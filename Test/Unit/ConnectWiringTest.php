<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\Url;
use Monei\MoneiPayment\Block\System\Config\Form\Field\ConnectButton;
use Monei\MoneiPayment\Controller\Adminhtml\Connect\Disconnect;
use Monei\MoneiPayment\Controller\Adminhtml\Connect\DismissNotice;
use Monei\MoneiPayment\Controller\Adminhtml\Connect\Start;
use Monei\MoneiPayment\Controller\Adminhtml\PaymentMethods\Refresh;
use Monei\MoneiPayment\Block\System\Config\Form\Field\ApiKeyField;
use Monei\MoneiPayment\Model\Config\Backend\AccountId;
use Monei\MoneiPayment\Model\Config\Backend\ApiKey;
use Monei\MoneiPayment\Model\Config\Backend\CredentialValue;
use Monei\MoneiPayment\Observer\RefreshPaymentMethodsAfterSave;
use Monei\MoneiPayment\Plugin\HideUnavailablePaymentMethods;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Declarations of "Connect with MONEI" that the framework acts on, which a mock test can only pin.
 *
 * Every test names the bug it catches.
 */
class ConnectWiringTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /**
     * Bug: the start, disconnect or refresh route runs without the admin check: without Magento\Backend\App\Action the
     * ADMIN_RESOURCE has no effect, another resource lets a lesser admin in, and a GET route takes a forged link
     * (the framework checks the form key of POST requests only).
     *
     * @dataProvider adminRoutes
     */
    public function testTheAdminRoutesAreAdminPostActionsOnTheConfigResource(string $class): void
    {
        $route = new ReflectionClass($class);

        $this->assertSame(
            [true, 'Monei_MoneiPayment::config', true, false],
            [
                $route->isSubclassOf(Action::class),
                $route->getConstant('ADMIN_RESOURCE'),
                $route->implementsInterface(HttpPostActionInterface::class),
                $route->implementsInterface(HttpGetActionInterface::class),
            ]
        );
    }

    public function adminRoutes(): array
    {
        return [
            'start' => [Start::class],
            'disconnect' => [Disconnect::class],
            'dismiss notice' => [DismissNotice::class],
            'refresh payment methods' => [Refresh::class],
        ];
    }

    /**
     * Bug: the callback URL comes from the backend URL model, which adds the admin secret key/… to a URL the broker
     * stores and shows; or the button and the start route build it apart, so the button shows for a URI the start
     * does not send.
     */
    public function testTheButtonAndTheStartRouteBuildTheCallbackWithTheFrontendUrlModel(): void
    {
        $types = function (string $class): array {
            return array_map(function ($parameter) {
                return (string) $parameter->getType();
            }, (new ReflectionClass($class))->getConstructor()->getParameters());
        };

        $this->assertSame(Url::class, $types(CallbackUrl::class)[0]);
        $this->assertContains(CallbackUrl::class, $types(ConnectButton::class));
        $this->assertContains(CallbackUrl::class, $types(Start::class));
    }

    /**
     * Bug: a key field saves without the ApiKey model, so a manual key change keeps the signing secret of the
     * replaced key, and the page shows the full scoped key; or the account IDs or the mode save without the stale
     * guard, so a page loaded before a connect writes them back.
     */
    public function testTheKeyAndModeFieldsUseTheirBackendModels(): void
    {
        $xml = simplexml_load_file(self::ROOT . '/etc/adminhtml/system.xml');
        $models = [];
        foreach (['test_api_key', 'production_api_key', 'test_account_id', 'production_account_id', 'mode'] as $id) {
            $field = "//group[@id='monei']/field[@id='$id']";
            $models[$id] = [
                (string) ($xml->xpath("$field/backend_model")[0] ?? ''),
                (string) ($xml->xpath("$field/frontend_model")[0] ?? ''),
            ];
        }

        $this->assertSame(
            [
                'test_api_key' => [ApiKey::class, ApiKeyField::class],
                'production_api_key' => [ApiKey::class, ApiKeyField::class],
                'test_account_id' => [AccountId::class, ''],
                'production_account_id' => [AccountId::class, ''],
                'mode' => [CredentialValue::class, ''],
            ],
            $models
        );
        $this->assertTrue(is_subclass_of(AccountId::class, CredentialValue::class));
    }

    /**
     * Bug: a wrong class name in di.xml breaks every admin page, and without the line no merchant sees the message of
     * a rejected key.
     */
    public function testTheSystemMessageOfARejectedKeyIsRegistered(): void
    {
        $xml = simplexml_load_file(self::ROOT . '/etc/adminhtml/di.xml');
        $messages = $xml->xpath(
            "type[@name='Magento\Framework\Notification\MessageList']//argument[@name='messages']/item"
        );

        $this->assertCount(1, $messages);
        $this->assertTrue(is_subclass_of((string) $messages[0], MessageInterface::class));
    }

    /**
     * Bug: without its line in the XML, the cart filter or the check after a settings save does not run, and nothing
     * shows an error.
     */
    public function testTheCartFilterAndTheSaveObserverAreRegistered(): void
    {
        $plugins = simplexml_load_file(self::ROOT . '/etc/di.xml')
            ->xpath("type[@name='Magento\Payment\Model\MethodList']/plugin/@type");
        $observers = simplexml_load_file(self::ROOT . '/etc/adminhtml/events.xml')
            ->xpath("event[@name='admin_system_config_changed_section_payment']/observer/@instance");

        $this->assertSame([HideUnavailablePaymentMethods::class], array_map('strval', $plugins));
        $this->assertContains(RefreshPaymentMethodsAfterSave::class, array_map('strval', $observers));
    }

    /**
     * Bug: a request with a scoped (mk_) key sends MONEI-Account-ID, which MONEI refuses. setAccountId sticks on the
     * cached client, so one call breaks every later call of the store.
     */
    public function testNoModuleCodeCallsSetAccountId(): void
    {
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen(self::ROOT) + 1);
            if ($file->getExtension() !== 'php' || preg_match('#^(vendor|node_modules|Test|tests)/#', $path)) {
                continue;
            }
            if (strpos((string) file_get_contents($file->getPathname()), 'setAccountId(') !== false) {
                $callers[] = $path;
            }
        }

        $this->assertSame([], $callers);
    }
}
