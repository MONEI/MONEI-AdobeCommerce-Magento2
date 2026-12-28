<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Shared;

use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\Internal\Psr\Http\Message\RequestInterface;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use PHPUnit\Framework\TestCase;

/**
 * AvailablePaymentMethods: what the checkout shows after each answer of MONEI, and when it calls again.
 *
 * Every test names the bug it catches.
 */
class AvailablePaymentMethodsTest extends TestCase
{
    use PaymentMethodsFakes;

    private const T = 1700000000;
    private const KEY = 'pk_test_a';

    protected function setUp(): void
    {
        $this->setUpPaymentMethodsFakes();
    }

    /**
     * Bug: the call has the 35 s limit of the SDK, so the checkout hangs in an outage; or it goes to another route or
     * without the key.
     */
    public function testTheCallHasTheKeyAndTheShortLimits(): void
    {
        $url = '';
        $this->monei->append(function (RequestInterface $request) use (&$url) {
            $url = $request->getMethod() . ' ' . $request->getUri();
            return self::methodList('card');
        });

        $this->assertSame(['card'], $this->availablePaymentMethods()->execute());

        $options = $this->monei->getLastOptions();
        $this->assertSame([5, 3], [$options['timeout'], $options['connect_timeout']]);
        $this->assertSame('GET https://api.monei.com/v1/allowed-payment-methods', $url);
        $this->assertSame([self::KEY], $this->moneiKeys);
    }

    /**
     * Bug: "no method is on" is read as an outage, so the checkout offers methods that are off for 1 h; or the old
     * list stays stored and comes back with the next failure.
     *
     * @dataProvider noMethodAnswers
     */
    public function testNoMethodsInMoneiHidesTheMethodsAtOnce(Response $answer): void
    {
        $this->monei->append(self::methodList('card'), $answer, self::timeout());
        $this->availablePaymentMethods()->execute();

        $this->now = self::T + 300;
        $this->assertSame([], $this->availablePaymentMethods()->execute());
        $this->now = self::T + 600;
        $this->assertSame([], $this->availablePaymentMethods()->execute());

        $this->assertCount(3, $this->moneiKeys);
    }

    public function noMethodAnswers(): array
    {
        return [
            '400' => [new Response(400, [], '{"message":"No payment methods"}')],
            '200 with an empty list' => [self::methodList()],
        ];
    }

    /**
     * Bug: a failure, or its wait, extends the hour of the last good list; a broken body empties the list; the cache
     * drops the list too early; or a redirect gets a second call with its own 5 s.
     *
     * @dataProvider failures
     * @param Response|\Throwable $failure
     */
    public function testAFailureKeepsTheLastGoodListForOneHour($failure): void
    {
        $this->monei->append(self::methodList('card'), $failure, $failure, $failure);
        $this->availablePaymentMethods()->execute();
        $longRequest = $this->availablePaymentMethods();

        $this->now = self::T + 59 * 60;
        $this->assertSame(['card'], $longRequest->execute());
        $this->assertCount(2, $this->moneiKeys);

        $this->now = self::T + 61 * 60;
        $this->assertSame([], $longRequest->execute());
        $this->assertSame([], $this->availablePaymentMethods()->execute());
    }

    public function failures(): array
    {
        return [
            'timeout' => [self::timeout()],
            '429' => [new Response(429)],
            '503' => [new Response(503)],
            '302' => [new Response(302, ['Location' => 'https://api.monei.com/v1/other'])],
            '200 with HTML' => [new Response(200, [], '<html>Maintenance</html>')],
            '200 without a list' => [new Response(200, [], '{}')],
            '200 with a value that is not a name' => [new Response(200, [], '{"paymentMethods":[1]}')],
            '401' => [new Response(401)],
        ];
    }

    /**
     * Bug: one wrong 401 between two good answers empties the checkout.
     */
    public function testOne401BetweenTwoListsNeverHidesTheMethods(): void
    {
        $this->monei->append(self::methodList('card'), new Response(401), self::methodList('card'));

        foreach ([0 => 1, 300 => 2, 599 => 2, 600 => 3] as $seconds => $calls) {
            $this->now = self::T + $seconds;
            $this->assertSame(['card'], $this->availablePaymentMethods()->execute(), "after $seconds s");
            $this->assertCount($calls, $this->moneiKeys, "after $seconds s");
        }
    }

