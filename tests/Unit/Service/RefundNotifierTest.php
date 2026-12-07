<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;

/**
 * A finding on a refund is told once, by whoever made the pass that found
 * it. What must hold whatever the shop is like: it is in the log, and a
 * notification that cannot be written fails nothing.
 */
class RefundNotifierTest extends TestCase
{
    private const ORDER_TRANSACTION = '0190c1d8a0e24c2b9c1e1a7b1d2e3f51';

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testAFindingIsWrittenForEverybodyWhoMayReadOrders(): void
    {
        $written = [];
        $scopes = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows, Context $context) use (&$written, &$scopes): EntityWrittenContainerEvent {
            array_push($written, ...$rows);
            $scopes[] = $context->getScope();

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        (new RefundNotifier($notifications, $this->orderTransactions('10042'), $this->logger))->finding($this->refund(), $this->finding());

        $this->assertCount(1, $written);
        $this->assertSame('warning', $written[0]['status']);
        $this->assertSame(['order:read'], $written[0]['requiredPrivileges']);
        $this->assertFalse($written[0]['adminOnly']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $written[0]['id']);
        $this->assertStringContainsString('order 10042', $written[0]['message']);
        $this->assertStringContainsString(RefundFinding::TAG_MISMATCH, $written[0]['message']);
        $this->assertStringContainsString(str_repeat('C', 64), $written[0]['message']);
        $this->assertSame([Context::SYSTEM_SCOPE], $scopes, 'written as the system: whoever looked may read orders and nothing else');

        $this->assertSame(1, $this->logger->count(), 'the finding, and no complaint about the notification');
        $this->assertSame('warning', $this->logger->records()[0]['level']);
        $this->assertSame(RefundFinding::TAG_MISMATCH, $this->logger->records()[0]['context']['finding']);
    }

