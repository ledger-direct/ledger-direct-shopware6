<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\SalesChannel;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Price\PriceUnavailableException;
use Hardcastle\LedgerDirect\Exception\NoPaymentIntentException;
use Hardcastle\LedgerDirect\Exception\PriceTemporarilyUnavailableException;
use Hardcastle\LedgerDirect\Exception\RefundInProgressException;
use Hardcastle\LedgerDirect\Exception\TransactionLifetimeException;
use Hardcastle\LedgerDirect\Presentation\AmountFormatter;
use Hardcastle\LedgerDirect\Presentation\PaymentPageView;
use Hardcastle\LedgerDirect\Service\OrderAccessGuard;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentAttempt;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['store-api']])]
class PaymentRoute
{
    private OrderTransactionService $orderTransactionService;

    private OrderAccessGuard $orderAccessGuard;

    private SettlementPolicy $settlementPolicy;

    private PaymentStateService $paymentState;

    private PaymentRedirect $paymentRedirect;

    private PaymentPageView $paymentPageView;

    private RefundFacade $refunds;

    public function __construct(
        OrderTransactionService $orderTransactionService,
        OrderAccessGuard $orderAccessGuard,
        SettlementPolicy $settlementPolicy,
        PaymentStateService $paymentState,
        PaymentRedirect $paymentRedirect,
        PaymentPageView $paymentPageView,
        RefundFacade $refunds
    ) {
        $this->orderTransactionService = $orderTransactionService;
        $this->orderAccessGuard = $orderAccessGuard;
        $this->settlementPolicy = $settlementPolicy;
        $this->paymentState = $paymentState;
        $this->paymentRedirect = $paymentRedirect;
        $this->paymentPageView = $paymentPageView;
        $this->refunds = $refunds;
    }

