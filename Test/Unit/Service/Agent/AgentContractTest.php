<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\QuoteFactory;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Translate\InlineInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Helper\Data as TaxHelper;
use Monei\MoneiPayment\Controller\Agent\Order;
use Monei\MoneiPayment\Service\Agent\AgentCatalog;
use Monei\MoneiPayment\Service\Agent\AgentHandler;
use Monei\MoneiPayment\Service\Agent\AgentHandlerInterface;
use Monei\MoneiPayment\Service\Agent\AgentRoutes;
use Monei\MoneiPayment\Service\Agent\AgentSignature;
use Monei\MoneiPayment\Service\Agent\NegativeAmount;
use Monei\MoneiPayment\Service\Quote\SetExpressAddressesOnQuote;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\FakeQuote;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The agent shop contract v1.2 (docs/plans/20261130-agent-shop-contract.md) on the signed routes, over a real
 * AgentRegistration (RegistrationFakes) with a test registration for store view 1 at the default scope.
 *
 * The quote and order work is a recording handler: a refused call must reach it zero times. Every test names the
 * bug it catches. The quote tests run the real AgentCatalog over Magento's pricing faked (FakeQuote): they check only
 * how Magento's figures become the answer. Tax, cart rules, stock and shipping rates need a real Magento (Task 14).
 */
class AgentContractTest extends TestCase
{
    use RegistrationFakes;

    private const SHOP = '00000000-0000-4000-8000-000000000001';
    private const SECRET = 'mksec_agent_shop_contract_test';
    private const T = 1796040000;

    /** The contract's fixed vector body, one line, UTF-8 */
    private const VECTOR = '{"type":"agent.quote","mode":"test","agentShopId":"00000000-0000-4000-8000-000000000001",'
        . '"agentCheckoutId":"ucs_contract_test","lines":[{"id":"sku-café","quantity":1}],"currency":"EUR"}';
    private const VECTOR_HEADER = 't=1796040000,v2=f65d31cc049dbc2628ef7cba521cd8218f9fbb2c0f68aeb4aba96e985a012106';

    /**
     * @var int
     */
    private int $now = self::T;

    /**
     * The handler calls: [method, request, store id, ...]
     *
     * @var array[]
     */
    private array $work = [];

    /**
     * @var Throwable|null What the handler throws
     */
    private ?Throwable $failure = null;

    /**
     * The guest quote that AgentCatalog prices
     *
     * @var FakeQuote
     */
    private FakeQuote $cart;

