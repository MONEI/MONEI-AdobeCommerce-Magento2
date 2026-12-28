<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Url;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiPayment\Observer\RefreshPaymentMethodsAfterSave;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Monei\MoneiPayment\Service\Shared\PaymentMethodMap;
use Monei\MoneiPayment\Test\Unit\Fake\ConnectServiceFakes;
use PHPUnit\Framework\TestCase;

/**
 * The settings save: which saves ask MONEI, with which key, and what the merchant reads.
 *
 * $this->config is the config after the save. Every test names the bug it catches.
 */
class RefreshPaymentMethodsAfterSaveTest extends TestCase
{
    use ConnectServiceFakes;

    private const T = 1700000000;

    /** @var array[] [type, text] of each message to the merchant */
    private array $messages = [];

    /** @var array<string, string> The key fingerprints that the settings page posts, by mode */
    private array $loadedKeys = [];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
        $this->setUpPaymentMethodsFakes();
    }

    /**
     * Bug: a failed call says "off in MONEI", or the save compares with the old list; a save turns a switch off or
     * fails; or the checkout waits up to 5 min after a failed save.
     *
     * @dataProvider answers
     * @param Response|\Throwable $answer
     */
    public function testTheMerchantReadsWhatMoneiAnswersNow($answer, array $expectedMessages, array $checkoutKeys): void
    {
        $this->turnOn('monei', 'monei_card', 'monei_bizum', 'monei_paypal');
        // PayPal is missing in the old list only.
        $this->monei->append(self::methodList('card', 'bizum'));
        $this->availablePaymentMethods()->execute();
        $config = $this->config;
        $this->now = self::T + 10;
        $this->moneiKeys = [];

        $this->monei->append($answer);
        $this->save(['payment/monei_bizum/active']);

        $this->assertSame($expectedMessages, $this->messages);
        $this->assertSame($config, $this->config);
        $this->assertSame(['pk_test_a'], $this->moneiKeys);

        $this->moneiKeys = [];
        $this->monei->append(self::methodList('card'));
        $this->availablePaymentMethods()->execute();
        $this->assertSame($checkoutKeys, $this->moneiKeys);
    }

    public function answers(): array
    {
        return [
            'no answer' => [
                self::timeout(),
                [['warning', 'MONEI did not answer. Try again later.']],
                ['pk_test_a'],
            ],
            'rejected key' => [
                new Response(401),
                [['warning', 'MONEI rejected the API key. Check the key and the mode.']],
                ['pk_test_a'],
            ],
            'no method is on' => [new Response(400), [self::notice('MONEI Redirect, Card, Bizum, PayPal')], []],
            'one method is off' => [self::methodList('card', 'paypal'), [self::notice('Bizum')], []],
        ];
    }

    /**
     * Bug: a shop without a key waits for MONEI, or reads that MONEI rejected its key.
     */
    public function testWithoutAKeyNothingHappens(): void
    {
        $this->turnOn('monei_card');
        $this->config['default/0/payment/monei/test_api_key'] = '';

        $this->save(['payment/monei_card/active']);

        $this->assertSame([[], [], []], [$this->moneiKeys, $this->messages, $this->logLines]);
    }

    /**
     * Bug: a merchant who saves a key with a wrong format reads that MONEI did not answer.
     */
    public function testAWrongKeyFormatHasItsOwnWarning(): void
    {
        $this->config['default/0/payment/monei/test_api_key'] = "pk_test\na";

        $this->save(['payment/monei/test_api_key']);

        $this->assertCount(1, $this->messages);
        $this->assertSame('warning', $this->messages[0][0]);
        $this->assertStringStartsWith('The MONEI API key has a character that is not allowed', $this->messages[0][1]);
    }

    /**
     * Bug: a merchant is told to fix Google/Apple Pay, which works with one of its two wallets.
     */
    public function testGoogleApplePayNeedsOnlyOneWallet(): void
    {
        $this->turnOn('monei_google_apple');
        $this->monei->append(self::methodList('applePay'));

        $this->save(['payment/monei/test_account_id']);

        $this->assertSame([], $this->messages);
        $this->assertSame(['pk_test_a'], $this->moneiKeys);
    }

    /**
     * Bug: a method that is off in MONEI is missing in the notice, so the merchant does not know why the checkout hides
     * it.
     */
    public function testTheNoticeNamesTheWalletsAndTheRedirectMethods(): void
    {
        $this->turnOn('monei_google_apple', 'monei_multibanco_redirect', 'monei_mbway_redirect');
        $this->monei->append(self::methodList('card'));

        $this->save(['payment/monei_mbway_redirect/active']);

        $this->assertSame([self::notice('Google/Apple Pay, Multibanco, MBWay')], $this->messages);
    }

    /**
     * Bug: the notice names stored cards, which are on by default and have no switch, or Express, whose PayPal button
     * works.
     */
    public function testTheNoticeLeavesOutStoredCardsAndExpress(): void
    {
        $this->turnOn('monei_express', 'monei_paypal', 'monei_bizum', 'monei_cc_vault');
        $this->monei->append(self::methodList('paypal'));

        $this->save(['payment/monei_express/active']);

        $this->assertSame([self::notice('Bizum')], $this->messages);
    }

    /**
     * Bug: a save in a website asks MONEI with the key of another scope or the old key, or reads the switches of
     * another scope.
     */
    public function testASaveInAWebsiteUsesItsNewKeyAndItsSwitches(): void
    {
        $this->turnOn('monei_card', 'monei_paypal');
        $this->config = [
            'websites/2/payment/monei/mode' => '2',
            'websites/2/payment/monei/test_api_key' => 'pk_test_w2',
            'websites/2/payment/monei/production_api_key' => 'pk_live_w2_new',
            'websites/2/payment/monei_card/active' => '0',
            'websites/2/payment/monei_bizum/active' => '1',
        ] + $this->config;
        $this->loadedKeys = ['live' => hash('sha256', 'pk_live_w2_old'), 'test' => hash('sha256', 'pk_test_w2')];
        $this->monei->append(self::methodList('mbway'));

        $this->save(['payment/monei/production_api_key'], '2');

        $this->assertSame(['pk_live_w2_new'], $this->moneiKeys);
        $this->assertSame([self::notice('Bizum, PayPal')], $this->messages);
    }

    /**
     * Bug: a save in a store view asks MONEI with the key of its website.
     */
    public function testASaveInAStoreViewUsesItsKey(): void
    {
        $this->config['websites/2/payment/monei/test_api_key'] = 'pk_test_w2';
        $this->config['stores/3/payment/monei/test_api_key'] = 'pk_test_s3';
        $this->monei->append(self::methodList('card'));

        $this->save(['payment/monei/test_account_id'], '', '3');

        $this->assertSame(['pk_test_s3'], $this->moneiKeys);
    }

    /**
     * Bug: env.php locks the mode to live and an old database row says test: the save checks the test key, which the
     * checkout does not use.
     */
    public function testTheModeComesFromTheConfigAndNotFromTheDatabase(): void
    {
        $this->db->rows['default/0/payment/monei/mode'] = '1';
        $this->config['default/0/payment/monei/mode'] = '2';
        $this->config['default/0/payment/monei/production_api_key'] = 'pk_live_a';
        $this->monei->append(self::methodList('card'));

        $this->save(['payment/monei/mode']);

        $this->assertSame(['pk_live_a'], $this->moneiKeys);
    }

    /**
     * Bug: each save of any payment provider waits for MONEI: the page posts a Connect key as an empty field, so core
     * always reports its path as changed. Or a replaced key, or one from bin/magento config:set, is not checked.
     *
     * @dataProvider loadedKeys
     */
    public function testAKeyPathCountsOnlyWhenTheKeyIsNotTheLoadedOne(array $loadedKeys, array $expectedKeys): void
    {
        $this->config['default/0/payment/monei/test_api_key'] = 'mk_test_a';
        $this->config['default/0/payment/monei/production_api_key'] = 'mk_live_a';
        $this->loadedKeys = $loadedKeys;
        $this->monei->append(self::methodList('card'));

        $this->save(['payment/checkmo/title', 'payment/monei/test_api_key', 'payment/monei/production_api_key']);

        $this->assertSame($expectedKeys, $this->moneiKeys);
    }

    public function loadedKeys(): array
    {
        $live = hash('sha256', 'mk_live_a');

        return [
            'same keys' => [['live' => $live, 'test' => hash('sha256', 'mk_test_a')], []],
            'another key' => [['live' => $live, 'test' => hash('sha256', 'mk_test_old')], ['mk_test_a']],
            'config:set posts none' => [[], ['mk_test_a']],
        ];
    }

    /**
     * Bug: an error in the check says that the save failed, although it is committed; or its text is in the log.
     */
    public function testAnErrorDoesNotLeaveTheObserver(): void
    {
        $this->turnOn('monei_card');
        $this->monei->append(new Response(400));
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->method('addNoticeMessage')->willThrowException(new \RuntimeException('pk_test_a', 7));

        $this->save(['payment/monei_card/active'], '', '', $messageManager);

        $log = implode("\n", $this->logLines);
        $this->assertStringContainsString('RuntimeException (7)', $log);
        $this->assertStringNotContainsString('pk_test_a', $log);
    }

    private static function notice(string $names): array
    {
        return [
            'notice',
            'On in Magento but off in MONEI: ' . $names . '. The checkout hides these methods until they are on in MONEI.'
                . ' Changed it in MONEI less than a minute ago? Try again in a minute.',
        ];
    }

    private function turnOn(string ...$codes): void
    {
        foreach ($codes as $code) {
            $this->config['default/0/payment/' . $code . '/active'] = '1';
        }
    }

    /**
     * Fire the event of a settings save as core does after the commit
     */
    private function save(
        array $changedPaths,
        string $website = '',
        string $store = '',
        ?ManagerInterface $messageManager = null
    ): void {
        if ($messageManager === null) {
            $messageManager = $this->createMock(ManagerInterface::class);
            foreach (['notice', 'warning', 'error', 'success'] as $type) {
                $messageManager->method('add' . ucfirst($type) . 'Message')->willReturnCallback(
                    function ($text) use ($type, $messageManager) {
                        $this->messages[] = [$type, (string) $text];
                        return $messageManager;
                    }
                );
            }
        }
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn ($name) => $name === 'monei_loaded_keys' && $this->loadedKeys !== [] ? $this->loadedKeys : null
        );
        $observer = new RefreshPaymentMethodsAfterSave(
            new CallbackUrl($this->createMock(Url::class), $this->storeManager()),
            $this->connectService(),
            $this->availablePaymentMethods(),
            new PaymentMethodMap(),
            $this->fakeScopeConfig(),
            $request,
            $messageManager,
            $this->recordingLogger()
        );
        $event = new Event(['website' => $website, 'store' => $store, 'changed_paths' => $changedPaths]);

        $observer->execute(new Observer(['event' => $event]));
    }
}
