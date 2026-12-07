<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Storefront\Controller;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Price\PriceUnavailableException;
use Hardcastle\LedgerDirect\Exception\NoPaymentIntentException;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Presentation\PageLogo;
use Hardcastle\LedgerDirect\Presentation\PaymentPageView;
use Hardcastle\LedgerDirect\Presentation\PaymentQrCode;
use Hardcastle\LedgerDirect\SalesChannel\PaymentRoute;
use Hardcastle\LedgerDirect\Service\OrderAccessGuard;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentAttempt;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;


#[Route(defaults: ['_routeScope' => ['storefront']])]
class XrplPaymentController extends StorefrontController
{
    /**
     * The flash type the payment page reads into its "quote expired" block
     * (payment.html.twig). A type of its own, not `warning`: the page shows
     * no other flash messages.
     */
    public const FLASH_PRICE_UNAVAILABLE = 'ledgerDirectPriceUnavailable';

    private OrderTransactionService $orderTransactionService;

    private PaymentRoute $paymentRoute;

    private SettlementPolicy $settlementPolicy;

    private OrderAccessGuard $orderAccessGuard;

    private PaymentStateService $paymentState;

    private PaymentRedirect $paymentRedirect;

    private PaymentPageView $paymentPageView;

    private PageLogo $pageLogo;

    private RefundFacade $refunds;

    public function __construct(
        OrderTransactionService $orderTransactionService,
        PaymentRoute $paymentRoute,
        SettlementPolicy $settlementPolicy,
        OrderAccessGuard $orderAccessGuard,
        PaymentStateService $paymentState,
        PaymentRedirect $paymentRedirect,
        PaymentPageView $paymentPageView,
        PageLogo $pageLogo,
        RefundFacade $refunds
    ) {
        $this->orderTransactionService = $orderTransactionService;
        $this->paymentRoute = $paymentRoute;
        $this->settlementPolicy = $settlementPolicy;
        $this->orderAccessGuard = $orderAccessGuard;
        $this->paymentState = $paymentState;
        $this->paymentRedirect = $paymentRedirect;
        $this->paymentPageView = $paymentPageView;
        $this->pageLogo = $pageLogo;
        $this->refunds = $refunds;
    }

    /**
     * No _loginRequired: the order's deepLinkCode (or the session customer
     * the order belongs to) authorises the request, see OrderAccessGuard.
     * With _loginRequired a guest — who has just placed the order — was sent
     * to a login page instead of the payment instructions.
     *
     * The page is about the order's current transaction (PaymentAttempt), the
     * one Shopware handed to pay(), not about its oldest: after the customer
     * changed the payment method, the first attempt is cancelled and the page
     * of the new one must be reachable.
     *
     * While a refund of the order's money is open or executed
     * (RefundFacade::holding()), the page shows a notice instead of the
     * payment request: the amount still to send would be the rest of a sum
     * that counts money which goes back. Decided on the refund, not on the
     * transaction's state, which does not always follow a refund. The ledger
     * is synced all the same, so a payment that arrives is stored and shown
     * to the merchant.
     */
    #[Route(path: '/ledger-direct/payment/{orderId}', name: 'frontend.checkout.ledger-direct.payment', methods: ['GET', 'POST'], options: ['seo' => 'false'])]
    public function payment(SalesChannelContext $context, string $orderId, Request $request): Response
    {
        $order = $this->orderAccessGuard->authorisedOrder($orderId, $request, $context);

        if (!$order) {
            // Same answer for "no such order" and "not yours": neither is told apart.
            return $this->redirectToRoute('frontend.account.order.page');
        }

        $attempt = PaymentAttempt::of($order, $request, $this->orderTransactionService);
        if ($attempt === null) {
            return $this->redirectToRoute('frontend.account.order.page');
        }

        if ($attempt->quoted !== null && !$attempt->currentIsQuoted()) {
            // The customer changed to a payment method that is not ours: nothing waits for a
            // ledger payment any more. To the order page, and not over the request's
            // returnUrl, whose token belongs to the attempt that was cancelled. Nothing is
            // synced and no state touched: the current transaction is another handler's.
            return new RedirectResponse($this->paymentRedirect->target($order, null));
        }

        if ($attempt->superseded && $attempt->currentIsQuoted()) {
            // A tab of an attempt that has been replaced: it must not show that attempt's
            // address, tag and amount again. The order's payment page, without this
            // request's token and transaction, shows the current attempt.
            return new RedirectResponse($this->paymentRedirect->paymentPage($order));
        }

        $orderTransaction = $attempt->current;
        $returnUrl = (string) $request->get('returnUrl');

        /*
         * Synced on render so the first page after the checkout shows the
         * current state; throttled so a reload costs no node request. A hit
         * moves the transaction's state right here, as the status endpoint
         * does.
         *
         * Something arriving on the tag is not the same as the order being
         * paid. A payment in the right asset but from the wrong issuer, or
         * one that falls short, is recorded on the intent but does not
         * settle it — sending the customer back to the shop at that point
         * leaves them with a partially paid order and no explanation, so
         * they stay here and the page tells them what is missing. Only a
         * transaction that is no longer open — settled, or closed by the
         * merchant — leaves the page.
         *
         * Only for a transaction with a payment record: one without is
         * another handler's, or was never quoted, and has nothing on the
         * ledger to look for.
         */
        if ($attempt->currentIsQuoted()) {
            $orderTransaction = $this->paymentState->syncAndApply($orderTransaction, $context->getContext(), throttled: true);
        }

        if (!$this->paymentState->isOpen($orderTransaction)) {
            return new RedirectResponse($this->paymentRedirect->target($order, $returnUrl));
        }

        if (PaymentMethodInstaller::chainAndAssetFor($orderTransaction->getPaymentMethodId()) === null) {
            return $this->redirectToRoute('frontend.checkout.cart.page');
        }

        return $this->renderPaymentPage($order, $orderTransaction, $returnUrl, $context);
    }

