<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\Service;

use Doctrine\DBAL\Connection;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\Traits\OrderFixture;

/**
 * A payment found on the ledger moves the order transaction with the shop's
 * own state machine, from every state that waits for money, on whichever
 * Shopware version the shop runs: 6.6 names some of these transitions
 * differently from 6.7 (`pay` from paid partially and reminded). No refund
 * is involved.
 */
class PaymentStateTransitionsTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderFixture;

    #[DataProvider('payments')]
    public function testAPaymentMovesTheTransactionFromEveryStateThatWaitsForMoney(string $from, float $paid, string $to, ?string $applied): void
    {
        $orderTransactionId = $this->givenOrderTransaction($from);
        $service = $this->getContainer()->get(OrderTransactionService::class);
        $context = Context::createCLIContext();
        $orderTransaction = $service->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);

        $result = $this->getContainer()->get(PaymentStateService::class)
            ->applyState($orderTransaction, self::quote()->withFulfillment(strtoupper(hash('sha256', $orderTransactionId)), $paid, null), $context);

        $this->assertSame($applied, $result);
        $this->assertSame($to, $this->stateOf($orderTransactionId));
    }

    /**
     * @return iterable<string, array{0: string, 1: float, 2: string, 3: string|null}>
     */
    public static function payments(): iterable
    {
        foreach (PaymentStateService::OPEN_STATES as $from) {
            yield "{$from}, settled" => [$from, 40.0, 'paid', 'paid'];

            yield "{$from}, short" => $from === 'paid_partially'
                ? [$from, 16.0, 'paid_partially', null]
                : [$from, 16.0, 'paid_partially', 'paid_partially'];
        }
    }

    /**
     * Loaded as open, closed by the merchant before the payment is applied:
     * the shop's state machine goes from these states to paid as well, and
     * the transaction keeps the merchant's state.
     */
    #[DataProvider('closedStates')]
    public function testATransactionClosedSinceItWasLoadedKeepsItsState(string $closed, float $paid): void
    {
        $orderTransactionId = $this->givenOrderTransaction('open');
        $context = Context::createCLIContext();
        $orderTransaction = $this->getContainer()->get(OrderTransactionService::class)->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);

        $this->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `order_transaction` SET `state_id` = UNHEX(:state) WHERE `id` = UNHEX(:id)',
            ['state' => $this->stateId($closed), 'id' => $orderTransactionId]
        );

        $result = $this->getContainer()->get(PaymentStateService::class)
            ->applyState($orderTransaction, self::quote()->withFulfillment(strtoupper(hash('sha256', $orderTransactionId)), $paid, null), $context);

        $this->assertNull($result);
        $this->assertSame($closed, $this->stateOf($orderTransactionId));
    }

    /**
     * @return iterable<string, array{0: string, 1: float}>
     */
    public static function closedStates(): iterable
    {
        foreach (['cancelled', 'failed', 'chargeback'] as $closed) {
            yield "{$closed}, settled" => [$closed, 40.0];
            yield "{$closed}, short" => [$closed, 16.0];
        }
    }

    /** An order with one transaction in the given state, quoted as 40 XRP. */
    private function givenOrderTransaction(string $state): string
    {
        $orderId = Uuid::randomHex();
        $orderTransactionId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $stateId = $this->stateId($state);

        $data = $this->getOrderData($orderId, $context);
        $data[0]['transactions'] = [[
            'id' => $orderTransactionId,
            'paymentMethodId' => PaymentMethodInstaller::XRP_PAYMENT_ID,
            'stateId' => $stateId,
            'amount' => new CalculatedPrice(100, 100, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'customFields' => [OrderTransactionService::CUSTOM_FIELDS_KEY => self::quote()->toArray()],
        ]];
        $this->getContainer()->get('order.repository')->create($data, $context);

        return $orderTransactionId;
    }

    private function stateId(string $state): string
    {
        $stateId = $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(s.`id`)) FROM `state_machine_state` s JOIN `state_machine` m ON m.`id` = s.`state_machine_id`
             WHERE m.`technical_name` = \'order_transaction.state\' AND s.`technical_name` = :state',
            ['state' => $state]
        );
        $this->assertIsString($stateId, "Shopware has no order transaction state '{$state}'");

        return $stateId;
    }

    private static function quote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL', destinationTag: 4711, expiry: time() + 300,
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
