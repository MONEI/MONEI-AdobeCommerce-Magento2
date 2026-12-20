<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Block\System\Config\Form\Field;

use Magento\Backend\Block\Template\Context;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ObjectManager as AppObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\Element\Select;
use Magento\Framework\Escaper;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\Url;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Monei\MoneiPayment\Block\System\Config\Form\Field\AgentToggle;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use Monei\MoneiPayment\Test\Unit\Service\Connect\MemoryFlagStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * The "Sell through AI agents" row on the default scope's payment configuration page, over a real
 * AgentRegistration (RegistrationFakes).
 *
 * Every test names the bug it catches.
 */
class AgentToggleTest extends TestCase
{
    use RegistrationFakes;

    private const TOGGLE = 'payment/monei/agent_enabled';

    /**
     * The admin block cache entries
     *
     * @var array<string, string>
     */
    private array $blockCache = [];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
    }

    /**
     * Bug: the merchant cannot find the AgentShop profile, or gets a feed URL that misses `index.php` or the store
     * code; or the signing secret of the registration state reaches the admin page.
     */
    public function testARegisteredShopShowsItsProfileAndFeedUrlButNoSecret(): void
    {
        $this->linkUrls[1] = 'https://shop.example/shop/';
        $this->rewrites = false;
        $this->storeInUrl = true;
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '/shop/index.php/default');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $html = $this->render('1');

        $this->assertStringContainsString('href="https://shops.monei.com/as_old"', $html);
        $this->assertStringContainsString(
            'OpenAI product feed: https://shop.example/shop/index.php/default/monei-agent-feed.jsonl.gz',
            $html
        );
        $this->assertStringNotContainsString('mksec', $html);
        $this->assertSame([], $this->puts());
    }

    /**
     * Contract "Registration" rules 1, 5 and 6. Bug: the toggle shows while MONEI has agent checkout off; or a scope whose
     * scoped key was replaced by hand shows no "Reconnect with MONEI" while agent sales are on (so the merchant
     * cannot turn them off either), or shows it while they are off.
     *
     * @dataProvider visibility
     */
    public function testTheFieldShowsOnlyWhereTheToggleApplies(
        int $availability,
        string $key,
        string $toggle,
        bool $shown,
        bool $reconnect
    ): void {
        $this->server = $this->monei(200, $availability);
        $this->connect('default', 0, 'test', $key, 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = $toggle;
        if ($key === 'pk_test_manual') {
            $this->flags->set(
                'monei_agent_registration_default_0_test',
                ['scope' => 'default', 'scopeId' => 0, 'mode' => 'test', 'reconnect' => true]
            );
        }

        $html = $this->render($toggle);

        $this->assertSame(
            [$shown, $reconnect],
            [$html !== '', strpos($html, 'Reconnect with MONEI') !== false]
        );
    }

    public function visibility(): array
    {
        return [
            'availability 404' => [404, 'mk_test_a', '1', false, false],
            'manual key, agent sales on' => [200, 'pk_test_manual', '1', true, true],
            'manual key, agent sales off' => [200, 'pk_test_manual', '0', false, false],
        ];
    }

    /**
     * Bug: a scope with its Test AgentShop on switches to Live with a manual `pk_` Live key; the field hides, so
     * the merchant cannot turn agent sales off and MONEI keeps advertising the Test AgentShop.
     */
    public function testTheFieldStaysWhileAModeThatIsNoLongerCurrentIsRegistered(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->connect('default', 0, 'live', 'pk_live_manual', '');
        $this->register('default', 0, 'test', '');
        $this->db->rows['default/0/payment/monei/mode'] = '2';
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $this->assertStringContainsString('<select></select>', $this->render('1'));
    }

    /**
     * Contract test 18. Bug: a register that failed is not sent again on admin page load, or every page load in
     * the same minute sends it again while MONEI still fails.
     */
    public function testAnAdminLoadRetriesAFailedRegisterOncePerMinute(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->server = $this->monei(503);
        $this->registration()->saveToggle('default', 0);

        $this->render('1');
        $this->render('1');

        $this->assertCount(2, $this->puts());
    }

    /**
     * Bug: a registration error on the admin page load breaks the whole payment settings page.
     */
    public function testTheRowRendersWhenTheReconcileFails(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->flags = new class extends MemoryFlagStore {
            public function codesWithPrefix(string $prefix): array
            {
                throw new RuntimeException('The flag table is gone.');
            }
        };

        $this->assertStringContainsString('<select></select>', $this->render('1'));
    }

    /**
     * Bug: a failed deregister or a refused call that no retry sends again shows nothing, so the merchant does not
     * know that MONEI may still advertise the shop.
     */
    public function testACallNoRetrySendsAgainAsksForANewSave(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '');
        $this->db->rows['default/0/' . self::TOGGLE] = '0';
        $this->server = $this->monei(422);
        $this->registration()->saveToggle('default', 0);

        $this->assertStringContainsString(
            'MONEI did not apply the agent shop change (HTTP 422). Save the setting again.',
            $this->render('0')
        );
    }

    /**
     * Render the row of the default scope with the toggle's value in effect
     *
     * @param string $value
     * @return string
     */
    private function render(string $value): string
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['website', null, null], ['store', null, null]]);
        $escaper = $this->createMock(Escaper::class);
        foreach (['escapeHtml', 'escapeHtmlAttr', 'escapeUrl'] as $method) {
            $escaper->method($method)->willReturnCallback(fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES));
        }
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($id) => $this->blockCache[$id] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id) {
            $this->blockCache[$id] = $data;
            return true;
        });
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getEscaper')->willReturn($escaper);
        $context->method('getCache')->willReturn($cache);
        $context->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));

        $element = $this->getMockBuilder(Select::class)->disableOriginalConstructor()
            ->onlyMethods(['getElementHtml', 'getHtmlId'])->getMock();
        $element->method('getElementHtml')->willReturn('<select></select>');
        $element->method('getHtmlId')->willReturn('payment_monei_agent_enabled');
        $element->setValue($value);
        $element->setLabel('Sell through AI agents');

        // The block constructors ask the global object manager for helpers; give it mocks, then put it back.
        $global = new ReflectionProperty(AppObjectManager::class, '_instance');
        $global->setAccessible(true);
        $before = $global->getValue();
        (new ObjectManager($this))->prepareObjectManager([
            [JsonHelper::class, $this->createMock(JsonHelper::class)],
            [DirectoryHelper::class, $this->createMock(DirectoryHelper::class)],
        ]);
        try {
            $block = new AgentToggle(
                $context,
                new CallbackUrl($this->createMock(Url::class), $this->storeManager()),
                $this->registration(),
                [],
                $this->createMock(SecureHtmlRenderer::class)
            );
        } finally {
            $global->setValue(null, $before);
        }

        return $block->render($element);
    }
}
