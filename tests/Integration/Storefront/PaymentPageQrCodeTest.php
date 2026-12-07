<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\Storefront;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Presentation\PaymentQrCode;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;

/**
 * The payment page as the storefront serves it, rendered by Twig in the
 * booted shop: without JavaScript it shows the QR code of its payment
 * request, an image inside [data-ld-qr]. The throttle is marked first, so
 * rendering the page asks no ledger node.
 */
class PaymentPageQrCodeTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderFixture;
    use StorefrontControllerTestBehaviour;

    private const ACCOUNT = 'rpgmK4KczivhfUv4iLLgFRANGE4gmyTgnr';

    public function testThePageShowsTheQrCodeOfItsPaymentRequestWithoutJavaScript(): void
    {
        $context = Context::createDefaultContext();
        $orderId = Uuid::randomHex();
        $data = $this->getOrderData($orderId, $context);
        $data[0]['salesChannelId'] = $this->getSalesChannelId();
        $data[0]['transactions'] = [[
            'id' => Uuid::randomHex(),
            'paymentMethodId' => PaymentMethodInstaller::XRP_PAYMENT_ID,
            'stateId' => $this->getContainer()->get(InitialStateIdLoader::class)->get(OrderTransactionStates::STATE_MACHINE),
            'amount' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'customFields' => [OrderTransactionService::CUSTOM_FIELDS_KEY => PaymentIntent::quote(
                type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
                pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
                destinationAccount: self::ACCOUNT, destinationTag: 110001, expiry: time() + 300,
            )->toArray()],
        ]];
        $this->getContainer()->get('order.repository')->create($data, $context);
        $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::ACCOUNT);

        $response = $this->request('GET', 'ledger-direct/payment/' . $orderId, ['deepLinkCode' => (string) $data[0]['deepLinkCode']]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = new \DOMDocument();
        @$document->loadHTML((string) $response->getContent());
        $xpath = new \DOMXPath($document);

        $pages = $xpath->query('//*[@data-ld-page]');
        $this->assertNotFalse($pages);
        $page = $pages->item(0);
        $this->assertInstanceOf(\DOMElement::class, $page);
        $paymentUri = $page->getAttribute('data-ld-payment-uri');
        $this->assertStringContainsString('to=' . self::ACCOUNT . '&dt=110001&amount=40', $paymentUri);

        $images = $xpath->query('//*[@data-ld-qr]/img');
        $this->assertNotFalse($images);
        $this->assertSame(1, $images->length, 'one image inside [data-ld-qr]');
        $image = $images->item(0);
        $this->assertInstanceOf(\DOMElement::class, $image);
        $this->assertSame(PaymentQrCode::dataUri($paymentUri), $image->getAttribute('src'), 'the code of the page\'s own payment request');
        $this->assertNotSame('', trim($image->getAttribute('alt')));
    }
}
