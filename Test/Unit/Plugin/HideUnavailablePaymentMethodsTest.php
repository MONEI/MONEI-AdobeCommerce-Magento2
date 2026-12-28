<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Plugin;

use Magento\Payment\Model\MethodInterface;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiPayment\Model\Config\MoneiPaymentModuleConfig;
use Monei\MoneiPayment\Plugin\HideUnavailablePaymentMethods;
use Monei\MoneiPayment\Service\Shared\PaymentMethodMap;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use PHPUnit\Framework\TestCase;

/**
 * HideUnavailablePaymentMethods: the method codes that a cart keeps after each answer of MONEI.
 *
 * Every test names the bug it catches.
 */
class HideUnavailablePaymentMethodsTest extends TestCase
{
    use PaymentMethodsFakes;

    protected function setUp(): void
    {
        $this->setUpPaymentMethodsFakes();
        $this->config['default/0/payment/monei/test_account_id'] = 'acc_a';
    }

    /**
     * Bug: an outage blocks every payment method, or leaves the hosted page and the stored cards.
     */
    public function testAnOutageWithNothingStoredHidesOnlyTheMoneiMethods(): void
    {
        $this->monei->append(self::timeout());

        $this->assertSame(
            ['checkmo'],
            $this->codesFor($this->cart(), ['monei', 'monei_card', 'checkmo', 'monei_cc_vault'])
        );
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: a buyer picks a stored card that MONEI refuses, or the hosted page is hidden while MONEI has a method; or
     * the list has key gaps, and REST sends an object.
     */
    public function testStoredCardsFollowTheCardAndTheHostedPageStays(): void
    {
        $this->monei->append(self::methodList('bizum'));

        $this->assertSame(
            ['monei', 'monei_bizum', 'checkmo'],
            $this->codesFor($this->cart(), ['monei', 'monei_card', 'monei_cc_vault', 'monei_bizum', 'checkmo'])
        );
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: the filter reads the wrong address, or the checkout of a guest without an address breaks.
     *
     * @dataProvider cartsByCountry
     */
    public function testTheCountryComesFromTheAddressThatTheCartUses(
        bool $isVirtual,
        ?string $shippingCountry,
        ?string $billingCountry,
        array $expected
    ): void {
        $this->monei->append(new Response(
            200,
            [],
            '{"paymentMethods":["card","mbway"],"metadata":{"mbway":{"countries":["PT"]}}}'
        ));

        $this->assertSame(
            $expected,
            $this->codesFor(
                $this->cart(1, $isVirtual, $shippingCountry, $billingCountry),
                ['monei', 'monei_mbway_redirect', 'monei_card']
            )
        );
    }

    public function cartsByCountry(): array
    {
        return [
            'physical' => [false, 'PT', 'ES', ['monei', 'monei_mbway_redirect', 'monei_card']],
            'virtual' => [true, 'PT', 'ES', ['monei', 'monei_card']],
            'no country yet' => [false, null, null, ['monei', 'monei_mbway_redirect', 'monei_card']],
            'empty country' => [false, '', '', ['monei', 'monei_mbway_redirect', 'monei_card']],
        ];
    }

    /**
     * Bug: the hosted page is hidden when MONEI allows no method in the country of the cart, although the buyer can
     * have another country there.
     */
    public function testTheHostedPageStaysWhenNoMethodIsAllowedInTheCountry(): void
    {
        $this->monei->append(new Response(
            200,
            [],
            '{"paymentMethods":["mbway"],"metadata":{"mbway":{"countries":["PT"]}}}'
        ));

        $this->assertSame(['monei'], $this->codesFor($this->cart(), ['monei', 'monei_mbway_redirect']));
    }

    /**
     * Bug: a method follows another MONEI method: Multibanco follows the card, or Google/Apple Pay is hidden in an
     * account that has only Google Pay.
     */
    public function testMultibancoAndTheWalletsFollowTheirOwnMethods(): void
    {
        $this->monei->append(self::methodList('multibanco', 'googlePay'));

        $this->assertSame(
            ['monei_multibanco_redirect', 'monei_google_apple'],
            $this->codesFor($this->cart(), ['monei_card', 'monei_multibanco_redirect', 'monei_google_apple'])
        );
    }

    /**
     * Bug: a REST client gets the methods of the account of another store.
     */
    public function testACartUsesTheKeyOfItsOwnStore(): void
    {
        $this->config['stores/3/payment/monei/test_api_key'] = 'pk_test_store3';
        $this->currentStore = 1;
        $this->monei->append(self::methodList('bizum'));

        $this->assertSame(
            ['monei_bizum'],
            $this->codesFor($this->cart(3), ['monei_card', 'monei_bizum'])
        );
        $this->assertSame(['pk_test_store3'], $this->moneiKeys);
    }

    /**
     * Bug: the checkout offers MONEI methods that cannot load, because the account ID of the current store is read.
     */
    public function testAStoreWithoutAnAccountIdHasNoMoneiMethods(): void
    {
        $this->config['stores/3/payment/monei/test_account_id'] = '';
        $this->currentStore = 1;
        $this->monei->append(self::methodList('card'));

        $this->assertSame(['checkmo'], $this->codesFor($this->cart(3), ['checkmo', 'monei', 'monei_card']));
    }

    /**
     * Bug: a shop that does not use MONEI waits for MONEI.
     */
    public function testAListWithoutMoneiMethodsSendsNoRequest(): void
    {
        $this->assertSame(['checkmo', 'free'], $this->codesFor($this->cart(), ['checkmo', 'free']));
        $this->assertSame([], $this->moneiKeys);
    }

    /**
     * Get the codes that stay when core lists these codes for a cart, in a new page request
     *
     * @param Quote $cart
     * @param string[] $codes
     * @return array With the keys of the filtered list
     */
    private function codesFor(Quote $cart, array $codes): array
    {
        $plugin = new HideUnavailablePaymentMethods(
            new MoneiPaymentModuleConfig($this->fakeScopeConfig()),
            $this->availablePaymentMethods(),
            new PaymentMethodMap()
        );
        $methods = array_map(function (string $code): MethodInterface {
            $method = $this->createMock(MethodInterface::class);
            $method->method('getCode')->willReturn($code);
            return $method;
        }, $codes);

        return array_map(
            fn (MethodInterface $method): string => $method->getCode(),
            $plugin->afterGetAvailableMethods($this->createMock(MethodList::class), $methods, $cart)
        );
    }

    private function cart(
        int $storeId = 1,
        bool $isVirtual = false,
        ?string $shippingCountry = 'ES',
        ?string $billingCountry = 'ES'
    ): Quote {
        $cart = $this->createMock(Quote::class);
        $cart->method('getStoreId')->willReturn($storeId);
        $cart->method('isVirtual')->willReturn($isVirtual);
        $cart->method('getShippingAddress')->willReturn($this->address($shippingCountry));
        $cart->method('getBillingAddress')->willReturn($this->address($billingCountry));

        return $cart;
    }

    private function address(?string $countryId): Address
    {
        $address = $this->createMock(Address::class);
        $address->method('getCountryId')->willReturn($countryId);

        return $address;
    }
}