    /**
     * The payment page's poll. Refusals answer as JSON, the same bodies as
     * Magento's and PrestaShop's status endpoints: thrown through the
     * storefront, Shopware's error handling would render its HTML error page
     * in prod, whatever the request accepts. The Store API route itself keeps
     * Shopware's own error format.
     */
    #[Route(path: '/ledger-direct/payment/check/{orderId}', name: 'frontend.checkout.ledger-direct.check-payment', methods: ['GET', 'POST'], defaults: ['XmlHttpRequest' => true])]
    public function checkPayment(SalesChannelContext $context, string $orderId, Request $request): Response
    {
        try {
            return $this->paymentRoute->check($orderId, $request, $context);
        } catch (NoPaymentIntentException) {
            return new JsonResponse(['error' => 'no_payment_intent'], Response::HTTP_NOT_FOUND);
        } catch (CartException $exception) {
            if ($exception->getStatusCode() !== Response::HTTP_FORBIDDEN) {
                throw $exception;
            }

            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * A new quote for an expired one — the button under the "quote expired"
     * notice. Only while nothing has arrived: a payment on the tag, short or
     * in the wrong asset, is matched against the quote it was made for, and
     * a refresh would re-quote an order that is already partly paid. The
     * destination account and tag stay the same either way
     * (see OrderTransactionService::prepareOrderTransaction()).
     *
     * No price for the new quote (the oracles disagree, or none answers):
     * nothing is stored, the page comes back expired with its button, and
     * a notice under it says to try again in a moment.
     */
    #[Route(path: '/ledger-direct/payment/refresh/{orderId}', name: 'frontend.checkout.ledger-direct.refresh-quote', methods: ['POST'], options: ['seo' => 'false'])]
    public function refreshQuote(SalesChannelContext $context, string $orderId, Request $request): Response
    {
        $order = $this->orderAccessGuard->authorisedOrder($orderId, $request, $context);

        if (!$order) {
            return $this->redirectToRoute('frontend.account.order.page');
        }

        // With the transaction the form was rendered for: the page tells from it whether
        // that attempt is still the current one, and its poll goes on naming it.
        $backToPaymentPage = $this->redirectToRoute('frontend.checkout.ledger-direct.payment', array_filter([
            'orderId' => $order->getId(),
            'deepLinkCode' => (string) $order->getDeepLinkCode(),
            'returnUrl' => (string) $request->get('returnUrl'),
            PaymentAttempt::TRANSACTION_ID_PARAMETER => (string) $request->get(PaymentAttempt::TRANSACTION_ID_PARAMETER),
        ]));

        $attempt = PaymentAttempt::of($order, $request, $this->orderTransactionService);

        // Only the current attempt is quoted again, and only when it is ours. A replaced
        // attempt keeps the quote it was cancelled with; the page sends its tab on.
        if ($attempt === null || !$attempt->isCurrent()) {
            return $backToPaymentPage;
        }

        $orderTransaction = $attempt->current;
        /** @var PaymentIntent $intent the current transaction carries a record, see isCurrent() */
        $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction);

        if (!$this->paymentState->isOpen($orderTransaction)) {
            return $backToPaymentPage;
        }

        if (PaymentStatus::fromIntent($intent, $this->settlementPolicy)->state() !== PaymentStatus::EXPIRED) {
            return $backToPaymentPage;
        }

        // A tab from before the refund can still send the button: no new quote while a refund holds the order.
        if ($this->refunds->holdOn($orderTransaction->getId(), $intent) !== null) {
            return $backToPaymentPage;
        }

        try {
            $this->orderTransactionService->prepareOrderTransaction($order, $orderTransaction, $context->getContext());
        } catch (PriceUnavailableException) {
            $this->addFlash(self::FLASH_PRICE_UNAVAILABLE, $this->trans('LedgerDirect.paymentPage.priceUnavailable'));
        }

        return $backToPaymentPage;
    }

    /**
     * The one payment page, for every chain and asset. Its values come from
     * PaymentPageView — the same set the Store API's `quote` hands out, so
     * the two cannot drift apart; this controller adds only what is the
     * storefront's: the logo markup, the QR image of the payment request and
     * its own URLs.
     */
    private function renderPaymentPage(
        OrderEntity $order,
        OrderTransactionEntity $orderTransaction,
        string $returnUrl,
        SalesChannelContext $context,
    ): Response
    {
        $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction);

        if ($intent === null || ChainCatalog::forType($intent->type) === null) {
            $this->addFlash('danger', $this->trans('LedgerDirect.checkout.notPayable'));
            return $this->redirectToRoute('frontend.checkout.cart.page');
        }

        $hold = $this->refunds->holdOn($orderTransaction->getId(), $intent);

        if ($hold !== null) {
            return $this->renderStorefront(
                '@Storefront/storefront/ledger-direct/refund-notice.html.twig',
                $this->refundNoticeParameters($order, $orderTransaction, $intent, $hold, $context)
            );
        }

        return $this->renderStorefront(
            '@Storefront/storefront/ledger-direct/payment.html.twig',
            $this->paymentPageParameters($order, $orderTransaction, $intent, $returnUrl, $context)
        );
    }