    /**
     * The catalog: product ID => [type, status, visibility, website IDs, custom options]
     *
     * @var array<int, array>
     */
    private array $products = [];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
        $this->db->rows['default/0/payment/monei/agent_enabled'] = '1';
        $this->flags->set('monei_agent_registration_default_0_test', [
            'scope' => 'default',
            'scopeId' => 0,
            'mode' => 'test',
            'agentShopId' => self::SHOP,
            'profileUrl' => 'https://shops.monei.com/as_1',
            'enabled' => true,
            'installPrefix' => '',
            'host' => 'shop.example',
            'storeId' => 1,
            'signingSecret' => self::SECRET,
        ]);
        $this->cart = new FakeQuote();
        $this->products[42] = [];
        $this->cart->figures[42] = ['name' => 'Organic cotton T-shirt', 'base_row_total' => 20.0, 'base_tax_amount' => 4.2];
    }

    /**
     * Contract test 1. Bug: the shop and MONEI sign different bytes or use different signature versions.
     */
    public function testTheFixedSignatureVectorVerifies(): void
    {
        $answer = $this->routes()->dispatch('POST', 'agent.quote', self::VECTOR, self::VECTOR_HEADER, 1);

        $this->assertSame(200, $answer['status']);
        $this->assertSame([[
            'quote',
            [
                'type' => 'agent.quote',
                'mode' => 'test',
                'agentShopId' => self::SHOP,
                'agentCheckoutId' => 'ucs_contract_test',
                'lines' => [['id' => 'sku-café', 'quantity' => 1]],
                'currency' => 'EUR',
            ],
            1,
        ]], $this->work);
    }

    /**
     * Contract tests 1 and 2: the age window is |now - t| <= 300, past and future.
     *
     * @dataProvider clocks
     */
    public function testTheSignedTimeMayDifferFromNowByUpTo300Seconds(int $now): void
    {
        $this->now = $now;

        $this->assertSame(200, $this->routes()->dispatch('POST', 'agent.quote', self::VECTOR, self::VECTOR_HEADER, 1)['status']);
    }

    public function clocks(): array
    {
        return [
            't 300 s in the past' => [self::T + 300],
            't 300 s in the future' => [self::T - 300],
        ];
    }

    /**
     * Contract test 2. Bug: a request crosses the time, route, store-view or shop boundary, a v1 signature or a
     * missing secret lets a forged call through, or a second `t` replays an old signed body. A refused call does
     * no quote or order work.
     *
     * @dataProvider refusals
     */
    public function testEachRefusalAnswers401AndDoesNoWork(
        string $type,
        int $storeId,
        string $header,
        int $now,
        array $state = [],
        ?string $body = null
    ): void {
        $this->now = $now;
        $code = 'monei_agent_registration_default_0_test';
        $this->flags->set($code, $state + $this->flags->get($code));

        $answer = $this->routes()->dispatch('POST', $type, $body ?? self::VECTOR, $header, $storeId);

        $this->assertSame(['status' => 401, 'body' => ['error' => 'signature']], $answer);
        $this->assertSame([], $this->work);
    }

    public function refusals(): array
    {
        $v2 = 'f65d31cc049dbc2628ef7cba521cd8218f9fbb2c0f68aeb4aba96e985a012106';
        $padded = substr(self::VECTOR, 0, -1) . ',"pad":"' . str_repeat('x', 262144) . '"}';
        $paddedHeader = 't=' . self::T . ',v2=' . hash_hmac('sha256', self::T . '.' . $padded, self::SECRET);

        return [
            'wrong signature' => ['agent.quote', 1, 't=1796040000,v2=' . str_repeat('0', 64), self::T],
            'stale t' => ['agent.quote', 1, self::VECTOR_HEADER, self::T + 301],
            'future t' => ['agent.quote', 1, self::VECTOR_HEADER, self::T - 301],
            'malformed t' => ['agent.quote', 1, 't=nope,v2=' . $v2, self::T],
            'a second t' => ['agent.quote', 1, 't=1796041000,t=1796040000,v2=' . $v2, self::T + 1000],
            'missing header' => ['agent.quote', 1, '', self::T],
            'v1 only' => ['agent.quote', 1, 't=1796040000,v1=' . $v2, self::T],
            'empty stored secret' => ['agent.quote', 1, self::VECTOR_HEADER, self::T, ['signingSecret' => '']],
            'agent.quote on the order route' => ['agent.order', 1, self::VECTOR_HEADER, self::T],
            'wrong agentShopId' => ['agent.quote', 1, self::VECTOR_HEADER, self::T, ['agentShopId' => 'as_other']],
            'store view with no registration' => ['agent.quote', 2, self::VECTOR_HEADER, self::T],
            'body over 256 KB' => ['agent.quote', 1, $paddedHeader, self::T, [], $padded],
        ];
    }

    /**
     * Contract v1.2 field rules. Bug: a field that breaks the contract types reaches the quote or order work, or a
     * null optional field is refused.
     *
     * @dataProvider requests
     */
    public function testAFieldThatBreaksItsRuleAnswers400(array $change, int $status): void
    {
        $request = array_replace($this->order(), $change);

        $answer = $this->routes()->dispatch('POST', 'agent.order', $this->body($request), $this->sign($request), 1);

        $this->assertSame($status, $answer['status']);
        $this->assertSame($status === 200 ? [$this->order()] : [], array_column($this->work, 1));
    }

    public function requests(): array
    {
        return [
            'empty lines' => [['lines' => []], 400],
            'quantity 0' => [['lines' => [['id' => '42', 'quantity' => 0]]], 400],
            'quantity "1"' => [['lines' => [['id' => '42', 'quantity' => '1']]], 400],
            'integer id' => [['lines' => [['id' => 42, 'quantity' => 1]]], 400],
            'agentCheckoutId over 128 characters' => [['agentCheckoutId' => 'ucs_' . str_repeat('a', 125)], 400],
            'two instruments' => [['bizumPhone' => '+34600000000'], 400],
            'no instrument' => [['sessionId' => null], 400],
            'null optional fields' => [[
                'selectedShipping' => null,
                'buyer' => ['email' => 'guest@example.com', 'name' => 'Ana Guest', 'phone' => null],
            ], 200],
        ];
    }

    /**
     * Bug: a GET reaches the quote or order work, gets the storefront's 404, or is cached.
     */
    public function testAGetAnswers405WithNoStore(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getMethod')->willReturn('GET');
        $request->method('getContent')->willReturn('');
        $request->method('getHeader')->willReturn(false);
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturnCallback(
            fn () => new Json($this->createMock(InlineInterface::class), new JsonSerializer())
        );
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $controller = new Order($this->routes(), $request, $jsonFactory, $storeManager);

        $sent = ['headers' => []];
        $response = $this->createMock(HttpInterface::class);
        $response->method('setHttpResponseCode')->willReturnCallback(function ($code) use (&$sent) {
            $sent['status'] = $code;
        });
        $response->method('setHeader')->willReturnCallback(function ($name, $value) use (&$sent) {
            $sent['headers'][$name] = $value;
        });
        $response->method('setBody')->willReturnCallback(function ($body) use (&$sent) {
            $sent['body'] = $body;
        });
        $controller->execute()->renderResult($response);

        $this->assertSame(405, $sent['status']);
        $this->assertSame('no-store', $sent['headers']['Cache-Control']);
        $this->assertSame('POST', $sent['headers']['Allow']);
        $this->assertSame('{"error":"method"}', $sent['body']);
        $this->assertSame([], $this->work);
    }

    /**
     * Contract "Non-200 answers": a quote while the AgentShop is not registered, agent sales are off, or the mode
     * does not match is 404. Bug: a quote is priced for a shop that does not sell through agents, also after a
     * failed deregister left the registration enabled while the merchant turned the toggle off.
     *
     * @dataProvider unregistered
     */
    public function testAQuoteWhileNotSellingAnswers404(array $state, string $toggle, string $mode): void
    {
        $code = 'monei_agent_registration_default_0_test';
        $this->flags->set($code, $state + $this->flags->get($code));
        // Live is registered and on too, so only the mode differs in the live row.
        $this->flags->set(
            'monei_agent_registration_default_0_live',
            ['mode' => 'live', 'agentShopId' => 'as_live', 'signingSecret' => 'mksec_live'] + $this->flags->get($code)
        );
        $this->db->rows['default/0/payment/monei/agent_enabled'] = $toggle;
        $this->db->rows['default/0/payment/monei/mode'] = $mode;

        $answer = $this->routes()->dispatch('POST', 'agent.quote', self::VECTOR, self::VECTOR_HEADER, 1);

        $this->assertSame(['status' => 404, 'body' => ['error' => 'mode']], $answer);
        $this->assertSame([], $this->work);
    }

    public function unregistered(): array
    {
        return [
            'deregistered' => [['enabled' => false], '1', '1'],
            'enabled registration, toggle off' => [[], '0', '1'],
            'store view in live mode' => [[], '1', '2'],
        ];
    }

    /**
     * Contract "Non-200 answers": an order while not selling or in another mode is 200 `{"error":"mode"}`. Bug:
     * MONEI gets a non-200 and retries an order that the shop refuses, a failed deregister that left the
     * registration enabled lets an order through while the toggle is off, or a payment starts in the wrong mode.
     *
     * @dataProvider notSelling
     */
    public function testAnOrderWhileNotSellingAnswersMode(array $state, string $toggle, string $mode): void
    {
        $code = 'monei_agent_registration_default_0_test';
        $this->flags->set($code, $state + $this->flags->get($code));
        $this->flags->set(
            'monei_agent_registration_default_0_live',
            ['mode' => 'live', 'agentShopId' => 'as_live', 'signingSecret' => 'mksec_live'] + $this->flags->get($code)
        );
        $this->db->rows['default/0/payment/monei/agent_enabled'] = $toggle;
        $this->db->rows['default/0/payment/monei/mode'] = $mode;
        $routes = new AgentRoutes(
            $this->registration(),
            new AgentSignature($this->registration(), $this->clock()),
            new AgentHandler($this->catalog())
        );
        $request = $this->order();

        $answer = $routes->dispatch('POST', 'agent.order', $this->body($request), $this->sign($request), 1);

        $this->assertSame(200, $answer['status']);
        $this->assertSame('{"error":"mode"}', json_encode($answer['body']));
    }

    public function notSelling(): array
    {
        return [
            'deregistered' => [['enabled' => false], '1', '1'],
            'enabled registration, toggle off' => [[], '0', '1'],
            'store view in live mode' => [[], '1', '2'],
        ];
    }

    /**
     * Bug: an order while agent sales are off is refused before its replay, so a paid attempt never completes;
     * the order work must get the request with `enabled` false.
     */
    public function testAnOrderWhileTheToggleIsOffStillReachesTheOrderWork(): void
    {
        $this->db->rows['default/0/payment/monei/agent_enabled'] = '0';
        $request = $this->order();

        $answer = $this->routes()->dispatch('POST', 'agent.order', $this->body($request), $this->sign($request), 1);

        $this->assertSame(200, $answer['status']);
        $this->assertSame([['order', $request, 1, 'test', false]], $this->work);
    }

    /**
     * Contract "Non-200 answers": a temporary failure is 503, a negative quote amount 422. Bug: a lock wait that
     * runs out gives a 500 page, or a negative quote reaches MONEI as a priced quote.
     *
     * @dataProvider failures
     */
    public function testAFailureOfTheWorkAnswersItsStatus(Throwable $failure, array $expected): void
    {
        $this->failure = $failure;

        $answer = $this->routes()->dispatch('POST', 'agent.quote', self::VECTOR, self::VECTOR_HEADER, 1);

        $this->assertSame($expected, $answer);
    }

    public function failures(): array
    {
        return [
            'lock wait ran out' => [new RuntimeException('lock'), ['status' => 503, 'body' => ['error' => 'unavailable']]],
            'Magento error' => [
                new LocalizedException(__('lock')),
                ['status' => 503, 'body' => ['error' => 'unavailable']],
            ],
            'negative amount' => [new NegativeAmount('negative'), ['status' => 422, 'body' => ['error' => 'amount']]],
        ];
    }

    /**
     * Contract tests 27 (quote part) and 3: the quote answer is the contract's quote literal, field for field, in key
     * order. Bug: MONEI refuses the quote (an integer ID, a missing field, totals that do not add up, a shipping
     * option gross of tax), and the agent platform gets 503.
     */
    public function testAQuoteAnswersTheContractQuoteLiteral(): void
    {
        $this->cart->setData('base_grand_total', 30.25);
        $this->cart->shipping->addData([
            'base_shipping_amount' => 5.0,
            'base_shipping_tax_amount' => 1.05,
            'base_tax_amount' => 5.25,
        ]);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 5.0], ['local_pickup:2', 'Local pickup', '', 0.0]];
        $request = $this->quote(['selectedShipping' => 'flat_rate:1']);
        $routes = new AgentRoutes(
            $this->registration(),
            new AgentSignature($this->registration(), $this->clock()),
            new AgentHandler($this->catalog())
        );

        $answer = $routes->dispatch('POST', 'agent.quote', $this->body($request), $this->sign($request), 1);

        $this->assertSame(200, $answer['status']);
        $this->assertSame(
            '{"lines":[{"id":"42","title":"Organic cotton T-shirt","quantity":2,"unitAmount":1000,"amountTax":420,'
            . '"amountTotal":2420}],"shippingOptions":[{"id":"flat_rate:1","title":"Flat rate","amount":500},'
            . '{"id":"local_pickup:2","title":"Local pickup","amount":0}],"totals":{"subtotal":2000,"tax":525,'
            . '"shipping":500,"total":3025},"currency":"EUR","messages":[]}',
            json_encode($answer['body'])
        );
    }

    /**
     * Contract quote rules 1, 3 and 5. Each line takes the change of the rounded running sum, and the last priced
     * line (not the free line after it) takes what is left. Bug: per-line rounding makes the lines add up to 899
     * while the payment charges 898, or a free line gets -1, and MONEI refuses the quote.
     */
    public function testTheLastPricedLineTakesTheRoundingRemainder(): void
    {
        foreach ([43, 44, 45] as $id) {
            $this->products[$id] = [];
            $this->cart->figures[$id] = ['name' => 'Tee ' . $id, 'base_row_total' => 2.997, 'base_tax_amount' => 0.6294];
        }
        $this->products[46] = [];
        $this->cart->figures[46] = ['name' => 'Gift', 'base_row_total' => 0.0, 'base_tax_amount' => 0.0];
        $this->cart->setData('base_grand_total', 10.86);
        $this->cart->shipping->setData('base_tax_amount', 1.88);
        $request = $this->quote(['lines' => [
            ['id' => '43', 'quantity' => 3],
            ['id' => '44', 'quantity' => 1],
            ['id' => '45', 'quantity' => 1],
            ['id' => '46', 'quantity' => 1],
        ], 'shippingAddress' => null]);

        $quote = $this->catalog()->calculate($request, 1)['quote'];

        $this->assertSame([
            ['id' => '43', 'title' => 'Tee 43', 'quantity' => 3, 'unitAmount' => 100, 'amountTax' => 63, 'amountTotal' => 363],
            ['id' => '44', 'title' => 'Tee 44', 'quantity' => 1, 'unitAmount' => 299, 'amountTax' => 63, 'amountTotal' => 362],
            ['id' => '45', 'title' => 'Tee 45', 'quantity' => 1, 'unitAmount' => 299, 'amountTax' => 62, 'amountTotal' => 361],
            ['id' => '46', 'title' => 'Gift', 'quantity' => 1, 'unitAmount' => 0, 'amountTax' => 0, 'amountTotal' => 0],
        ], $quote['lines']);
        $this->assertSame(['subtotal' => 898, 'tax' => 188, 'shipping' => 0, 'total' => 1086], $quote['totals']);
    }

    /**
     * Contract quote rules 2 and 4: `totals.shipping` and the selected option are the rate net of tax after the
     * cart-rule shipping discount. Bug: the option shows 500 while the total charges 300, and MONEI refuses the
     * quote, or the shipping tax is counted in the line taxes.
     */
    public function testShippingIsNetOfTheCartRuleShippingDiscount(): void
    {
        $this->cart->setData('base_grand_total', 27.83);
        $this->cart->shipping->addData([
            'base_shipping_amount' => 5.0,
            'base_shipping_discount_amount' => 2.0,
            'base_shipping_tax_amount' => 0.63,
            'base_tax_amount' => 4.83,
        ]);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 5.0], ['local_pickup:2', 'Local pickup', '', 0.0]];

        $quote = $this->catalog()->calculate($this->quote(['selectedShipping' => 'flat_rate:1']), 1)['quote'];

        $this->assertSame(
            '{"lines":[{"id":"42","title":"Organic cotton T-shirt","quantity":2,"unitAmount":1000,"amountTax":420,'
            . '"amountTotal":2420}],"shippingOptions":[{"id":"flat_rate:1","title":"Flat rate","amount":300},'
            . '{"id":"local_pickup:2","title":"Local pickup","amount":0}],"totals":{"subtotal":2000,"tax":483,'
            . '"shipping":300,"total":2783},"currency":"EUR","messages":[]}',
            json_encode($quote)
        );
    }

    /**
     * Contract "Non-200 answers": a quote with a negative amount is 422. Bug: a cart whose discount takes the
     * subtotal below zero reaches MONEI as a priced quote.
     */
    public function testANegativeSubtotalThrowsNegativeAmount(): void
    {
        $this->cart->figures[42] = ['name' => 'Tee', 'base_row_total' => 20.0, 'base_discount_amount' => 20.0];
        $this->cart->setData('base_grand_total', 3.0);
        $this->cart->shipping->addData(['base_shipping_amount' => 5.0]);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 5.0]];

        $this->expectException(NegativeAmount::class);

        $this->catalog()->calculate($this->quote(['selectedShipping' => 'flat_rate:1']), 1);
    }

    /**
     * Contract quote message `not_found`. Bug: an agent buys a product that the storefront does not sell (disabled,
     * in another website, hidden, a type the quote cannot price, or one that needs a custom option).
     *
     * @dataProvider unsellable
     */
    public function testAProductTheStorefrontDoesNotSellIsNotFound(string $id, array $product): void
    {
        $this->products[(int) $id] = $product;
        $this->cart->figures[(int) $id] = ['name' => 'Tee', 'base_row_total' => 10.0];

        $quote = $this->catalog()->calculate($this->quote(['lines' => [['id' => $id, 'quantity' => 1]]]), 1)['quote'];

        $this->assertSame([], $quote['lines']);
        $this->assertSame([['code' => 'not_found', 'lineId' => $id]], $quote['messages']);
    }

    public function unsellable(): array
    {
        return [
            'not a product ID' => ['sku-café', []],
            'unknown ID' => ['99', ['missing' => true]],
            'disabled' => ['50', ['status' => 2]],
            'in another website' => ['50', ['websites' => [2]]],
            'not visible, with no visible parent' => ['50', ['visibility' => 1]],
            'bundle' => ['50', ['type' => 'bundle']],
            'a required custom option' => ['50', ['options' => [new DataObject(['is_require' => '1'])]]],
        ];
    }

    /**
     * Contract quote message `out_of_stock`. Bug: a stock refusal from Magento gives a 503, drops the whole quote,
     * or keeps the line at a quantity the shop cannot sell.
     */
    public function testAStockRefusalLeavesTheLineOutWithOutOfStock(): void
    {
        $this->products[47] = [];
        $this->cart->stockErrors[47] = 'The requested qty is not available';

        $request = $this->quote([
            'lines' => [['id' => '42', 'quantity' => 2], ['id' => '47', 'quantity' => 1]],
            'shippingAddress' => null,
        ]);
        $quote = $this->catalog()->calculate($request, 1)['quote'];

        $this->assertSame(['42'], array_column($quote['lines'], 'id'));
        $this->assertSame([['code' => 'out_of_stock', 'lineId' => '47']], $quote['messages']);
    }

    /**
     * Technical Details "Quote", `no_shipping`. Bug: a physical cart that cannot ship reaches checkout with no
     * message, or the first quote (no address yet) or a virtual cart gets `no_shipping`.
     *
     * @dataProvider shippingCases
     */
    public function testShippingMessages(array $change, bool $isVirtual, array $rates, array $options, array $messages): void
    {
        $this->cart->virtual = $isVirtual;
        $this->cart->shipping->rates = $rates;

        $quote = $this->catalog()->calculate($this->quote($change), 1)['quote'];

        $this->assertSame($options, $quote['shippingOptions']);
        $this->assertSame($messages, $quote['messages']);
    }

    public function shippingCases(): array
    {
        $flat = [['flatrate_flatrate', 'Flat Rate', 'Fixed', 5.0]];

        return [
            'a country with no rates' => [[], false, [], [], [['code' => 'no_shipping']]],
            'an unknown selectedShipping' => [
                ['selectedShipping' => 'tablerate_bestway'],
                false,
                $flat,
                [['id' => 'flatrate_flatrate', 'title' => 'Flat Rate - Fixed', 'amount' => 500]],
                [['code' => 'no_shipping']],
            ],
            'no country yet' => [['shippingAddress' => null], false, $flat, [], []],
            'a virtual cart' => [[], true, $flat, [], []],
        ];
    }

    /**
     * Contract tests 28 (quote part): JPY and JOD are refused by name, and a request in another currency than the
     * base currency gets `price_changed`. The answer stays in the base currency. Bug: a decimals check lets JOD (3
     * decimals) through, or the shop quotes base-currency amounts as if they were in the requested currency.
     *
     * @dataProvider currencies
     */
    public function testACurrencyTheShopCannotQuoteGetsPriceChanged(string $base, string $requested): void
    {
        $this->baseCurrency = $base;

        $quote = $this->catalog()->calculate($this->quote(['currency' => $requested, 'shippingAddress' => null]), 1)['quote'];

        $this->assertSame($base, $quote['currency']);
        $this->assertSame([['code' => 'price_changed']], $quote['messages']);
    }

    public function currencies(): array
    {
        return [
            'JPY base' => ['JPY', 'JPY'],
            'JOD base' => ['JOD', 'JOD'],
            'request in another currency' => ['EUR', 'USD'],
        ];
    }

    /**
     * Get the routes over a recording handler
     *
     * @return AgentRoutes
     */
    private function routes(): AgentRoutes
    {
        $handler = new class ($this) implements AgentHandlerInterface {
            /**
             * @var AgentContractTest
             */
            private AgentContractTest $test;

            public function __construct(AgentContractTest $test)
            {
                $this->test = $test;
            }

            public function quote(array $request, int $storeId): array
            {
                return $this->test->record(['quote', $request, $storeId]);
            }

            public function order(array $request, int $storeId, string $mode, bool $enabled): array
            {
                return $this->test->record(['order', $request, $storeId, $mode, $enabled]);
            }
        };

        return new AgentRoutes(
            $this->registration(),
            new AgentSignature($this->registration(), $this->clock()),
            $handler
        );
    }

    /**
     * Record a handler call, then throw the set failure
     *
     * @param array $call
     * @return array
     */
    public function record(array $call): array
    {
        $this->work[] = $call;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return [];
    }

    /**
     * @return DateTime A clock frozen at $this->now
     */
    private function clock(): DateTime
    {
        $clock = $this->createMock(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(fn () => $this->now);

        return $clock;
    }

    /**
     * Get the real AgentCatalog over the faked Magento edges: the quote factory, the product repository, the
     * configurable type, the store and the tax helper
     *
     * @return AgentCatalog
     */
    private function catalog(): AgentCatalog
    {
        $quoteFactory = $this->createMock(QuoteFactory::class);
        $quoteFactory->method('create')->willReturnCallback(fn () => $this->cart);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function ($id) {
            $state = $this->products[$id] ?? ['missing' => true];
            if (!empty($state['missing'])) {
                throw new NoSuchEntityException(__('No such product.'));
            }
            $product = $this->createMock(Product::class);
            $product->method('getId')->willReturn($id);
            $product->method('getTypeId')->willReturn($state['type'] ?? 'simple');
            $product->method('getStatus')->willReturn($state['status'] ?? 1);
            $product->method('getVisibility')->willReturn($state['visibility'] ?? 4);
            $product->method('getWebsiteIds')->willReturn($state['websites'] ?? [1]);
            $product->method('getOptions')->willReturn($state['options'] ?? []);

            return $product;
        });
        $configurable = $this->createMock(Configurable::class);
        $configurable->method('getParentIdsByChild')->willReturn([]);
        $taxHelper = $this->createMock(TaxHelper::class);
        $taxHelper->method('getShippingPrice')->willReturnArgument(0);

        return new AgentCatalog(
            $quoteFactory,
            $repository,
            $configurable,
            $this->storeManager(),
            $taxHelper,
            new SetExpressAddressesOnQuote()
        );
    }

    /**
     * @param array $change Fields to replace; a null field is left out
     * @return array A quote request for two of product 42, shipped to Madrid
     */
    private function quote(array $change = []): array
    {
        $request = array_replace([
            'type' => 'agent.quote',
            'mode' => 'test',
            'agentShopId' => self::SHOP,
            'agentCheckoutId' => 'ucs_contract_test',
            'lines' => [['id' => '42', 'quantity' => 2]],
            'currency' => 'EUR',
            'shippingAddress' => [
                'street_address' => 'Calle Mayor 1',
                'address_locality' => 'Madrid',
                'postal_code' => '28013',
                'address_country' => 'ES',
                'first_name' => 'Ana',
                'last_name' => 'Guest',
            ],
        ], $change);

        return array_filter($request, static fn ($value): bool => $value !== null);
    }

    /**
     * @return array A valid card order request
     */
    private function order(): array
    {
        return [
            'type' => 'agent.order',
            'mode' => 'test',
            'agentShopId' => self::SHOP,
            'agentCheckoutId' => 'ucs_contract_test',
            'attempt' => 1,
            'lines' => [['id' => '42', 'quantity' => 2]],
            'currency' => 'EUR',
            'buyer' => ['email' => 'guest@example.com', 'name' => 'Ana Guest'],
            'expectedTotal' => 3025,
            'submitBefore' => self::T + 300,
            'sessionId' => 'ucp_contract_test',
        ];
    }

    /**
     * @param array $request
     * @return string The request as MONEI sends it
     */
    private function body(array $request): string
    {
        return json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array $request
     * @return string A valid MONEI-Signature header for the request at T
     */
    private function sign(array $request): string
    {
        return 't=' . self::T . ',v2=' . hash_hmac('sha256', self::T . '.' . $this->body($request), self::SECRET);
    }
}