    /**
     * The payment-status endpoint: "is this order paid?" while its customer
     * watches the payment page.
     *
     * The answer is the core's PaymentStatus payload (INVARIANTS.md,
     * "Payment status") — the same seven fields every LedgerDirect plugin
     * returns — plus the one field only this platform can build: `redirect`.
     * It is present as soon as the transaction is no longer open, whatever
     * closed it: settled on the ledger, or cancelled or paid by hand in the
     * administration, for which the contract has no state. Shopware adds
     * `apiAlias` of its own.
     *
     * While the transaction is open the ledger is synced (throttled, see
     * SyncThrottle) and a hit moves the transaction's state right here —
     * the customer need not come back over the returnUrl for the merchant
     * to see "paid" or "partially paid".
     *
     * The answer is about the order's current transaction (PaymentAttempt),
     * and it is `redirect` at once, without a sync and without a state
     * change, in two cases. The customer changed to a payment method that is
     * not ours: the order no longer waits for a ledger payment, and the
     * target is the order page. Or the request names, as
     * `orderTransactionId`, an attempt that is no longer the current one:
     * the page that polls shows a cancelled attempt's address, tag and
     * amount, and the target is the order's payment page without a payment
     * token, which shows the current attempt. Both answer 200 with the
     * contract's fields: a page treats every other status as "nothing new"
     * and would stay as it is.
     *
     * While a refund of the order's money holds the transaction
     * (RefundFacade::holding()), the answer is `redirect` as well, after the
     * sync: what arrives is still stored and shown to the merchant. Where
     * to: PaymentRedirect::onHold(). And whatever the answer is about (the
     * current transaction, open or closed, or the record a replaced attempt
     * is answered from), its fields are those of the quote alone, `waiting`
     * or `expired`, without what arrived, for as long as a refund holds that
     * transaction: see statusOf().
     *
     * Guarded by the order's deepLinkCode or the session customer, not by
     * _loginRequired — see OrderAccessGuard. 403 for anything else, without
     * telling whether the order exists; 404 for an order that was never
     * quoted for XRPL.
     */
    #[Route(
        path: '/store-api/ledger-direct/payment/check/{orderId}',
        name: 'store-api.ledger-direct.payment.check',
        methods: ['GET', 'POST']
    )]
    public function check(string $orderId, Request $request, SalesChannelContext $context): PaymentRouteResponse
    {
        $order = $this->orderAccessGuard->authorisedOrder($orderId, $request, $context);

        if ($order === null) {
            throw CartException::insufficientPermission();
        }

        $attempt = PaymentAttempt::of($order, $request, $this->orderTransactionService);

        if ($attempt === null || $attempt->quoted === null) {
            throw new NoPaymentIntentException($orderId);
        }

        if (!$attempt->isCurrent()) {
            return new PaymentRouteResponse(new ArrayStruct($this->movedOnPayload($order, $attempt)));
        }

        $orderTransaction = $this->paymentState->syncAndApply($attempt->current, $context->getContext(), throttled: true);

        /** @var \Hardcastle\LedgerDirect\Core\Payment\PaymentIntent $intent the record just checked, or as the sync left it */
        $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction);

        [$payload, $held] = $this->statusOf($orderTransaction, $intent);

        if (!$this->paymentState->isOpen($orderTransaction)) {
            $payload['redirect'] = $this->paymentRedirect->target($order, $request->get('returnUrl'));
        } elseif ($held) {
            $payload['redirect'] = $this->paymentRedirect->onHold($order);
        }

        return new PaymentRouteResponse(new ArrayStruct($payload));
    }

    /**
     * The status fields of an order transaction's payment record, and
     * whether a refund of the order's money holds the transaction.
     *
     * The contract's seven fields and, once a payment is on record, its
     * hash: the success view shows it with the explorer link, and a front
     * end's order page can, too.
     *
     * While a refund holds the transaction the fields are those of the quote
     * alone, and there is no hash. The core does not subtract refunds, so
     * the sum on the record still counts money that went back, and `settled`
     * would say "paid" of an order that is being paid back: a page shows
     * that word and the sum before it follows `redirect`. This holds for
     * every answer made from the record, also the one for a transaction
     * that is closed and the one for a replaced attempt.
     *
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function statusOf(OrderTransactionEntity $orderTransaction, PaymentIntent $intent): array
    {
        if ($this->refunds->holdOn($orderTransaction->getId(), $intent) !== null) {
            return [PaymentStatus::fromIntent(self::quoteAlone($intent), $this->settlementPolicy)->toArray(), true];
        }

        $payload = PaymentStatus::fromIntent($intent, $this->settlementPolicy)->toArray();

        if ($intent->hash !== null) {
            $payload['hash'] = $intent->hash;
        }

        return [$payload, false];
    }

    /**
     * The quote endpoint: what a payment page shows — for a headless front
     * end that renders its own.
     *
     * Guarded like `check`: the order's deepLinkCode or the session customer
     * (OrderAccessGuard), no login. A guest who has just placed the order
     * has the code; so has anyone opening the confirmation mail hours later.
     * Nothing becomes visible that the storefront's payment page does not
     * show for the same code. 403 for anything else, without telling whether
     * the order exists; 404 for an order never quoted with LedgerDirect; 410
     * for an order that no longer waits for a payment — `check` carries the
     * redirect for it. That includes an order whose customer changed to
     * another payment method, and a request that names, as
     * `orderTransactionId`, an attempt which is no longer the order's current
     * one. 409 LEDGER_DIRECT__REFUND_IN_PROGRESS while a refund of the order's
     * money is open or paid out: the front end shows a notice and no payment
     * instructions (RefundInProgressException). An expired quote is handed out as the page shows it,
     * with `page.state` `expired`: the amount is stale and the page says so;
     * `refresh` is the way to a current one.
     *
     * The payload has two layers. The flat fields are the Store API contract
     * from the first release and stay as they are. `page` is the complete
     * value set of the payment page — the same PaymentPageView the Twig page
     * renders, for every chain and asset — with its own `schema_version`.
     * `orderTransactionId`, among the flat fields, names the transaction the
     * quote is of, for the front end to send back (see quotePayload()).
     */
    #[Route(
        path: '/store-api/ledger-direct/payment/quote/{orderId}',
        name: 'store-api.ledger-direct.payment.quote',
        methods: ['GET', 'POST']
    )]
    public function quote(string $orderId, Request $request, SalesChannelContext $context): PaymentRouteResponse
    {
        [$order, $orderTransaction, $intent] = $this->openOrder($orderId, $request, $context);

        return new PaymentRouteResponse(new ArrayStruct($this->quotePayload($order, $orderTransaction, $intent, $context)));
    }

    /**
     * A current quote: the same answer as `quote`, after re-quoting an order
     * whose quote has expired — the button under the "quote expired" notice,
     * for a front end. Only while nothing has arrived: a payment on the tag,
     * short or in the wrong asset, is matched against the quote it was made
     * for, and a refresh would re-quote an order that is already partly
     * paid; such an order gets its current quote back unchanged. The
     * destination account and tag stay the same, unless the merchant changed
     * the receiving account in between (OrderTransactionService::prepareOrderTransaction()).
     *
     * No price for the new quote (the oracles disagree, or none answers):
     * 409 LEDGER_DIRECT__PRICE_UNAVAILABLE, and nothing changes — the order
     * keeps its expired quote and the front end can offer to try again.
     */
    #[Route(
        path: '/store-api/ledger-direct/payment/refresh/{orderId}',
        name: 'store-api.ledger-direct.payment.refresh',
        methods: ['POST']
    )]
    public function refresh(string $orderId, Request $request, SalesChannelContext $context): PaymentRouteResponse
    {
        [$order, $orderTransaction, $intent] = $this->openOrder($orderId, $request, $context);

        if (PaymentStatus::fromIntent($intent, $this->settlementPolicy)->state() === PaymentStatus::EXPIRED) {
            try {
                $this->orderTransactionService->prepareOrderTransaction($order, $orderTransaction, $context->getContext());
            } catch (PriceUnavailableException $exception) {
                // Nothing stored: the expired quote stays, and so does the way to try again.
                throw new PriceTemporarilyUnavailableException($exception);
            }

            $orderTransaction = $this->orderTransactionService->getOrderTransactionById($orderTransaction->getId(), $context->getContext()) ?? $orderTransaction;
            $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction) ?? $intent;
        }

        return new PaymentRouteResponse(new ArrayStruct($this->quotePayload($order, $orderTransaction, $intent, $context)));
    }

    /**
     * The order behind `quote` and `refresh`, synced and still waiting for a
     * payment. Synced before answering, throttled, as the storefront page is
     * on render: a payment that reached the ledger since the last poll
     * settles the order right here, and a customer coming back to the page
     * is not handed instructions to pay a second time.
     *
     * @return array{0: OrderEntity, 1: OrderTransactionEntity, 2: PaymentIntent}
     */
    private function openOrder(string $orderId, Request $request, SalesChannelContext $context): array
    {
        $order = $this->orderAccessGuard->authorisedOrder($orderId, $request, $context);

        if ($order === null) {
            throw CartException::insufficientPermission();
        }

        $attempt = PaymentAttempt::of($order, $request, $this->orderTransactionService);

        if ($attempt === null || $attempt->quoted === null) {
            throw new NoPaymentIntentException($orderId);
        }

        /*
         * The order was quoted, but what is asked for is not its current
         * attempt: the customer changed to a payment method that is not ours,
         * or the request names an attempt that has been replaced. Gone, not
         * "never quoted", and nothing of the replaced attempt is handed out
         * as if it could still be paid.
         */
        if (!$attempt->isCurrent()) {
            throw new TransactionLifetimeException('This order no longer waits for this payment');
        }

        $orderTransaction = $this->paymentState->syncAndApply($attempt->current, $context->getContext(), throttled: true);

        /** @var PaymentIntent $intent the record as the sync left it */
        $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction);

        if (ChainCatalog::forType($intent->type) === null) {
            throw new NoPaymentIntentException($orderId);
        }

        /*
         * No payment instructions for an order that no longer waits for a
         * payment — settled, or cancelled or paid by hand in the
         * administration: nothing sent now would be applied to it. The
         * storefront page redirects in that case; a front end polls `check`,
         * whose `redirect` says where to go.
         */
        if (!$this->paymentState->isOpen($orderTransaction)) {
            throw new TransactionLifetimeException('This order no longer waits for a payment');
        }

        /*
         * No payment instructions while a refund holds the order either: the
         * amount still to send would be the rest of a sum that counts money
         * which goes back. Not "gone": the order can be paid again once the
         * refund is withdrawn.
         */
        $hold = $this->refunds->holdOn($orderTransaction->getId(), $intent);

        if ($hold !== null) {
            throw new RefundInProgressException($hold);
        }

        return [$order, $orderTransaction, $intent];
    }

    /**
     * The record as it was quoted, without what arrived on it.
     */
    private static function quoteAlone(PaymentIntent $intent): PaymentIntent
    {
        return PaymentIntent::fromArray(['hash' => null, 'ctid' => null, 'amount_paid' => null] + $intent->toArray());
    }

    /**
     * The status answer for a request that is not about a current attempt of
     * ours: the contract's fields and `redirect`. Nothing is synced and no
     * state touched; the request only has to leave.
     *
     * The fields come from the newest payment record the order has. For a
     * request that named a replaced attempt that is the current
     * transaction's record: a page shows "paid" for `settled` before it
     * follows `redirect`, and it must say that only when the order is.
     *
     * Where to: when an attempt of ours is current, the order's payment
     * page, which shows it; without a payment token, because the one the
     * request carries is the replaced transaction's. Otherwise the order
     * page: nothing is left to pay here, and a front end sent to its payment
     * page would ask for a quote, get 410, poll, and be sent there again.
     *
     * @return array<string, mixed>
     */
    private function movedOnPayload(OrderEntity $order, PaymentAttempt $attempt): array
    {
        /** @var OrderTransactionEntity $quoted the caller has checked that the order was quoted */
        $quoted = $attempt->quoted;
        /** @var PaymentIntent $intent */
        $intent = $this->orderTransactionService->readPaymentIntent($quoted);

        // "Paid" only when the order is: not while a refund holds the transaction the record is on.
        [$payload] = $this->statusOf($quoted, $intent);

        $payload['redirect'] = $attempt->currentIsQuoted()
            ? $this->paymentRedirect->paymentPage($order)
            : $this->paymentRedirect->target($order, null);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function quotePayload(OrderEntity $order, OrderTransactionEntity $orderTransaction, PaymentIntent $intent, SalesChannelContext $context): array
    {
        return [
            'orderId' => $order->getId(),
            'orderNumber' => $order->getOrderNumber(),
            /*
             * The transaction this quote is of, under the name the routes
             * take it back by. A front end keeps it with the page it builds
             * and sends it on `check`, `quote` and `refresh`: once the
             * customer has changed the payment method, `check` answers that
             * page `redirect` instead of reporting on the new attempt under
             * this one's address, tag and amount. The storefront's page gets
             * the same id from its controller. Here and not under `page`:
             * that is what a payment page shows, this is a parameter.
             */
            PaymentAttempt::TRANSACTION_ID_PARAMETER => $orderTransaction->getId(),
            'currencyCode' => $intent->quoteCurrency,
            'currencySymbol' => $order->getCurrency()?->getSymbol(),
            'price' => $orderTransaction->getAmount()->getTotalPrice(),
            'network' => $intent->network,
            'destinationAccount' => $intent->destinationAccount,
            'destinationTag' => $intent->destinationTag,
            'xrpAmount' => $intent->amountRequested,
            'exchangeRate' => $intent->exchangeRate,
            /*
             * The raw values above stay as they are — they are an existing
             * store-api contract. These are the same numbers as the payment
             * page renders them, so a headless client shows the customer the
             * amount the shop actually expects.
             */
            'amountRequestedDisplay' => AmountFormatter::amountRequested($intent),
            'exchangeRateDisplay' => AmountFormatter::rate($intent->exchangeRate),
            'showNoTransactionFoundError' => true,
            'page' => ['schema_version' => PaymentPageView::SCHEMA_VERSION]
                + $this->paymentPageView->values($order, $orderTransaction, $intent, $context),
        ];
    }
}
