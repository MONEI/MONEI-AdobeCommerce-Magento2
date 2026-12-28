<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Controller\Adminhtml\PaymentMethods;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\Url;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiPayment\Controller\Adminhtml\PaymentMethods\Refresh;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Monei\MoneiPayment\Test\Unit\Fake\ConnectServiceFakes;
use PHPUnit\Framework\TestCase;

/**
 * The "Refresh payment methods" button: the key it uses, what the merchant reads, and what the checkout then shows.
 *
 * The configured time zone is Europe/Madrid. Every test names the bug it catches.
 */
class RefreshTest extends TestCase
{
    use ConnectServiceFakes;

    /** 2023-11-14 22:13:20 UTC */
    private const T = 1700000000;

    /** @var array[] [type, text] of each message to the merchant */
    private array $messages = [];

    /** @var array[] The path and the parameters of each redirect */
    private array $redirects = [];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
        $this->setUpPaymentMethodsFakes();
    }

    /**
     * Bug: the button uses the key of another scope, stops at the pause of a rejected key, or does not reach the
     * checkout; or the checkout keeps the answer for 5 min, although MONEI can repeat an old list after a change.
     */
    public function testARefreshInThePauseOfARejectedKeyReachesTheCheckoutOfTheWebsite(): void
    {
        $this->config['websites/2/payment/monei/test_api_key'] = 'pk_test_w2';
        $this->monei->append(new Response(401));
        $this->availablePaymentMethods()->execute(3);
        $this->now = self::T + 10;
        $this->assertSame([], $this->availablePaymentMethods()->execute(3));
        $this->moneiKeys = [];

        $this->monei->append(self::methodList('card', 'googlePay', 'notAMoneiMethod'));
        $this->refresh('2');

        $this->assertSame(['pk_test_w2'], $this->moneiKeys);
        $this->assertSame(
            [[
                'success',
                'On in MONEI: Card, Google Pay, notAMoneiMethod. Checked: 2023-11-14 23:13:30.'
                    . ' Changed it in MONEI less than a minute ago? Try again in a minute.',
            ]],
            $this->messages
        );
        $this->assertSame(
            [['adminhtml/system_config/edit', ['section' => 'payment', 'website' => '2']]],
            $this->redirects
        );

        $this->now = self::T + 10 + 59;
        $this->assertSame(
            ['card', 'googlePay', 'notAMoneiMethod'],
            $this->availablePaymentMethods()->execute(3)
        );
        $this->assertSame(['pk_test_w2'], $this->moneiKeys);

        $this->now = self::T + 10 + 60;
        $this->monei->append(self::methodList('card'));
        $this->assertSame(['card'], $this->availablePaymentMethods()->execute(3));
    }

    /**
     * Bug: a failure says that no method is on, or changes the stored list or the time of the next checkout call; or
     * an account without methods reads an empty list.
     *
     * @dataProvider answersWithoutMethods
     */
    public function testAnAnswerWithoutMethods(Response $answer, array $expectedMessage, array $checkoutMethods): void
    {
        $this->monei->append(self::methodList('card'));
        $this->availablePaymentMethods()->execute();
        $this->now = self::T + 10;
        $this->moneiKeys = [];

        $this->monei->append($answer);
        $this->refresh();

        $this->assertSame([$expectedMessage], $this->messages);
        $this->assertSame($checkoutMethods, $this->availablePaymentMethods()->execute());
        $this->assertSame(['pk_test_a'], $this->moneiKeys);
    }

    public function answersWithoutMethods(): array
    {
        $noMethodIsOn = [
            'notice',
            'No payment method is on in MONEI. Checked: 2023-11-14 23:13:30.'
                . ' Changed it in MONEI less than a minute ago? Try again in a minute.',
        ];

        return [
            'rejected key' => [
                new Response(401),
                ['warning', 'MONEI rejected the API key. Check the key and the mode.'],
                ['card'],
            ],
            'no method is on' => [new Response(400), $noMethodIsOn, []],
        ];
    }

    /**
     * Bug: the default scope of a shop with a key in each website calls MONEI without a key and reads that MONEI
     * rejected it.
     */
    public function testWithoutAKeyTheMerchantIsAskedForAScope(): void
    {
        $this->config['default/0/payment/monei/test_api_key'] = '';
        $this->config['websites/2/payment/monei/test_api_key'] = 'pk_test_w2';

        $this->refresh();

        $this->assertSame([], $this->moneiKeys);
        $this->assertSame(
            [['warning', 'This scope has no API key for the mode in use. Select a website or store view that has one.']],
            $this->messages
        );
    }

    /**
     * Bug: a merchant whose key has a wrong format reads that MONEI did not answer, and clicks again for ever.
     */
    public function testAWrongKeyFormatHasItsOwnWarning(): void
    {
        $this->config['default/0/payment/monei/test_api_key'] = "pk_test\na";

        $this->refresh();

        $this->assertCount(1, $this->messages);
        $this->assertSame('warning', $this->messages[0][0]);
        $this->assertStringStartsWith('The MONEI API key has a character that is not allowed', $this->messages[0][1]);
    }

    /**
     * Bug: in a store view the button uses the key of the website, or goes back to the page of another scope.
     */
    public function testARefreshInAStoreViewUsesItsKeyAndGoesBackToIt(): void
    {
        $this->config['websites/2/payment/monei/test_api_key'] = 'pk_test_w2';
        $this->config['stores/3/payment/monei/test_api_key'] = 'pk_test_s3';
        $this->monei->append(self::methodList('card'));

        $this->refresh('', '3');

        $this->assertSame(['pk_test_s3'], $this->moneiKeys);
        $this->assertSame(
            [['adminhtml/system_config/edit', ['section' => 'payment', 'store' => '3']]],
            $this->redirects
        );
    }

    /**
     * Bug: a click on the page of a website that was deleted ends in an error page, or goes back to that page.
     */
    public function testAScopeThatDoesNotExistShowsAnError(): void
    {
        $this->refresh('9');

        $this->assertSame([['error', 'This scope does not exist. Nothing was changed.']], $this->messages);
        $this->assertSame([], $this->moneiKeys);
        $this->assertSame([['adminhtml/system_config/edit', ['section' => 'payment']]], $this->redirects);
    }

    /**
     * Click the button on the settings page of a website, a store view, or the default scope
     */
    private function refresh(string $website = '', string $store = ''): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['website', null, $website], ['store', null, $store]]);
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function ($path, $params) use ($redirect) {
            $this->redirects[] = [$path, $params];
            return $redirect;
        });
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $messageManager = $this->createMock(ManagerInterface::class);
        // Only these methods escape the text when the page prints it.
        foreach (['notice', 'warning', 'error', 'success'] as $type) {
            $messageManager->method('add' . ucfirst($type) . 'Message')->willReturnCallback(
                function ($text) use ($type, $messageManager) {
                    $this->messages[] = [$type, (string) $text];
                    return $messageManager;
                }
            );
        }
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $context->method('getMessageManager')->willReturn($messageManager);
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(
            fn () => (new \DateTime('@' . $this->now))->setTimezone(new \DateTimeZone('Europe/Madrid'))
        );
        $timezone->method('formatDateTime')->willReturnCallback(fn ($date) => $date->format('Y-m-d H:i:s'));

        (new Refresh(
            $context,
            $this->connectService(),
            new CallbackUrl($this->createMock(Url::class), $this->storeManager()),
            $this->availablePaymentMethods(),
            $timezone
        ))->execute();
    }
}
