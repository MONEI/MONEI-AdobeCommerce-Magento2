<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Checkout\Model\Type\Onepage;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;
use Monei\ApiException;
use Monei\Model\Payment;
use Monei\MoneiPayment\Api\Config\MoneiBizumPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiCardPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Data\OrderInterface as MoneiOrderInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\LockManagerInterface as OrderLockManagerInterface;
use Monei\MoneiPayment\Api\PaymentProcessorInterface;
use Monei\MoneiPayment\Model\Data\PaymentDTO;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Api\CreatePayment;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use RuntimeException;
use Throwable;

/**
 * Answers `agent.order`: one guest order and one MONEI payment per attempt of an AgentCheckout.
 *
 * Each attempt places a new order. A new attempt starts only when the earlier attempt that the contract's "Closed
 * attempt" selects is closed, and it cancels the orders of that attempt and of the skipped attempts first. The
 * verified payment callback settles an agent order (onPayment), and a cron cancels the orders that hold stock with
 * no payment (cleanUp). Locks: the checkout lock, then the order lock, never the reverse.
 */
class AgentOrder
{
    /** Seconds a `creating` row answers `in_flight`: MONEI's order call limit */
    private const CREATE_WINDOW = 40;

    /** Seconds after `started_at` that close an attempt with no payment: MONEI's final payment lookup */
    private const CLOSE_AFTER = 600;

    private const LOCK_WAIT = 10;

    /** Seconds after an AgentCheckout's last attempt that its unpaid orders stop holding stock */
    private const ABANDONED_AFTER = 86400;

    /** The cleanup looks back this far only: the table keeps every row */
    private const CLEAN_UP_WINDOW = 7 * 86400;

    private const PAID = ['SUCCEEDED', 'AUTHORIZED', 'PAID_OUT'];

    private const REFUNDED = ['REFUNDED', 'PARTIALLY_REFUNDED'];

    private const FAILED = ['FAILED', 'CANCELED', 'EXPIRED', ...self::REFUNDED];

    /** MONEI's currencies without JPY and JOD, whose amount unit is not settled */
    private const SUPPORTED_CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF', 'SEK', 'DKK', 'PLN'];

    /** How a row's attempt counts for the next attempt */
    private const PAID_ATTEMPT = 'paid';
    private const OPEN_ATTEMPT = 'open';
    private const CLOSED_ATTEMPT = 'closed';
    private const FAILED_ATTEMPT = 'failed';

    /** The order states a module cancel may cancel; a paid order never */
    private const CANCELLABLE = [Order::STATE_NEW, Order::STATE_PROCESSING];

    /** The outcomes of a module cancel */
    private const CANCEL_DONE = 'done';
    private const CANCEL_REFUSED = 'refused';
    private const CANCEL_BUSY = 'busy';
    private const CANCEL_PAID = 'paid';

    /**
     * @var AgentAttempts
     */
    private AgentAttempts $attempts;

    /**
     * @var AgentCatalog
     */
    private AgentCatalog $catalog;

    /**
     * @var CreatePayment
     */
    private CreatePayment $createPayment;

    /**
     * @var MoneiApiClient
     */
    private MoneiApiClient $apiClient;

    /**
     * @var CartRepositoryInterface
     */
    private CartRepositoryInterface $quoteRepository;

    /**
     * @var QuoteManagement
     */
    private QuoteManagement $cartManagement;

    /**
     * @var OrderFactory
     */
    private OrderFactory $orderFactory;

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $locks;

    /**
     * @var OrderLockManagerInterface
     */
    private OrderLockManagerInterface $orderLocks;

    /**
     * @var DateTime
     */
    private DateTime $clock;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var MoneiCardPaymentModuleConfigInterface
     */
    private MoneiCardPaymentModuleConfigInterface $cardConfig;

    /**
     * @var MoneiBizumPaymentModuleConfigInterface
     */
    private MoneiBizumPaymentModuleConfigInterface $bizumConfig;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @param AgentAttempts $attempts
     * @param AgentCatalog $catalog
     * @param CreatePayment $createPayment
     * @param MoneiApiClient $apiClient
     * @param CartRepositoryInterface $quoteRepository
     * @param QuoteManagement $cartManagement
     * @param OrderFactory $orderFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param LockManagerInterface $locks
     * @param OrderLockManagerInterface $orderLocks
     * @param DateTime $clock
     * @param StoreManagerInterface $storeManager
     * @param MoneiCardPaymentModuleConfigInterface $cardConfig
     * @param MoneiBizumPaymentModuleConfigInterface $bizumConfig
     * @param Logger $logger
     */
    public function __construct(
        AgentAttempts $attempts,
        AgentCatalog $catalog,
        CreatePayment $createPayment,
        MoneiApiClient $apiClient,
        CartRepositoryInterface $quoteRepository,
        QuoteManagement $cartManagement,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository,
        LockManagerInterface $locks,
        OrderLockManagerInterface $orderLocks,
        DateTime $clock,
        StoreManagerInterface $storeManager,
        MoneiCardPaymentModuleConfigInterface $cardConfig,
        MoneiBizumPaymentModuleConfigInterface $bizumConfig,
        Logger $logger
    ) {
        $this->attempts = $attempts;
        $this->catalog = $catalog;
        $this->createPayment = $createPayment;
        $this->apiClient = $apiClient;
        $this->quoteRepository = $quoteRepository;
        $this->cartManagement = $cartManagement;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->locks = $locks;
        $this->orderLocks = $orderLocks;
        $this->clock = $clock;
        $this->storeManager = $storeManager;
        $this->cardConfig = $cardConfig;
        $this->bizumConfig = $bizumConfig;
        $this->logger = $logger;
    }

