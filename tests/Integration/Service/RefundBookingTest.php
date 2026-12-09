<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\Service;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntentService;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Stellar\PaymentIntentService as StellarPaymentIntentService;
use Hardcastle\LedgerDirect\Core\Stellar\SyncService as StellarSyncService;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Port\DbalRefundRepository;
use Hardcastle\LedgerDirect\Port\DbalXrplTransactionRepository;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\RefundNodeStub;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;

/**
 * What an executed refund leaves in the booted shop: the state Shopware's
 * own state machine lets the order transaction go to, the copy in the
 * transaction's custom fields as the database holds it, and what the
 * storefront and the shop's own services make of a refund that holds an
 * order.
 *
 * The core's refund services run over the shop's tables with a node of the
 * test; Shopware's state machine, its repositories and the storefront are
 * the real ones. No node is asked over the network.
 */
class RefundBookingTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderFixture;
    use SalesChannelApiTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';

    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';

    private RefundNodeStub $node;

    private int $tag;

    protected function setUp(): void
    {
        $this->node = (new RefundNodeStub())->account(self::CUSTOMER)->account(self::MERCHANT);
        $this->tag = random_int(1_000_000, 2_000_000_000);
    }

    /**
     * Every state an order transaction can be in, with part and with all of
     * the order's money going back. Where Shopware's state machine has the
     * transition the state follows the refund; where it has none the state
     * stays, and the refund is booked all the same, with the reason.
     */
    #[DataProvider('states')]
    public function testTheStateFollowsTheRefundWhereShopwareHasTheTransition(string $from, bool $everything, string $to, string $note): void
    {
        [, $orderTransactionId] = $this->givenOrder($from);
        $paid = $this->paid('40000000');
        $refund = $this->refund($orderTransactionId, $paid, $everything ? ['amount' => null, 'everything' => true] : ['amount' => '10']);
        $this->paysAsAsked($refund);

        [$booked] = $this->facade()->look($refund);

        $this->assertTrue($booked->isExecuted());
        $this->assertTrue($booked->isBooked(), 'booked whatever the state machine allows');
        $this->assertSame($note, $booked->bookingNote);
        $this->assertSame($to, $this->stateOf($orderTransactionId));
        $this->assertSame([$refund->id], array_keys($this->customFieldsOf($orderTransactionId)[OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY]));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool, 2: string, 3: string}>
     */
    public static function states(): iterable
    {
        $transitions = [
            'paid' => ['refunded_partially', 'refunded'],
            'paid_partially' => ['refunded_partially', 'refunded'],
            'cancelled' => ['refunded_partially', 'refunded'],
            'refunded_partially' => [null, 'refunded'],
            'refunded' => [null, null],
            'open' => [null, null],
            'in_progress' => [null, null],
            'unconfirmed' => [null, null],
            'reminded' => [null, null],
            'authorized' => [null, null],
            'failed' => [null, null],
            'chargeback' => [null, null],
        ];

        foreach ($transitions as $from => [$afterPart, $afterAll]) {
            foreach ([[false, $afterPart, 'refunded_partially'], [true, $afterAll, 'refunded']] as [$everything, $to, $target]) {
                $note = match (true) {
                    $to !== null => $to,
                    $from === $target => RefundBooking::NOTE_ALREADY . $from,
                    default => RefundBooking::NOTE_NO_TRANSITION . $from,
                };

                yield $from . ($everything ? ', all goes back' : ', a part goes back') => [$from, $everything, $to ?? $from, $note];
            }
        }
    }

    /**
     * The copy as the database holds it, beside the payment record: both
     * under their own key, and whatever else is on the transaction untouched.
     */
    public function testTheCopyIsWrittenBesideThePaymentRecordAndLeavesItAlone(): void
    {
        [, $orderTransactionId] = $this->givenOrder('paid', ['another_plugins_field' => 'kept']);
        $before = $this->customFieldsOf($orderTransactionId);
        $paid = $this->paid('40000000');
        $refund = $this->refund($orderTransactionId, $paid, ['amount' => '10']);
        $this->paysAsAsked($refund);

        $this->facade()->look($refund);

        $after = $this->customFieldsOf($orderTransactionId);
        $this->assertEquals($before[OrderTransactionService::CUSTOM_FIELDS_KEY], $after[OrderTransactionService::CUSTOM_FIELDS_KEY]);
        $this->assertSame('kept', $after['another_plugins_field']);
        // MySQL keeps a JSON object's keys in an order of its own, so the entry is compared by key.
        $this->assertEquals([$refund->id => [
            'hash' => self::hash('execution-' . $refund->id),
            'amount' => '10',
            'currency' => 'XRP',
            'issuer' => null,
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'executed_at' => gmdate(\DATE_ATOM, 848500511 + 946684800),
        ]], $after[OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY]);
    }

    /**
     * The payment sync loads the order transaction, asks the ledger, and
     * writes the payment record seconds later, from the entity it loaded.
     * That entity carries the copy as it was then. A second refund booked in
     * between must still be in the copy afterwards: the sync must not write
     * the older copy back over it.
     */
    public function testAPaymentRecordWrittenFromAnOlderEntityDoesNotPutAnOlderCopyBack(): void
    {
        $first = ['hash' => 'FIRST', 'amount' => '5', 'currency' => 'XRP', 'issuer' => null, 'purpose' => 'surplus_return', 'executed_at' => '2026-12-04T10:00:00+00:00'];
        [, $orderTransactionId] = $this->givenOrder('paid_partially', [OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY => ['first-refund' => $first]]);
        $this->paid('16000000');
        $service = $this->getContainer()->get(OrderTransactionService::class);
        $context = Context::createDefaultContext();

        // Loaded before the second booking, as a payment page's request would have it.
        $stale = $service->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $stale);
        $this->assertSame(['first-refund'], array_keys((array) ($stale->getCustomFields()[OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY] ?? [])));

        $copy = ['first-refund' => $first, 'second-refund' => ['hash' => 'SECOND', 'amount' => '10', 'currency' => 'XRP', 'issuer' => null, 'purpose' => 'order_refund', 'executed_at' => '2026-12-05T10:00:00+00:00']];
        $fresh = $service->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $fresh);
        $service->persistRefundCopy($fresh, $copy, $context);

        $fulfilled = $service->matchOrderTransaction($stale, $context);

        $this->assertNotNull($fulfilled?->hash, 'the match found the payment and wrote the record');
        $stored = $this->customFieldsOf($orderTransactionId);
        $this->assertEquals($copy, $stored[OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY]);
        $this->assertSame($fulfilled->hash, $stored[OrderTransactionService::CUSTOM_FIELDS_KEY]['hash']);
    }

    /**
     * Each key is replaced whole, not merged into what was there: no field
     * of an older payment record survives under the new one, and a refund
     * that is no longer in the copy is gone from it.
     */
    public function testEachKeyIsReplacedWholeNotMerged(): void
    {
        [, $orderTransactionId] = $this->givenOrder('paid_partially', [
            OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY => ['an-older-entry' => ['hash' => 'OLD']],
        ]);
        $this->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `order_transaction` SET `custom_fields` = JSON_SET(`custom_fields`, \'$.ledger_direct.left_over\', \'from an older record\') WHERE `id` = UNHEX(:id)',
            ['id' => $orderTransactionId]
        );
        $this->assertSame('from an older record', $this->customFieldsOf($orderTransactionId)[OrderTransactionService::CUSTOM_FIELDS_KEY]['left_over']);
        $this->paid('16000000');
        $service = $this->getContainer()->get(OrderTransactionService::class);
        $context = Context::createDefaultContext();
        $orderTransaction = $service->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);

        $service->matchOrderTransaction($orderTransaction, $context);
        $service->persistRefundCopy($orderTransaction, ['a-newer-entry' => ['hash' => 'NEW']], $context);

        $stored = $this->customFieldsOf($orderTransactionId);
        $this->assertArrayNotHasKey('left_over', $stored[OrderTransactionService::CUSTOM_FIELDS_KEY]);
        $this->assertSame(['a-newer-entry' => ['hash' => 'NEW']], $stored[OrderTransactionService::REFUNDS_CUSTOM_FIELDS_KEY]);
    }

    /**
     * RF-17 with the shop's own services: 16 of 40 XRP were paid and are
     * being refunded when the other 24 arrive, in a later ledger. The sum is
     * 40. The order is not set to paid, and matching tells nobody: the
     * payment is the core's finding on the refund, and whoever may read
     * orders is told once, by the look for payments after a refund. Once
     * the refund is withdrawn, the same payment settles the order.
     */
    public function testAPaymentOnAnOrderWithAnOpenRefundDoesNotSetItToPaidUntilTheRefundIsWithdrawn(): void
    {
        [, $orderTransactionId, $orderNumber] = $this->givenOrder('paid_partially');
        $first = $this->paid('16000000');
        $refund = $this->refund($orderTransactionId, $first, ['amount' => null, 'everything' => true]);
        $topUp = $this->paid('24000000', 'top-up', $refund->createdLedger + 1);
        $paymentState = $this->getContainer()->get(PaymentStateService::class);
        $service = $this->getContainer()->get(OrderTransactionService::class);
        $context = Context::createCLIContext();

        foreach ([1, 2] as $_) {
            $orderTransaction = $service->getOrderTransactionById($orderTransactionId, $context);
            $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);
            $paymentState->matchAndApply($orderTransaction, $context);
        }

        $this->assertSame('paid_partially', $this->stateOf($orderTransactionId));
        $this->assertSame([], $this->notificationsNaming($topUp), 'matching reports nothing of its own');

        $facade = $this->facade();
        $followedUp = $facade->followedUpOrders($context);
        $this->assertArrayHasKey($orderTransactionId, $followedUp);
        $ours = [$orderTransactionId => $followedUp[$orderTransactionId]];

        $this->assertSame(1, $facade->lookForPaymentsAfter($ours));
        $this->assertSame(0, $facade->lookForPaymentsAfter($ours), 'recorded once on the refund, told once');

        $this->assertCount(1, $this->notificationsNaming($topUp));
        $this->assertSame(
            'LedgerDirect: a payment arrived for order ' . $orderNumber . ' after a refund of its money was created (' . RefundFinding::PAYMENT_AFTER_REFUND . ', ' . $topUp . '). Open the order to see what arrived.',
            $this->notificationsNaming($topUp)[0]['message']
        );
        $this->assertSame(['order:read'], json_decode((string) $this->notificationsNaming($topUp)[0]['required_privileges'], true));
        $this->assertSame([RefundFinding::PAYMENT_AFTER_REFUND], array_map(
            static fn (RefundFinding $finding): string => $finding->code,
            $this->getContainer()->get(DbalRefundRepository::class)->find($refund->id)->findings ?? []
        ));

        $this->assertTrue($facade->cancel($refund)->refund?->isCancelled());
        $orderTransaction = $service->getOrderTransactionById($orderTransactionId, $context);
        $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);
        $paymentState->matchAndApply($orderTransaction, $context);

        $this->assertSame('paid', $this->stateOf($orderTransactionId));
    }

    /**
     * The payment the refund goes back from is on the ledger and not yet in
     * the shop's table. Creating the refund reads the receiving account
     * first, on the test's node, and the refund is created from the payment
     * that read stored.
     */
    public function testCreatingARefundSyncsTheReceivingAccountFirst(): void
    {
        [, $orderTransactionId] = $this->givenOrder('paid');
        $onTheLedgerOnly = self::hash('unsynced-' . $this->tag);
        $this->node->payment($onTheLedgerOnly, self::CUSTOMER, self::MERCHANT, '40000000', 4000, destinationTag: $this->tag);
        $this->node->received(self::MERCHANT, $onTheLedgerOnly);

        $refund = $this->refund($orderTransactionId, $onTheLedgerOnly, ['amount' => '10']);

        $this->assertSame($onTheLedgerOnly, $refund->sourceHash);
        $this->assertSame(['account_tx', self::MERCHANT], [$this->node->calls[0]['method'], $this->node->calls[0]['subject']], 'the receiving account is read before the core asks anything');
        $this->assertSame([$onTheLedgerOnly], $this->getContainer()->get(DbalXrplTransactionRepository::class)->findExistingHashes([$onTheLedgerOnly]), 'and the payment stored');
    }

    /**
     * RF-22 in the storefront: while the refund is open, the payment page
     * of the order shows the notice and nothing to pay with; once it is
     * withdrawn, the page asks for the payment again.
     */
    public function testTheStorefrontShowsTheNoticeWhileARefundHoldsTheOrder(): void
    {
        [$orderId, $orderTransactionId, , $deepLinkCode] = $this->givenOrder('paid_partially');
        $first = $this->paid('16000000');
        $refund = $this->refund($orderTransactionId, $first, ['amount' => null, 'everything' => true]);
        // The receiving account counts as read a moment ago: the page asks no node.
        $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::MERCHANT);

        $held = $this->request('GET', 'ledger-direct/payment/' . $orderId, ['deepLinkCode' => $deepLinkCode]);
        $page = (string) $held->getContent();

        $this->assertSame(200, $held->getStatusCode(), substr($page, 0, 2000));
        $this->assertStringContainsString('data-ld-refund-notice="open"', $page);
        $this->assertStringContainsString('A refund is being processed for this order. Please do not pay again.', $page);
        $this->assertStringNotContainsString('data-ld-page', $page);
        $this->assertStringNotContainsString(self::MERCHANT, $page);
        $this->assertStringNotContainsString((string) $this->tag, $page);

        $this->assertTrue($this->facade()->cancel($refund)->refund?->isCancelled());
        $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::MERCHANT);

        $open = (string) $this->request('GET', 'ledger-direct/payment/' . $orderId, ['deepLinkCode' => $deepLinkCode])->getContent();

        $this->assertStringContainsString('data-ld-page="true"', $open);
        $this->assertStringContainsString(self::MERCHANT, $open);
        $this->assertStringNotContainsString('data-ld-refund-notice', $open);
    }

    /**
     * The same for a front end of its own, over the Store API as the shop
     * serves it: no payment instructions, 409 with a code of its own and
     * whether the refund is still open, and a status in schema 2 that says
     * `refund`, with what arrived and nothing due, and sends it to the
     * notice.
     */
    public function testTheStoreApiRefusesAQuoteAndSendsAPollAwayWhileARefundHoldsTheOrder(): void
    {
        [$orderId, $orderTransactionId, , $deepLinkCode] = $this->givenOrder('paid_partially');
        $first = $this->paid('16000000');
        $this->refund($orderTransactionId, $first, ['amount' => null, 'everything' => true]);
        $this->getContainer()->get(SyncThrottle::class)->markSynced('testnet', self::MERCHANT);
        $browser = $this->getSalesChannelBrowser();

        $browser->request('GET', '/store-api/ledger-direct/payment/quote/' . $orderId, ['deepLinkCode' => $deepLinkCode]);
        $refused = json_decode((string) $browser->getResponse()->getContent(), true);

        $this->assertSame(409, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $this->assertSame('LEDGER_DIRECT__REFUND_IN_PROGRESS', $refused['errors'][0]['code']);
        $this->assertSame(['state' => 'open'], $refused['errors'][0]['meta']['parameters']);

        $browser->request('GET', '/store-api/ledger-direct/payment/check/' . $orderId, ['deepLinkCode' => $deepLinkCode]);
        $status = json_decode((string) $browser->getResponse()->getContent(), true);

        $this->assertSame(200, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $this->assertSame(2, $status['schema_version']);
        $this->assertSame('refund', $status['state']);
        $this->assertSame('open', $status['refund']);
        $this->assertEquals(16, $status['amount_paid'], 'what arrived');
        $this->assertNull($status['shortfall']);
        $this->assertNull($status['seconds_left']);
        $this->assertSame($first, $status['hash']);
        $this->assertStringContainsString('/ledger-direct/payment/' . $orderId, $status['redirect']);
    }

    /* ---------- the world of these tests ---------- */

    /**
     * The refund facade over the shop's tables and repositories and
     * Shopware's own state machine, with the test's node in place of the
     * network.
     */
    private function facade(): RefundFacade
    {
        $container = $this->getContainer();
        $logger = new NullLogger();

        return RefundStack::facade(
            $this->node,
            $container->get(DbalXrplTransactionRepository::class),
            new InMemoryXrplTransactionRepository(),
            $container->get(DbalRefundRepository::class),
            $container->get('ledger_direct.xahau.refund_repository'),
            new RefundNotifier($container->get('notification.repository'), $container->get('order_transaction.repository'), $logger),
            $logger,
            null,
            null,
            $this->orderTransactions(),
            $container->get(StateMachineRegistry::class),
            $container->get(OrderTransactionStateHandler::class),
        );
    }

    /**
     * The shop's order transaction service, as the container builds it, with
     * the payment syncs of the XRP Ledger and Xahau on the test's node.
     */
    private function orderTransactions(): OrderTransactionService
    {
        $container = $this->getContainer();
        $http = new HttpFactory();
        $logger = new NullLogger();

        return new OrderTransactionService(
            $container->get('order.repository'),
            $container->get('order_transaction.repository'),
            $container->get('currency.repository'),
            $container->get(PaymentIntentService::class),
            new SyncService(new XrplClient($this->node, $http, $http), $container->get(DbalXrplTransactionRepository::class), $logger),
            $container->get(StellarPaymentIntentService::class),
            $container->get(StellarSyncService::class),
            $container->get(SyncThrottle::class),
            $logger,
            $container->get('ledger_direct.xahau.intents'),
            new SyncService(new XrplClient($this->node, $http, $http, 'XAHAU'), new InMemoryXrplTransactionRepository(), $logger, null, 'XAHAU'),
            $container->get('ledger_direct.xahau.sync_throttle'),
        );
    }

    /**
     * An order with one transaction in the given state, quoted as 40 XRP for
     * 100.00 EUR on this test's tag.
     *
     * @param array<string, mixed> $customFields beside the payment record
     * @return array{0: string, 1: string, 2: string, 3: string} the ids of the order and its transaction, the order number, the deepLinkCode
     */
    private function givenOrder(string $state, array $customFields = []): array
    {
        $orderId = Uuid::randomHex();
        $orderTransactionId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $stateId = $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(s.`id`)) FROM `state_machine_state` s JOIN `state_machine` m ON m.`id` = s.`state_machine_id`
             WHERE m.`technical_name` = \'order_transaction.state\' AND s.`technical_name` = :state',
            ['state' => $state]
        );
        $this->assertIsString($stateId, "Shopware has no order transaction state '{$state}'");

        $data = $this->getOrderData($orderId, $context);
        $data[0]['orderNumber'] = 'T' . substr($orderId, 0, 12);
        $data[0]['transactions'] = [[
            'id' => $orderTransactionId,
            'paymentMethodId' => PaymentMethodInstaller::XRP_PAYMENT_ID,
            'stateId' => $stateId,
            'amount' => new CalculatedPrice(100, 100, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'customFields' => $customFields + [OrderTransactionService::CUSTOM_FIELDS_KEY => PaymentIntent::quote(
                type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
                pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
                destinationAccount: self::MERCHANT, destinationTag: $this->tag, expiry: time() + 300,
            )->toArray()],
        ]];
        $this->getContainer()->get('order.repository')->create($data, $context);

        return [$orderId, $orderTransactionId, (string) $data[0]['orderNumber'], (string) $data[0]['deepLinkCode']];
    }

    /**
     * A payment on the order's tag: on the ledger of the test, and in the
     * shop's table as the payment sync stores it.
     *
     * @return string its hash
     */
    private function paid(string $drops, string $name = 'paid', ?int $ledger = null): string
    {
        $hash = self::hash($name . '-' . $this->tag);
        $ledger ??= $name === 'paid' ? 4000 : 4001;
        $this->node->payment($hash, self::CUSTOMER, self::MERCHANT, $drops, $ledger, destinationTag: $this->tag);

        $this->getContainer()->get(DbalXrplTransactionRepository::class)->saveTransactions([new XrplTransaction(
            network: 'testnet', ledgerIndex: (string) $ledger, hash: $hash,
            ctid: 'C000' . strtoupper(dechex($ledger)) . str_pad(strtoupper(dechex($this->tag % 65536)), 4, '0', \STR_PAD_LEFT) . '0001',
            account: self::CUSTOMER, destination: self::MERCHANT, destinationTag: $this->tag, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $drops],
            tx: ['TransactionType' => 'Payment', 'Account' => self::CUSTOMER, 'Destination' => self::MERCHANT, 'DestinationTag' => $this->tag, 'Amount' => $drops, 'hash' => $hash, 'ledger_index' => $ledger],
        )]);

        return $hash;
    }

    /**
     * An order refund of the payment as a user of the administration asks for it.
     *
     * @param array<string, mixed> $typed
     */
    private function refund(string $orderTransactionId, string $sourceHash, array $typed): Refund
    {
        $service = $this->getContainer()->get(OrderTransactionService::class);
        $orderTransaction = $service->getOrderTransactionById($orderTransactionId, Context::createDefaultContext());
        $this->assertInstanceOf(OrderTransactionEntity::class, $orderTransaction);
        $intent = $service->readPaymentIntent($orderTransaction);
        $this->assertInstanceOf(PaymentIntent::class, $intent);

        return $this->facade()->create($this->facade()->request($orderTransaction, $intent, 'refund.clerk', $typed + [
            'sourceHash' => $sourceHash,
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '10',
            'fiatAmount' => null,
            'everything' => false,
            'destination' => null,
            'destinationTag' => null,
            'destinationTagRepeat' => null,
            'ownWalletConfirmed' => true,
            'reason' => null,
        ]));
    }

    /** The merchant signs the refund's own request, in a ledger after the one it was created in. */
    private function paysAsAsked(Refund $refund): void
    {
        $this->node->validatedLedger += 10;
        $this->node->payment(
            self::hash('execution-' . $refund->id),
            self::MERCHANT,
            self::CUSTOMER,
            (string) (int) round((float) $refund->amount->value * 1_000_000),
            $this->node->validatedLedger - 5,
            invoiceId: $refund->reference
        );
    }

    /**
     * @return list<array<string, mixed>> the administration notifications whose message names $hash, as the database holds them now
     *
     * @phpstan-impure
     */
    private function notificationsNaming(string $hash): array
    {
        return $this->getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT * FROM `notification` WHERE `message` LIKE :hash',
            ['hash' => '%' . $hash . '%']
        );
    }

    private function stateOf(string $orderTransactionId): string
    {
        return (string) $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT s.`technical_name` FROM `order_transaction` t JOIN `state_machine_state` s ON s.`id` = t.`state_id` WHERE t.`id` = UNHEX(:id)',
            ['id' => $orderTransactionId]
        );
    }

    /**
     * @return array<string, mixed> the custom fields of the order transaction as the database holds them
     */
    private function customFieldsOf(string $orderTransactionId): array
    {
        $json = $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT `custom_fields` FROM `order_transaction` WHERE `id` = UNHEX(:id)',
            ['id' => $orderTransactionId]
        );

        return json_decode((string) $json, true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function hash(string $name): string
    {
        return strtoupper(hash('sha256', $name));
    }
}
