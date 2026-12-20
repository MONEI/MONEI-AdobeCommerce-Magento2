<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\GetPageByIdentifierInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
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
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as ObjectManagerHelper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Api\Data\QuoteDetailsInterface;
use Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory;
use Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory;
use Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory;
use Magento\Tax\Api\Data\TaxDetailsInterface;
use Magento\Tax\Api\Data\TaxDetailsItemInterface;
use Magento\Tax\Api\TaxCalculationInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Magento\Tax\Model\Sales\Quote\ItemDetails;
use Magento\Tax\Model\Sales\Quote\QuoteDetails;
use Magento\Tax\Model\TaxClass\Key as TaxClassKey;
use Monei\MoneiPayment\Api\PaymentProcessorInterface;
use Monei\MoneiPayment\App\AgentFeedAction;
use Monei\MoneiPayment\Controller\Agent\Order;
use Monei\MoneiPayment\Controller\Agent\Quote;
use Monei\MoneiPayment\Controller\Router\AgentFeed as FeedRouter;
use Monei\MoneiPayment\Cron\CleanUpAgentOrders;
use Monei\MoneiPayment\Service\Agent\AgentCatalog;
use Monei\MoneiPayment\Service\Agent\AgentFeed;
use Monei\MoneiPayment\Service\Agent\AgentHandlerInterface;
use Monei\MoneiPayment\Service\Agent\AgentRoutes;
use Monei\MoneiPayment\Service\Agent\AgentSignature;
use Monei\MoneiPayment\Service\Agent\GuestPrice;
use Monei\MoneiPayment\Service\Agent\NegativeAmount;
use Monei\MoneiPayment\Service\Quote\SetExpressAddressesOnQuote;
use Monei\ApiException;
use Monei\Model\Payment;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\FakeOrder;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\FakeQuote;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\OrderFakes;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The agent shop contract (docs/plans/20261130-agent-shop-contract.md) on the signed routes, over a real
 * AgentRegistration (RegistrationFakes) with a test registration for store view 1 at the default scope.
 *
 * The route tests use a recording handler: a refused call must reach it zero times. Every test names the
 * bug it catches. The quote tests run the real AgentCatalog over Magento's pricing faked (FakeQuote): they check only
 * how Magento's figures become the answer. Tax, cart rules, stock and shipping rates need a real Magento.
 *
 * The order tests run the real AgentOrder, AgentAttempts, AgentCatalog and CreatePayment (OrderFakes). Each order
 * answer is compared with its contract literal from "Example answers" (test 27): only `orderRef`, `paymentId`, `orderUrl` and the shop `message` are the
 * shop's own. The orders get increment IDs from 1234 up, as the literals use.
 */
class AgentContractTest extends TestCase
{
    use RegistrationFakes;
    use OrderFakes;

    private const SHOP = '00000000-0000-4000-8000-000000000001';
    private const SECRET = 'mksec_agent_shop_contract_test';
    private const T = 1796040000;

    /** The contract's fixed vector body, one line, UTF-8 */
    private const VECTOR = '{"type":"agent.quote","mode":"test","agentShopId":"00000000-0000-4000-8000-000000000001",'
        . '"agentCheckoutId":"ucs_contract_test","lines":[{"id":"sku-café","quantity":1}],"currency":"EUR"}';
    private const VECTOR_HEADER = 't=1796040000,v2=f65d31cc049dbc2628ef7cba521cd8218f9fbb2c0f68aeb4aba96e985a012106';

    private const PAYMENT_ID = 'af6029f80f5fc73a8ad2753eea0b1be0';
    private const OTHER_PAYMENT_ID = 'bf6029f80f5fc73a8ad2753eea0b1be0';

    /** The contract's success literal for order 1234, before the callback paid it */
    private const UNPAID_1234 = '{"paymentId":"af6029f80f5fc73a8ad2753eea0b1be0","amount":3025,"currency":"EUR",'
        . '"orderRef":"1234","orderPaid":false,"orderUrl":"https://shop.example/sales/guest/form/"}';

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
     * @var Throwable|null What the handler and the feed's product collection throw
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

    /**
     * @var bool Whether the store view shows catalog prices with tax
     */
    private bool $displaysTax = false;

    /**
     * @var bool Whether the carrier rates include tax
     */
    private bool $shippingIncludesTax = false;

    /**
     * The tax calculations that GuestPrice asked for
     *
     * @var QuoteDetailsInterface[]
     */
    private array $taxRequests = [];

    /**
     * The CMS pages of store view 1: identifier => active
     *
     * @var array<string, bool>
     */
    private array $pages = ['privacy-policy-cookie-restriction-mode' => true, 'terms-and-conditions' => true];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
        $this->db->rows['default/0/payment/monei/agent_enabled'] = '1';
        $this->db->rows['default/0/payment/monei/test_api_key'] = 'mk_test_default';
        $this->db->rows['default/0/payment/monei/test_signing_secret'] = self::SECRET;
        $this->cachedConfig['default/0/payment/monei/test_api_key'] = 'mk_test_default';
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
        $this->setUpOrderFakes();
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
     * Contract "Quote and order fields" rules. Bug: a field that breaks the contract types reaches the quote or order work, or a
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
            'lowercase currency' => [['currency' => 'eur'], 400],
            'lines not a list' => [['lines' => ['a' => ['id' => '42', 'quantity' => 1]]], 400],
            'selectedShipping not a string' => [['selectedShipping' => 1], 400],
            'an address field not a string' => [['shippingAddress' => ['postal_code' => 28013]], 400],
            'negative attempt' => [['attempt' => -1], 400],
            'negative expectedTotal' => [['expectedTotal' => -1], 400],
            'no submitBefore' => [['submitBefore' => null], 400],
            'sessionId without ucp_' => [['sessionId' => 'cs_contract_test'], 400],
            'invalid buyer email' => [['buyer' => ['email' => 'guest', 'name' => 'Ana Guest']], 400],
            'blank buyer name' => [['buyer' => ['email' => 'guest@example.com', 'name' => ' ']], 400],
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
        $sent = $this->sendToController(Order::class, 'GET', '', false);