    public function testAnEnteredDestinationIsToldToEverybodyWhoMayChangeOrders(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $notifier = new RefundNotifier($notifications, $this->orderTransactions('10042'), $this->logger);

        $notifier->destinationEntered($this->refund());

        $this->assertCount(1, $written);
        $this->assertSame(['order:update'], $written[0]['requiredPrivileges']);
        $this->assertSame(
            "LedgerDirect: m.jansen created a refund of order 10042 to a destination entered by hand: rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk, destination tag 12345. It is not paid yet.",
            $written[0]['message']
        );

        $withoutTag = Refund::request(
            id: str_repeat('b', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION, sourceHash: str_repeat('A', 64), serial: 2,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rB2CxqjRjUkbebPZ6MgnXEaoSUFrmfsC9', null, RefundDestination::ORIGIN_STATED, RefundDestination::ATTESTATION_OWN_WALLET),
            amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: 'm.jansen',
        );
        $notifier->destinationEntered($withoutTag);

        $this->assertCount(2, $written);
        $this->assertStringContainsString('rB2CxqjRjUkbebPZ6MgnXEaoSUFrmfsC9, without a destination tag', $written[1]['message']);
    }

    /**
     * Shopware 6.6.5 refuses a notification whose message is longer than
     * 255 characters, and the notifier would only log that. An order number
     * and a login name can be as long as the shop lets them be: they are
     * cut, and what says where the money goes and which transaction it is
     * about is not.
     */
    public function testAMessageIsNeverLongerThanShopwareStoresIt(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $orderNumber = str_repeat('N', 64);
        $notifier = new RefundNotifier($notifications, $this->orderTransactions($orderNumber), $this->logger);

        // The findings of the paying account; the customer's payment after a refund has a sentence of its own.
        $ofTheAccount = array_values(array_diff(RefundFinding::CODES, [RefundFinding::PAYMENT_AFTER_REFUND]));

        foreach ($ofTheAccount as $code) {
            $notifier->finding($this->refund(), $this->finding($code));
        }

        $this->assertCount(\count($ofTheAccount), $written);

        foreach ($written as $index => $row) {
            $this->assertLessThanOrEqual(255, mb_strlen($row['message']), $ofTheAccount[$index]);
            $this->assertStringContainsString(' of order ' . str_repeat('N', 23) . '… and', $row['message']);
            $this->assertStringContainsString('(' . $ofTheAccount[$index] . ', ' . str_repeat('C', 64) . ')', $row['message']);
            $this->assertStringEndsWith('Open the order to see what happened.', $row['message']);
        }

        $account = 'r' . str_repeat('D', 34);
        $name = str_repeat('ü', intdiv(Refund::MAX_CREATED_BY_LENGTH, 2));
        $notifier->destinationEntered(Refund::request(
            id: str_repeat('b', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION, sourceHash: str_repeat('A', 64), serial: 2,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination($account, 4294967295, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: $name,
        ));

        $message = $written[\count($ofTheAccount)]['message'];
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringStartsWith('LedgerDirect: ' . str_repeat('ü', 63) . '… created a refund of order ' . str_repeat('N', 23) . '… to', $message);
        $this->assertStringEndsWith($account . ', destination tag 4294967295. It is not paid yet.', $message);

        $this->assertSame([], array_filter($this->logger->records(), static fn (array $record): bool => $record['level'] === 'error'));
    }

    /**
     * Shopware removes what looks like a tag when it stores a message and
     * shows the rest as HTML. A name with `<` in it must not take the rest
     * of the sentence with it, and one with `&` must read as it was typed.
     */
    public function testANameAndANumberAreWrittenAsTextNotAsHtml(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $notifier = new RefundNotifier($notifications, $this->orderTransactions('A<1&2'), $this->logger);
        $by = static fn (string $name): Refund => Refund::request(
            id: str_repeat('b', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION, sourceHash: str_repeat('A', 64), serial: 2,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', 12345, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: $name,
        );

        $notifier->destinationEntered($by('Ann <a href="x">\'s & co'));
        $notifier->finding($this->refund(), $this->finding());

        $this->assertSame(
            'LedgerDirect: Ann &lt;a href=&quot;x&quot;&gt;&#039;s &amp; co created a refund of order A&lt;1&amp;2 to a destination entered by hand: rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk, destination tag 12345. It is not paid yet.',
            $written[0]['message']
        );
        $this->assertSame($written[0]['message'], strip_tags($written[0]['message']), 'nothing in it that Shopware would remove');
        $this->assertStringContainsString(' of order A&lt;1&amp;2 and', $written[1]['message']);

        // The limit is that of what is stored: 64 characters hold fifteen "<" and the "…".
        $notifier->destinationEntered($by(str_repeat('<', Refund::MAX_CREATED_BY_LENGTH)));

        $this->assertLessThanOrEqual(255, mb_strlen($written[2]['message']));
        $this->assertStringStartsWith('LedgerDirect: ' . str_repeat('&lt;', 15) . '… created a refund', $written[2]['message']);
        $this->assertStringEndsWith('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk, destination tag 12345. It is not paid yet.', $written[2]['message']);
    }

    /** A name and a number that fit are told as they are, to the last character. */
    public function testWhatFitsIsNotCut(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $orderNumber = str_repeat('N', 24);
        $name = str_repeat('u', 64);
        $notifier = new RefundNotifier($notifications, $this->orderTransactions($orderNumber), $this->logger);

        $notifier->finding($this->refund(), $this->finding());
        $notifier->destinationEntered(Refund::request(
            id: str_repeat('b', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION, sourceHash: str_repeat('A', 64), serial: 2,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', null, RefundDestination::ORIGIN_STATED, RefundDestination::ATTESTATION_OWN_WALLET),
            amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: $name,
        ));

        $this->assertStringContainsString(' of order ' . $orderNumber . ' and', $written[0]['message']);
        $this->assertStringStartsWith('LedgerDirect: ' . $name . ' created a refund of order ' . $orderNumber . ' to', $written[1]['message']);
    }

    /** The order transaction is gone: the finding is still told, without a number. */
    public function testAFindingOnARefundWhoseOrderIsGoneIsStillTold(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        (new RefundNotifier($notifications, $this->orderTransactions(null), $this->logger))->finding($this->refund(), $this->finding());

        $this->assertCount(1, $written);
        $this->assertStringNotContainsString('of order', $written[0]['message']);
        $this->assertStringContainsString(RefundFinding::TAG_MISMATCH, $written[0]['message']);
    }

    /** A shop without the administration has no notifications. The log entry is what remains. */
    public function testWithoutNotificationsTheLogEntryRemains(): void
    {
        $orderTransactions = $this->createMock(EntityRepository::class);
        $orderTransactions->expects($this->never())->method('search');

        (new RefundNotifier(null, $orderTransactions, $this->logger))->finding($this->refund(), $this->finding());

        $this->assertSame(1, $this->logger->count());
        $this->assertSame('LedgerDirect: finding on a refund', $this->logger->records()[0]['message']);
    }

    /**
     * The finding is stored on the refund by then. A notification that
     * cannot be written must not fail the request or the pass that found it.
     */
    public function testANotificationThatCannotBeWrittenFailsNothing(): void
    {
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willThrowException(new \RuntimeException('The table is locked.'));

        (new RefundNotifier($notifications, $this->orderTransactions('10042'), $this->logger))->finding($this->refund(), $this->finding());

        $this->assertSame(['warning', 'error'], array_column($this->logger->records(), 'level'));
        $this->assertSame('The table is locked.', $this->logger->records()[1]['context']['exception']);
    }

    /**
     * A payment of the customer on the order after its refund is a finding
     * like the others, told to whoever may read orders and logged. Its
     * sentence is its own: the transaction did not come from the paying
     * account, and nothing in it executed or missed the refund.
     */
    public function testAPaymentAfterARefundIsToldAsTheCustomersPayment(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        (new RefundNotifier($notifications, $this->orderTransactions('10042'), $this->logger))
            ->finding($this->refund(), $this->finding(RefundFinding::PAYMENT_AFTER_REFUND));

        $this->assertCount(1, $written);
        $this->assertSame('warning', $written[0]['status']);
        $this->assertSame(['order:read'], $written[0]['requiredPrivileges']);
        $this->assertSame(
            'LedgerDirect: a payment arrived for order 10042 after a refund of its money was created (payment_after_refund, ' . str_repeat('C', 64) . '). Open the order to see what arrived.',
            $written[0]['message']
        );
        $this->assertSame('warning', $this->logger->records()[0]['level']);
        $this->assertSame(RefundFinding::PAYMENT_AFTER_REFUND, $this->logger->records()[0]['context']['finding']);
        $this->assertSame(self::ORDER_TRANSACTION, $this->logger->records()[0]['context']['order_transaction']);
    }

    public function testThatMessageFitsToo(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $after = $this->finding(RefundFinding::PAYMENT_AFTER_REFUND);

        (new RefundNotifier($notifications, $this->orderTransactions(str_repeat('<', 64)), $this->logger))->finding($this->refund(), $after);
        (new RefundNotifier($notifications, $this->orderTransactions(null), $this->logger))->finding($this->refund(), $after);

        $this->assertLessThanOrEqual(255, mb_strlen($written[0]['message']));
        $this->assertStringContainsString(' for order ' . str_repeat('&lt;', 5) . '… after', $written[0]['message'], 'cut to what is stored, and written as text');
        $this->assertStringStartsWith('LedgerDirect: a payment arrived for an order after a refund of its money was created', $written[1]['message']);
    }

    /**
     * The order's number is a help in the message, not what the message is
     * for. When it cannot be read, the notification is written without it.
     */
    public function testAnOrderThatCannotBeReadDoesNotKeepTheNotificationBack(): void
    {
        $written = [];
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows) use (&$written): EntityWrittenContainerEvent {
            array_push($written, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $orderTransactions = $this->createStub(EntityRepository::class);
        $orderTransactions->method('search')->willThrowException(new \RuntimeException('The order could not be read.'));
        $notifier = new RefundNotifier($notifications, $orderTransactions, $this->logger);

        $notifier->finding($this->refund(), $this->finding());
        $notifier->destinationEntered($this->refund());

        $this->assertCount(2, $written);
        $this->assertStringContainsString('concerns a refund and did not execute it (' . RefundFinding::TAG_MISMATCH . ', ' . str_repeat('C', 64) . ')', $written[0]['message']);
        $this->assertStringContainsString('m.jansen created a refund to a destination entered by hand: rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk, destination tag 12345', $written[1]['message']);
        $this->assertSame(['warning', 'warning', 'notice', 'warning'], array_column($this->logger->records(), 'level'), 'each is logged, and so is each lookup that failed; no notification failed');
        $this->assertSame('The order could not be read.', $this->logger->records()[1]['context']['exception']);
    }

    private function orderTransactions(?string $orderNumber): EntityRepository
    {
        $found = [];

        if ($orderNumber !== null) {
            $order = new OrderEntity();
            $order->setId('0190c1d8a0e24c2b9c1e1a7b1d2e3f50');
            $order->setOrderNumber($orderNumber);

            $orderTransaction = new OrderTransactionEntity();
            $orderTransaction->setId(self::ORDER_TRANSACTION);
            $orderTransaction->setUniqueIdentifier(self::ORDER_TRANSACTION);
            $orderTransaction->setOrder($order);
            $found[] = $orderTransaction;
        }

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order_transaction',
            \count($found),
            new OrderTransactionCollection($found),
            null,
            new Criteria(),
            Context::createDefaultContext()
        ));

        return $repository;
    }

    private function refund(): Refund
    {
        return Refund::request(
            id: str_repeat('a', 32),
            chain: 'XRPL',
            network: 'testnet',
            purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION,
            sourceHash: str_repeat('A', 64),
            serial: 1,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', 12345, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('10'),
            reference: str_repeat('B', 64),
            createdAt: 1_800_000_000,
            createdLedger: 2000,
            createdBy: 'm.jansen',
        );
    }

    /** The refund's payment went out without its tag. */
    private function finding(string $code = RefundFinding::TAG_MISMATCH): RefundFinding
    {
        return new RefundFinding(
            $code,
            str_repeat('C', 64),
            2010,
            'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk',
            null,
            LedgerAmount::native('10'),
            'tesSUCCESS',
            'Payment',
            1_800_000_100,
        );
    }
}
