<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model\System\Message;

use Magento\Framework\Escaper;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiPayment\Model\Config\MoneiPaymentModuleConfig;
use Monei\MoneiPayment\Model\System\Message\RejectedApiKey;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;

/**
 * The system message of a rejected API key, on an admin page after the calls of the checkout.
 *
 * Every test names the bug it catches.
 */
class RejectedApiKeyTest extends TestCase
{
    use PaymentMethodsFakes;
    use RegistrationFakes;

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
        $this->setUpPaymentMethodsFakes();
        $this->config['default/0/payment/monei_card/active'] = '1';
    }

    /**
     * Bug: the message goes away in a quiet night, stays after a good answer, blames a store view with another key,
     * runs HTML from a store view name, or makes every admin page wait for MONEI.
     */
    public function testTheMessageNamesTheStoreViewUntilAGoodAnswer(): void
    {
        $this->storeNames[2] = '<b>x</b>';
        $this->config['stores/2/payment/monei/test_api_key'] = 'pk_test_s2';
        $this->monei->append(self::methodList('card'), new Response(401));
        $this->availablePaymentMethods()->execute(1);
        $this->availablePaymentMethods()->execute(2);
        $this->moneiKeys = [];

        $this->now += 10 * 3600;
        $message = $this->message();
        $this->assertTrue($message->isDisplayed());
        $this->assertSame(
            'MONEI rejected the API key of these store views: &lt;b&gt;x&lt;/b&gt;. Their checkout hides the MONEI'
                . ' payment methods now or within 1 hour. Check the key and the mode in Stores > Configuration > Sales'
                . ' > Payment Methods.',
            $message->getText()
        );
        $this->assertSame([], $this->moneiKeys);

        $this->monei->append(self::methodList('card'));
        $this->availablePaymentMethods()->execute(2);
        $this->assertFalse($this->message()->isDisplayed());
        $this->assertSame(['pk_test_s2'], $this->moneiKeys);
    }

    /**
     * Bug: a second rejected store view keeps the identity of the first message, so core keeps its old date and sorts
     * it below newer critical messages; or the identity is longer than the database column, so every admin page fails.
     */
    public function testASecondRejectedStoreViewIsANewMessage(): void
    {
        $this->config['stores/2/payment/monei/test_api_key'] = 'pk_test_s2';
        $this->config['stores/3/payment/monei/test_api_key'] = 'pk_test_s3';
        $this->monei->append(new Response(401), new Response(401));
        $this->availablePaymentMethods()->execute(2);
        $first = $this->message();
        $firstIdentity = $first->getIdentity();
        $this->assertSame($firstIdentity, $this->message()->getIdentity());

        $this->availablePaymentMethods()->execute(3);
        $second = $this->message();

        $this->assertNotSame($firstIdentity, $second->getIdentity());
        $this->assertLessThanOrEqual(100, strlen($second->getIdentity()));
        $this->assertStringContainsString('store views: Spanish, Outlet. ', $second->getText());
    }

    /**
     * Bug: a false checkout warning stays for up to 24 h after the merchant turns off the MONEI methods, because no
     * checkout call replaces the stored answer; or a shop that has only Multibanco or MB WAY on gets no warning.
     */
    public function testOnlyAStoreViewThatOffersAMoneiMethodIsNamed(): void
    {
        $this->config = [
            'default/0/payment/monei_card/active' => '0',
            'default/0/payment/monei_cc_vault/active' => '1',
            'default/0/payment/monei_express/active' => '1',
            'stores/1/payment/monei_mbway_redirect/active' => '1',
        ] + $this->config;
        $this->monei->append(new Response(401));
        $this->availablePaymentMethods()->execute(1);

        $this->assertStringContainsString('store views: English. ', $this->message()->getText());
    }

    /**
     * Bug: an error of the check breaks every admin page, or its text is in the log.
     */
    public function testAnErrorDoesNotLeaveTheMessage(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willThrowException(new \RuntimeException('pk_test_a', 7));

        $message = $this->message($storeManager);

        $this->assertFalse($message->isDisplayed());
        $this->assertNotSame('', $message->getIdentity());
        $this->assertCount(1, $this->logLines);
        $this->assertStringContainsString('RuntimeException (7)', $this->logLines[0]);
        $this->assertStringNotContainsString('pk_test_a', $this->logLines[0]);
    }

    /**
     * Get the message as a new admin page has it
     */
    private function message(?StoreManagerInterface $storeManager = null): RejectedApiKey
    {
        return new RejectedApiKey(
            $storeManager ?? $this->storeManager(),
            new MoneiPaymentModuleConfig($this->fakeScopeConfig()),
            $this->fakeScopeConfig(),
            $this->availablePaymentMethods(),
            new Escaper(),
            $this->recordingLogger()
        );
    }
}