    /**
     * What the notice names: the shop, the order and which of the two
     * sentences applies. No address, no tag, no amount and no payment
     * request: nothing on that view can be paid.
     *
     * @return array<string, mixed>
     */
    private function refundNoticeParameters(
        OrderEntity $order,
        OrderTransactionEntity $orderTransaction,
        PaymentIntent $intent,
        string $hold,
        SalesChannelContext $context,
    ): array {
        $values = $this->paymentPageView->values($order, $orderTransaction, $intent, $context);

        return [
            'hold' => $hold,
            'chain' => $values['chain'],
            'network' => $values['network'],
            'shopName' => $values['shopName'],
            'accentColor' => $values['accentColor'],
            'orderNumber' => $values['orderNumber'],
            'logo' => $this->pageLogo->forShop((string) $values['shopName'], $context->getContext()),
            'deepLinkCode' => (string) $order->getDeepLinkCode(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPageParameters(
        OrderEntity $order,
        OrderTransactionEntity $orderTransaction,
        PaymentIntent $intent,
        string $returnUrl,
        SalesChannelContext $context,
    ): array {
        $values = $this->paymentPageView->values($order, $orderTransaction, $intent, $context);
        $deepLinkCode = (string) $order->getDeepLinkCode();

        // The poll names the transaction this page was rendered for, whether or not the
        // request did: once the customer changes the payment method, the poll of this
        // page is told to leave instead of reporting on the new attempt under the old
        // one's address, tag and amount (PaymentAttempt).
        $routeParameters = array_filter([
            'orderId' => $order->getId(),
            'deepLinkCode' => $deepLinkCode,
            'returnUrl' => $returnUrl,
            PaymentAttempt::TRANSACTION_ID_PARAMETER => $orderTransaction->getId(),
        ]);

        return $values + [
            'logo' => $this->pageLogo->forShop((string) $values['shopName'], $context->getContext()),
            // Drawn from the page's own payment request, the one in data-ld-payment-uri, never from another.
            'qrDataUri' => is_string($values['paymentUri']) && $values['paymentUri'] !== '' ? PaymentQrCode::dataUri($values['paymentUri']) : null,
            'returnUrl' => $returnUrl,
            'deepLinkCode' => $deepLinkCode,
            'orderTransactionId' => $orderTransaction->getId(),
            'pageUrl' => $this->generateUrl('frontend.checkout.ledger-direct.payment', ['orderId' => $order->getId()]),
            'pollUrl' => $this->generateUrl('frontend.checkout.ledger-direct.check-payment', $routeParameters),
            'refreshUrl' => $this->generateUrl('frontend.checkout.ledger-direct.refresh-quote', ['orderId' => $order->getId()]),
        ];
    }
}
