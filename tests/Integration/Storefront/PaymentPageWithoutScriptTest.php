<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\Storefront;

use Doctrine\DBAL\Connection;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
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
use Symfony\Component\HttpFoundation\Response;

/**
 * The payment page as a browser without JavaScript gets it, rendered by
 * Twig in the booted shop: "Check payment now" is a GET form to the page
 * itself, and submitting it is a reload of the page, which shows the state
 * as it is and creates nothing. The time the amount is guaranteed reads in
 * minutes and seconds, the form the script writes into the same place.
 *
 * The throttle is marked first, so no render asks a ledger node.
 */
class PaymentPageWithoutScriptTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderFixture;
    use StorefrontControllerTestBehaviour;

    private const ACCOUNT = 'rpgmK4KczivhfUv4iLLgFRANGE4gmyTgnr';

    private const RETURN_URL = 'http://localhost/payment/finalize-transaction?_sw_payment_token=not-a-token';

    public function testCheckingThePaymentWithoutJavaScriptReloadsThePageAndChangesNothing(): void
    {
        [$orderId, $orderTransactionId, $deepLinkCode] = $this->givenUnpaidOrder(expiresIn: 260);

        $first = $this->page('ledger-direct/payment/' . $orderId, [
            'deepLinkCode' => $deepLinkCode,
            'returnUrl' => self::RETURN_URL,
            'orderTransactionId' => $orderTransactionId,
        ]);
        $form = $this->single($first, '//form[@data-ld-check-form]');

        $this->assertSame('get', strtolower($form->getAttribute('method')));
        $action = $form->getAttribute('action');
        $this->assertSame('/ledger-direct/payment/' . $orderId, (string) parse_url($action, \PHP_URL_PATH), 'the page itself');
        $this->assertNull(parse_url($action, \PHP_URL_QUERY), 'a GET form drops the query of its action');
        $fields = $this->fields($first, $form);
        $this->assertSame(['deepLinkCode' => $deepLinkCode, 'returnUrl' => self::RETURN_URL, 'orderTransactionId' => $orderTransactionId], $fields);

        $record = $this->paymentRecordOf($orderTransactionId);

        // Pressed twice, as a browser submits a GET form: the page again, for the same attempt.
        foreach ([1, 2] as $_) {
            $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::ACCOUNT);
            $checked = $this->page(ltrim((string) parse_url($action, \PHP_URL_PATH), '/'), $fields);

            $this->assertSame('waiting', $this->single($checked, '//*[@data-ld-page]')->getAttribute('data-ld-state'));
            $this->assertSame($orderTransactionId, $this->fields($checked, $this->single($checked, '//form[@data-ld-check-form]'))['orderTransactionId']);
        }

        $this->assertSame($record, $this->paymentRecordOf($orderTransactionId), 'no new quote, nothing written');
        $this->assertSame('open', $this->stateOf($orderTransactionId));
    }

    public function testTheGuaranteedTimeReadsInMinutesAndSeconds(): void
    {
        $start = time();
        [$orderId, , $deepLinkCode] = $this->givenUnpaidOrder(expiresIn: 260);

        $page = $this->page('ledger-direct/payment/' . $orderId, ['deepLinkCode' => $deepLinkCode]);
        $used = time() - $start;
        $countdown = trim($this->single($page, '//*[@data-ld-countdown]')->textContent);
        $timer = preg_replace('/\s+/', ' ', trim($this->single($page, '//*[@data-ld-timer]')->textContent));

        // 260 seconds are 4:20, less what the run took up to the render.
        $this->assertMatchesRegularExpression('/^(\d+):([0-5]\d)$/', $countdown, 'minutes and seconds, as the script writes them, not 260');
        [$minutes, $seconds] = array_map('intval', explode(':', $countdown));
        $this->assertGreaterThanOrEqual(260 - $used - 1, $minutes * 60 + $seconds);
        $this->assertLessThanOrEqual(260, $minutes * 60 + $seconds);
        $this->assertSame('Amount guaranteed for ' . $countdown . ' minutes', $timer);
    }

    /**
     * An open order of the storefront's sales channel, quoted as 40 XRP on
     * a receiving account nobody pays to, its quote valid for the given time.
     *
     * @return array{0: string, 1: string, 2: string} the order's id, its transaction's id and its deepLinkCode
     */
    private function givenUnpaidOrder(int $expiresIn): array
    {
        $context = Context::createDefaultContext();
        $orderId = Uuid::randomHex();
        $orderTransactionId = Uuid::randomHex();
        $data = $this->getOrderData($orderId, $context);
        $data[0]['salesChannelId'] = $this->getSalesChannelId();
        $data[0]['transactions'] = [[
            'id' => $orderTransactionId,
            'paymentMethodId' => PaymentMethodInstaller::XRP_PAYMENT_ID,
            'stateId' => $this->getContainer()->get(InitialStateIdLoader::class)->get(OrderTransactionStates::STATE_MACHINE),
            'amount' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'customFields' => [OrderTransactionService::CUSTOM_FIELDS_KEY => PaymentIntent::quote(
                type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
                pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
                destinationAccount: self::ACCOUNT, destinationTag: random_int(1_000_000, 2_000_000_000), expiry: time() + $expiresIn,
            )->toArray()],
        ]];
        $this->getContainer()->get('order.repository')->create($data, $context);
        $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::ACCOUNT);

        return [$orderId, $orderTransactionId, (string) $data[0]['deepLinkCode']];
    }

    /**
     * @param array<string, string> $query
     */
    private function page(string $path, array $query): \DOMXPath
    {
        $response = $this->request('GET', $path, $query);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), substr((string) $response->getContent(), 0, 2000));

        $document = new \DOMDocument();
        @$document->loadHTML((string) $response->getContent());

        return new \DOMXPath($document);
    }

    private function single(\DOMXPath $page, string $query): \DOMElement
    {
        $nodes = $page->query($query);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    /**
     * What a browser sends for the form: its named fields with their values.
     *
     * @return array<string, string>
     */
    private function fields(\DOMXPath $page, \DOMElement $form): array
    {
        $fields = [];
        $inputs = $page->query('.//input[@name]', $form);
        $this->assertNotFalse($inputs);

        foreach ($inputs as $input) {
            $this->assertInstanceOf(\DOMElement::class, $input);
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $fields;
    }

    private function paymentRecordOf(string $orderTransactionId): string
    {
        return (string) $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT `custom_fields` FROM `order_transaction` WHERE `id` = UNHEX(:id)',
            ['id' => $orderTransactionId]
        );
    }

    private function stateOf(string $orderTransactionId): string
    {
        return (string) $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT s.`technical_name` FROM `order_transaction` t JOIN `state_machine_state` s ON s.`id` = t.`state_id` WHERE t.`id` = UNHEX(:id)',
            ['id' => $orderTransactionId]
        );
    }
}