        $this->assertSame(405, $sent['status']);
        $this->assertSame('no-store', $sent['headers']['Cache-Control']);
        $this->assertSame('POST', $sent['headers']['Allow']);
        $this->assertSame('{"error":"method"}', $sent['body']);
        $this->assertSame([], $this->work);
    }

    /**
     * Bug: the controller reads another header than `MONEI-Signature`, a parsed body instead of the raw bytes, or
     * another store view, so every signed call answers 401; or a proxy caches an answer.
     */
    public function testASignedPostReachesTheWorkWithNoStore(): void
    {
        $sent = $this->sendToController(Quote::class, 'POST', self::VECTOR, self::VECTOR_HEADER);

        $this->assertSame([200, 'no-store'], [$sent['status'], $sent['headers']['Cache-Control']]);
        $this->assertSame([['quote', 1]], array_map(fn (array $call): array => [$call[0], $call[2]], $this->work));
    }

    /**
     * Run a signed route's controller for store view 1 over the recording handler
     *
     * @param string $class Order or Quote
     * @param string $method
     * @param string $body
     * @param string|false $signature The MONEI-Signature header, or false when it is missing
     * @return array{status: int, headers: array<string, string>, body: string} What the response sent
     */
    private function sendToController(string $class, string $method, string $body, $signature): array
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getMethod')->willReturn($method);
        $request->method('getContent')->willReturn($body);
        $request->method('getHeader')->willReturnCallback(
            fn ($name) => $name === 'MONEI-Signature' ? $signature : false
        );
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturnCallback(
            fn () => new Json($this->createMock(InlineInterface::class), new JsonSerializer())
        );
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $controller = new $class($this->routes(), $request, $jsonFactory, $storeManager);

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

        return $sent;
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
        $this->cachedConfig['default/0/payment/monei/mode'] = $mode;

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
     * registration enabled lets an order through while the toggle is off, or a payment starts in the wrong mode or
     * with another key than the registered scope's.
     *
     * @dataProvider notSelling
     */
    public function testAnOrderWhileNotSellingAnswersMode(
        array $state,
        string $toggle,
        string $mode,
        ?string $paymentMode = null,
        array $cachedConfig = [],
        array $committed = []
    ): void {
        $code = 'monei_agent_registration_default_0_test';
        $this->flags->set($code, $state + $this->flags->get($code));
        $this->flags->set(
            'monei_agent_registration_default_0_live',
            ['mode' => 'live', 'agentShopId' => 'as_live', 'signingSecret' => 'mksec_live'] + $this->flags->get($code)
        );
        $this->db->rows['default/0/payment/monei/agent_enabled'] = $toggle;
        $this->db->rows['default/0/payment/monei/mode'] = $mode;
        $this->cachedConfig['default/0/payment/monei/mode'] = $paymentMode ?? $mode;
        $this->cachedConfig = $cachedConfig + $this->cachedConfig;
        $this->db->rows = $committed + $this->db->rows;
        $routes = new AgentRoutes(
            $this->registration(),
            new AgentSignature($this->registration(), $this->clock()),
            $this->handler(),
            $this->createMock(Logger::class)
        );
        $request = $this->order();

        $answer = $routes->dispatch('POST', 'agent.order', $this->body($request), $this->sign($request), 1);

        $this->assertSame(200, $answer['status']);
        $this->assertSame('{"error":"mode"}', json_encode($answer['body']));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
        $this->assertNull($this->attemptRow(1));
    }

    public function notSelling(): array
    {
        return [
            'deregistered' => [['enabled' => false], '1', '1'],
            'enabled registration, toggle off' => [[], '0', '1'],
            'store view in live mode' => [[], '1', '2'],
            // The payment takes its key from the config cache, which reads env.php and config.php too.
            'live mode locked in env.php over a test row' => [[], '1', '1', '2'],
            // The website's own key, refused as a duplicate registration, is what the store view's payment uses.
            'a website key over the registered default key' => [
                [],
                '1',
                '1',
                null,
                ['store/1/payment/monei/test_api_key' => 'mk_test_website'],
            ],
            // A Connect switch to another account whose register got 409: MONEI still signs for the old key.
            'a switched key whose register failed' => [
                [],
                '1',
                '1',
                null,
                ['default/0/payment/monei/test_api_key' => 'mk_test_other'],
                [
                    'default/0/payment/monei/test_api_key' => 'mk_test_other',
                    'default/0/payment/monei/test_signing_secret' => 'mksec_other',
                ],
            ],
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
     * Contract "Non-200 answers": a temporary failure is 503, a negative quote amount 422. Bug: a lock wait, a
     * database error or a PHP error gives a 500 page, or a negative quote reaches MONEI as a priced quote.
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
            'a PHP error' => [new \TypeError('type'), ['status' => 503, 'body' => ['error' => 'unavailable']]],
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
            $this->handler(),
            $this->createMock(Logger::class)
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
     * Contract quote rules 2–4, with a shipping rate that includes tax: a 10% cart rule on the 5.00 rate leaves 4.59
     * with tax, so 3.79 net and 0.80 tax. Magento keeps the 0.07 above the 4.13 − 0.41 excluding-tax discount as the
     * shipping discount tax compensation. Bug (dev stack): the 0.07 went into the lines, so a 18.00 line
     * showed 18.07 and the shipping 3.72.
     */
    public function testShippingTakesItsDiscountTaxCompensation(): void
    {
        $this->cart->figures[42] = ['name' => 'Cap', 'base_row_total' => 20.0, 'base_discount_amount' => 2.0];
        $this->cart->setData('base_grand_total', 22.59);
        $this->cart->shipping->addData([
            'base_shipping_amount' => 4.13,
            'base_shipping_discount_amount' => 0.41,
            'base_shipping_discount_tax_compensation_amount' => 0.07,
            'base_shipping_tax_amount' => 0.8,
            'base_tax_amount' => 0.8,
        ]);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 4.13]];

        $quote = $this->catalog()->calculate($this->quote(['selectedShipping' => 'flat_rate:1']), 1)['quote'];

        $this->assertSame(
            '{"lines":[{"id":"42","title":"Cap","quantity":2,"unitAmount":900,"amountTax":0,"amountTotal":1800}],'
            . '"shippingOptions":[{"id":"flat_rate:1","title":"Flat rate","amount":379}],"totals":{"subtotal":1800,'
            . '"tax":80,"shipping":379,"total":2259},"currency":"EUR","messages":[]}',
            json_encode($quote)
        );
    }

    /**
     * Contract quote rule 2: an option the agent has not selected is net of tax too, at the cart's addresses. Bug
     * (dev stack): with shipping prices that include tax, catalog prices shown with tax and cart prices
     * shown without, Magento's tax helper skips the conversion, and the option shows the gross 500 while the same
     * rate, once selected, charges 413 net.
     */
    public function testAnUnselectedShippingOptionIsNetOfTax(): void
    {
        $this->shippingIncludesTax = true;
        $this->cart->shipping->dataModel = $this->createMock(AddressInterface::class);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 5.0], ['local_pickup:2', 'Local pickup', '', 0.0]];

        $quote = $this->catalog()->calculate($this->quote(), 1)['quote'];

        $this->assertSame([
            ['id' => 'flat_rate:1', 'title' => 'Flat rate', 'amount' => 413],
            ['id' => 'local_pickup:2', 'title' => 'Local pickup', 'amount' => 0],
        ], $quote['shippingOptions']);
        $this->assertSame($this->cart->shipping->dataModel, $this->taxRequests[0]->getShippingAddress());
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
     * Contract "`agent.quote`" message codes, `no_shipping`. Bug: a physical cart that cannot ship reaches checkout
     * with no message, a carrier that cannot ship is offered at 0, or the first quote (no address yet) or a virtual
     * cart gets `no_shipping`.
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
            // "Show Method if Not Applicable" adds an error rate with no price.
            'a carrier that cannot ship to the address' => [
                ['selectedShipping' => 'ups_error'],
                false,
                array_merge($flat, [['ups_error', 'UPS', '', 0.0, 'This shipping method is not available.']]),
                [['id' => 'flatrate_flatrate', 'title' => 'Flat Rate - Fixed', 'amount' => 500]],
                [['code' => 'no_shipping']],
            ],
            'no country yet' => [['shippingAddress' => null], false, $flat, [], []],
            'a virtual cart' => [[], true, $flat, [], []],
        ];
    }

    /**
     * Dev stack finding. A quote whose street address the order would refuse (for example a Spanish address
     * with no region) answers `no_shipping` with no options, so the agent fixes the address before the order. A
     * coarse locality with no street still gets its options. Bug: the agent learns of a bad address only at order
     * time, as `total_changed`; or every shipping estimate is refused.
     *
     * @dataProvider validatedAddresses
     */
    public function testAQuoteRefusesAStreetAddressTheOrderWouldRefuse(array $address, array $options, array $messages): void
    {
        $this->cart->shipping->rates = [['flatrate_flatrate', 'Flat Rate', 'Fixed', 5.0]];
        $this->cart->shipping->errors = ['"regionId" is required. Enter and try again.'];

        $quote = $this->catalog()->calculate($this->quote(['shippingAddress' => $address]), 1)['quote'];

        $this->assertSame([$options, $messages], [$quote['shippingOptions'], $quote['messages']]);
    }

    public function validatedAddresses(): array
    {
        return [
            'a street address' => [
                ['street_address' => 'Calle Mayor 1', 'address_locality' => 'Madrid', 'postal_code' => '28013', 'address_country' => 'ES'],
                [],
                [['code' => 'no_shipping']],
            ],
            'a country and a postal code only' => [
                ['postal_code' => '28013', 'address_country' => 'ES'],
                [['id' => 'flatrate_flatrate', 'title' => 'Flat Rate - Fixed', 'amount' => 500]],
                [],
            ],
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
     * Contract tests 4 and 27 (success part). A fresh attempt places a guest order on the instrument's
     * gateway under the reserved increment ID, creates one SALE payment for it, and answers the success shape with
     * `orderPaid: false` and the guest-form `orderUrl`. Bug: a guest needs an account, the callback ignores an order
     * on another gateway, MONEI's identity check fails on snake-cased metadata, the card token or the Bizum phone is
     * missing, the callback cannot tell a test payment from a live one after a mode switch, or the attempt stores no
     * lines fingerprint and every callback holds its order.
     *
     * @dataProvider instruments
     */
    public function testAFreshAttemptPlacesAGuestOrderAndCreatesItsPayment(
        array $instrument,
        string $method,
        array $payload
    ): void {
        $this->sellTheTShirt();

        $answer = $this->handler()->order($this->orderRequest($instrument), 1, 'test', true);

        $this->assertSame(self::UNPAID_1234, self::encode($answer));
        $order = $this->orderByRef('1234');
        $this->assertSame(
            [$method, 'guest', true, 0, 'guest@example.com'],
            [
                $order->getPayment()->getMethod(),
                $order->getData('checkout_method'),
                (bool) $order->getData('customer_is_guest'),
                (int) $order->getData('customer_group_id'),
                $order->getData('customer_email'),
            ]
        );
        $this->assertSame([['is_active' => false]], $this->savedCarts);
        $address = [
            'line1' => 'Calle Mayor 1',
            'city' => 'Madrid',
            'zip' => '28013',
            'country' => 'ES',
        ];
        $this->assertEquals([[
            'amount' => 3025,
            'currency' => 'EUR',
            'orderId' => '1234',
            'callbackUrl' => 'https://shop.example/monei/payment/callback/',
            'completeUrl' => 'https://shop.example/monei/payment/complete/',
            'cancelUrl' => 'https://shop.example/monei/payment/cancel/',
            'transactionType' => 'SALE',
            'autoRecover' => false,
            'generatePaymentToken' => false,
            'customer' => ['name' => 'Ana Guest', 'email' => 'guest@example.com'],
            'billingDetails' => ['address' => $address],
            'shippingDetails' => ['address' => $address],
            'metadata' => ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => 1, 'magento_store_id' => '1'],
        ] + $payload], $this->creates);
        $row = $this->attemptRow(1);
        $this->assertSame(
            ['finished', self::PAYMENT_ID, (int) $order->getEntityId()],
            [$row['state'], $row['result']['paymentId'], $row['order_entity_id']]
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row['lines_fingerprint']);
        $this->assertSame(
            [self::PAYMENT_ID, 'test'],
            [$order->getData('monei_payment_id'), $order->getPayment()->getAdditionalInformation('monei_payment_mode')]
        );
    }

    public function instruments(): array
    {
        return [
            'card' => [
                [],
                'monei_card',
                ['allowedPaymentMethods' => ['card'], 'sessionId' => 'ucp_contract_test'],
            ],
            'Bizum' => [
                ['sessionId' => null, 'bizumPhone' => '+34500000000'],
                'monei_bizum',
                [
                    'allowedPaymentMethods' => ['bizum'],
                    'paymentMethod' => ['bizum' => ['phoneNumber' => '+34500000000']],
                ],
            ],
        ];
    }

    /**
     * Contract tests 5 and 12. A repeated attempt answers the same payment and reference, and `orderPaid: true` once
     * the order is paid. Bug: a retry creates a second payment or order, or a paid checkout never completes.
     */
    public function testARepeatedAttemptAnswersItsPaymentBeforeAndAfterTheOrderIsPaid(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();

        $first = $handler->order($this->orderRequest(), 1, 'test', true);
        $again = $handler->order($this->orderRequest(), 1, 'test', true);
        $this->orderByRef('1234')->pay(self::PAYMENT_ID);
        $paid = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame(self::UNPAID_1234, self::encode($first));
        $this->assertSame(self::UNPAID_1234, self::encode($again));
        $this->assertSame(str_replace('false', 'true', self::UNPAID_1234), self::encode($paid));
        $this->assertSame([1, 1], [$this->submits, count($this->creates)]);
    }

    /**
     * Contract tests 5, 11, 23 and 28 (replay part). A stored payment is replayed before every refusal:
     * agent sales off, a shop mode switch, the gateway off, a passed `submitBefore`, and a stored JPY attempt. Bug:
     * a paid checkout never completes because the shop refuses its replay.
     *
     * @dataProvider laterRefusals
     */
    public function testAStoredPaymentIsReplayedBeforeEveryRefusal(
        array $change,
        bool $enabled,
        string $mode,
        string $currency
    ): void {
        $this->gateways['card'] = $enabled ? '1' : '0';
        $this->baseCurrency = $currency;
        $this->storeAttempt(1, 'finished', [
            'paymentId' => self::PAYMENT_ID,
            'amount' => 3025,
            'currency' => $currency,
            'orderRef' => '1234',
        ]);

        $answer = $this->handler()->order($this->orderRequest($change), 1, $mode, $enabled);

        $this->assertSame(str_replace('EUR', $currency, self::UNPAID_1234), self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function laterRefusals(): array
    {
        return [
            'agent sales and the card gateway off' => [[], false, 'test', 'EUR'],
            'the shop switched to live mode' => [[], true, 'live', 'EUR'],
            'submitBefore passed' => [['submitBefore' => self::T - 1], true, 'test', 'EUR'],
            'a stored JPY attempt' => [['currency' => 'JPY'], true, 'test', 'JPY'],
        ];
    }

    /**
     * As Woo's `replay`: a request in another mode than its stored attempt answers `mode`. Bug: a live
     * request replays a test payment as if it paid.
     */
    public function testAReplayInAnotherModeThanItsAttemptAnswersMode(): void
    {
        $this->storeAttempt(1, 'finished', ['paymentId' => self::PAYMENT_ID, 'amount' => 3025, 'currency' => 'EUR']);

        $answer = $this->handler()->order($this->orderRequest(['mode' => 'live']), 1, 'live', true);

        $this->assertSame('{"error":"mode"}', self::encode($answer));
    }

    /**
     * Bug: after a test-to-live switch, a live attempt 2 closes or cancels the test attempt 1 and starts a live
     * payment for the same checkout.
     */
    public function testANewAttemptAfterAnAttemptOfAnotherModeAnswersMode(): void
    {
        $this->sellTheTShirt();
        $earlier = $this->storeEarlier(['fetch' => 'PENDING']);

        $answer = $this->handler()->order($this->orderRequest(['attempt' => 2, 'mode' => 'live']), 1, 'live', true);

        $this->assertSame('{"error":"mode"}', self::encode($answer));
        $this->assertSame([null, 'new', 0, 0], [
            $this->attemptRow(2),
            $earlier->getState(),
            $this->submits,
            count($this->creates),
        ]);
        $this->assertArrayNotHasKey('closed', $this->attemptRow(1)['result']);
    }

    /**
     * Contract tests 5, 6 and 11. A `creating` row answers `in_flight` while its create can still run
     * (40 s), then `unknown`; neither places an order or creates. Bug: a slow create is answered as lost, or a
     * second payment starts.
     *
     * @dataProvider createWindow
     */
    public function testACreatingAttemptAnswersInFlightThenUnknown(int $age, string $expected): void
    {
        $this->storeAttempt(1, 'creating', [], $age);

        $answer = $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function createWindow(): array
    {
        return [
            '39 s' => [39, '{"error":"in_flight","orderRef":"1234"}'],
            '40 s' => [40, '{"error":"unknown","orderRef":"1234"}'],
        ];
    }

    /**
     * Contract "Replay and orderPaid", tests 12, 25 and 27 (the `orderPaid: false` replay example). Bug: a PENDING
     * callback's processing state reads as paid, a second payment reads as completed while another payment paid the
     * order (also after MONEI paid that payment out), or an order paid by hand raises a false `unpaid_order` alarm.
     *
     * @dataProvider paidStates
     */
    public function testOrderPaidFollowsTheReplayRule(array $order, ?string $record, string $status, bool $expected): void
    {
        $placed = $this->storeAttempt(
            1,
            'finished',
            ['paymentId' => self::PAYMENT_ID, 'amount' => 3025, 'currency' => 'EUR'],
            0,
            $order
        );
        if ($record !== null) {
            $placed->pay($record);
            $placed->getPayment()->setAdditionalInformation('monei_payment_status', $status);
        }

        $answer = $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame(
            $expected ? str_replace('false', 'true', self::UNPAID_1234) : self::UNPAID_1234,
            self::encode($answer)
        );
    }

    public function paidStates(): array
    {
        return [
            'a PENDING callback set processing, nothing paid' => [['state' => 'processing'], null, '', false],
            'another payment paid the order' => [[], 'pay_other', 'SUCCEEDED', false],
            'another payment paid the order, then MONEI paid it out' => [[], 'pay_other', 'PAID_OUT', false],
            'paid by hand, no payment recorded' => [['state' => 'processing', 'base_total_paid' => 30.25], null, '', true],
        ];
    }

    /**
     * Contract test 6. Another request holds the checkout lock: once its row exists, this call
     * answers `in_flight` and places nothing, whether its lock wait runs out or it gets the lock afterwards. Bug:
     * two requests of one attempt place two orders or send two creates, or a busy lock gives 503 while a create
     * runs.
     *
     * @dataProvider concurrentRequests
     */
    public function testAConcurrentRequestOfOneAttemptAnswersInFlight(array $result, bool $isLockFree): void
    {
        $this->sellTheTShirt();
        $this->locks->onLock = function () use ($result, $isLockFree) {
            if (!isset($this->attemptTable->rows["ucs_contract_test\0" . '1'])) {
                $this->storeAttempt(1, 'creating', $result);
            }

            return $isLockFree;
        };

        $answer = $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"in_flight","orderRef":"1234"}', self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function concurrentRequests(): array
    {
        return [
            'the lock wait runs out, the other reserved' => [[], false],
            'the lock wait runs out, the other retries a blocked create' => [['blocked' => true], false],
            'the lock comes after the other reserved' => [[], true],
        ];
    }

    /**
     * Contract "Non-200 answers": a temporary failure is 503 with no order. Bug: a busy lock places a second order,
     * a closed earlier order is left holding stock, or a shop with no MONEI key places an order it cannot charge.
     *
     * @dataProvider temporaryFailures
     */
    public function testATemporaryFailureAnswers503AndPlacesNoOrder(callable $failure): void
    {
        $this->sellTheTShirt();
        $failure($this);
        $request = $this->orderRequest(['attempt' => 2]);
        $routes = new AgentRoutes(
            $this->registration(),
            new AgentSignature($this->registration(), $this->clock()),
            $this->handler(),
            $this->createMock(Logger::class)
        );

        $answer = $routes->dispatch('POST', 'agent.order', $this->body($request), $this->sign($request), 1);

        $this->assertSame(['status' => 503, 'body' => ['error' => 'unavailable']], $answer);
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
        $this->assertNull($this->attemptRow(2));
    }

    public function temporaryFailures(): array
    {
        return [
            'the checkout lock wait runs out with no row' => [function (self $test) {
                $test->locks->onLock = fn () => false;
            }],
            'the order lock of the closed earlier order is busy' => [function (self $test) {
                $test->storeEarlier(['fetch' => 'FAILED']);
                $test->locks->busyOrders['1234'] = true;
            }],
            'the store view has no MONEI key' => [function (self $test) {
                $test->hasNoKey = true;
            }],
        ];
    }

    /**
     * Contract tests 9, 22 and 26. While the latest earlier attempt can
     * still charge the buyer, or its order is under review, a new attempt answers `pending_processing` with that
     * attempt's `orderRef` and touches nothing. Bug: a second payment starts while the first can still charge the
     * buyer, or the module cancels an order the merchant holds for review.
     *
     * @dataProvider openEarlierAttempts
     */
    public function testANewAttemptWhileTheEarlierCanStillChargeAnswersPendingProcessing(array $earlier): void
    {
        $this->sellTheTShirt();
        $order = $this->storeEarlier($earlier);
        $state = $order !== null ? $order->getState() : null;

        $answer = $this->handler()->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
        $this->assertNull($this->attemptRow(2));
        $this->assertSame($state, $order !== null ? $order->getState() : null);
    }

    public function openEarlierAttempts(): array
    {
        return [
            'its create is still running' => [['state' => 'creating', 'age' => 39]],
            'no payment, 599 s after its reservation' => [['state' => 'creating', 'age' => 599]],
            'an unknown create, 599 s after its reservation' => [['state' => 'unknown', 'age' => 599]],
            'an open Bizum push' => [['fetch' => 'PENDING']],
            'closed, but its payment fetch fails' => [['closed' => true, 'fetch' => 'throws']],
            'every earlier attempt is blocked, also past 600 s' => [['state' => 'creating', 'blocked' => true, 'age' => 700]],
            'its order is on hold, though its payment failed' => [['fetch' => 'FAILED', 'order' => ['state' => 'holded']]],
            'no payment past 600 s, its order on hold' => [['state' => 'creating', 'age' => 600, 'order' => ['state' => 'holded']]],
            'Magento cannot cancel its order' => [['fetch' => 'FAILED', 'refusesCancel' => true]],
            'the merchant cancelled it while its create is open' => [
                ['state' => 'creating', 'age' => 599, 'order' => ['state' => 'canceled']],
            ],
        ];
    }

    /**
     * Contract tests 8 and 26. After a closed earlier attempt, a new attempt
     * closes that attempt (mark first), cancels its open order, which frees its stock, and places a new order with a
     * new `orderRef` for the new lines and total. Bug: a new attempt reuses the failed payment or charges stale
     * lines, the old order keeps its stock, a FAILED callback's cancel reads as a merchant cancel, or the module tries
     * to cancel an invoiced order whose payment was refunded.
     *
     * @dataProvider closedEarlierAttempts
     */
    public function testANewAttemptAfterAClosedEarlierPlacesANewOrder(array $earlier, string $earlierState): void
    {
        $this->sellTheTShirt();
        $this->cart->setData('base_grand_total', 45.38);
        $old = $this->storeEarlier($earlier);

        $answer = $this->handler()->order(
            $this->orderRequest([
                'attempt' => 2,
                'lines' => [['id' => '42', 'quantity' => 3]],
                'expectedTotal' => 4538,
            ]),
            1,
            'test',
            true
        );

        $this->assertSame(
            '{"paymentId":"af6029f80f5fc73a8ad2753eea0b1be0","amount":4538,"currency":"EUR","orderRef":"1235",'
            . '"orderPaid":false,"orderUrl":"https://shop.example/sales/guest/form/"}',
            self::encode($answer)
        );
        $this->assertSame([[4538, '1235']], array_map(fn ($create) => [$create['amount'], $create['orderId']], $this->creates));
        $this->assertSame($earlierState, $old->getState());
        $this->assertTrue($this->attemptRow(1)['result']['closed']);
    }

    public function closedEarlierAttempts(): array
    {
        return [
            'its payment FAILED' => [['fetch' => 'FAILED'], 'canceled'],
            'an unconfirmed card PENDING' => [['fetch' => 'PENDING', 'next' => 'CONFIRM'], 'canceled'],
            'its payment was REFUNDED' => [['fetch' => 'REFUNDED'], 'canceled'],
            'its payment was PARTIALLY_REFUNDED' => [['fetch' => 'PARTIALLY_REFUNDED'], 'canceled'],
            'no payment, 600 s after its reservation' => [['state' => 'creating', 'age' => 600], 'canceled'],
            'its create got create_failed' => [
                ['closed' => true, 'answer' => ['error' => 'create_failed', 'code' => '400', 'statusCode' => '400'],
                    'order' => ['state' => 'canceled']],
                'canceled',
            ],
            'closed, but a busy order lock left its order open' => [['closed' => true], 'canceled'],
            'its FAILED callback cancelled the order with no mark' => [
                ['fetch' => 'FAILED', 'order' => ['state' => 'canceled']],
                'canceled',
            ],
            'REFUNDED in MONEI while the order stays invoiced' => [
                ['fetch' => 'REFUNDED', 'order' => ['state' => 'processing', 'base_total_paid' => 30.25]],
                'processing',
            ],
        ];
    }

    /**
     * An attempt closed by time answers `unknown` with its `orderRef` on replay. Bug: the replay of a closed
     * row with no payment answers nothing MONEI can read.
     */
    public function testAnAttemptClosedByTimeReplaysUnknown(): void
    {
        $this->sellTheTShirt();
        $this->storeEarlier(['state' => 'creating', 'age' => 600]);
        $handler = $this->handler();
        $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($answer));
    }

    /**
     * Contract test 26 and "Closed attempt". Attempt 1 has a card PENDING payment with `nextAction` CONFIRM,
     * so attempt 2 closes attempt 1. Attempt 2 sends no create, gets `create_failed`, or has no known payment at the
     * 600 s cutoff. The payment of attempt 1 then moves to a challenge: attempt 3 answers `pending_processing` with
     * attempt 1's `orderRef`. When that payment fails, attempt 3 places a new order, and attempt 2's order does not
     * stay open. Bug: each attempt has its own `orderRef`, so MONEI's duplicate check never sees the older payment,
     * and a second payment starts while the buyer can still pay the first.
     *
     * @dataProvider attemptsWithNoPayment
     */
    public function testAnAttemptWithNoPaymentCannotHideAnOpenPaymentBeforeIt(
        array $change,
        array $outcomes,
        int $wait,
        ?string $secondOrderState,
        array $createdFor
    ): void {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'PENDING', 'CONFIRM');
        $this->createOutcomes = $outcomes;
        $handler->order($this->orderRequest(['attempt' => 2] + $change), 1, 'test', true);
        $this->now += $wait;
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'PENDING', 'CHALLENGE');
        $third = ['attempt' => 3, 'submitBefore' => $this->now + 300];

        $open = $handler->order($this->orderRequest($third), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'FAILED');
        $this->createOutcomes = [$this->payment(self::OTHER_PAYMENT_ID)];
        $failed = $handler->order($this->orderRequest($third), 1, 'test', true);

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::encode($open));
        $this->assertSame([self::OTHER_PAYMENT_ID, '1236'], [$failed['paymentId'] ?? null, $failed['orderRef']]);
        $this->assertSame($createdFor, array_column($this->creates, 'orderId'));
        $this->assertSame($secondOrderState, $this->orderByRef('1235')?->getState());
    }

    public function attemptsWithNoPayment(): array
    {
        return [
            'attempt 2 sent no create' => [['submitBefore' => self::T], [], 0, null, ['1234', '1236']],
            'attempt 2 got create_failed' => [
                [],
                [new ApiException('[429] Too Many Requests', 429, [], '')],
                0,
                'canceled',
                ['1234', '1235', '1236'],
            ],
            'attempt 2 has no known payment at 600 s' => [
                [],
                [new ApiException('cURL error 28: timed out', 0)],
                600,
                'canceled',
                ['1234', '1235', '1236'],
            ],
        ];
    }

    /**
     * Contract test 26 and "Closed attempt": attempt 1 sends no create and attempt 2's create gets a
     * duplicate refusal. No earlier attempt with a payment is left, and a skipped one is `blocked`: attempt 3 answers
     * `pending_processing` with the `blocked` attempt's `orderRef`. Bug: the shop starts a new payment while MONEI
     * holds a payment for attempt 2's order that the shop has no record of.
     */
    public function testABlockedAttemptAfterOneWithNoPaymentKeepsNewAttemptsWaiting(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(['submitBefore' => self::T]), 1, 'test', true);
        $this->createOutcomes = [new ApiException(
            '[400] Bad Request',
            400,
            [],
            '{"status":"BadRequestError","statusCode":400,"message":"Order 1235 is pending processing"}'
        )];
        $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $answer = $handler->order($this->orderRequest(['attempt' => 3]), 1, 'test', true);

        $this->assertSame('{"error":"pending_processing","orderRef":"1235"}', self::encode($answer));
        $this->assertSame(['1235'], array_column($this->creates, 'orderId'));
    }

    /**
     * Contract test 9. The resubmit of a `blocked` attempt whose earlier payment FAILED, while the earlier order is
     * paid by hand, answers `already_paid`. Only a refund in MONEI lets a paid earlier order go on. Bug: the retry
     * starts a second payment for a paid checkout.
     */
    public function testABlockedRetryAfterAFailedPaymentWhoseOrderIsPaidAnswersAlreadyPaid(): void
    {
        $this->sellTheTShirt();
        $this->storeEarlier(['fetch' => 'FAILED', 'order' => ['state' => 'processing', 'base_total_paid' => 30.25]]);
        $this->storeEarlier(['state' => 'creating', 'blocked' => true], 2);

        $answer = $this->handler()->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame('{"error":"already_paid","orderRef":"1234"}', self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    /**
     * Contract "Closed attempt" and order rule 7: the resubmit of a `blocked` attempt retries its create only
     * when the earlier attempt that the walk selects is closed. Attempt 1's card PENDING payment with `nextAction`
     * CONFIRM lets attempt 2 start; attempt 2 gets a duplicate refusal; attempt 1's payment then moves to a challenge
     * or succeeds before its callback. The resubmit of attempt 2 answers `pending_processing` or `already_paid` with
     * attempt 1's `orderRef`, and retries only after that payment fails. Bug: the retry starts a second payment while
     * the buyer can still pay, or has paid, the first.
     *
     * @dataProvider earlierPaymentsOfABlockedRetry
     */
    public function testABlockedRetryWaitsWhileAnEarlierPaymentIsOpen(string $status, ?string $next, string $expected): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'PENDING', 'CONFIRM');
        $this->createOutcomes = [new ApiException(
            '[400] Bad Request',
            400,
            [],
            '{"status":"BadRequestError","statusCode":400,"message":"Order 1235 is pending processing"}'
        )];
        $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, $status, $next);

        $open = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'FAILED');
        $this->createOutcomes = [$this->payment(self::OTHER_PAYMENT_ID)];
        $failed = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame($expected, self::encode($open));
        $this->assertSame([self::OTHER_PAYMENT_ID, '1235'], [$failed['paymentId'] ?? null, $failed['orderRef']]);
        $this->assertSame(['1234', '1235', '1235'], array_column($this->creates, 'orderId'));
    }

    public function earlierPaymentsOfABlockedRetry(): array
    {
        return [
            'a challenge' => ['PENDING', 'CHALLENGE', '{"error":"pending_processing","orderRef":"1234"}'],
            'SUCCEEDED, its callback not yet in' => ['SUCCEEDED', null, '{"error":"already_paid","orderRef":"1234"}'],
        ];
    }

    /**
     * Contract tests 9 and 22. A paid earlier attempt answers `already_paid` with the paid
     * `orderRef`, also when the merchant cancelled its order. Bug: an authorized or paid-out sale appears unpaid and
     * the buyer pays twice.
     *
     * @dataProvider paidEarlierAttempts
     */
    public function testANewAttemptAfterAPaidEarlierAnswersAlreadyPaid(array $attempts, string $orderRef): void
    {
        $this->sellTheTShirt();
        foreach ($attempts as $number => $earlier) {
            $this->storeEarlier($earlier, $number + 1);
        }

        $answer = $this->handler()->order($this->orderRequest(['attempt' => count($attempts) + 1]), 1, 'test', true);

        $this->assertSame('{"error":"already_paid","orderRef":"' . $orderRef . '"}', self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function paidEarlierAttempts(): array
    {
        return [
            'SUCCEEDED, the merchant cancelled its order' => [
                [['fetch' => 'SUCCEEDED', 'order' => ['state' => 'canceled']]],
                '1234',
            ],
            'PAID_OUT' => [[['fetch' => 'PAID_OUT']], '1234'],
            'an older attempt paid its order, the latest failed' => [
                [['fetch' => 'FAILED', 'order' => ['state' => 'processing', 'base_total_paid' => 30.25]],
                    ['fetch' => 'FAILED', 'paymentId' => 'pay_2']],
                '1234',
            ],
        ];
    }

    /**
     * Contract tests 12 and 24: an attempt closed with no payment, whose payment then succeeds
     * (the callback links it and pays the order), answers `already_paid` to the next attempt, and its replay
     * answers `orderPaid: true`. Bug: paid loses to closed, and a paid checkout fails or charges twice.
     */
    public function testAClosedAttemptWhosePaymentSucceedsLaterWinsOverClosed(): void
    {
        $this->sellTheTShirt();
        $order = $this->storeEarlier([
            'closed' => true,
            'answer' => ['error' => 'unknown', 'orderRef' => '1234'],
            'order' => ['state' => 'canceled'],
        ]);
        $this->attempts()->linkPayment('ucs_contract_test', 1, [
            'paymentId' => self::PAYMENT_ID,
            'amount' => 3025,
            'currency' => 'EUR',
        ]);
        $order->pay(self::PAYMENT_ID);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'SUCCEEDED');
        $handler = $this->handler();

        $next = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"already_paid","orderRef":"1234"}', self::encode($next));
        $this->assertSame(str_replace('false', 'true', self::UNPAID_1234), self::encode($replay));
        $this->assertSame(0, count($this->creates));
    }

    /**
     * Contract tests 9 and 12. A late callback pays, or the merchant holds, an earlier order while the next attempt
     * waits for that order's lock to cancel it. The next attempt answers from that order. Bug: the cancel skips the
     * order but the next attempt reads it as cancelled, and creates a second payment.
     *
     * @dataProvider ordersChangedWhileTheirCancelWaits
     */
    public function testAnEarlierOrderChangedWhileItsCancelWaitsStopsTheNewAttempt(
        array $earlier,
        callable $change,
        string $expected,
        string $state
    ): void {
        $this->sellTheTShirt();
        $order = $this->storeEarlier($earlier);
        $this->locks->onLock = function (string $name) use ($order, $change) {
            if ($name === 'order_1234') {
                $this->locks->onLock = null;
                $change($this, $order);
            }

            return null;
        };

        $answer = $this->handler()->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
        $this->assertSame($state, $order->getState());
    }

    public function ordersChangedWhileTheirCancelWaits(): array
    {
        return [
            'no known payment, its late callback pays it' => [
                ['state' => 'creating', 'age' => 600],
                static function (self $test, FakeOrder $order): void {
                    $test->attempts()->linkPayment('ucs_contract_test', 1, [
                        'paymentId' => self::PAYMENT_ID,
                        'amount' => 3025,
                        'currency' => 'EUR',
                    ]);
                    $order->pay(self::PAYMENT_ID);
                },
                '{"error":"already_paid","orderRef":"1234"}',
                'processing',
            ],
            'its payment FAILED, another payment pays it' => [
                ['fetch' => 'FAILED'],
                static fn (self $test, FakeOrder $order) => $order->pay(self::OTHER_PAYMENT_ID),
                '{"error":"already_paid","orderRef":"1234"}',
                'processing',
            ],
            'its payment FAILED, the merchant holds it' => [
                ['fetch' => 'FAILED'],
                static fn (self $test, FakeOrder $order) => $order->hold(),
                '{"error":"pending_processing","orderRef":"1234"}',
                'holded',
            ],
        ];
    }

    /**
     * Contract test 22, rule 2. A merchant cancel of the latest earlier order, while its attempt is closed
     * but no payment failed, answers the `order_cancelled` literal, and the next new attempt gets it again. Bug: the
     * shop places a new order the merchant refused, or a 600 s close hides the merchant's cancel.
     *
     * @dataProvider merchantCancels
     */
    public function testAMerchantCancelAnswersOrderCancelled(array $earlier): void
    {
        $this->sellTheTShirt();
        $this->storeEarlier($earlier + ['order' => ['state' => 'canceled']]);
        $handler = $this->handler();

        $second = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $third = $handler->order($this->orderRequest(['attempt' => 3]), 1, 'test', true);

        $literal = '{"error":"create_failed","code":"order_cancelled","statusCode":"order_cancelled"}';
        $this->assertSame([$literal, $literal], [self::encode($second), self::encode($third)]);
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function merchantCancels(): array
    {
        return [
            'no payment, 600 s after its reservation' => [['state' => 'creating', 'age' => 600]],
            'an unconfirmed card PENDING' => [['fetch' => 'PENDING', 'next' => 'CONFIRM']],
        ];
    }

    /**
     * Contract "Replay and orderPaid". A lower attempt with no row never creates: it answers
     * `pending_processing` with the highest `orderRef`, then `already_paid` once that order is paid. Bug: a late
     * duplicate of an old attempt starts a second payment.
     */
    public function testALowerAttemptWithNoRowNeverCreates(): void
    {
        $this->sellTheTShirt();
        $higher = $this->storeEarlier(['state' => 'creating'], 2);
        $handler = $this->handler();

        $open = $handler->order($this->orderRequest(), 1, 'test', true);
        $higher->pay(self::PAYMENT_ID);
        $paid = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"pending_processing","orderRef":"1235"}', self::encode($open));
        $this->assertSame('{"error":"already_paid","orderRef":"1235"}', self::encode($paid));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    /**
     * Contract tests 23 and 28, order rule 7. JPY and JOD, a shop currency outside the 7 supported ones, then a gateway
     * that is off or refuses the cart, are refused before any reservation, order or create, also past `submitBefore`;
     * turning off only Bizum leaves card sales working. Bug: a JPY payment charges an amount the buyer did not accept,
     * a shop that changed to JPY saves an order on the deadline path, a shop in a currency MONEI refuses answers
     * `method_unavailable` instead of `total_changed`, a swapped gateway check refuses every sale, or a refused attempt
     * leaves a reserved row.
     *
     * @dataProvider currencyAndGatewayRefusals
     */
    public function testACurrencyOrGatewayRefusalReservesNothing(
        array $change,
        array $setup,
        string $expected
    ): void {
        $this->sellTheTShirt();
        $this->gateways = $setup['gateways'] ?? $this->gateways;
        $this->baseCurrency = $setup['base'] ?? 'EUR';
        $this->cart->refusedMethods = $setup['refused'] ?? [];

        $answer = $this->handler()->order($this->orderRequest($change), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame(
            $expected === self::UNPAID_1234 ? [true, 1, 1] : [false, 0, 0],
            [$this->attemptRow(1) !== null, $this->submits, count($this->creates)]
        );
    }

    public function currencyAndGatewayRefusals(): array
    {
        $unavailable = '{"error":"create_failed","code":"method_unavailable","statusCode":"method_unavailable"}';
        $bizum = ['sessionId' => null, 'bizumPhone' => '+34500000000'];

        return [
            'a JPY request' => [['currency' => 'JPY'], [], '{"error":"total_changed"}'],
            'a JOD request' => [['currency' => 'JOD'], [], '{"error":"total_changed"}'],
            'a JPY order in a JPY shop' => [['currency' => 'JPY'], ['base' => 'JPY'], '{"error":"total_changed"}'],
            'a JOD order in a JOD shop' => [['currency' => 'JOD'], ['base' => 'JOD'], '{"error":"total_changed"}'],
            'an EUR order in a JPY shop, past submitBefore' => [
                ['submitBefore' => self::T],
                ['base' => 'JPY'],
                '{"error":"total_changed"}',
            ],
            'a NOK shop with the card gateway off' => [
                [],
                ['base' => 'NOK', 'gateways' => ['card' => '0', 'bizum' => '1']],
                '{"error":"total_changed"}',
            ],
            'card gateway off' => [[], ['gateways' => ['card' => '0', 'bizum' => '1']], $unavailable],
            'Bizum gateway off' => [$bizum, ['gateways' => ['card' => '1', 'bizum' => '0']], $unavailable],
            'the card gateway refuses this cart' => [[], ['refused' => ['monei_card']], $unavailable],
            'only Bizum off, a card sale' => [[], ['gateways' => ['card' => '1', 'bizum' => '0']], self::UNPAID_1234],
        ];
    }

    /**
     * Contract test 3, order rule 5. A request the shop cannot charge as accepted is
     * refused before any reservation, order or create. Bug: a payment starts at a wrong price, in a wrong currency,
     * for stock the shop cannot sell, with no shipping, for a negative cart, or to an address Magento refuses after
     * the payment exists.
     *
     * @dataProvider pricingRefusals
     */
    public function testAPricingRefusalReservesNothing(array $change, callable $setup, string $expected): void
    {
        $this->sellTheTShirt();
        $setup($this->cart);

        $answer = $this->handler()->order($this->orderRequest($change), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertNull($this->attemptRow(1));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
    }

    public function pricingRefusals(): array
    {
        $none = static function (FakeQuote $cart) {
        };

        return [
            'the total changed' => [['expectedTotal' => 3000], $none, '{"error":"total_changed"}'],
            'another currency' => [['currency' => 'USD'], $none, '{"error":"total_changed"}'],
            'a line out of stock' => [
                [],
                static function (FakeQuote $cart) {
                    $cart->stockErrors[42] = 'The requested qty is not available';
                },
                '{"error":"out_of_stock","message":"A requested item or quantity is unavailable."}',
            ],
            'a physical cart with no shipping option' => [
                ['selectedShipping' => null],
                $none,
                '{"error":"total_changed","message":"Choose an available shipping option."}',
            ],
            'a negative cart' => [
                [],
                static function (FakeQuote $cart) {
                    $cart->setData('base_grand_total', 3.0);
                },
                '{"error":"total_changed"}',
            ],
            'an address Magento refuses' => [
                [],
                static function (FakeQuote $cart) {
                    $cart->billing->errors = ['"Phone Number" is required.'];
                },
                '{"error":"total_changed","message":"\"Phone Number\" is required."}',
            ],
        ];
    }

    /**
     * Contract test 11, order rule 6. Past `submitBefore` before the order is placed: `unknown` with the
     * reserved `orderRef`, no order, no create, the row closed, and its replay answers the same. Bug: a create after
     * MONEI's deadline starts a payment MONEI never looks up.
     */
    public function testPastSubmitBeforeBeforeTheOrderAnswersUnknownAndPlacesNothing(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(['submitBefore' => self::T]), 1, 'test', true);
        $replay = $handler->order($this->orderRequest(['submitBefore' => self::T]), 1, 'test', true);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($answer));
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($replay));
        $this->assertSame([0, 0], [$this->submits, count($this->creates)]);
        $this->assertTrue($this->attemptRow(1)['result']['closed']);
    }

    /**
     * A failed submit is priced again: `out_of_stock` when the stock is gone, else
     * `total_changed`, not 503. An order that submit() placed before it threw is cancelled. The row is closed with
     * that answer, its replay answers the same, and the next attempt places a new order. Bug: a sold-out line gives
     * 503 until checkout expiry, a placed order holds its stock, or a replay answers `in_flight` for ever.
     *
     * @dataProvider submitFailures
     */
    public function testAFailedSubmitClosesTheAttemptAndTheNextPlacesANewOrder(
        string $failure,
        bool $isSoldOut,
        string $expected
    ): void {
        $this->sellTheTShirt();
        $this->submitFailure = $failure;
        if ($isSoldOut) {
            $this->onSubmit = function () {
                $this->cart->stockErrors[42] = 'The requested qty is not available';
            };
        }
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);
        $placedState = $this->orderByRef('1234')?->getState();
        $this->submitFailure = null;
        $this->onSubmit = null;
        $this->cart->stockErrors = [];
        $next = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame([$expected, $expected], [self::encode($answer), self::encode($replay)]);
        $this->assertSame($failure === 'after' ? 'canceled' : null, $placedState);
        $this->assertSame('1235', $next['orderRef']);
        $this->assertSame(['1235'], array_column($this->creates, 'orderId'));
    }

    public function submitFailures(): array
    {
        return [
            'stock sold since the check' => [
                'before',
                true,
                '{"error":"out_of_stock","message":"A requested item or quantity is unavailable."}',
            ],
            'another submit error' => ['before', false, '{"error":"total_changed"}'],
            'an error after the order was placed' => ['after', false, '{"error":"total_changed"}'],
        ];
    }

    /**
     * Anything that throws after the order is placed and before the create cancels the order and
     * closes the row with `unknown`. Bug: an order nobody pays holds its stock, or the replay answers `in_flight`.
     */
    public function testALinkFailureCancelsThePlacedOrder(): void
    {
        $this->sellTheTShirt();
        $this->attemptTable->beforeUpdate = function (array $bind) {
            if (isset($bind['order_entity_id'])) {
                throw new RuntimeException('Lost connection to MySQL server');
            }
        };
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);
        $this->attemptTable->beforeUpdate = null;
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($answer));
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($replay));
        $this->assertSame('canceled', $this->orderByRef('1234')->getState());
        $this->assertSame(0, count($this->creates));
    }

    /**
     * Contract tests 3 and 11: a placed order that charges another total, or a
     * `submitBefore` that passes while Magento places the order, cancels that order with no create; the next attempt
     * places a new order and does not get `order_cancelled`. Bug: the payment charges a total the buyer did not
     * accept, or starts after MONEI's deadline, or the module's own cancel reads as a merchant cancel.
     *
     * @dataProvider placedOrderRefusals
     */
    public function testARefusalAfterTheOrderIsPlacedCancelsIt(callable $setup, string $expected): void
    {
        $this->sellTheTShirt();
        $setup($this);
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);
        $this->placedTotal = null;
        $this->onSubmit = null;
        $next = $handler->order($this->orderRequest(['attempt' => 2, 'submitBefore' => $this->now + 300]), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame('canceled', $this->orderByRef('1234')->getState());
        $this->assertSame('1235', $next['orderRef']);
        $this->assertSame(['1235'], array_column($this->creates, 'orderId'));
    }

    public function placedOrderRefusals(): array
    {
        return [
            'the placed total differs' => [function (self $test) {
                $test->placedTotal = 31.0;
            }, '{"error":"total_changed"}'],
            'submitBefore passes while the order is placed' => [function (self $test) {
                $test->onSubmit = function () use ($test) {
                    $test->now = self::T + 300;
                };
            }, '{"error":"unknown","orderRef":"1234"}'],
        ];
    }

    /**
     * Contract tests 10 and 11, "Errors" (create error mapping). Bug: a possible Bizum push looks
     * failed, a create that never ran stalls the checkout, a duplicate refusal loses its `orderRef`, a final refusal
     * keeps the order's stock, or `create_failed` fails MONEI's schema (an integer code, a `paymentId`).
     *
     * @dataProvider createOutcomes
     */
    public function testEachCreateOutcomeAnswersItsLiteral(
        $outcome,
        string $expected,
        string $orderState,
        string $rowState
    ): void {
        $this->sellTheTShirt();
        $this->createOutcomes = [$outcome];
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);
        $row = $this->attemptRow(1);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame($orderState, $this->orderByRef('1234')->getState());
        $this->assertSame(
            $rowState,
            $row['state'] . (empty($row['result']['blocked']) ? '' : '+blocked') . (empty($row['result']['closed']) ? '' : '+closed')
        );
        if (in_array($rowState, ['unknown', 'finished+closed'], true)) {
            // A lost create response or a final refusal: the replay gives the same answer with no second create.
            $this->assertSame($expected, self::encode($handler->order($this->orderRequest(), 1, 'test', true)));
            $this->assertSame(1, count($this->creates));
        }
    }

    /**
     * Bug: the create response is lost, so the order has no payment mode. After a test-to-live switch, the callback
     * of the test payment that charged the buyer is refused, and the order stays unpaid.
     */
    public function testALostCreateResponseLeavesTheAttemptModeOnTheOrder(): void
    {
        $this->sellTheTShirt();
        $this->createOutcomes = [new ApiException('cURL error 28: timed out', 0)];

        $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('test', $this->orderByRef('1234')->getPayment()->getAdditionalInformation('monei_payment_mode'));
    }

    public function createOutcomes(): array
    {
        $unknown = '{"error":"unknown","orderRef":"1234"}';
        $moneiBody = '{"status":"BadRequestError","statusCode":400,"message":"Invalid option: expected one of '
            . '\"EUR\"|\"USD\"|\"GBP\"|\"JPY\"|\"CHF\"|\"SEK\"|\"DKK\"|\"PLN\"|\"JOD\" at \"body.currency\"",'
            . '"requestId":"03cc62dd-afdc-492b-a390-3dd0fe6d9ef5","requestTime":"2026-12-16T15:57:51Z","details":{"errors":[],'
            . '"properties":{"body":{"errors":[],"properties":{"currency":{"errors":["Invalid option: expected one of '
            . '\"EUR\"|\"USD\"|\"GBP\"|\"JPY\"|\"CHF\"|\"SEK\"|\"DKK\"|\"PLN\"|\"JOD\""]}}}}}}';
        $duplicate = fn (string $message) => new ApiException(
            '[400] Bad Request',
            400,
            [],
            json_encode(['status' => 'BadRequestError', 'statusCode' => 400, 'message' => $message])
        );

        return [
            'no response' => [new ApiException('cURL error 28: timed out', 0), $unknown, 'new', 'unknown'],
            'a 5xx with a body' => [
                new ApiException('[502] Bad Gateway', 502, [], '{"status":"BadGatewayError","statusCode":502}'),
                $unknown,
                'new',
                'unknown',
            ],
            'a 408' => [new ApiException('[408] Request Timeout', 408), $unknown, 'new', 'unknown'],
            'a 2xx with no payment ID' => [new Payment(['status' => 'PENDING']), $unknown, 'new', 'unknown'],
            'an error that is not a MONEI error' => [new RuntimeException('DNS failure'), $unknown, 'new', 'unknown'],
            'a real MONEI 400' => [
                new ApiException('[400] Bad Request', 400, [], $moneiBody),
                '{"error":"create_failed","code":"BadRequestError","statusCode":"400"}',
                'canceled',
                'finished+closed',
            ],
            'an HTML 403' => [
                new ApiException('[403] Forbidden', 403, [], '<html><body>Forbidden</body></html>'),
                '{"error":"create_failed","code":"403","statusCode":"403"}',
                'canceled',
                'finished+closed',
            ],
            'a 429' => [
                new ApiException('[429] Too Many Requests', 429, [], ''),
                '{"error":"create_failed","code":"429","statusCode":"429"}',
                'canceled',
                'finished+closed',
            ],
            'the order has already been paid' => [
                $duplicate('Order 1234 has already been paid'),
                '{"error":"already_paid","orderRef":"1234"}',
                'new',
                'creating+blocked',
            ],
            'the order has already been authorized' => [
                $duplicate('Order 1234 has already been authorized'),
                '{"error":"already_paid","orderRef":"1234"}',
                'new',
                'creating+blocked',
            ],
            'the order is pending processing' => [
                $duplicate('Order 1234 is pending processing'),
                '{"error":"pending_processing","orderRef":"1234"}',
                'new',
                'creating+blocked',
            ],
            'an E703 pending payment' => [
                new Payment([
                    'id' => self::PAYMENT_ID,
                    'amount' => 3025,
                    'currency' => 'EUR',
                    'status' => 'PENDING',
                    'status_code' => 'E703',
                ]),
                self::UNPAID_1234,
                'new',
                'finished',
            ],
        ];
    }

    /**
     * A busy order lock (the payment's own callback holds it) skips the order write, and the answer is
     * still the payment, stored on the row. Bug: a fast callback turns a created payment into a 503 or a second
     * create.
     */
    public function testABusyOrderLockAfterTheCreateStillAnswersThePayment(): void
    {
        $this->sellTheTShirt();
        $this->onCreate = function () {
            $this->locks->busyOrders['1234'] = true;
        };

        $answer = $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame(self::UNPAID_1234, self::encode($answer));
        $this->assertSame(self::PAYMENT_ID, $this->attemptRow(1)['result']['paymentId']);
        $this->assertNull($this->orderByRef('1234')->getData('monei_payment_id'));
    }

    /**
     * The row changed while the create ran: the callback linked the payment first, or a next attempt
     * closed the row at 600 s. The create's payment is linked when the row has none, a close mark stays, and the
     * answer is the row's success shape. Bug: a created payment is answered as lost, a closed row loses its mark, or
     * a payment that can charge the buyer is never recorded.
     *
     * @dataProvider rowChangesDuringTheCreate
     */
    public function testARowThatChangedDuringTheCreateKeepsThePayment(callable $change, bool $isClosed): void
    {
        $this->sellTheTShirt();
        $this->onCreate = fn () => $change($this->attempts());

        $answer = $this->handler()->order($this->orderRequest(), 1, 'test', true);
        $row = $this->attemptRow(1);

        $this->assertSame(self::UNPAID_1234, self::encode($answer));
        $this->assertSame(
            ['finished', self::PAYMENT_ID, $isClosed, false],
            [$row['state'], $row['result']['paymentId'], !empty($row['result']['closed']), isset($row['result']['answer'])]
        );
    }

    public function rowChangesDuringTheCreate(): array
    {
        return [
            'the callback linked the payment first' => [function ($attempts) {
                $attempts->linkPayment('ucs_contract_test', 1, [
                    'paymentId' => self::PAYMENT_ID,
                    'amount' => 3025,
                    'currency' => 'EUR',
                ]);
            }, false],
            'a next attempt closed the row by time' => [function ($attempts) {
                $attempts->close('ucs_contract_test', 1, ['error' => 'unknown', 'orderRef' => '1234']);
            }, true],
        ];
    }

    /**
     * A busy order lock on the `create_failed` cancel keeps the answer and the close mark; the next attempt
     * cancels that order and places a new one. Bug: the order holds its stock for ever, or its later cancel reads as
     * a merchant cancel.
     */
    public function testABusyOrderLockOnACreateFailedCancelIsCancelledByTheNextAttempt(): void
    {
        $this->sellTheTShirt();
        $this->createOutcomes = [new ApiException('[429] Too Many Requests', 429, [], '')];
        $this->onCreate = function () {
            $this->locks->busyOrders['1234'] = true;
        };
        $handler = $this->handler();

        $answer = $handler->order($this->orderRequest(), 1, 'test', true);
        $stateAfterRefusal = $this->orderByRef('1234')->getState();
        $this->locks->busyOrders = [];
        $this->onCreate = null;
        $next = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame('{"error":"create_failed","code":"429","statusCode":"429"}', self::encode($answer));
        $this->assertSame(['new', 'canceled'], [$stateAfterRefusal, $this->orderByRef('1234')->getState()]);
        $this->assertSame('1235', $next['orderRef']);
    }

    /**
     * Contract tests 9, 22, 26 and 28: a resubmit of a `blocked` attempt retries the create on the
     * same order, and only after the same checks as a new attempt. Bug: a second order for one attempt, two payments
     * in one AgentCheckout (a retry after a later attempt exists), a create after MONEI's deadline, or a retry for an
     * order the merchant cancelled or holds, or in JPY.
     *
     * @dataProvider blockedRetries
     */
    public function testABlockedAttemptRetriesItsCreateOnlyWhenNothingRefusesIt(
        callable $setup,
        array $change,
        string $expected,
        int $creates
    ): void {
        $this->sellTheTShirt();
        $order = $this->storeEarlier(['state' => 'creating', 'blocked' => true, 'age' => 60]);
        $setup($this, $order);
        $state = $order->getState();

        $answer = $this->handler()->order($this->orderRequest($change), 1, 'test', true);

        $this->assertSame($expected, self::encode($answer));
        $this->assertSame([0, $creates], [$this->submits, count($this->creates)]);
        // MONEI may hold a payment for this order: a retry never cancels it.
        $this->assertSame($state, $order->getState());
        if ($creates === 1) {
            $this->assertSame('1234', $this->creates[0]['orderId']);
        }
    }

    public function blockedRetries(): array
    {
        $none = static function () {
        };

        return [
            'nothing refuses: the create runs again for its order' => [$none, [], self::UNPAID_1234, 1],
            'a later attempt exists' => [function (self $test) {
                $test->storeEarlier(['state' => 'creating'], 2);
            }, [], '{"error":"pending_processing","orderRef":"1235"}', 0],
            'submitBefore passed' => [$none, ['submitBefore' => self::T], '{"error":"unknown","orderRef":"1234"}', 0],
            'the merchant cancelled its order' => [function (self $test, FakeOrder $order) {
                $order->setState('canceled');
            }, [], '{"error":"create_failed","code":"order_cancelled","statusCode":"order_cancelled"}', 0],
            'its order is on hold' => [function (self $test, FakeOrder $order) {
                $order->setState('holded');
            }, [], '{"error":"pending_processing","orderRef":"1234"}', 0],
            'a JPY request' => [$none, ['currency' => 'JPY'], '{"error":"total_changed"}', 0],
        ];
    }

    /**
     * Contract test 26: a `blocked` retry whose create ends `unknown` stays `blocked`, so the next attempt
     * still answers `pending_processing` past 600 s. Bug: the row closes by time while MONEI holds a payment that can
     * charge the buyer.
     */
    public function testABlockedRetryThatEndsUnknownStaysBlocked(): void
    {
        $this->sellTheTShirt();
        $this->storeEarlier(['state' => 'creating', 'blocked' => true, 'age' => 60]);
        $this->createOutcomes = [new ApiException('[503] Service Unavailable', 503)];
        $handler = $this->handler();

        $retry = $handler->order($this->orderRequest(), 1, 'test', true);
        $this->now += 601;
        $next = $handler->order($this->orderRequest(['attempt' => 2, 'submitBefore' => $this->now + 300]), 1, 'test', true);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($retry));
        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::encode($next));
    }

    /**
     * `create_failed` on a `blocked` retry closes the attempt; `closed` wins over `blocked`, and the next
     * attempt places a new order. Bug: a final refusal blocks the checkout until it expires.
     */
    public function testACreateFailedBlockedRetryLetsTheNextAttemptCreate(): void
    {
        $this->sellTheTShirt();
        $this->storeEarlier(['state' => 'creating', 'blocked' => true, 'age' => 60]);
        $this->createOutcomes = [new ApiException('[429] Too Many Requests', 429, [], '')];
        $handler = $this->handler();

        $retry = $handler->order($this->orderRequest(), 1, 'test', true);
        $next = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);

        $this->assertSame('{"error":"create_failed","code":"429","statusCode":"429"}', self::encode($retry));
        $this->assertSame('1235', $next['orderRef']);
    }

    /**
     * Contract tests 12 and 13. A verified SUCCEEDED pays the agent order: one invoice, nothing due, and the replay
     * answers `orderPaid: true`. A second SUCCEEDED changes nothing. Bug: the shop leaves an agent order unpaid, so
     * the checkout never completes, or a repeated callback invoices twice.
     */
    public function testAVerifiedSucceededPaysTheAgentOrderOnce(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);

        $this->sendCallback('1234');
        $this->sendCallback('1234');
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);

        $order = $this->orderByRef('1234');
        $this->assertSame(['processing', 0.0, 1], [$order->getState(), (float) $order->getBaseTotalDue(), $order->getData('fake_invoices')]);
        $this->assertSame(str_replace('false', 'true', self::UNPAID_1234), self::encode($replay));
    }

    /**
     * Contract tests 5 and 11. A create whose answer was lost leaves the attempt `unknown`; its
     * callback links the payment and pays the order, and the replay then answers that payment. Bug: a lost create
     * answer leaves a paid checkout `unknown` until it expires.
     */
    public function testTheCallbackOfALostCreateLinksItsPayment(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $this->createOutcomes = [new ApiException('[503] Service Unavailable', 503)];
        $lost = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->sendCallback('1234');
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::encode($lost));
        $this->assertSame(str_replace('false', 'true', self::UNPAID_1234), self::encode($replay));
        $this->assertCount(1, $this->creates);
    }

    /**
     * Contract "Payment callback rules". Only the attempt's own payment changes the order: the same
     * `agentCheckoutId`, the attempt as a number or a numeric string, the same mode, and the attempt's amount for a
     * link. The signed path gives the metadata as an object. Bug: another payment for the same increment ID (the
     * cause of a duplicate refusal) cancels or settles the order, or a real callback is ignored.
     *
     * @dataProvider callbacksOfALostCreate
     */
    public function testOnlyTheAttemptsOwnPaymentLinksAndChangesTheOrder(array $payment, array $expected): void
    {
        $this->sellTheTShirt();
        $this->createOutcomes = [new ApiException('[503] Service Unavailable', 503)];
        $this->handler()->order($this->orderRequest(), 1, 'test', true);

        $this->sendCallback('1234', $payment + ['status' => 'PENDING']);

        $this->assertSame($expected, [
            $this->attemptRow(1)['result']['paymentId'] ?? null,
            $this->orderByRef('1234')->getState(),
        ]);
    }

    public function callbacksOfALostCreate(): array
    {
        return [
            'the attempt as a numeric string' => [
                ['metadata' => ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => '1']],
                [self::PAYMENT_ID, 'processing'],
            ],
            'the signed path, metadata as an object' => [
                ['metadata' => (object) ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => 1]],
                [self::PAYMENT_ID, 'processing'],
            ],
            'another agent checkout\'s FAILED' => [
                ['status' => 'FAILED', 'metadata' => ['agentCheckoutId' => 'ucs_other', 'attempt' => 1]],
                [null, 'new'],
            ],
            'another attempt' => [['metadata' => ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => 2]], [null, 'new']],
            'a live payment' => [['livemode' => true], [null, 'new']],
            'another amount' => [['amount' => 3000], [null, 'holded']],
        ];
    }

    /**
     * Contract tests 8, 13 and 22. A FAILED callback closes the attempt before its order is cancelled, so
     * the next attempt places a new order, not `order_cancelled`. Late FAILED and CANCELED callbacks of that attempt
     * leave the next attempt's paid order paid by its own payment. Bug: a decline reads as a merchant cancel and the
     * checkout fails, or a late failure overwrites a successful sale.
     */
    public function testAFailedAttemptLetsTheNextPayAndItsLateFailuresChangeNothing(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $this->sendCallback('1234', ['status' => 'FAILED']);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'FAILED');
        $this->createOutcomes = [$this->payment(self::OTHER_PAYMENT_ID)];

        $next = $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $this->sendCallback('1235', ['id' => self::OTHER_PAYMENT_ID, 'metadata' => self::metadata(2)]);
        foreach (['FAILED', 'CANCELED'] as $late) {
            $this->sendCallback('1234', ['status' => $late]);
        }

        $this->assertTrue($this->attemptRow(1)['result']['closed']);
        $this->assertSame('1235', $next['orderRef'] ?? self::encode($next));
        $paid = $this->orderByRef('1235');
        $this->assertSame(
            ['canceled', 'processing', self::OTHER_PAYMENT_ID],
            [$this->orderByRef('1234')->getState(), $paid->getState(), $paid->getData('monei_payment_id')]
        );
    }

    /**
     * Bug: a close whose cancel found the order lock busy leaves the order open (`new`, or `processing` after a
     * PENDING callback), and the payment's FAILED callback does not cancel it either, so the order holds its stock.
     *
     * @dataProvider callbacksBeforeTheClose
     */
    public function testAFailedCallbackCancelsTheOpenOrderOfAClosedAttempt(array $before): void
    {
        $this->sellTheTShirt();
        $this->handler()->order($this->orderRequest(), 1, 'test', true);
        foreach ($before as $status) {
            $this->sendCallback('1234', ['status' => $status]);
        }
        $this->attempts()->close('ucs_contract_test', 1);

        $this->sendCallback('1234', ['status' => 'FAILED']);

        $this->assertSame('canceled', $this->orderByRef('1234')->getState());
    }

    public function callbacksBeforeTheClose(): array
    {
        return [
            'none' => [[]],
            'a PENDING callback set processing' => [['PENDING']],
        ];
    }

    /**
     * A double success. Attempt 1 (an unconfirmed card PENDING) is closed and its order cancelled; attempt
     * 2 pays; then attempt 1's payment succeeds. Its order stays cancelled, not restored or invoiced, with a note to
     * refund it. Bug: two paid orders for one checkout, or a silent no-op that hides the buyer's second charge.
     */
    public function testASecondSuccessOfOneCheckoutIsNotPaidAndAsksForARefund(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'PENDING', 'CONFIRM');
        $this->createOutcomes = [$this->payment(self::OTHER_PAYMENT_ID)];
        $handler->order($this->orderRequest(['attempt' => 2]), 1, 'test', true);
        $this->sendCallback('1235', ['id' => self::OTHER_PAYMENT_ID, 'metadata' => self::metadata(2)]);

        $this->sendCallback('1234');

        $first = $this->orderByRef('1234');
        $this->assertSame(['canceled', null], [$first->getState(), $first->getData('fake_invoices')]);
        $this->assertContains(
            'MONEI agent checkout: payment ' . self::PAYMENT_ID . ' succeeded, but order 1235 of the same agent checkout'
            . ' is paid already. Refund payment ' . self::PAYMENT_ID . '.',
            $first->comments
        );
        $this->assertSame('processing', $this->orderByRef('1235')->getState());
    }

    /**
     * Contract tests 17 and 24. A matching SUCCEEDED restores and pays a cancelled agent order, found by
     * the callback's order and reloaded under its lock: cancelled by a FAILED of the same increment ID, or by the
     * merchant, which gets a note. Bug: the buyer's money is taken and the order stays cancelled.
     *
     * @dataProvider cancelledAgentOrders
     */
    public function testAMatchingSucceededRestoresAndPaysACancelledOrder(callable $cancel, bool $isMerchantCancel): void
    {
        $this->sellTheTShirt();
        $this->handler()->order($this->orderRequest(), 1, 'test', true);
        $cancel($this);

        $this->sendCallback('1234');

        $order = $this->orderByRef('1234');
        $this->assertSame(['processing', 1], [$order->getState(), $order->getData('fake_invoices')]);
        $this->assertSame($isMerchantCancel, in_array(
            'MONEI agent checkout: the order was cancelled in the admin, but payment ' . self::PAYMENT_ID
            . ' took the buyer\'s money. The order is restored and paid.',
            $order->comments,
            true
        ));
    }

    public function cancelledAgentOrders(): array
    {
        return [
            'a FAILED callback' => [fn (self $test) => $test->sendCallback('1234', ['status' => 'FAILED']), false],
            'the merchant' => [fn (self $test) => $test->orderByRef('1234')->cancel(), true],
        ];
    }

    /**
     * Contract tests 24 and 25 (callback part). Attempt 1 is closed by time with no payment, and attempt 2
     * has its own payment on order 1235. Attempt 1's late SUCCEEDED links to its closed row, restores and pays
     * order 1234, and does not pay order 1235. The replays answer `orderPaid` per order. Bug: an earlier payment is
     * lost because its row is closed, or it pays the later order.
     */
    public function testALateEarlierSuccessPaysItsOwnOrder(): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $this->createOutcomes = [new ApiException('[503] Service Unavailable', 503)];
        $handler->order($this->orderRequest(), 1, 'test', true);
        $this->now += 600;
        $this->createOutcomes = [$this->payment(self::OTHER_PAYMENT_ID)];
        $secondRequest = $this->orderRequest(['attempt' => 2, 'submitBefore' => self::T + 900]);
        $handler->order($secondRequest, 1, 'test', true);

        $this->sendCallback('1234');
        $first = $handler->order($this->orderRequest(), 1, 'test', true);
        $second = $handler->order($secondRequest, 1, 'test', true);

        $this->assertSame(str_replace('false', 'true', self::UNPAID_1234), self::encode($first));
        $this->assertSame(
            '{"paymentId":"' . self::OTHER_PAYMENT_ID . '","amount":3025,"currency":"EUR","orderRef":"1235",'
            . '"orderPaid":false,"orderUrl":"https://shop.example/sales/guest/form/"}',
            self::encode($second)
        );
        $this->assertTrue($this->attemptRow(1)['result']['closed']);
        $this->assertSame('new', $this->orderByRef('1235')->getState());
    }

    /**
     * Contract test 24 and "Payment callback rules". A SUCCEEDED pays only when its amount and currency
     * equal the attempt's and the live order's, and the attempt's lines fingerprint equals the live order's. Else
     * an open order goes on hold, a cancelled one stays cancelled, each with a note, and the replay answers
     * `orderPaid: false`. Two shipping options at one price differ. Bug: the shop ships goods the buyer did not pay
     * for, or a missing fingerprint compares empty with empty and pays.
     *
     * @dataProvider mismatchedPayments
     */
    public function testASucceededThatDiffersFromItsOrderDoesNotPay(callable $change, array $payment, string $state): void
    {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $change($this, $this->orderByRef('1234'));

        $this->sendCallback('1234', $payment);
        $replay = $handler->order($this->orderRequest(), 1, 'test', true);

        $order = $this->orderByRef('1234');
        $this->assertSame([$state, null], [$order->getState(), $order->getData('fake_invoices')]);
        $this->assertContains(
            'MONEI agent checkout: payment ' . self::PAYMENT_ID . ' succeeded, but its amount, currency or lines differ'
            . ' from the order. Review the order, then invoice it or refund the payment.',
            $order->comments
        );
        $this->assertFalse($replay['orderPaid']);
    }

    public function mismatchedPayments(): array
    {
        $none = static function () {
        };

        return [
            'another amount' => [$none, ['amount' => 3000], 'holded'],
            'another currency' => [$none, ['currency' => 'USD'], 'holded'],
            'the merchant changed the lines' => [
                static fn (self $test, FakeOrder $order) => $order->items[0]->setQtyOrdered(3),
                [],
                'holded',
            ],
            'another shipping option at the same price' => [
                static fn (self $test, FakeOrder $order) => $order->setShippingMethod('tablerate_bestway')
                    ->setShippingDescription('Best way'),
                [],
                'holded',
            ],
            'no stored fingerprint' => [
                static function (self $test) {
                    $test->attemptTable->rows['ucs_contract_test' . "\0" . '1']['lines_fingerprint'] = null;
                },
                [],
                'holded',
            ],
            'an order the module cancelled' => [
                static fn (self $test) => $test->sendCallback('1234', ['status' => 'FAILED']),
                ['amount' => 3000],
                'canceled',
            ],
        ];
    }

    /**
     * A held order stays held on SUCCEEDED, with a note and no invoice, and a complete order
     * stays complete. An AUTHORIZED puts an open order on hold (a SALE never authorizes). A PENDING leaves a
     * cancelled order cancelled and sends no email. Bug: Magento's handlers take a held order off hold unpaid, move
     * a shipped order back to processing, leave an authorized sale looking pending, or reopen a cancelled order and
     * mail the buyer.
     *
     * @dataProvider statusesTheAgentRulesStop
     */
    public function testTheAgentRulesStopAStatusThatMustNotChangeTheOrder(
        callable $setup,
        string $status,
        string $state,
        ?string $note
    ): void {
        $this->sellTheTShirt();
        $handler = $this->handler();
        $handler->order($this->orderRequest(), 1, 'test', true);
        $setup($this, $handler);
        $before = count($this->orderByRef('1234')->comments);

        $this->sendCallback('1234', ['status' => $status]);

        $order = $this->orderByRef('1234');
        $this->assertSame([$state, null, []], [$order->getState(), $order->getData('fake_invoices'), $this->orderEmails]);
        $this->assertSame($note === null ? [] : [$note], array_slice($order->comments, $before));
    }

    public function statusesTheAgentRulesStop(): array
    {
        return [
            'SUCCEEDED on a held order' => [
                static fn (self $test) => $test->orderByRef('1234')->hold(),
                'SUCCEEDED',
                'holded',
                'MONEI agent checkout: payment ' . self::PAYMENT_ID . ' succeeded while the order is on hold. Review'
                . ' the order and invoice it, or refund the payment.',
            ],
            'SUCCEEDED on a complete order' => [
                static fn (self $test) => $test->orderByRef('1234')->pay(self::PAYMENT_ID)->setState('complete'),
                'SUCCEEDED',
                'complete',
                null,
            ],
            'AUTHORIZED' => [
                static function () {
                },
                'AUTHORIZED',
                'holded',
                'MONEI agent checkout: payment ' . self::PAYMENT_ID . ' is AUTHORIZED, but agent payments are sales.'
                . ' Order put on hold for review.',
            ],
            'PENDING after a merchant cancel' => [
                static fn (self $test) => $test->orderByRef('1234')->cancel(),
                'PENDING',
                'canceled',
                null,
            ],
            'PENDING after a later attempt closed the attempt' => [
                static function (self $test, $handler) {
                    $test->fetched[self::PAYMENT_ID] = $test->payment(self::PAYMENT_ID, 'PENDING', 'CONFIRM');
                    $test->createOutcomes = [$test->payment(self::OTHER_PAYMENT_ID)];
                    $handler->order($test->orderRequest(['attempt' => 2]), 1, 'test', true);
                },
                'PENDING',
                'canceled',
                null,
            ],
        ];
    }

    /**
     * Contract "Payment callback rules": only the verified callback pays an agent order, never the buyer's return to
     * `completeUrl` or the pending-orders cron. An ordinary order still settles on the return page. Bug: a payment
     * the agent rules never checked pays an agent order (a second order of a paid checkout included), or the return
     * page stops settling ordinary orders.
     *
     * @dataProvider fetchedPayments
     */
    public function testOnlyTheCallbackSettlesAnAgentOrder(bool $isAgentOrder, string $path, array $expected): void
    {
        $this->sellTheTShirt();
        if ($isAgentOrder) {
            $this->handler()->order($this->orderRequest(), 1, 'test', true);
        } else {
            $this->storeOrder(['increment_id' => '1234']);
        }
        $order = $this->orderByRef('1234');

        if ($path === 'cron') {
            $this->fetched[self::PAYMENT_ID] = $this->payment(self::PAYMENT_ID, 'SUCCEEDED')->setOrderId('1234');
            $this->paymentProcessor()->processPaymentById($order, self::PAYMENT_ID);
        } else {
            $this->sendCallback('1234', [], PaymentProcessorInterface::SOURCE_FETCH);
        }

        $this->assertSame($expected, [$order->getState(), $order->getData('fake_invoices')]);
    }

    public function fetchedPayments(): array
    {
        return [
            'an agent order, the return page' => [true, 'return', ['new', null]],
            'an agent order, the pending-orders cron' => [true, 'cron', ['new', null]],
            'an ordinary order, the return page' => [false, 'return', ['processing', 1]],
        ];
    }

    /**
     * 24 h after an AgentCheckout's last attempt, the cron cancels each order still `new`, or `processing` and unpaid
     * after a PENDING callback, whose attempt is closed or can get no payment, and writes the close mark first. It
     * keeps an order whose payment can still pay (open, paid, or a failed fetch), an order younger than 24 h, and a
     * `processing` order whose row has no payment ID. Bug: an abandoned order holds stock for ever, the cron cancels
     * a buyer still on the 3DS page or an order paid while its callback is late, its cancel reads as a merchant
     * cancel, or after a mode switch the cron fetches with the other mode's key and keeps the order for ever.
     *
     * @dataProvider abandonedAttempts
     */
    public function testTheCleanupCronCancelsOnlyOrdersNoPaymentCanPay(array $earlier, array $expected): void
    {
        $order = $this->storeEarlier($earlier + ['age' => 86400]);
        $this->shopMode = $earlier['shopMode'] ?? 'test';

        (new CleanUpAgentOrders($this->agentOrder()))->execute();

        $this->assertSame($expected, [$order->getState(), !empty($this->attemptRow(1)['result']['closed'])]);
    }

    public function abandonedAttempts(): array
    {
        return [
            'no payment, creating' => [['state' => 'creating'], ['canceled', true]],
            'no payment, unknown' => [['state' => 'unknown'], ['canceled', true]],
            'no payment, blocked' => [['state' => 'creating', 'blocked' => true], ['canceled', true]],
            'closed, its cancel skipped' => [['closed' => true], ['canceled', true]],
            'an unconfirmed card PENDING' => [['fetch' => 'PENDING', 'next' => 'CONFIRM'], ['canceled', true]],
            'a FAILED payment' => [['fetch' => 'FAILED'], ['canceled', true]],
            'a FAILED test payment, the shop now live' => [['fetch' => 'FAILED', 'shopMode' => 'live'], ['canceled', true]],
            'an open Bizum push' => [['fetch' => 'PENDING'], ['new', false]],
            'a SUCCEEDED payment whose callback is late' => [['fetch' => 'SUCCEEDED'], ['new', false]],
            'the fetch fails' => [['fetch' => 'throws'], ['new', false]],
            'no payment, 1 s before 24 h' => [['state' => 'unknown', 'age' => 86399], ['new', false]],
            'an unconfirmed card PENDING, 1 h' => [['fetch' => 'PENDING', 'next' => 'CONFIRM', 'age' => 3600], ['new', false]],
            'a PENDING callback set processing' => [
                ['state' => 'unknown', 'order' => ['state' => 'processing']],
                ['processing', false],
            ],
            'processing after PENDING, then FAILED' => [
                ['fetch' => 'FAILED', 'order' => ['state' => 'processing']],
                ['canceled', true],
            ],
            'processing after PENDING, an open Bizum push' => [
                ['fetch' => 'PENDING', 'order' => ['state' => 'processing']],
                ['processing', false],
            ],
            'processing and paid, a FAILED payment' => [
                ['fetch' => 'FAILED', 'order' => ['state' => 'processing', 'base_total_paid' => 30.25]],
                ['processing', false],
            ],
        ];
    }

    /**
     * The cron links an order placed before the process died (no `order_entity_id`)
     * and cancels it. It skips an AgentCheckout whose order call holds the checkout lock, and one whose latest
     * attempt is younger than 24 h. Bug: an unlinked order holds stock for ever, or the cron cancels while a
     * submit decides on the same checkout.
     *
     * @dataProvider cleanupCases
     */
    public function testTheCleanupCronLinksUnlinkedOrdersAndSkipsBusyOrRecentCheckouts(callable $setup, string $state): void
    {
        $order = $this->storeEarlier(['state' => 'creating', 'age' => 86400]);
        $setup($this);

        (new CleanUpAgentOrders($this->agentOrder()))->execute();

        $this->assertSame([$state, (int) $order->getEntityId()], [$order->getState(), $this->attemptRow(1)['order_entity_id']]);
    }

    public function cleanupCases(): array
    {
        return [
            'an order with no order_entity_id' => [
                static function (self $test) {
                    $test->attemptTable->rows['ucs_contract_test' . "\0" . '1']['order_entity_id'] = null;
                },
                'canceled',
            ],
            'an order call holds the checkout lock' => [
                static function (self $test) {
                    $test->locks->busy['monei_agent_checkout_' . hash('sha256', 'ucs_contract_test')] = true;
                },
                'new',
            ],
            'a later attempt started 1 min ago' => [
                static fn (self $test) => $test->storeEarlier(['state' => 'creating', 'age' => 60], 2),
                'new',
            ],
        ];
    }

    /**
     * Contract test 20 and "Product feed": the body gunzips to JSON Lines, one OpenAI product object per line, each
     * ended by `\n`, with the price, seller, market and variant fields. Bug: Business Hub refuses the file (plain
     * NDJSON, a body compressed again, a `Content-Length` of other bytes), a CDN keeps it (`s-maxage`), a product
     * on sale shows only its sale price, or a configurable child has no group, a 404 URL or no image.
     */
    public function testTheFeedIsGzippedJsonLinesOfTheProductsTheQuoteSells(): void
    {
        $this->stockTheFeed();

        $answer = $this->feed()->answer('GET', 1);

        $this->assertSame([
            'status' => 200,
            'headers' => [
                'Content-Type' => 'application/gzip',
                'Content-Length' => (string) strlen($answer['body']),
                'Cache-Control' => 'public, max-age=60',
            ],
        ], ['status' => $answer['status'], 'headers' => $answer['headers']]);
        $seller = '"seller_name":"Shop Example","seller_url":"https://shop.example/",'
            . '"seller_privacy_policy":"https://shop.example/privacy-policy-cookie-restriction-mode",'
            . '"seller_tos":"https://shop.example/terms-and-conditions","target_countries":["ES","PT"],'
            . '"store_country":"ES"}';
        $this->assertSame(
            '{"item_id":"42","title":"Organic cotton T-shirt","description":"Soft & organic. Made in Spain.",'
            . '"brand":"Acme","url":"https://shop.example/tee.html",'
            . '"image_url":"https://shop.example/media/catalog/product/t/e/tee.jpg","availability":"in_stock",'
            . '"price":"25.00 EUR","sale_price":"20.00 EUR",' . $seller . "\n"
            . '{"item_id":"61","title":"Hoodie-Blue","description":"Hoodie-Blue","brand":"Shop Example",'
            . '"url":"https://shop.example/hoodie.html",'
            . '"image_url":"https://shop.example/media/catalog/product/h/o/hoodie.jpg","availability":"out_of_stock",'
            . '"price":"40.00 EUR","group_id":"60","listing_has_variations":true,"variant_dict":{"Color":"Blue"},'
            . $seller . "\n",
            gzdecode($answer['body'])
        );
    }

    /**
     * Contract "Product feed": HEAD answers the GET status and headers with no body. Bug: a HEAD check of the URL
     * reads another length or type than the file, or downloads the whole catalog.
     */
    public function testAHeadAnswersTheGetHeadersWithNoBody(): void
    {
        $this->stockTheFeed();
        $feed = $this->feed();

        $head = $feed->answer('HEAD', 1);

        $this->assertSame(array_replace($feed->answer('GET', 1), ['body' => '']), $head);
    }

    /**
     * Contract price rules: compare in minor units; `sale_price` only when regular > active > 0; skip an active
     * price of 0. Bug: a product shows a sale with no discount, a sale below one cent, or a free product the
     * payment cannot charge.
     *
     * @dataProvider priceRules
     */
    public function testTheFeedPriceFollowsThePriceRules(float $regular, float $active, ?array $expected): void
    {
        $this->stockTheFeed();
        $this->products[42]['price'] = $regular;
        $this->products[42]['finalPrice'] = $active;

        $rows = self::feedRows($this->feed()->answer('GET', 1));

        $this->assertSame(
            $expected,
            isset($rows['42']) ? array_intersect_key($rows['42'], ['price' => 0, 'sale_price' => 0]) : null
        );
    }

    public function priceRules(): array
    {
        return [
            'regular equals active' => [20.0, 20.0, ['price' => '20.00 EUR']],
            'active above regular' => [20.0, 25.0, ['price' => '25.00 EUR']],
            'less than a cent apart' => [20.004, 20.0, ['price' => '20.00 EUR']],
            'active 0' => [20.0, 0.0, null],
        ];
    }

    /**
     * Contract price rule 1: the active price is the one the storefront shows and charges. Bug: the public feed
     * shows the tier or catalog rule price of the logged-in customer whose request rebuilt it, or misses the guest's
     * one-unit tier price that the cart applies.
     */
    public function testTheFeedPriceIsTheGuestPriceOfOneUnit(): void
    {
        $this->stockTheFeed();
        $this->products[42]['finalPrices'] = ['0/1' => 18.0, '1/1' => 15.0];

        $row = self::feedRows($this->feed()->answer('GET', 1))['42'];

        $this->assertSame(['25.00 EUR', '18.00 EUR'], [$row['price'], $row['sale_price']]);
    }

    /**
     * Contract price rule 1, with tax shown: both prices are on the display basis, for a guest at the store's
     * default tax address. Bug: a sale compares a price with tax to one without, or the logged-in requester's tax
     * class or default address (Magento's fallback for a customer ID) prices the public feed.
     */
    public function testTheFeedPricesShowTaxAsAGuestSeesIt(): void
    {
        $this->stockTheFeed();
        $this->displaysTax = true;

        $row = self::feedRows($this->feed()->answer('GET', 1))['42'];

        $this->assertSame(['30.25 EUR', '24.20 EUR'], [$row['price'], $row['sale_price']]);
        $request = $this->taxRequests[0];
        $this->assertSame(
            [null, null, null, '3', '2'],
            [
                $request->getCustomerId(),
                $request->getShippingAddress(),
                $request->getBillingAddress(),
                $request->getCustomerTaxClassKey()->getValue(),
                $request->getItems()[0]->getTaxClassKey()->getValue(),
            ]
        );
    }

    /**
     * Contract "Product feed": skip a row with no image or URL, and every row the quote would refuse. Bug: the feed
     * advertises an ID that the quote answers `not_found` or `price_changed`, or a row Business Hub refuses.
     *
     * @dataProvider refusedFeedRows
     */
    public function testTheFeedSkipsARowTheQuoteOrTheFeedRefuses(callable $change, array $expected): void
    {
        $this->stockTheFeed();
        $change($this);

        $this->assertSame($expected, array_keys(self::feedRows($this->feed()->answer('GET', 1))));
    }

    public function refusedFeedRows(): array
    {
        return [
            'a disabled product' => [fn (self $test) => $test->products[42]['status'] = 2, [61]],
            'no image' => [fn (self $test) => $test->products[42]['image'] = 'no_selection', [61]],
            'no URL' => [fn (self $test) => $test->products[42]['url'] = '', [61]],
            'a base currency the quote refuses' => [fn (self $test) => $test->baseCurrency = 'JPY', []],
            'a product whose row throws' => [
                fn (self $test) => $test->products[42]['text'] = ['manufacturer' => new RuntimeException('No option.')],
                [61],
            ],
        ];
    }

    /**
     * Contract "Product feed": a temporary failure is 503 with `no-store`. Bug: a database error during the build
     * gives Magento's error page, which a CDN can keep.
     */
    public function testAFeedBuildThatFailsAnswers503(): void
    {
        $this->stockTheFeed();
        $this->failure = new RuntimeException('MySQL server has gone away');

        $answer = $this->feed()->answer('GET', 1);

        $this->assertSame(
            [503, 'no-store', '1'],
            [$answer['status'], $answer['headers']['Cache-Control'], $answer['headers']['Retry-After']]
        );
    }

    /**
     * Contract "Product feed": a stale copy or 503, never an empty feed. Bug: an error that breaks every row (a tax
     * or media config error) serves an empty feed and overwrites the last good stale copy.
     */
    public function testAFeedBuildWhereEveryRowFailsServesTheStaleCopy(): void
    {
        $this->stockTheFeed();
        $first = $this->feed()->answer('GET', 1);
        unset($this->cache['monei_agent_feed_1_test']);
        foreach ([42, 61] as $id) {
            $this->products[$id]['data']['manufacturer'] = '12';
            $this->products[$id]['text'] = ['manufacturer' => new RuntimeException('No option.')];
        }

        $this->assertSame($first, $this->feed()->answer('GET', 1));
    }

    /**
     * Contract "Product feed": one product object per line. Bug: a name with invalid UTF-8 writes an empty line.
     */
    public function testANameWithInvalidUtf8StillGivesItsRow(): void
    {
        $this->stockTheFeed();
        $this->products[42]['name'] = "Organic cotton T-shirt \xB1";

        $rows = self::feedRows($this->feed()->answer('GET', 1));

        $this->assertSame("Organic cotton T-shirt \u{FFFD}", $rows['42']['title']);
    }

    /**
     * Contract seller rules. Bug: `seller_tos` names a page the buyer cannot open, or the home URL stands in for it.
     *
     * @dataProvider missingTerms
     */
    public function testTheFeedSendsTheTermsOnlyForAnActivePage(array $pages): void
    {
        $this->stockTheFeed();
        $this->pages = $pages;

        $row = self::feedRows($this->feed()->answer('GET', 1))['42'];

        $this->assertArrayNotHasKey('seller_tos', $row);
        $this->assertSame(['seller_url'], array_keys($row, 'https://shop.example/', true));
    }

    public function missingTerms(): array
    {
        return [
            'inactive' => [['privacy-policy-cookie-restriction-mode' => true, 'terms-and-conditions' => false]],
            'absent' => [['privacy-policy-cookie-restriction-mode' => true]],
        ];
    }

    /**
     * Contract "Product feed": 404 with `no-store` when the AgentShop is not registered or agent sales are off,
     * checked before the cache. Bug: a feed built while selling stays public up to 5 min after toggle off, also
     * after a failed deregister left the registration enabled.
     *
     * @dataProvider notSellingFeeds
     */
    public function testAFeedWhileNotSellingAnswers404EvenWhenCached(array $state, string $toggle, string $mode): void
    {
        $this->stockTheFeed();
        $this->assertSame(200, $this->feed()->answer('GET', 1)['status']);
        $code = 'monei_agent_registration_default_0_test';
        $this->flags->set($code, $state + $this->flags->get($code));
        $this->db->rows['default/0/payment/monei/agent_enabled'] = $toggle;
        $this->db->rows['default/0/payment/monei/mode'] = $mode;
        $this->cachedConfig['default/0/payment/monei/mode'] = $mode;

        $answer = $this->feed()->answer('GET', 1);

        $this->assertSame([
            'status' => 404,
            'headers' => [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Length' => '21',
                'Cache-Control' => 'no-store',
            ],
            'body' => '{"error":"not_found"}',
        ], $answer);
    }

    public function notSellingFeeds(): array
    {
        return [
            'deregistered' => [['enabled' => false], '1', '1'],
            'enabled registration, toggle off' => [[], '0', '1'],
            'store view in live mode, live not registered' => [[], '1', '2'],
        ];
    }

    /**
     * Bug: a feed built before toggle off is served again when the merchant turns agent sales on, with products
     * changed in between.
     */
    public function testToggleOffDropsTheCachedFeed(): void
    {
        $this->stockTheFeed();
        $this->feed()->answer('GET', 1);
        $this->db->rows['default/0/payment/monei/agent_enabled'] = '0';

        $this->registration()->saveToggle('default', 0);

        $this->assertSame([], array_values(preg_grep('/^monei_agent_feed/', array_keys($this->cache))));
    }

    /**
     * Contract "Product feed": any method but GET and HEAD gets 405 with `Allow: GET, HEAD` and `no-store`.
     * Bug: a POST gets the feed, or a cacheable refusal.
     */
    public function testAPostToTheFeedAnswers405(): void
    {
        $this->assertSame([
            'status' => 405,
            'headers' => [
                'Allow' => 'GET, HEAD',
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Length' => '18',
                'Cache-Control' => 'no-store',
            ],
            'body' => '{"error":"method"}',
        ], $this->feed()->answer('POST', 1));
    }

    /**
     * Contract "Product feed": cache 60 s; while another request rebuilds, serve a stale copy of up to 5 min, else
     * 503 with `Retry-After` and `no-store`. Bug: each request builds the whole catalog, a rebuild makes every
     * other request wait or fail, or a 503 is cached.
     */
    public function testTheFeedIsKeptAMinuteAndAStaleCopyServesDuringARebuild(): void
    {
        $this->stockTheFeed();
        $first = $this->feed()->answer('GET', 1);
        $this->products[42]['name'] = 'Recycled T-shirt';

        $this->assertSame($first, $this->feed()->answer('GET', 1), 'within the minute');
        $this->assertSame(
            [60, 300],
            [$this->cache['monei_agent_feed_1_test'][1], $this->cache['monei_agent_feed_1_test_stale'][1]]
        );

        unset($this->cache['monei_agent_feed_1_test']);
        $this->locks->busy['monei_agent_feed_1_test'] = true;
        $this->assertSame($first, $this->feed()->answer('GET', 1), 'stale during a rebuild');

        unset($this->cache['monei_agent_feed_1_test_stale']);
        $this->assertSame([
            'status' => 503,
            'headers' => [
                'Retry-After' => '1',
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Length' => '23',
                'Cache-Control' => 'no-store',
            ],
            'body' => '{"error":"unavailable"}',
        ], $this->feed()->answer('GET', 1), 'no stale copy');

        $this->locks->busy = [];
        $this->assertSame(
            'Recycled T-shirt',
            self::feedRows($this->feed()->answer('GET', 1))['42']['title'],
            'rebuilt after the minute'
        );
    }

    /**
     * Contract "Product feed", Magento row: the URL is the store view base URL and the file name. The path info is
     * the path after that base URL. Bug: the feed misses the URL the admin shows, or a deeper URL that ends with the
     * file name gets the feed.
     *
     * @dataProvider feedPaths
     */
    public function testTheFeedRouterMatchesOnlyTheFeedPath(string $pathInfo, bool $isMatch): void
    {
        $action = $this->createMock(ActionInterface::class);
        $actionFactory = $this->createMock(ActionFactory::class);
        $actionFactory->method('create')->with(AgentFeedAction::class)->willReturn($action);
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPathInfo')->willReturn($pathInfo);

        $this->assertSame($isMatch ? $action : null, (new FeedRouter($actionFactory))->match($request));
    }

    public function feedPaths(): array
    {
        return [
            'the feed path' => ['/monei-agent-feed.jsonl.gz', true],
            'with a trailing slash' => ['/monei-agent-feed.jsonl.gz/', true],
            'a deeper path' => ['/shop/monei-agent-feed.jsonl.gz', false],
        ];
    }

    /**
     * @param int $attempt
     * @return array The metadata of an agent payment of ucs_contract_test
     */
    private static function metadata(int $attempt): array
    {
        return ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => $attempt];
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
            $handler,
            $this->createMock(Logger::class)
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
     * configurable type, the store and the tax calculation
     *
     * @return AgentCatalog
     */
    private function catalog(): AgentCatalog
    {
        $quoteFactory = $this->createMock(QuoteFactory::class);
        $quoteFactory->method('create')->willReturnCallback(fn () => clone $this->cart);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function ($id) {
            $state = $this->products[$id] ?? ['missing' => true];
            if (!empty($state['missing'])) {
                throw new NoSuchEntityException(__('No such product.'));
            }
            $product = $this->getMockBuilder(Product::class)
                ->disableOriginalConstructor()
                ->onlyMethods([
                    'getId', 'getTypeId', 'getStatus', 'getVisibility', 'getWebsiteIds', 'getOptions', 'getName',
                    'getImage', 'getProductUrl', 'getPrice', 'getFinalPrice', 'isSalable', 'getData',
                    'getAttributeText',
                ])
                ->addMethods(['getDescription', 'getShortDescription', 'getTaxClassId', 'setCustomerGroupId'])
                ->getMock();
            $group = null;
            $product->method('setCustomerGroupId')->willReturnCallback(function ($id) use (&$group, $product) {
                $group = $id;
                return $product;
            });
            $product->method('getTaxClassId')->willReturn('2');
            $product->method('getId')->willReturn($id);
            $product->method('getTypeId')->willReturn($state['type'] ?? 'simple');
            $product->method('getStatus')->willReturn($state['status'] ?? 1);
            $product->method('getVisibility')->willReturn($state['visibility'] ?? 4);
            $product->method('getWebsiteIds')->willReturn($state['websites'] ?? [1]);
            $product->method('getOptions')->willReturn($state['options'] ?? []);
            $product->method('getName')->willReturn($state['name'] ?? 'Tee');
            $product->method('getDescription')->willReturn($state['description'] ?? null);
            $product->method('getShortDescription')->willReturn(null);
            $product->method('getImage')->willReturn($state['image'] ?? '/t/e/tee.jpg');
            $product->method('getProductUrl')->willReturn($state['url'] ?? 'https://shop.example/tee.html');
            $product->method('getPrice')->willReturn($state['price'] ?? 10.0);
            // `finalPrices` by "<customer group>/<quantity>": a tier or catalog rule price
            $product->method('getFinalPrice')->willReturnCallback(
                function ($qty = null) use (&$group, $state) {
                    return $state['finalPrices'][$group . '/' . $qty] ?? $state['finalPrice'] ?? $state['price'] ?? 10.0;
                }
            );
            $product->method('isSalable')->willReturn($state['salable'] ?? true);
            $product->method('getData')->willReturnCallback(fn ($key = '') => $state['data'][$key] ?? null);
            $product->method('getAttributeText')->willReturnCallback(function ($code) use ($state) {
                $text = $state['text'][$code] ?? false;
                if ($text instanceof Throwable) {
                    throw $text;
                }

                return $text;
            });

            return $product;
        });

        return new AgentCatalog(
            $quoteFactory,
            $repository,
            $this->configurable(),
            $this->storeManager(),
            $this->guestPrice(),
            new SetExpressAddressesOnQuote()
        );
    }

    /**
     * Get the configurable type over $this->products: a child's `parents`, a parent's `attributes`
     *
     * @return Configurable
     */
    private function configurable(): Configurable
    {
        $configurable = $this->createMock(Configurable::class);
        $configurable->method('getParentIdsByChild')->willReturnCallback(
            fn ($id) => $this->products[(int) $id]['parents'] ?? []
        );
        $configurable->method('getConfigurableAttributesAsArray')->willReturnCallback(
            fn ($parent) => $this->products[(int) $parent->getId()]['attributes'] ?? []
        );

        return $configurable;
    }

    /**
     * Get the real AgentFeed over the real AgentRegistration and AgentCatalog, with the product collection, the
     * tax price, the media URL, the countries, the store config and the CMS pages faked
     *
     * @return AgentFeed
     */
    private function feed(): AgentFeed
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('setStoreId')->willReturnSelf();
        $collection->method('addWebsiteFilter')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getAllIds')->willReturnCallback(function () {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return array_keys(array_filter(
                $this->products,
                fn (array $state): bool => in_array($state['type'] ?? 'simple', ['simple', 'virtual'], true)
            ));
        });
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);
        $mediaConfig = $this->createMock(MediaConfig::class);
        $mediaConfig->method('getMediaUrl')->willReturnCallback(
            fn ($file) => 'https://shop.example/media/catalog/product/' . ltrim($file, '/')
        );
        $allowedCountries = $this->createMock(AllowedCountries::class);
        $allowedCountries->method('getAllowedCountries')->willReturn(['ES' => 'ES', 'PT' => 'PT']);
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn ($path) => [
            'general/store_information/country_id' => 'ES',
            'general/country/default' => 'US',
        ][$path] ?? null);
        $pages = $this->createMock(GetPageByIdentifierInterface::class);
        $pages->method('execute')->willReturnCallback(function ($identifier) {
            if (!isset($this->pages[$identifier])) {
                throw new NoSuchEntityException(__('No such page.'));
            }
            $page = $this->createMock(PageInterface::class);
            $page->method('isActive')->willReturn($this->pages[$identifier]);
            $page->method('getIdentifier')->willReturn($identifier);

            return $page;
        });

        return new AgentFeed(
            $this->registration(),
            $this->catalog(),
            $this->cacheFake(),
            $this->locks,
            $collectionFactory,
            $this->configurable(),
            $this->storeManager(),
            $this->guestPrice(),
            $mediaConfig,
            $allowedCountries,
            $scopeConfig,
            $pages,
            $this->createMock(Logger::class)
        );
    }

    /**
     * Get the real GuestPrice over Magento's tax calculation, faked at 21% on every price, and the tax config of
     * $this->displaysTax: catalog prices without tax, shown with tax
     *
     * @return GuestPrice
     */
    private function guestPrice(): GuestPrice
    {
        $objects = new ObjectManagerHelper($this);
        $factory = function (string $factoryClass, string $class) use ($objects) {
            $factory = $this->createMock($factoryClass);
            $factory->method('create')->willReturnCallback(fn () => $objects->getObject($class));

            return $factory;
        };
        $taxCalculation = $this->createMock(TaxCalculationInterface::class);
        $taxCalculation->method('calculateTax')->willReturnCallback(function (QuoteDetailsInterface $details) {
            $this->taxRequests[] = $details;
            $item = $details->getItems()[0];
            $unit = (float) $item->getUnitPrice();
            $net = $item->getIsTaxIncluded() ? round($unit / 1.21, 2) : $unit;
            $taxed = $this->createMock(TaxDetailsItemInterface::class);
            $taxed->method('getPrice')->willReturn($net);
            $taxed->method('getPriceInclTax')->willReturn(round($net * 1.21, 2));
            $result = $this->createMock(TaxDetailsInterface::class);
            $result->method('getItems')->willReturn(['feed' => $taxed]);

            return $result;
        });
        $taxConfig = $this->createMock(TaxConfig::class);
        $taxConfig->method('needPriceConversion')->willReturnCallback(fn () => $this->displaysTax);
        $taxConfig->method('priceIncludesTax')->willReturn(false);
        $taxConfig->method('shippingPriceIncludesTax')->willReturnCallback(fn () => $this->shippingIncludesTax);
        $taxConfig->method('getShippingTaxClass')->willReturn(4);
        $taxConfig->method('getPriceDisplayType')->willReturn(TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);
        $guests = $this->createMock(GroupInterface::class);
        $guests->method('getTaxClassId')->willReturn(3);
        $groups = $this->createMock(GroupManagementInterface::class);
        $groups->method('getNotLoggedInGroup')->willReturn($guests);

        return new GuestPrice(
            $taxCalculation,
            $factory(QuoteDetailsInterfaceFactory::class, QuoteDetails::class),
            $factory(QuoteDetailsItemInterfaceFactory::class, ItemDetails::class),
            $factory(TaxClassKeyInterfaceFactory::class, TaxClassKey::class),
            $taxConfig,
            $groups
        );
    }

    /**
     * A T-shirt on sale (42), and the blue child (61) of a hoodie (60) with no image of its own and no stock
     *
     * @return void
     */
    private function stockTheFeed(): void
    {
        $this->products[42] = [
            'name' => 'Organic cotton T-shirt',
            'description' => "<p>Soft &amp; organic.</p>\n<p>Made in Spain.</p>",
            'price' => 25.0,
            'finalPrice' => 20.0,
            'data' => ['manufacturer' => '12'],
            'text' => ['manufacturer' => 'Acme'],
        ];
        $this->products[60] = [
            'type' => 'configurable',
            'name' => 'Hoodie',
            'image' => '/h/o/hoodie.jpg',
            'url' => 'https://shop.example/hoodie.html',
            'attributes' => [93 => [
                'label' => 'Color',
                'store_label' => 'Colour',
                'attribute_code' => 'color',
                'values' => [['value_index' => '5', 'label' => 'Red'], ['value_index' => '6', 'label' => 'Blue']],
            ]],
        ];
        $this->products[61] = [
            'name' => 'Hoodie-Blue',
            'visibility' => 1,
            'parents' => [60],
            'image' => 'no_selection',
            'url' => 'https://shop.example/catalog/product/view/id/61/',
            'price' => 40.0,
            'salable' => false,
            'data' => ['color' => '6'],
        ];
    }

    /**
     * @param array $answer A feed answer
     * @return array[] The rows of its body, by item_id
     */
    private static function feedRows(array $answer): array
    {
        $rows = [];
        $lines = rtrim((string) gzdecode($answer['body']), "\n");
        foreach ($lines === '' ? [] : explode("\n", $lines) as $line) {
            $row = json_decode($line, true);
            $rows[$row['item_id']] = $row;
        }

        return $rows;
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
     * Price the contract's quote literal on the cart: 2 × product 42 shipped by `flat_rate:1`, 30.25 EUR
     *
     * @return void
     */
    private function sellTheTShirt(): void
    {
        $this->cart->setData('base_grand_total', 30.25);
        $this->cart->shipping->addData([
            'base_shipping_amount' => 5.0,
            'base_shipping_tax_amount' => 1.05,
            'base_tax_amount' => 5.25,
            'shipping_description' => 'Flat rate',
        ]);
        $this->cart->shipping->rates = [['flat_rate:1', 'Flat rate', '', 5.0], ['local_pickup:2', 'Local pickup', '', 0.0]];
    }

    /**
     * @param array $change Fields to replace; a null field is left out
     * @return array A card order for the quote literal, shipped to Madrid
     */
    private function orderRequest(array $change = []): array
    {
        $request = array_replace($this->order(), [
            'selectedShipping' => 'flat_rate:1',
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
     * Store an earlier attempt of ucs_contract_test, with its order and its payment as MONEI answers a fetch
     *
     * @param array $spec state (finished), age (0), closed, blocked, answer, fetch (the status a fetch of its payment
     *     answers, or 'throws'; with no fetch the row has no payment), paymentId, next (the next action), order (its
     *     data; null for no order), refusesCancel
     * @param int $attempt
     * @return FakeOrder|null
     */
    private function storeEarlier(array $spec, int $attempt = 1): ?FakeOrder
    {
        $result = [];
        if (isset($spec['fetch'])) {
            $paymentId = $spec['paymentId'] ?? self::PAYMENT_ID;
            $result = ['paymentId' => $paymentId, 'amount' => 3025, 'currency' => 'EUR', 'orderRef' => (string) (1233 + $attempt)];
            $this->fetched[$paymentId] = $spec['fetch'] === 'throws'
                ? new ApiException('[500] Internal Server Error', 500)
                : $this->payment($paymentId, $spec['fetch'], $spec['next'] ?? null);
        }
        if (isset($spec['answer'])) {
            $result['answer'] = $spec['answer'];
        }
        foreach (['closed', 'blocked'] as $mark) {
            if (!empty($spec[$mark])) {
                $result[$mark] = true;
            }
        }
        $order = $this->storeAttempt(
            $attempt,
            $spec['state'] ?? 'finished',
            $result,
            $spec['age'] ?? 0,
            array_key_exists('order', $spec) ? $spec['order'] : []
        );
        if ($order !== null && !empty($spec['refusesCancel'])) {
            $order->refusesCancel = true;
        }

        return $order;
    }

    /**
     * @param array $answer
     * @return string The answer as JSON, with the slashes of `orderUrl` as the literals write them
     */
    private static function encode(array $answer): string
    {
        return (string) json_encode($answer, JSON_UNESCAPED_SLASHES);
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
