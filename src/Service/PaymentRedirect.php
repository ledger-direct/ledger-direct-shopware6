<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Shopware\Core\Checkout\Order\OrderEntity;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Where the payment page sends the customer once the transaction is no
 * longer open — the one field of the status payload only the platform can
 * build (INVARIANTS.md, "Payment status": `redirect` is the adapter's).
 *
 * Preferably Shopware's own returnUrl: it runs the payment handler's
 * finalize() and lands on the finish page. Its payment token lives 30
 * minutes, though, and a customer who pays after 40 would run into
 * "token expired". Then the order page, which the deepLinkCode opens for
 * a guest too — the storefront's, or the external front end's where a
 * sales channel has one configured (HeadlessTargets).
 *
 * The returnUrl is never passed through as given. Only its token is
 * taken and the URL rebuilt from the router — the customer's own request
 * carries it, and a payment page must not become an open redirect.
 */
final class PaymentRedirect
{
    private const TOKEN_PARAMETER = '_sw_payment_token';

    public function __construct(
        private readonly RouterInterface $router,
        private readonly HeadlessTargets $headlessTargets,
    ) {
    }

    /**
     * @param string|null $returnUrl the returnUrl Shopware handed pay(), as
     *     the page carried it along, or null when it is not known
     * @param int|null $now unix timestamp; defaults to the current time
     */
    public function target(OrderEntity $order, ?string $returnUrl, ?int $now = null): string
    {
        $token = self::usablePaymentToken($returnUrl, $now ?? time());

        if ($token !== null) {
            return $this->router->generate(
                'payment.finalize.transaction',
                [self::TOKEN_PARAMETER => $token],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
        }

        // A sales channel with an external front end has its own order page;
        // the storefront's would be a page that front end does not serve.
        // From the configuration, never from the token: its finishUrl is set
        // by whoever made the request.
        return $this->headlessTargets->orderPageUrl($order) ?? $this->router->generate(
            'frontend.account.order.single.page',
            ['deepLinkCode' => (string) $order->getDeepLinkCode()],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    /**
     * The order's payment page with nothing of a request on it: no payment
     * token, no transaction. Where a tab is sent that was rendered for an
     * attempt which is no longer the order's current one. Its own returnUrl
     * will not do: the token in it belongs to the cancelled transaction. The
     * page then shows the current attempt, or leaves itself.
     *
     * The external front end's page where a sales channel has one, with an
     * empty returnUrl; built from the configuration and the router like
     * every target here.
     */
    public function paymentPage(OrderEntity $order): string
    {
        return $this->headlessTargets->paymentPageUrl($order, '') ?? $this->router->generate(
            'frontend.checkout.ledger-direct.payment',
            ['orderId' => $order->getId(), 'deepLinkCode' => (string) $order->getDeepLinkCode()],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    /**
     * Where a payment page goes that still asks for a payment while a refund
     * holds the order (RefundFacade::holding()).
     *
     * The storefront's payment page: it shows the notice instead of the
     * payment request then, and that view does not poll. An external front
     * end is sent to its order page instead. Sent to its payment page it
     * would ask for a quote, be refused, poll, and be sent there again.
     */
    public function onHold(OrderEntity $order): string
    {
        return $this->headlessTargets->paymentPageUrl($order, '') === null
            ? $this->paymentPage($order)
            : $this->target($order, null);
    }

    /**
     * The payment token from the returnUrl, if it is still valid. Only the
     * `exp` claim is read, without verifying the signature: whether the
     * token is genuine is Shopware's check at the finalize route. This only
     * decides whether sending the customer there can still work.
     */
    private static function usablePaymentToken(?string $returnUrl, int $now): ?string
    {
        if ($returnUrl === null || $returnUrl === '') {
            return null;
        }

        parse_str((string) parse_url($returnUrl, PHP_URL_QUERY), $query);
        $token = $query[self::TOKEN_PARAMETER] ?? null;

        if (!is_string($token) || $token === '') {
            return null;
        }

        $expiry = self::expiryOf($token);

        return $expiry !== null && $expiry > $now ? $token : null;
    }

    private static function expiryOf(string $jwt): ?int
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($segments[1], '-_', '+/'), true), true);

        return is_array($claims) && is_int($claims['exp'] ?? null) ? $claims['exp'] : null;
    }
}
