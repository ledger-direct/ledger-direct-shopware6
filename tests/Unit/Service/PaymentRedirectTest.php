<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Service\HeadlessTargets;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Tests\Mock\LedgerDirect\Service\ConfigurationServiceMock;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderEntity;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Where the customer goes once the transaction is closed: Shopware's
 * returnUrl while its token lives, the order page afterwards — and never
 * the returnUrl as handed in.
 */
class PaymentRedirectTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const NOW = 1_700_000_000;

    /** @var RouterInterface&Mockery\MockInterface */
    private RouterInterface $router;

    protected function setUp(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $this->router = $router;
    }

    public function testAReturnUrlWithALiveTokenLeadsToTheFinalizeRoute(): void
    {
        $token = self::jwt(['exp' => self::NOW + 1000]);

        $this->router->shouldReceive('generate')
            ->once()
            ->with('payment.finalize.transaction', ['_sw_payment_token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)
            ->andReturn('https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token);

        $target = $this->redirect()->target($this->order(), 'https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token, self::NOW);

        $this->assertStringStartsWith('https://shop.example/payment/finalize-transaction', $target);
    }

    /**
     * The token lives 30 minutes. A customer who pays after that must not be
     * sent into Shopware's "token expired" page while their order is paid.
     */
    public function testAnExpiredTokenLeadsToTheOrderPage(): void
    {
        $token = self::jwt(['exp' => self::NOW - 1]);
        $this->expectOrderPage();

        $target = $this->redirect()->target($this->order(), 'https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token, self::NOW);

        $this->assertSame('https://shop.example/account/order/the-code', $target);
    }

    public function testNoReturnUrlLeadsToTheOrderPage(): void
    {
        $this->expectOrderPage();

        $this->assertSame('https://shop.example/account/order/the-code', $this->redirect()->target($this->order(), null, self::NOW));
    }

    /**
     * The returnUrl comes from the customer's request. A URL without
     * Shopware's token — whatever host it names — is not followed.
     */
    public function testAReturnUrlWithoutATokenIsNotFollowed(): void
    {
        $this->expectOrderPage();

        $this->assertSame(
            'https://shop.example/account/order/the-code',
            $this->redirect()->target($this->order(), 'https://evil.example/phish', self::NOW)
        );
    }

    public function testAMalformedTokenIsNotFollowed(): void
    {
        $this->expectOrderPage();

        $orderPage = 'https://shop.example/account/order/the-code';

        $this->assertSame($orderPage, $this->redirect()->target($this->order(), 'https://shop.example/x?_sw_payment_token=not.a.jwt.at.all', self::NOW));
        $this->assertSame($orderPage, $this->redirect()->target($this->order(), 'https://shop.example/x?_sw_payment_token=' . self::jwt(['sub' => 'no-exp']), self::NOW));
    }

    /*
     * A sales channel with an external front end: the expired-token case goes
     * to its order page, from the configuration; the live-token case stays
     * Shopware's finalize route, which redirects to the front end's finishUrl
     * itself. Without the configuration, character for character as before.
     */

    public function testWithAnExternalFrontEndAnExpiredTokenLeadsToItsOrderPage(): void
    {
        $token = self::jwt(['exp' => self::NOW - 1]);
        $this->router->shouldReceive('generate')->never();

        $target = $this->redirect(['LedgerDirect.config.headlessOrderPageUrl' => 'https://frontend.example/orders/{orderId}?code={deepLinkCode}'])
            ->target($this->order(), 'https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token, self::NOW);

        $this->assertSame('https://frontend.example/orders/order-id?code=the-code', $target);
    }

    public function testWithAnExternalFrontEndALiveTokenStillLeadsToTheFinalizeRoute(): void
    {
        $token = self::jwt(['exp' => self::NOW + 1000]);
        $this->router->shouldReceive('generate')
            ->once()
            ->with('payment.finalize.transaction', ['_sw_payment_token' => $token], UrlGeneratorInterface::ABSOLUTE_URL)
            ->andReturn('https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token);

        $target = $this->redirect(['LedgerDirect.config.headlessOrderPageUrl' => 'https://frontend.example/orders/{orderId}?code={deepLinkCode}'])
            ->target($this->order(), 'https://shop.example/payment/finalize-transaction?_sw_payment_token=' . $token, self::NOW);

        $this->assertStringStartsWith('https://shop.example/payment/finalize-transaction', $target);
    }

    /*
     * The order's payment page, for a tab that shows an attempt which has
     * been replaced: from the order alone. Nothing of a request goes on it,
     * least of all the payment token, which is the cancelled transaction's.
     */

    public function testThePaymentPageOfAnOrderCarriesItsIdAndCodeAndNothingElse(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $router->shouldReceive('generate')
            ->once()
            ->with('frontend.checkout.ledger-direct.payment', ['orderId' => 'order-id', 'deepLinkCode' => 'the-code'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->andReturn('https://shop.example/ledger-direct/payment/order-id?deepLinkCode=the-code');
        $redirect = new PaymentRedirect($router, new HeadlessTargets(ConfigurationServiceMock::createInstance([])));

        $this->assertSame('https://shop.example/ledger-direct/payment/order-id?deepLinkCode=the-code', $redirect->paymentPage($this->order()));
    }

    public function testWithAnExternalFrontEndThePaymentPageIsItsOwnWithoutAReturnUrl(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $router->shouldReceive('generate')->never();
        $redirect = new PaymentRedirect($router, new HeadlessTargets(ConfigurationServiceMock::createInstance([
            'LedgerDirect.config.headlessPaymentPageUrl' => 'https://frontend.example/pay/{orderId}?code={deepLinkCode}&return={returnUrl}',
        ])));

        $this->assertSame('https://frontend.example/pay/order-id?code=the-code&return=', $redirect->paymentPage($this->order()));
    }

    /**
     * Where a page goes that still asks for a payment while a refund holds
     * the order: the storefront's payment page, which shows the notice then.
     */
    public function testAnOrderHeldByARefundGoesToThePaymentPage(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $router->shouldReceive('generate')
            ->once()
            ->with('frontend.checkout.ledger-direct.payment', ['orderId' => 'order-id', 'deepLinkCode' => 'the-code'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->andReturn('https://shop.example/ledger-direct/payment/order-id?deepLinkCode=the-code');
        $redirect = new PaymentRedirect($router, new HeadlessTargets(ConfigurationServiceMock::createInstance([])));

        $this->assertSame('https://shop.example/ledger-direct/payment/order-id?deepLinkCode=the-code', $redirect->onHold($this->order()));
    }

    /**
     * An external front end's payment page asks for a quote, is refused
     * while the refund holds, polls, and would be sent to its payment page
     * again. It goes to its order page; without one, to the storefront's.
     */
    public function testWithAnExternalFrontEndAnOrderHeldByARefundGoesToTheOrderPage(): void
    {
        $paymentPage = ['LedgerDirect.config.headlessPaymentPageUrl' => 'https://frontend.example/pay/{orderId}?code={deepLinkCode}&return={returnUrl}'];

        $this->assertSame(
            'https://frontend.example/order/order-id?code=the-code',
            $this->redirect($paymentPage + ['LedgerDirect.config.headlessOrderPageUrl' => 'https://frontend.example/order/{orderId}?code={deepLinkCode}'])->onHold($this->order())
        );

        $this->expectOrderPage();
        $this->assertSame('https://shop.example/account/order/the-code', $this->redirect($paymentPage)->onHold($this->order()));
    }

    private function expectOrderPage(): void
    {
        $this->router->shouldReceive('generate')
            ->with('frontend.account.order.single.page', ['deepLinkCode' => 'the-code'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->andReturn('https://shop.example/account/order/the-code');
    }

    /**
     * @param array<string, string> $config
     */
    private function redirect(array $config = []): PaymentRedirect
    {
        return new PaymentRedirect($this->router, new HeadlessTargets(ConfigurationServiceMock::createInstance($config)));
    }

    private function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setDeepLinkCode('the-code');
        $order->setSalesChannelId('sales-channel-id');

        return $order;
    }

    /**
     * An unsigned JWT with the given claims — the signature is not what the
     * redirect looks at.
     */
    private static function jwt(array $claims): string
    {
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $encode(['alg' => 'none']) . '.' . $encode($claims) . '.sig';
    }
}