    /**
     * Bug: a rejected key keeps its list for ever, because each 401 extends the hour; or a shop with a wrong key
     * calls MONEI on every page.
     */
    public function testRepeated401StopTheListAfterOneHourAndThenCallOnceAnHour(): void
    {
        $this->monei->append(self::methodList('card'), ...array_fill(0, 13, new Response(401)));
        $this->availablePaymentMethods()->execute();

        for ($seconds = 300; $seconds < 3600; $seconds += 300) {
            $this->now = self::T + $seconds;
            $this->assertSame(['card'], $this->availablePaymentMethods()->execute(), "after $seconds s");
        }
        $this->now = self::T + 3600;
        $this->assertSame([], $this->availablePaymentMethods()->execute());
        $this->assertCount(13, $this->moneiKeys);

        $this->now = self::T + 3600 + 3599;
        $this->assertSame([], $this->availablePaymentMethods()->execute());
        $this->assertCount(13, $this->moneiKeys);
        $this->now = self::T + 3600 + 3600;
        $this->availablePaymentMethods()->execute();
        $this->assertCount(14, $this->moneiKeys);
    }

    /**
     * Bug: after a change to live mode the checkout shows the list of the test account.
     */
    public function testEachKeyHasItsOwnList(): void
    {
        $this->config['default/0/payment/monei/production_api_key'] = 'pk_live_a';
        $this->monei->append(self::methodList('card'), self::methodList('bizum'));
        $request = $this->availablePaymentMethods();
        $this->assertSame(['card'], $request->execute());

        $this->config['default/0/payment/monei/mode'] = '2';

        $this->assertSame(['bizum'], $request->execute());
        $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
        $this->assertSame([self::KEY, 'pk_live_a'], $this->moneiKeys);
    }

    /**
     * Bug: the merchant of a key with a wrong format reads that MONEI did not answer, and tries again for ever.
     */
    public function testAWrongKeyFormatHasItsOwnMessage(): void
    {
        $key = "pk_test_first\nsecond_half";
        $this->config['default/0/payment/monei/test_api_key'] = $key;
        $module = $this->availablePaymentMethods();

        $this->assertSame([], $module->execute());
        $refreshed = $module->refresh($key);

        $this->assertSame(['result' => 'no_answer', 'methods' => []], $refreshed);
        $this->assertCount(2, $this->logLines);
        $this->assertCount(1, $this->storedEntries);
        $message = $module->failureMessage($refreshed['result'], $key);
        $this->assertSame(
            'The MONEI API key has a character that is not allowed, for example a line break. Please enter the key'
                . ' again in the module configuration.',
            $message
        );
        $written = print_r([$this->logLines, $this->storedEntries], true);
        $this->assertStringNotContainsString('pk_test_first', $written);
        $this->assertStringNotContainsString('second_half', $written);
    }

    /**
     * Bug: in an outage with nothing stored, one page waits for several timeouts, and so does every next page.
     */
    public function testAFailedCallIsNotRepeatedFor30Seconds(): void
    {
        $this->monei->append(self::timeout(), self::timeout());
        $request = $this->availablePaymentMethods();

        $request->execute();
        $request->execute();
        $request->getCardBrands();
        $this->now = self::T + 29;
        $this->availablePaymentMethods()->execute();
        $this->assertCount(1, $this->moneiKeys);

        $this->now = self::T + 30;
        $this->availablePaymentMethods()->execute();
        $this->assertCount(2, $this->moneiKeys);
    }