    /**
     * Answer an `agent.order` request
     *
     * A stored attempt is replayed first, also while agent sales are off or the shop's mode changed.
     *
     * @param array $request A verified, valid `agent.order` request
     * @param int $storeId The store view of the request URL
     * @param string $mode The store view's mode
     * @param bool $enabled Whether agent sales are on for the store view
     * @return array The order answer
     * @throws RuntimeException|LocalizedException A temporary failure: the checkout lock is busy and the attempt has
     *     no row, the order lock of a closed earlier order is busy, or the MONEI client cannot start.
     */
    public function submit(array $request, int $storeId, string $mode, bool $enabled): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];
        $answer = $this->replay($this->attempts->find($checkoutId, $attempt), $request['mode']);
        if ($answer !== null) {
            return $answer;
        }
        if (!$enabled || $mode !== $request['mode']) {
            return ['error' => 'mode'];
        }

        $lock = self::checkoutLock($checkoutId);
        if (!$this->locks->lock($lock, self::LOCK_WAIT)) {
            $row = $this->attempts->find($checkoutId, $attempt);
            // A `blocked` row is no replay: its retry holds the lock in the other request.
            $answer = $this->replay($row, $request['mode'])
                ?? ($row !== null ? self::refusal('in_flight', $row['increment_id']) : null);
            if ($answer === null) {
                throw new RuntimeException('The agent checkout is busy.');
            }

            return $answer;
        }
        try {
            $prepared = $this->prepare($request, $storeId);
            if (!isset($prepared['order'])) {
                return $prepared;
            }
            if ($prepared['isRetry']) {
                // Two retries of one `blocked` attempt must not both create: the lock is held across the create.
                return $this->create($request, $prepared['row'], $prepared['order'], false);
            }
        } finally {
            $this->locks->unlock($lock);
        }

        return $this->create($request, $prepared['row'], $prepared['order'], true);
    }

    /**
     * Apply the agent rules to a payment, under the order lock the caller holds
     *
     * Only the verified callback settles an agent order, never the buyer's return or the pending-orders cron. It
     * links the payment to its attempt, and decides whether the module's status handlers may change the order.
     * A SUCCEEDED pays only when the payment, the attempt and the live order agree (contract "Earlier attempt
     * success", "Payment callback rules"). Else the order is held or stays cancelled, with a note.
     *
     * @param Order $order The order, reloaded under its order lock
     * @param PaymentDTO $payment
     * @param string $source PaymentProcessorInterface::SOURCE_CALLBACK or SOURCE_FETCH
     * @return bool True when the status handlers go on; false when the agent rules decided the payment
     */
    public function onPayment(Order $order, PaymentDTO $payment, string $source): bool
    {
        $row = $this->attempts->byOrder((int) $order->getEntityId());
        if ($row === null) {
            return true;
        }
        $context = ['orderRef' => (string) $order->getIncrementId(), 'paymentId' => $payment->getId()];
        if ($source !== PaymentProcessorInterface::SOURCE_CALLBACK) {
            $this->logger->info('[Agent] Agent order left for its callback', $context + [
                'status' => $payment->getStatus(),
            ]);

            return false;
        }
        if (!self::isAttemptPayment($row, $payment)) {
            // Most likely another payment for the same increment ID: it must not cancel or pay this order.
            $this->logger->critical('[Agent] A payment that is not its attempt\'s reached an agent order', $context);

            return false;
        }
        $isAttemptAmount = $payment->getAmountInCents() === $row['amount']
            && $payment->getCurrency() === $row['currency'];
        if (!isset($row['result']['paymentId']) && $isAttemptAmount) {
            $this->attempts->linkPayment($row['checkout_id'], $row['attempt'], [
                'paymentId' => $payment->getId(),
                'amount' => $payment->getAmountInCents(),
                'currency' => $payment->getCurrency(),
            ]);
        }
        $isClosed = !empty($row['result']['closed']);
        $state = $order->getState();

        if ($payment->isSucceeded()) {
            return $this->onSucceeded($order, $payment, $row, $isAttemptAmount);
        }
        if ($payment->isAuthorized()) {
            // A SALE never authorizes: the merchant decides.
            if ($state === Order::STATE_NEW || ($state === Order::STATE_PROCESSING && !self::isPaid($order))) {
                $this->holdWithNote($order, __(
                    'MONEI agent checkout: payment %1 is AUTHORIZED, but agent payments are sales. Order put on hold'
                    . ' for review.',
                    $payment->getId()
                ));
            }

            return false;
        }
        if ($payment->isPending()) {
            // Else the PENDING handler reopens a cancelled order and sends its email.
            return !$isClosed && !in_array($state, [Order::STATE_CANCELED, Order::STATE_HOLDED], true);
        }
        if ($payment->isFailed() || $payment->isCanceled() || $payment->isExpired()) {
            if ($isClosed) {
                // A close whose cancel found the order lock busy left the order open: the status handler cancels it.
                return in_array($state, self::CANCELLABLE, true) && !self::isPaid($order);
            }
            // The mark first: a cancel with no mark reads as a merchant cancel to the next attempt.
            $this->close($row, self::refusal('unknown', $row['increment_id']));
        }

        return true;
    }

    /**
     * Cancel the agent orders that still hold stock 24 h after their AgentCheckout's last attempt, with no payment
     * that can still pay them
     *
     * An AgentCheckout whose order call runs now is skipped: the next run sees it.
     *
     * @return void
     */
    public function cleanUp(): void
    {
        $now = $this->now();
        $rows = $this->attempts->startedBetween($now - self::CLEAN_UP_WINDOW, $now - self::ABANDONED_AFTER);
        foreach (array_unique(array_column($rows, 'checkout_id')) as $checkoutId) {
            $lock = self::checkoutLock($checkoutId);
            if (!$this->locks->lock($lock, 0)) {
                continue;
            }
            try {
                $this->cleanUpCheckout($checkoutId, $now);
            } catch (Throwable $e) {
                $this->logger->error('[Agent] Cleanup failed', [
                    'checkoutId' => $checkoutId,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                $this->locks->unlock($lock);
            }
        }
    }

    /**
     * Get the lines fingerprint of an order: its purchasable item IDs and quantities, and its shipping method
     *
     * It equals the fingerprint stored at `reserve` while the order has the lines and shipping of its attempt.
     *
     * @param OrderInterface $order
     * @return string
     */
    private function linesFingerprint(OrderInterface $order): string
    {
        $lines = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $children = $item->getChildrenItems();
            $child = $children ? reset($children) : null;
            $lines[] = [
                (string) ($child ? $child->getProductId() : $item->getProductId()),
                (int) round((float) $item->getQtyOrdered()),
            ];
        }
        $isVirtual = (bool) $order->getIsVirtual();

        return self::fingerprint(
            $lines,
            $isVirtual ? '' : (string) $order->getShippingMethod(),
            $isVirtual ? '' : (string) $order->getShippingDescription()
        );
    }

    /**
     * Decide a fresh submit under the checkout lock, and place its order
     *
     * @param array $request
     * @param int $storeId
     * @return array An answer, or ['row' => …, 'order' => …, 'isRetry' => bool] to create the payment for
     */
    private function prepare(array $request, int $storeId): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];
        $rows = [];
        foreach ($this->attempts->forCheckout($checkoutId) as $row) {
            $rows[$row['attempt']] = $row;
        }
        $own = $rows[$attempt] ?? null;
        $answer = $this->replay($own, $request['mode']);
        if ($answer !== null) {
            return $answer;
        }
        $orders = array_map(fn (array $row): ?Order => $this->loadOrder($row['order_entity_id']), $rows);
        if (max(array_keys($rows) ?: [0]) > $attempt) {
            return $this->answerLowerAttempt($rows, $orders);
        }
        foreach ($rows as $row) {
            if ($row['mode'] !== $request['mode']) {
                return ['error' => 'mode'];
            }
        }

        // Contract "Closed attempt": a `blocked` row, or a row with no payment, says nothing about the rows before it.
        $skipped = [];
        $blocked = null;
        $latest = null;
        foreach (array_reverse($rows) as $row) {
            if ($row['attempt'] >= $attempt) {
                continue;
            }
            if (self::isBlocked($row)) {
                $blocked = $blocked ?? $row;
            } elseif ($this->hasNoPayment($row)) {
                $skipped[] = $row;
            } else {
                $latest = $row;
                break;
            }
        }
        $payment = $latest !== null ? $this->fetchPayment($latest) : null;
        $class = $latest !== null ? $this->classify($latest, $payment) : null;
        // A refund in MONEI leaves the order invoiced: only that paid order lets a new attempt start.
        $refundedAttempt = $payment !== null && in_array($payment['status'], self::REFUNDED, true)
            ? $latest['attempt']
            : null;
        foreach (array_reverse($rows, true) as $number => $row) {
            if (self::isPaid($orders[$number]) && $number !== $refundedAttempt) {
                return self::refusal('already_paid', $row['increment_id']);
            }
        }
        if ($own !== null) {
            // A retry is no new attempt: it closes and cancels nothing, but it waits for an open earlier payment too.
            if ($latest !== null && $class === self::PAID_ATTEMPT) {
                return self::refusal('already_paid', $latest['increment_id']);
            }
            if ($latest !== null && $class === self::OPEN_ATTEMPT) {
                return self::refusal('pending_processing', $latest['increment_id']);
            }

            return $this->prepareRetry($request, $storeId, $own, $orders[$attempt]);
        }
        if ($latest === null && $blocked !== null) {
            return self::refusal('pending_processing', $blocked['increment_id']);
        }
        $answer = $this->closeEarlier($skipped, $latest, $class, $orders, $refundedAttempt);
        if ($answer !== null) {
            return $answer;
        }

        $answer = $this->refuseCurrencyOrMethod($request, $storeId);
        if ($answer !== null) {
            return $answer;
        }

        return $this->place($request, $storeId);
    }

    /**
     * Decide whether the earlier rows let a new attempt start, and close them and cancel their orders when they do
     *
     * @param array[] $skipped The earlier rows with no payment after $latest, latest first
     * @param array|null $latest The earlier row that "Closed attempt" selects
     * @param string|null $class The class of $latest
     * @param array<int, Order|null> $orders The order of each row, by attempt
     * @param int|null $refundedAttempt The attempt of $latest when its payment is refunded
     * @return array|null An answer, or null to place the new order
     * @throws RuntimeException The order lock of an order to cancel is busy
     */
    private function closeEarlier(
        array $skipped,
        ?array $latest,
        ?string $class,
        array $orders,
        ?int $refundedAttempt
    ): ?array {
        if ($latest !== null && $class === self::PAID_ATTEMPT) {
            return self::refusal('already_paid', $latest['increment_id']);
        }
        $walked = $latest === null ? $skipped : array_merge($skipped, [$latest]);
        foreach ($walked as $row) {
            $order = $orders[$row['attempt']];
            if ($order !== null && $order->getState() === Order::STATE_HOLDED) {
                return self::refusal('pending_processing', $row['increment_id']);
            }
        }
        if ($latest !== null && $class === self::OPEN_ATTEMPT) {
            return self::refusal('pending_processing', $latest['increment_id']);
        }
        foreach ($walked as $row) {
            $order = $orders[$row['attempt']];
            $isFailed = $class === self::FAILED_ATTEMPT && $row['attempt'] === $latest['attempt'];
            // A cancel the module did not make, while the payment did not fail: the merchant cancelled the order.
            if ($order !== null && $order->getState() === Order::STATE_CANCELED
                && empty($row['result']['closed']) && !$isFailed) {
                return self::createFailed('order_cancelled');
            }
        }

        foreach ($walked as $row) {
            $orderRef = $row['increment_id'];
            if (empty($row['result']['closed'])) {
                $this->close($row, isset($row['result']['paymentId']) ? null : self::refusal('unknown', $orderRef));
            }
            $outcome = $this->cancelOrder($row, (int) $row['store_id']);
            if ($outcome === self::CANCEL_BUSY) {
                throw new RuntimeException('The order lock of an earlier agent order is busy.');
            }
            // A late callback can pay or the merchant can hold the order while the cancel waits for its lock.
            if ($outcome === self::CANCEL_PAID && $row['attempt'] !== $refundedAttempt) {
                return self::refusal('already_paid', $orderRef);
            }
            if ($outcome === self::CANCEL_REFUSED) {
                return self::refusal('pending_processing', $orderRef);
            }
        }

        return null;
    }

    /**
     * Decide the resubmit of an attempt whose create got a duplicate refusal: it retries the create
     *
     * @param array $request
     * @param int $storeId
     * @param array $row The attempt's own `blocked` row
     * @param Order|null $order
     * @return array An answer, or the row and order to retry the create for
     */
    private function prepareRetry(array $request, int $storeId, array $row, ?Order $order): array
    {
        $orderRef = $row['increment_id'];
        if ($order === null) {
            return self::refusal('unknown', $orderRef);
        }
        if ($order->getState() === Order::STATE_HOLDED) {
            return self::refusal('pending_processing', $orderRef);
        }
        if ($order->getState() === Order::STATE_CANCELED) {
            return self::createFailed('order_cancelled');
        }
        $answer = $this->refuseCurrencyOrMethod($request, $storeId);
        if ($answer !== null) {
            return $answer;
        }
        if ($this->now() < $request['submitBefore'] && !self::isExpected($order, $request)) {
            return ['error' => 'total_changed'];
        }

        return ['row' => $row, 'order' => $order, 'isRetry' => true];
    }

    /**
     * Answer a lower attempt than the latest one: it never creates
     *
     * @param array<int, array> $rows
     * @param array<int, Order|null> $orders
     * @return array
     */
    private function answerLowerAttempt(array $rows, array $orders): array
    {
        foreach (array_reverse($rows, true) as $number => $row) {
            if (self::isPaid($orders[$number])) {
                return self::refusal('already_paid', $row['increment_id']);
            }
        }

        return self::refusal('pending_processing', $rows[max(array_keys($rows))]['increment_id']);
    }

    /**
     * Refuse a request or shop currency that the contract does not support, then an instrument whose gateway is off
     *
     * @param array $request
     * @param int $storeId
     * @return array|null
     */
    private function refuseCurrencyOrMethod(array $request, int $storeId): ?array
    {
        $base = (string) $this->storeManager->getStore($storeId)->getBaseCurrencyCode();
        if (!in_array($request['currency'], self::SUPPORTED_CURRENCIES, true)
            || !in_array($base, self::SUPPORTED_CURRENCIES, true)) {
            return ['error' => 'total_changed'];
        }
        $isEnabled = isset($request['bizumPhone'])
            ? $this->bizumConfig->isEnabled($storeId)
            : $this->cardConfig->isEnabled($storeId);

        return $isEnabled ? null : self::createFailed('method_unavailable');
    }

    /**
     * Price the request, reserve the attempt and place its order
     *
     * @param array $request
     * @param int $storeId
     * @return array An answer, or the row and the placed order
     * @throws LocalizedException The MONEI client cannot start: no order is placed
     */
    private function place(array $request, int $storeId): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];
        try {
            $calculated = $this->catalog->calculate($request, $storeId);
        } catch (NegativeAmount $e) {
            return ['error' => 'total_changed'];
        }
        $answer = self::refuseQuote($calculated['quote'], $calculated['cart'], $request);
        if ($answer !== null) {
            return $answer;
        }
        /** @var Quote $cart */
        $cart = $calculated['cart'];
        $method = isset($request['bizumPhone']) ? Monei::BIZUM_CODE : Monei::CARD_CODE;
        $this->prepareGuest($cart, $request['buyer']['email']);
        try {
            // The payment of an unsaved quote has no quote, and importData() reads its store.
            $cart->getPayment()->setQuote($cart)->importData(['method' => $method]);
        } catch (LocalizedException $e) {
            // The gateway is on, but refuses this cart (a country or amount rule).
            return self::createFailed('method_unavailable');
        }
        // The callback of a payment whose create response is lost must still settle the order after a mode switch.
        $cart->getPayment()->setAdditionalInformation(PaymentInfoInterface::PAYMENT_MODE, $request['mode']);
        $answer = self::refuseAddresses($cart);
        if ($answer !== null) {
            return $answer;
        }
        // Fail before an order exists when the shop has no MONEI key for the store view.
        $this->apiClient->getMoneiSdk($storeId);

        $cart->reserveOrderId();
        $orderRef = (string) $cart->getReservedOrderId();
        $isReserved = $this->attempts->reserve($checkoutId, $attempt, [
            'increment_id' => $orderRef,
            'store_id' => $storeId,
            'mode' => $request['mode'],
            'amount' => $calculated['quote']['totals']['total'],
            'currency' => $calculated['quote']['currency'],
            'lines_fingerprint' => self::cartFingerprint($cart),
            'started_at' => $this->now(),
        ]);
        $row = $this->attempts->find($checkoutId, $attempt);
        if (!$isReserved || $row === null) {
            return $this->replay($row, $request['mode']) ?? self::refusal('unknown', $orderRef);
        }
        if ($this->now() >= $request['submitBefore']) {
            $answer = self::refusal('unknown', $orderRef);
            $this->close($row, $answer);

            return $answer;
        }

        $order = null;
        try {
            // resolveItems keys the order items by quote item ID: unsaved items collide and lose their parent.
            $cart->setIsActive(false);
            $this->quoteRepository->save($cart);
            $order = $this->cartManagement->submit($cart);
        } catch (Throwable $e) {
            $this->logger->warning('[Agent] Order submit failed', [
                'orderRef' => $orderRef,
                'error' => $e->getMessage(),
            ]);
            $order = null;
        }
        if (!$order instanceof Order) {
            // submit() can throw after it placed the order.
            $this->close($row, self::refusal('unknown', $orderRef));
            $this->cancelOrder($row, $storeId);
            $answer = $this->priceAgain($request, $storeId);
            $this->close($row, $answer);

            return $answer;
        }

        try {
            $this->attempts->linkOrder($checkoutId, $attempt, (int) $order->getEntityId());
            if (!self::isExpected($order, $request)) {
                $answer = ['error' => 'total_changed'];
                $this->closeAndCancel($row, $answer, (int) $order->getEntityId());

                return $answer;
            }
            $row = $this->attempts->find($checkoutId, $attempt);
        } catch (Throwable $e) {
            $this->logger->error('[Agent] Order link failed', ['orderRef' => $orderRef, 'error' => $e->getMessage()]);
            $answer = self::refusal('unknown', $orderRef);
            $this->closeAndCancel($row, $answer, (int) $order->getEntityId());

            return $answer;
        }

        return ['row' => $row, 'order' => $order, 'isRetry' => false];
    }

    /**
     * Create the payment of a placed order and answer its outcome
     *
     * @param array $request
     * @param array $row
     * @param Order $order
     * @param bool $isFresh False for the retry of a `blocked` attempt, which sent a create already
     * @return array
     */
    private function create(array $request, array $row, Order $order, bool $isFresh): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];
        $orderRef = $row['increment_id'];
        if ($this->now() >= $request['submitBefore']) {
            $answer = self::refusal('unknown', $orderRef);
            if ($isFresh) {
                $this->closeAndCancel($row, $answer, (int) $order->getEntityId());
            }

            return $answer;
        }

        $payment = null;
        try {
            $payment = $this->createPayment->submitAgentPayment(self::paymentData($request, $order));
            $answer = (string) $payment->getId() === '' ? self::refusal('unknown', $orderRef) : null;
        } catch (ApiException $e) {
            $answer = self::createError($e, $orderRef);
        } catch (Throwable $e) {
            $this->logger->error('[Agent] Payment create failed', [
                'orderRef' => $orderRef,
                'error' => $e->getMessage(),
            ]);
            $answer = self::refusal('unknown', $orderRef);
        }

        if ($answer === null) {
            $fields = [
                'paymentId' => (string) $payment->getId(),
                'amount' => (int) ($payment->getAmount() ?? $row['amount']),
                'currency' => (string) ($payment->getCurrency() ?? $row['currency']),
                'orderRef' => $orderRef,
            ];
            // false: the callback linked it first, or a later attempt closed this row by time.
            if (!$this->attempts->finish($checkoutId, $attempt, AgentAttempts::STATE_FINISHED, $fields)) {
                $this->attempts->linkPayment($checkoutId, $attempt, $fields);
            }
            $this->storePaymentId($order, $payment);

            return $this->replay($this->attempts->find($checkoutId, $attempt), $request['mode'])
                ?? self::refusal('unknown', $orderRef);
        }

        switch ($answer['error']) {
            case 'unknown':
                // A `blocked` row must stay `blocked`, so it is never closed by time.
                $result = ['orderRef' => $orderRef] + (self::isBlocked($row) ? ['blocked' => true] : []);
                $this->attempts->finish($checkoutId, $attempt, AgentAttempts::STATE_UNKNOWN, $result);
                break;
            case 'already_paid':
            case 'pending_processing':
                $this->attempts->block($checkoutId, $attempt);
                break;
            default:
                $this->closeAndCancel($row, $answer, (int) $order->getEntityId());
        }

        return $answer;
    }

    /**
     * Answer a stored attempt
     *
     * @param array|null $row
     * @param string $mode The request's mode
     * @return array|null Null when there is no row, or the row is `blocked`: its resubmit retries the create
     */
    private function replay(?array $row, string $mode): ?array
    {
        if ($row === null) {
            return null;
        }
        if ($row['mode'] !== $mode) {
            return ['error' => 'mode'];
        }
        $result = $row['result'];
        $orderRef = $row['increment_id'];
        if (isset($result['paymentId'])) {
            $answer = [
                'paymentId' => (string) $result['paymentId'],
                'amount' => (int) $result['amount'],
                'currency' => (string) $result['currency'],
                'orderRef' => $orderRef,
            ];
            $order = $this->loadOrder($row['order_entity_id']);
            if ($order !== null) {
                $answer['orderPaid'] = self::isPaidBy($order, $answer['paymentId']);
                $answer['orderUrl'] = (string) $this->storeManager->getStore((int) $row['store_id'])
                    ->getUrl('sales/guest/form', ['_secure' => true, '_nosid' => true]);
            }

            return $answer;
        }
        if (!empty($result['closed'])) {
            return $result['answer'] ?? self::refusal('unknown', $orderRef);
        }
        if ($row['state'] === AgentAttempts::STATE_CREATING) {
            if (self::isBlocked($row)) {
                return null;
            }

            $code = $this->now() < $row['started_at'] + self::CREATE_WINDOW ? 'in_flight' : 'unknown';

            return self::refusal($code, $orderRef);
        }

        return self::refusal('unknown', $orderRef);
    }

    /**
     * Classify a row for the next attempt
     *
     * @param array $row
     * @param array|null $payment ['status' => …, 'isConfirmable' => bool], or null when the fetch failed
     * @return string
     */
    private function classify(array $row, ?array $payment): string
    {
        $result = $row['result'];
        if (isset($result['paymentId'])) {
            if ($payment === null) {
                return self::OPEN_ATTEMPT;
            }
            if (in_array($payment['status'], self::PAID, true)) {
                return self::PAID_ATTEMPT;
            }
            if (in_array($payment['status'], self::FAILED, true)) {
                return self::FAILED_ATTEMPT;
            }
            // An unconfirmed card payment cannot charge the buyer: MONEI lets a new payment replace it. The close mark
            // does not decide: a payment the module closed as unconfirmed can still move to a challenge.
            return $payment['status'] === 'PENDING' && $payment['isConfirmable']
                ? self::CLOSED_ATTEMPT
                : self::OPEN_ATTEMPT;
        }

        return $this->hasNoPayment($row) ? self::CLOSED_ATTEMPT : self::OPEN_ATTEMPT;
    }

    /**
     * Check a row has no payment (contract "Closed attempt"): it sent no create, its create got `create_failed`, or
     * it has no known payment past the 600 s cutoff
     *
     * Every row with no payment ID that the module closed is one of these. A `blocked` row is never closed by time.
     *
     * @param array $row
     * @return bool
     */
    private function hasNoPayment(array $row): bool
    {
        if (isset($row['result']['paymentId'])) {
            return false;
        }

        return !empty($row['result']['closed'])
            || (!self::isBlocked($row) && $this->now() >= $row['started_at'] + self::CLOSE_AFTER);
    }

    /**
     * Fetch the payment of a row
     *
     * @param array $row
     * @return array|null ['status' => …, 'isConfirmable' => bool]; null when the row has no payment or the fetch
     *     failed
     */
    private function fetchPayment(array $row): ?array
    {
        $paymentId = $row['result']['paymentId'] ?? null;
        if ($paymentId === null) {
            return null;
        }
        try {
            $payment = $this->apiClient->getMoneiSdkForMode((int) $row['store_id'], $row['mode'])
                ->payments->get((string) $paymentId);
        } catch (Throwable $e) {
            $this->logger->warning('[Agent] Earlier payment fetch failed', [
                'paymentId' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
        $nextAction = $payment->getNextAction();

        return [
            'status' => (string) $payment->getStatus(),
            'isConfirmable' => $nextAction !== null && $nextAction->getType() === 'CONFIRM',
        ];
    }

    /**
     * Decide a verified SUCCEEDED of an agent order (contract "Payment callback rules")
     *
     * @param Order $order
     * @param PaymentDTO $payment
     * @param array $row The order's attempt
     * @param bool $isAttemptAmount Whether the payment's amount and currency are the attempt's
     * @return bool True when the SUCCEEDED handler pays, and restores a cancelled order
     */
    private function onSucceeded(Order $order, PaymentDTO $payment, array $row, bool $isAttemptAmount): bool
    {
        $paymentId = $payment->getId();
        $state = $order->getState();
        if (self::isPaid($order) || in_array($state, [Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
            return false;
        }
        foreach ($this->attempts->forCheckout($row['checkout_id']) as $other) {
            if ($other['attempt'] !== $row['attempt'] && self::isPaid($this->loadOrder($other['order_entity_id']))) {
                $this->logger->critical('[Agent] A second payment succeeded for one agent checkout', [
                    'orderRef' => (string) $order->getIncrementId(),
                    'paymentId' => $paymentId,
                    'paidOrderRef' => $other['increment_id'],
                ]);
                $this->holdWithNote($order, __(
                    'MONEI agent checkout: payment %1 succeeded, but order %2 of the same agent checkout is paid'
                    . ' already. Refund payment %1.',
                    $paymentId,
                    $other['increment_id']
                ));

                return false;
            }
        }
        if ($state === Order::STATE_HOLDED) {
            // Magento cannot invoice a held order, and the handler would take it off hold unpaid.
            $order->addCommentToStatusHistory(__(
                'MONEI agent checkout: payment %1 succeeded while the order is on hold. Review the order and invoice'
                . ' it, or refund the payment.',
                $paymentId
            ));
            $this->orderRepository->save($order);

            return false;
        }
        // A missing stored fingerprint never equals a computed one.
        $fingerprint = (string) ($row['lines_fingerprint'] ?? '');
        if (!$isAttemptAmount
            || AgentCatalog::cents((float) $order->getBaseGrandTotal()) !== $row['amount']
            || (string) $order->getBaseCurrencyCode() !== $row['currency']
            || !hash_equals($fingerprint, $this->linesFingerprint($order))) {
            $this->logger->critical('[Agent] A payment does not match its agent order', [
                'orderRef' => (string) $order->getIncrementId(),
                'paymentId' => $paymentId,
            ]);
            $this->holdWithNote($order, __(
                'MONEI agent checkout: payment %1 succeeded, but its amount, currency or lines differ from the order.'
                . ' Review the order, then invoice it or refund the payment.',
                $paymentId
            ));

            return false;
        }
        if ($state === Order::STATE_CANCELED && empty($row['result']['closed'])) {
            $order->addCommentToStatusHistory(__(
                'MONEI agent checkout: the order was cancelled in the admin, but payment %1 took the buyer\'s money.'
                . ' The order is restored and paid.',
                $paymentId
            ));
        }

        return true;
    }

    /**
     * Put an open order on hold, and add the note; a cancelled or held order only gets the note
     *
     * @param Order $order
     * @param Phrase $note
     * @return void
     */
    private function holdWithNote(Order $order, Phrase $note): void
    {
        if ($order->canHold()) {
            $order->hold();
        }
        $order->addCommentToStatusHistory($note);
        $this->orderRepository->save($order);
    }

    /**
     * Cancel the unpaid orders of an abandoned AgentCheckout, under its checkout lock
     *
     * @param string $checkoutId
     * @param int $now
     * @return void
     */
    private function cleanUpCheckout(string $checkoutId, int $now): void
    {
        $rows = $this->attempts->forCheckout($checkoutId);
        if ($rows === [] || max(array_column($rows, 'started_at')) > $now - self::ABANDONED_AFTER) {
            return;
        }
        foreach ($rows as $row) {
            $storeId = (int) $row['store_id'];
            $order = $row['order_entity_id'] !== null
                ? $this->loadOrder($row['order_entity_id'])
                : $this->loadOrderByRef((string) $row['increment_id'], $storeId);
            if ($order === null) {
                if (empty($row['result']['closed'])) {
                    $this->close($row, self::refusal('unknown', $row['increment_id']));
                }
                continue;
            }
            if ($row['order_entity_id'] === null) {
                // The process died between the order commit and linkOrder.
                $this->attempts->linkOrder($checkoutId, $row['attempt'], (int) $order->getEntityId());
                $row['order_entity_id'] = (int) $order->getEntityId();
            }
            $state = $order->getState();
            // A PENDING callback sets an unpaid order processing. With no payment ID the cron cannot check that
            // payment, so it keeps the order.
            $isOpen = $state === Order::STATE_NEW
                || ($state === Order::STATE_PROCESSING && isset($row['result']['paymentId']) && !self::isPaid($order));
            if (!$isOpen) {
                continue;
            }
            if (isset($row['result']['paymentId']) && empty($row['result']['closed'])) {
                // A failed fetch classifies as open: it can hide a paid payment.
                $class = $this->classify($row, $this->fetchPayment($row));
                if (!in_array($class, [self::CLOSED_ATTEMPT, self::FAILED_ATTEMPT], true)) {
                    continue;
                }
            }
            if (empty($row['result']['closed'])) {
                $this->close($row, self::refusal('unknown', $row['increment_id']));
            }
            $this->cancelOrder($row, $storeId, [$state]);
        }
    }

    /**
     * Mark a row closed, then cancel its order
     *
     * The mark comes first: a cancel with no mark reads as a merchant cancel.
     *
     * @param array $row
     * @param array $answer
     * @param int $orderEntityId
     * @return void
     */
    private function closeAndCancel(array $row, array $answer, int $orderEntityId): void
    {
        $this->close($row, $answer);
        $this->cancelOrder(['order_entity_id' => $orderEntityId] + $row, (int) $row['store_id']);
    }

    /**
     * Close a row
     *
     * @param array $row
     * @param array|null $answer The answer a replay of a row with no payment gets
     * @return void
     */
    private function close(array $row, ?array $answer): void
    {
        $this->attempts->close($row['checkout_id'], (int) $row['attempt'], $answer);
    }

    /**
     * Cancel the open order of a closed row under its order lock, which releases its stock
     *
     * @param array $row
     * @param int $storeId
     * @param string[] $states The order states to cancel; a paid order is never cancelled
     * @return string CANCEL_DONE also when there is nothing to cancel; CANCEL_PAID when the order is paid;
     *     CANCEL_REFUSED when it is held or Magento cannot cancel it
     */
    private function cancelOrder(array $row, int $storeId, array $states = self::CANCELLABLE): string
    {
        $orderRef = (string) $row['increment_id'];
        if (!$this->orderLocks->lockOrder($orderRef)) {
            // The row keeps its close mark: the next attempt or the cleanup cron cancels the order.
            $this->logger->warning('[Agent] Order lock busy, cancel skipped', ['orderRef' => $orderRef]);

            return self::CANCEL_BUSY;
        }
        try {
            $order = $row['order_entity_id'] !== null
                ? $this->loadOrder((int) $row['order_entity_id'])
                : $this->loadOrderByRef($orderRef, $storeId);
            if (self::isPaid($order)) {
                return self::CANCEL_PAID;
            }
            if ($order !== null && $order->getState() === Order::STATE_HOLDED) {
                return self::CANCEL_REFUSED;
            }
            if ($order === null || !in_array($order->getState(), $states, true)) {
                return self::CANCEL_DONE;
            }
            if (!$order->canCancel()) {
                return self::CANCEL_REFUSED;
            }
            $order->cancel();
            $order->addCommentToStatusHistory(
                __('MONEI agent checkout: the attempt of this order is closed. The order is cancelled.')
            );
            $this->orderRepository->save($order);

            return self::CANCEL_DONE;
        } finally {
            $this->orderLocks->unlockOrder($orderRef);
        }
    }

    /**
     * Store the payment ID and mode on a fresh copy of the order, under its order lock
     *
     * When the lock is busy, the payment's own callback holds it and writes the payment ID itself.
     *
     * @param Order $order
     * @param Payment $payment
     * @return void
     */
    private function storePaymentId(Order $order, Payment $payment): void
    {
        $orderRef = (string) $order->getIncrementId();
        $paymentId = (string) $payment->getId();
        if (!$this->orderLocks->lockOrder($orderRef)) {
            $this->logger->warning('[Agent] Order lock busy, payment ID not stored', [
                'orderRef' => $orderRef,
                'paymentId' => $paymentId,
            ]);

            return;
        }
        try {
            $fresh = $this->loadOrder((int) $order->getEntityId());
            $stored = $fresh !== null ? (string) $fresh->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID) : '';
            if ($fresh === null || ($stored !== '' && $stored !== $paymentId)) {
                return;
            }
            $fresh->setData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID, $paymentId);
            $fresh->getPayment()->setAdditionalInformation(PaymentInfoInterface::PAYMENT_ID, $paymentId);
            CreatePayment::storePaymentMode($payment, $fresh->getPayment());
            $this->orderRepository->save($fresh);
        } catch (Throwable $e) {
            $this->logger->error('[Agent] Payment ID not stored', [
                'orderRef' => $orderRef,
                'paymentId' => $paymentId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->orderLocks->unlockOrder($orderRef);
        }
    }

    /**
     * Price the request again after a failed submit
     *
     * @param array $request
     * @param int $storeId
     * @return array `out_of_stock` when a line cannot be sold now, else `total_changed`
     */
    private function priceAgain(array $request, int $storeId): array
    {
        try {
            $codes = array_column($this->catalog->calculate($request, $storeId)['quote']['messages'], 'code');
        } catch (Throwable $e) {
            return ['error' => 'total_changed'];
        }

        return array_intersect($codes, ['out_of_stock', 'not_found']) !== []
            ? self::outOfStock()
            : ['error' => 'total_changed'];
    }

    /**
     * Set what submit() needs for a guest
     *
     * Duplicated from ExpressCheckout::prepareCheckoutMethod, plus the customer name, as placeOrder() sets it.
     *
     * @param Quote $cart
     * @param string $email
     * @return void
     */
    private function prepareGuest(Quote $cart, string $email): void
    {
        $billing = $cart->getBillingAddress();
        $cart->setCheckoutMethod(Onepage::METHOD_GUEST)
            ->setCustomerId(null)
            ->setCustomerEmail($email)
            ->setCustomerIsGuest(true)
            ->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID)
            ->setCustomerFirstname($billing->getFirstname())
            ->setCustomerLastname($billing->getLastname());
    }

    /**
     * Load an order from the database, not from a cache
     *
     * @param int|null $entityId
     * @return Order|null
     */
    private function loadOrder(?int $entityId): ?Order
    {
        if ($entityId === null) {
            return null;
        }
        $order = $this->orderFactory->create();
        // @phpstan-ignore-next-line
        $order->load($entityId);

        return $order->getId() ? $order : null;
    }

    /**
     * Load an order by its increment ID in one store view
     *
     * @param string $incrementId
     * @param int $storeId
     * @return Order|null
     */
    private function loadOrderByRef(string $incrementId, int $storeId): ?Order
    {
        $order = $this->orderFactory->create()->loadByIncrementIdAndStoreId($incrementId, $storeId);

        return $order->getId() ? $order : null;
    }

    /**
     * Get now as a Unix timestamp
     *
     * @return int
     */
    private function now(): int
    {
        return (int) $this->clock->gmtTimestamp();
    }

    /**
     * Refuse a priced request that the order cannot charge as accepted
     *
     * @param array $quote
     * @param Quote $cart
     * @param array $request
     * @return array|null
     */
    private static function refuseQuote(array $quote, Quote $cart, array $request): ?array
    {
        $codes = array_column($quote['messages'], 'code');
        if (array_intersect($codes, ['out_of_stock', 'not_found']) !== []) {
            return self::outOfStock();
        }
        if (in_array('no_shipping', $codes, true) || (!$cart->isVirtual() && !isset($request['selectedShipping']))) {
            return ['error' => 'total_changed', 'message' => (string) __('Choose an available shipping option.')];
        }
        if ($quote['totals']['total'] !== $request['expectedTotal'] || $quote['currency'] !== $request['currency']) {
            return ['error' => 'total_changed'];
        }

        return null;
    }

    /**
     * Refuse addresses that Magento would refuse at submit
     *
     * @param Quote $cart
     * @return array|null
     */
    private static function refuseAddresses(Quote $cart): ?array
    {
        $addresses = [$cart->getBillingAddress()];
        if (!$cart->isVirtual()) {
            $addresses[] = $cart->getShippingAddress();
        }
        foreach ($addresses as $address) {
            $errors = $address->validate();
            if ($errors !== true) {
                $messages = is_array($errors) ? array_map('strval', $errors) : [(string) $errors];

                return ['error' => 'total_changed', 'message' => implode(' ', $messages)];
            }
        }

        return null;
    }

    /**
     * Check the order charges what MONEI accepted
     *
     * @param Order $order
     * @param array $request
     * @return bool
     */
    private static function isExpected(Order $order, array $request): bool
    {
        return AgentCatalog::cents((float) $order->getBaseGrandTotal()) === $request['expectedTotal']
            && (string) $order->getBaseCurrencyCode() === $request['currency'];
    }

    /**
     * Build the create data of an attempt from its placed order
     *
     * @param array $request
     * @param Order $order
     * @return array The keys that CreatePayment::submitAgentPayment reads
     */
    private static function paymentData(array $request, Order $order): array
    {
        $buyer = $request['buyer'];
        $billing = $order->getBillingAddress();
        $shipping = $order->getIsVirtual() ? $billing : ($order->getShippingAddress() ?? $billing);
        $data = [
            'amount' => AgentCatalog::cents((float) $order->getBaseGrandTotal()),
            'currency' => (string) $order->getBaseCurrencyCode(),
            'order_id' => (string) $order->getIncrementId(),
            'customer' => ['name' => $buyer['name'], 'email' => $buyer['email']]
                + (isset($buyer['phone']) ? ['phone' => $buyer['phone']] : []),
            'shipping_details' => self::addressDetails($shipping),
            'billing_details' => self::addressDetails($billing),
            'metadata' => ['agentCheckoutId' => $request['agentCheckoutId'], 'attempt' => $request['attempt']],
        ];
        if (isset($request['bizumPhone'])) {
            $data['allowed_payment_methods'] = ['bizum'];
            $data['payment_method'] = ['bizum' => ['phone_number' => $request['bizumPhone']]];
        } else {
            $data['allowed_payment_methods'] = ['card'];
            $data['session_id'] = $request['sessionId'];
        }

        return $data;
    }

    /**
     * Map an order address to the MONEI address that CreatePayment sends
     *
     * @param OrderAddressInterface|null $address
     * @return array
     */
    private static function addressDetails(?OrderAddressInterface $address): array
    {
        if ($address === null) {
            return [];
        }
        $street = (array) $address->getStreet();
        $details = [
            'country' => $address->getCountryId(),
            'city' => $address->getCity(),
            'line1' => $street[0] ?? '',
            'zip' => $address->getPostcode(),
            'state' => $address->getRegion(),
        ];
        if (($street[1] ?? '') !== '') {
            $details['line2'] = $street[1];
        }

        // CreatePayment sends only the address of the details.
        return ['address' => $details];
    }

    /**
     * Map a create error (contract "Errors"): unknown, then the duplicate messages, then create_failed
     *
     * @param ApiException $e
     * @param string $orderRef
     * @return array
     */
    private static function createError(ApiException $e, string $orderRef): array
    {
        $status = (int) $e->getCode();
        if ($status < 400 || $status === 408 || $status >= 500) {
            return self::refusal('unknown', $orderRef);
        }
        $raw = $e->getResponseBody();
        $body = is_string($raw) ? json_decode($raw, true) : json_decode((string) json_encode($raw), true);
        $body = is_array($body) ? $body : [];
        $message = strtolower(is_string($body['message'] ?? null) ? $body['message'] : '');
        if (preg_match('/has already been (?:paid|authorized)\b/', $message)) {
            return self::refusal('already_paid', $orderRef);
        }
        if (strpos($message, 'is pending processing') !== false) {
            return self::refusal('pending_processing', $orderRef);
        }
        $code = is_string($body['status'] ?? null) && $body['status'] !== '' ? $body['status'] : (string) $status;

        return ['error' => 'create_failed', 'code' => $code, 'statusCode' => (string) $status];
    }

    /**
     * Get the lines fingerprint of a priced cart
     *
     * @param Quote $cart
     * @return string
     */
    private static function cartFingerprint(Quote $cart): string
    {
        $lines = [];
        foreach ($cart->getAllVisibleItems() as $item) {
            $child = $item->getOptionByCode('simple_product');
            $lines[] = [
                (string) ($child ? $child->getValue() : $item->getProductId()),
                (int) round((float) $item->getQty()),
            ];
        }
        $address = $cart->getShippingAddress();

        return self::fingerprint(
            $lines,
            $cart->isVirtual() ? '' : (string) $address->getShippingMethod(),
            $cart->isVirtual() ? '' : (string) $address->getShippingDescription()
        );
    }

    /**
     * Hash the sorted lines and the shipping method and label (contract "Earlier attempt success")
     *
     * @param array<int, array{0: string, 1: int}> $lines
     * @param string $method
     * @param string $label
     * @return string
     */
    private static function fingerprint(array $lines, string $method, string $label): string
    {
        sort($lines);

        return hash('sha256', (string) json_encode([$lines, $method, $label]));
    }

    /**
     * Check an order is paid: processing or complete, and nothing due
     *
     * A PENDING callback also sets processing, so the state alone is not enough.
     *
     * @param Order|null $order
     * @return bool
     */
    private static function isPaid(?Order $order): bool
    {
        return $order !== null
            && in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)
            && (float) $order->getBaseTotalDue() <= 0.0;
    }

    /**
     * Check an order is paid by a payment (contract "Replay and orderPaid")
     *
     * The order's succeeded-payment record is its MONEI payment ID while its stored status is SUCCEEDED, or PAID_OUT
     * after it. A paid order with no record was paid by hand, and counts for every payment.
     *
     * @param Order $order
     * @param string $paymentId
     * @return bool
     */
    private static function isPaidBy(Order $order, string $paymentId): bool
    {
        if (!self::isPaid($order)) {
            return false;
        }
        $payment = $order->getPayment();
        $status = $payment ? $payment->getAdditionalInformation(PaymentInfoInterface::PAYMENT_STATUS) : null;
        $record = in_array($status, ['SUCCEEDED', 'PAID_OUT'], true)
            ? (string) $order->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID)
            : '';

        return $record === '' || $record === $paymentId;
    }

    /**
     * Check a verified payment is the one of the attempt: its metadata, its mode and the attempt's payment ID
     *
     * @param array $row
     * @param PaymentDTO $payment
     * @return bool
     */
    private static function isAttemptPayment(array $row, PaymentDTO $payment): bool
    {
        $metadata = $payment->getMetadata() ?? [];
        $attempt = $metadata['attempt'] ?? null;
        // MONEI can return a metadata number as a string.
        if (is_string($attempt) && preg_match('/^[0-9]+\z/', $attempt)) {
            $attempt = (int) $attempt;
        }
        $paymentId = $row['result']['paymentId'] ?? null;

        return ($metadata['agentCheckoutId'] ?? null) === $row['checkout_id']
            && $attempt === $row['attempt']
            && ($payment->getRawData()['livemode'] ?? null) === ($row['mode'] === 'live')
            && ($paymentId === null || (string) $paymentId === $payment->getId());
    }

    /**
     * Get the name of an AgentCheckout's lock
     *
     * @param string $checkoutId
     * @return string
     */
    private static function checkoutLock(string $checkoutId): string
    {
        return 'monei_agent_checkout_' . hash('sha256', $checkoutId);
    }

    /**
     * Check a row got a duplicate refusal and is not closed
     *
     * @param array $row
     * @return bool
     */
    private static function isBlocked(array $row): bool
    {
        return !empty($row['result']['blocked']) && empty($row['result']['closed']);
    }

    /**
     * Build a refusal that carries the order reference
     *
     * @param string $code
     * @param string $orderRef
     * @return array
     */
    private static function refusal(string $code, string $orderRef): array
    {
        return ['error' => $code, 'orderRef' => $orderRef];
    }

    /**
     * Build a local `create_failed` refusal
     *
     * @param string $code
     * @return array
     */
    private static function createFailed(string $code): array
    {
        return ['error' => 'create_failed', 'code' => $code, 'statusCode' => $code];
    }

    /**
     * Build the `out_of_stock` refusal
     *
     * @return array
     */
    private static function outOfStock(): array
    {
        return ['error' => 'out_of_stock', 'message' => (string) __('A requested item or quantity is unavailable.')];
    }
}
