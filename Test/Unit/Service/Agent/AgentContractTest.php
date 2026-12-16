<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Translate\InlineInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Controller\Agent\Order;
use Monei\MoneiPayment\Service\Agent\AgentHandler;
use Monei\MoneiPayment\Service\Agent\AgentHandlerInterface;
use Monei\MoneiPayment\Service\Agent\AgentRoutes;
use Monei\MoneiPayment\Service\Agent\AgentSignature;
use Monei\MoneiPayment\Service\Agent\NegativeAmount;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The agent shop contract v1.2 (docs/plans/20261130-agent-shop-contract.md) on the signed routes, over a real
 * AgentRegistration (RegistrationFakes) with a test registration for store view 1 at the default scope.
 *
 * The quote and order work is a recording handler: a refused call must reach it zero times. Every test names the
 * bug it catches.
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
            new AgentHandler()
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