    /**
     * Bug: an outage of the cache server breaks the checkout, or one page waits for several timeouts of MONEI.
     */
    public function testACacheThatFailsDoesNotBreakTheCheckout(): void
    {
        $this->cacheIsDown = true;
        $this->monei->append(self::timeout());
        $request = $this->availablePaymentMethods();

        $this->assertSame([], $request->execute());
        $this->assertSame([], $request->getCardBrands());
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: a slow request brings back a method that is off: its old list replaces a newer answer, because a failure
     * that was stored later hides the time of that answer.
     *
     * @dataProvider newerAnswers
     */
    public function testALateOldListDoesNotReplaceANewerAnswer(Response $newer, array $expected): void
    {
        $this->monei->append(
            function () use ($newer) {
                $this->now = self::T + 1;
                $this->monei->append($newer, self::timeout());
                $this->availablePaymentMethods()->execute();
                $this->now = self::T + 301;
                $this->availablePaymentMethods()->execute();
                return self::methodList('card');
            }
        );

        $this->assertSame($expected, $this->availablePaymentMethods()->execute());
        $this->assertSame($expected, $this->availablePaymentMethods()->execute());
        $this->assertCount(3, $this->moneiKeys);
    }

    public function newerAnswers(): array
    {
        return [
            'a list' => [self::methodList('bizum'), ['bizum']],
            'no methods' => [new Response(400), []],
        ];
    }

    /**
     * Bug: a slow request that times out ends the pause and the admin message of a key that MONEI rejected later.
     */
    public function testALateOldTimeoutDoesNotReplaceANewer401(): void
    {
        $this->monei->append(function () {
            $this->now = self::T + 1;
            $this->monei->append(new Response(401));
            $this->availablePaymentMethods()->execute();
            return self::timeout();
        });
        $this->availablePaymentMethods()->execute();

        $this->assertTrue($this->availablePaymentMethods()->isKeyRejected(self::KEY));
        $this->now = self::T + 3600;
        $this->availablePaymentMethods()->execute();
        $this->assertCount(2, $this->moneiKeys);
    }

    /**
     * Bug: the age of a list counts from its answer and not from the start of its call, so the slow answer of an old
     * call beats a call that started later.
     */
    public function testTheCallThatStartedLaterWinsOverASlowOlderAnswer(): void
    {
        $this->now = self::T + 1;
        $this->monei->append(function () {
            $this->now = self::T;
            $this->monei->append(function () {
                $this->now = self::T + 2;
                return self::methodList('card');
            });
            $this->assertSame(['card'], $this->availablePaymentMethods()->execute());
            $this->now = self::T + 3;
            return new Response(400);
        });

        $this->assertSame([], $this->availablePaymentMethods()->execute());
        $this->assertSame([], $this->availablePaymentMethods()->execute());
        $this->assertCount(2, $this->moneiKeys);
    }

    /**
     * Bug: one wrong 401 throws away the good list of a call that started before it, and hides the methods for 1 h.
     */
    public function testALaterFailureDoesNotStopAGoodList(): void
    {
        $this->monei->append(function () {
            $this->now = self::T + 1;
            $this->monei->append(new Response(401));
            $this->availablePaymentMethods()->execute();
            return self::methodList('card');
        });
        $this->availablePaymentMethods()->execute();

        $this->now = self::T + 300;
        $this->assertSame(['card'], $this->availablePaymentMethods()->execute());
        $this->assertCount(2, $this->moneiKeys);
        $this->monei->append(self::methodList('card'));
        $this->now = self::T + 301;
        $this->availablePaymentMethods()->execute();
        $this->assertCount(3, $this->moneiKeys);
    }

    /**
     * Bug: a failure writes back the entry that it read before its call, and deletes the list that another request
     * stored in that time.
     */
    public function testAFailureKeepsTheListThatAnotherRequestStoredDuringTheCall(): void
    {
        $this->now = self::T + 1;
        $this->monei->append(function () {
            $this->now = self::T;
            $this->monei->append(self::methodList('card'));
            $this->availablePaymentMethods()->execute();
            $this->now = self::T + 2;
            return self::timeout();
        });

        $this->assertSame(['card'], $this->availablePaymentMethods()->execute());
        $this->assertSame(['card'], $this->availablePaymentMethods()->execute());
        $this->assertCount(2, $this->moneiKeys);
    }

    /**
     * Bug: buyers wait behind one slow call although a list is stored; or a request that died blocks the refresh.
     */
    public function testDuringACallTheOthersUseTheStoredListFor30Seconds(): void
    {
        $this->monei->append(self::methodList('card'), function () {
            $this->now = self::T + 329;
            $this->assertSame(['card'], $this->availablePaymentMethods()->execute());
            $this->assertCount(2, $this->moneiKeys);

            $this->now = self::T + 330;
            $this->monei->append(self::methodList('bizum'));
            $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
            $this->assertCount(3, $this->moneiKeys);
            return self::timeout();
        });
        $this->availablePaymentMethods()->execute();

        $this->now = self::T + 300;
        $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
        $this->assertCount(3, $this->moneiKeys);
    }

    /**
     * Bug: a method that the installed SDK does not know hides every MONEI method.
     */
    public function testAnUnknownMethodDoesNotHideTheKnownOnes(): void
    {
        $this->monei->append(self::methodList('card', 'notAMoneiMethod', 'bizum'));

        $methods = $this->availablePaymentMethods()->execute();

        $this->assertContains('card', $methods);
        $this->assertContains('bizum', $methods);
    }

    /**
     * Bug: an account with only card terminals counts as one with methods, so the checkout keeps the hosted page
     * without a method to pay with; or the merchant reads the raw name of the card terminals.
     */
    public function testCardTerminalsAreNotAMethodOfTheShop(): void
    {
        $this->monei->append(self::methodList('card', 'cardPresent', 'bizum'), self::methodList('cardPresent'));
        $module = $this->availablePaymentMethods();

        $this->assertSame(['result' => 'methods', 'methods' => ['card', 'bizum']], $module->refresh(self::KEY));
        $this->assertSame(['result' => 'none', 'methods' => []], $module->refresh(self::KEY));
    }

    /**
     * Bug: a wrong JSON path shows MB WAY in every country or loses the card brands, at once or after the cache.
     */
    public function testCountriesAndCardBrandsComeFromTheMetadata(): void
    {
        $this->monei->append(new Response(200, [], '{"livemode":false,"paymentMethods":["card","mbway"],"metadata":'
            . '{"card":{"brands":["visa","mastercard"]},"mbway":{"countries":["PT"]}},"countryCode":"ES"}'));

        foreach (['from MONEI', 'from the cache'] as $source) {
            $module = $this->availablePaymentMethods();
            $this->assertSame(['card', 'mbway'], $module->execute(null, 'PT'), $source);
            $this->assertSame(['card'], $module->execute(null, 'ES'), $source);
            $this->assertSame(['card', 'mbway'], $module->execute(), $source);
            $this->assertSame(['visa', 'mastercard'], $module->getCardBrands(), $source);
        }
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: a bad cache value breaks the checkout, or gives an empty list for ever. Each row but the first two is a
     * usable entry with one wrong field.
     *
     * @dataProvider brokenEntries
     */
    public function testABrokenEntryIsTheSameAsNoEntry(string $text): void
    {
        $this->monei->append(self::methodList('card'), self::methodList('bizum'));
        $this->availablePaymentMethods()->execute();
        foreach (array_keys($this->storedEntries) as $id) {
            $this->storedEntries[$id] = [$text, null];
        }

        $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
    }

    public function brokenEntries(): array
    {
        $entries = [
            'not JSON' => ['<html>'],
            'fields missing' => ['{"nextAt":9999999999}'],
        ];
        $usable = [
            'methods' => ['card'],
            'countries' => ['card' => ['ES']],
            'brands' => ['visa'],
            'goodAt' => self::T,
            'result' => 'methods',
            'startedAt' => self::T,
            'nextAt' => self::T + 300,
        ];
        foreach (['methods', 'countries', 'brands', 'goodAt', 'result', 'startedAt', 'nextAt'] as $field) {
            $entries['wrong type of ' . $field] = [json_encode([$field => 'x'] + $usable)];
        }
        $entries['countries of a method are not a list'] = [json_encode(['countries' => ['card' => 'ES']] + $usable)];

        return $entries;
    }

    /**
     * Bug: the slow answer of a refresh replaces a newer list, because its age counts from the answer; or the merchant
     * reads the stored list and not the answer of the refresh.
     */
    public function testASlowRefreshDoesNotReplaceANewerList(): void
    {
        $this->monei->append(function () {
            $this->now = self::T + 1;
            $this->monei->append(self::methodList('bizum'));
            $this->availablePaymentMethods()->execute();
            $this->now = self::T + 2;
            return self::methodList('card');
        });

        $refreshed = $this->availablePaymentMethods()->refresh(self::KEY);

        $this->assertSame(['result' => 'methods', 'methods' => ['card']], $refreshed);
        $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
    }

    /**
     * Bug: a refresh in the same second as a checkout call does not reach the checkout.
     */
    public function testARefreshInTheSameSecondReplacesTheList(): void
    {
        $this->monei->append(self::methodList('card'), self::methodList('bizum'));
        $this->availablePaymentMethods()->execute();

        $this->availablePaymentMethods()->refresh(self::KEY);

        $this->assertSame(['bizum'], $this->availablePaymentMethods()->execute());
    }

    /**
     * Bug: a refresh that fails deletes the list or changes its times; or after a failed save the checkout still
     * waits for the rest of its 5 min.
     */
    public function testAFailedRefreshChangesNothingUntilTheListIsMarkedDue(): void
    {
        $this->monei->append(self::methodList('card'), new Response(401), self::timeout());
        $module = $this->availablePaymentMethods();
        $module->execute();
        $stored = $this->storedEntries;

        $this->now = self::T + 10;
        $this->assertSame(['result' => 'rejected', 'methods' => []], $module->refresh(self::KEY));
        $this->assertSame($stored, $this->storedEntries);

        $module->markDue(self::KEY);
        $this->assertSame(['card'], $module->execute());
        $this->assertCount(3, $this->moneiKeys);
    }
}
