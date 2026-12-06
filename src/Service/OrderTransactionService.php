<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Exception;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntentService;
use Hardcastle\LedgerDirect\Core\Stellar\PaymentIntentService as StellarPaymentIntentService;
use Hardcastle\LedgerDirect\Core\Stellar\StellarPayment;
use Hardcastle\LedgerDirect\Core\Stellar\SyncService as StellarSyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;

/**
 * The Shopware side of a LedgerDirect payment: loading order entities and
 * persisting the payment record on the order transaction.
 *
 * Everything about *what* is owed — exchange rate, requested amount,
 * destination tag, matching an on-ledger payment — comes from
 * hardcastle/ledger-direct-core and is not recomputed here.
 */
class OrderTransactionService
{
    /**
     * Storage key inside the order transaction's customFields. Not part of
     * the cross-plugin contract (the PaymentIntent it holds is), so it stays
     * as it was.
     */
    public const CUSTOM_FIELDS_KEY = 'ledger_direct';

    /**
     * Where the order transaction keeps a copy of its executed refunds, by
     * refund id. A key of its own beside the payment record's: that one is
     * replaced whole with every sync, this one with every booking, and
     * neither write touches the other's key.
     */
    public const REFUNDS_CUSTOM_FIELDS_KEY = 'ledger_direct_refunds';

    /** What syncLedger() did: asked the node and stored what it answered. */
    public const SYNC_DONE = 'synced';

    /** What syncLedger() did: nothing, the account was synced within the throttle's interval. */
    public const SYNC_THROTTLED = 'throttled';

    /** What syncLedger() did: asked the node and got no usable answer; the table is as it was. */
    public const SYNC_FAILED = 'failed';

    private EntityRepository $orderRepository;

    private EntityRepository $orderTransactionRepository;

    private EntityRepository $currencyRepository;

    private PaymentIntentService $xrplIntents;

    private SyncService $xrplSync;

    private StellarPaymentIntentService $stellarIntents;

    private StellarSyncService $stellarSync;

    private SyncThrottle $syncThrottle;

    private LoggerInterface $logger;

    private PaymentIntentService $xahauIntents;

    private SyncService $xahauSync;

    private SyncThrottle $xahauThrottle;

    /**
     * One intent service and one sync per chain; which pair serves an order
     * is decided by its payment method (a fresh quote) or by the chain the
     * stored intent names (everything after). Xahau's pair is the XRPL
     * classes again, built for that chain.
     *
     * The XRP Ledger and Stellar share a throttle: an `r…` and a `G…` never
     * collide. Xahau has one of its own, because the same `r…` address is
     * valid on the XRP Ledger too, and a sync there must not hold back
     * the one here.
     */
    public function __construct(
        EntityRepository $orderRepository,
        EntityRepository $orderTransactionRepository,
        EntityRepository $currencyRepository,
        PaymentIntentService $xrplIntents,
        SyncService $xrplSync,
        StellarPaymentIntentService $stellarIntents,
        StellarSyncService $stellarSync,
        SyncThrottle $syncThrottle,
        LoggerInterface $logger,
        PaymentIntentService $xahauIntents,
        SyncService $xahauSync,
        SyncThrottle $xahauThrottle
    ) {
        $this->orderRepository = $orderRepository;
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->currencyRepository = $currencyRepository;
        $this->xrplIntents = $xrplIntents;
        $this->xrplSync = $xrplSync;
        $this->stellarIntents = $stellarIntents;
        $this->stellarSync = $stellarSync;
        $this->syncThrottle = $syncThrottle;
        $this->logger = $logger;
        $this->xahauIntents = $xahauIntents;
        $this->xahauSync = $xahauSync;
        $this->xahauThrottle = $xahauThrottle;
    }

    /**
     * Retrieves an OrderTransaction (incl. its order and payment method) by ID.
     *
     * Needed since Shopware 6.7: the AbstractPaymentHandler receives only the
     * orderTransactionId via PaymentTransactionStruct, not the loaded entities.
     */
    public function getOrderTransactionById(string $orderTransactionId, Context $context): ?OrderTransactionEntity
    {
        $criteria = new Criteria([$orderTransactionId]);
        $criteria->addAssociation('order');
        $criteria->addAssociation('paymentMethod');
        // PaymentStateService decides on the loaded state; see there.
        $criteria->addAssociation('stateMachineState');

        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();

        return $orderTransaction instanceof OrderTransactionEntity ? $orderTransaction : null;
    }

    /**
     * Retrieves an order with its associated transactions and currency information.
     */
    public function getOrderWithTransactions(string $orderId, Context $context): ?OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('currency');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('transactions.stateMachineState');
        // prepareOrderTransaction() quotes by payment method.
        $criteria->addAssociation('transactions.paymentMethod');
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));

        $order = $this->orderRepository->search($criteria, $context)->getEntities()->first();

        return $order instanceof OrderEntity ? $order : null;
    }

    /**
     * Quotes the order in the asset its payment method stands for and stores
     * the resulting PaymentIntent on the order transaction.
     *
     * An intent already on the transaction is handed to the core so a repeated
     * attempt keeps its destination account and tag — the customer may already
     * be looking at those on the payment page, or have a payment in flight.
     *
     * @throws Exception
     */
    public function prepareOrderTransaction(
        OrderEntity $order,
        OrderTransactionEntity $orderTransaction,
        Context $context
    ): void {
        $paymentMethodId = $orderTransaction->getPaymentMethod()?->getId();
        $chainAndAsset = PaymentMethodInstaller::chainAndAssetFor($paymentMethodId);

        if ($chainAndAsset === null) {
            throw new Exception('Unsupported payment method: ' . (string) $paymentMethodId);
        }

        [$chain, $asset] = $chainAndAsset;

        $intent = $this->intentServiceFor($chain->chain)->quoteForOrder(
            $order->getAmountTotal(),
            $this->getQuoteCurrency($order, $context),
            $asset->code,
            $this->readReusablePaymentIntent($orderTransaction)
        );

        $this->persistPaymentIntent($orderTransaction, $intent, $context);
    }

    /**
     * Syncs the merchant's incoming payments on the order's chain and, when
     * they pay this order, records the settlement on the intent.
     *
     * What pays is the core's decision: every payment in the quoted asset on
     * the tag counts and they add up, so a top-up of a shortfall settles; a
     * payment in another asset is the fulfillment only while nothing in the
     * right one has arrived, so the page can say "wrong token". The intent
     * records the hash and ctid of the newest contributing transaction.
     *
     * @param bool $throttled skip the node request when this receiving
     *     account was synced within SyncThrottle's interval and match
     *     against what is stored locally — the payment page and the status
     *     endpoint pass true, the scheduled task never does: it is the
     *     safety net on its own schedule
     *
     * @return PaymentIntent|null the fulfilled intent, or null while nothing
     *     payable has arrived: no transaction on the tag yet, only ones that
     *     delivered nothing measurable (an EscrowCreate lands in the same
     *     table), or only ones in the other asset class — the core logs and
     *     skips those.
     * @throws Exception
     */
    public function syncOrderTransaction(
        OrderTransactionEntity $orderTransaction,
        Context $context,
        bool $throttled = false
    ): ?PaymentIntent {
        $intent = $this->readPaymentIntent($orderTransaction);

        if ($intent === null) {
            return null;
        }

        $this->syncLedger($intent->chain, $intent->destinationAccount, $intent->network, $throttled);

        return $this->matchOrderTransaction($orderTransaction, $context);
    }

    /**
     * The "match" half of syncOrderTransaction(): what the local
     * transaction table holds for this order's tag, and whether it pays.
     * The scheduled task syncs each receiving account once and then
     * matches every open order against the table — one node request per
     * account, not one per order.
     *
     * @return PaymentIntent|null as syncOrderTransaction()
     */
    public function matchOrderTransaction(OrderTransactionEntity $orderTransaction, Context $context): ?PaymentIntent
    {
        $intent = $this->readPaymentIntent($orderTransaction);

        if ($intent === null) {
            return null;
        }

        $fulfilledIntent = $this->syncFor($intent->chain)->findFulfillmentFor($intent)?->applyTo($intent);

        if ($fulfilledIntent === null) {
            return null;
        }

        $this->persistPaymentIntent($orderTransaction, $fulfilledIntent, $context);

        return $fulfilledIntent;
    }

    /**
     * Everything the local table holds on the intent's receiving account
     * and tag (memo id on Stellar), newest first. For showing what arrived,
     * not for deciding what pays; that stays findFulfillmentFor()'s job.
     *
     * Only rows of the intent's network: the same account and tag exist on
     * testnet and mainnet, and test money must not be listed under a real
     * order. The core skips them the same way when it matches.
     *
     * Reads the table and nothing else. No ledger sync is started here;
     * what the payment page, the status endpoint and the scheduled task
     * have synced is what is found.
     *
     * @return list<XrplTransaction|StellarPayment>
     * @throws Exception
     */
    public function findReceivedPayments(PaymentIntent $intent): array
    {
        $sync = $this->syncFor($intent->chain);

        $stored = $sync instanceof StellarSyncService
            ? $sync->findPayments($intent->destinationAccount, (string) $intent->destinationTag)
            : $sync->findTransactions($intent->destinationAccount, $intent->destinationTag);

        return array_values(array_filter(
            $stored,
            static fn (XrplTransaction|StellarPayment $payment): bool => $payment->network === $intent->network
        ));
    }

    /**
     * Pulls the account's transactions from the ledger into the local table.
     *
     * Throttled per receiving account and network, not per order: the sync
     * fetches the whole account in one go and matching afterwards is local,
     * so ten waiting customers inside one window cost one node request. The
     * mark is set before the request, not after a successful one — a node
     * that is down must not be hit harder than one that answers.
     *
     * A failed sync is logged, not thrown: the checkout must not go down
     * with the node, and matching still runs against what is stored.
     *
     * @return self::SYNC_* what happened, for a caller that has to say
     *     whether what is stored is current (the administration's refresh);
     *     the payment page and the scheduled task do not look at it
     */
    public function syncLedger(string $chain, string $destinationAccount, string $network, bool $throttled): string
    {
        if ($throttled) {
            $throttle = $chain === ChainCatalog::XAHAU ? $this->xahauThrottle : $this->syncThrottle;

            if (!$throttle->shouldSync($network, $destinationAccount)) {
                return self::SYNC_THROTTLED;
            }

            $throttle->markSynced($network, $destinationAccount);
        }

        try {
            $this->syncFor($chain)->sync($destinationAccount, $network);

            // One line per node request, at debug level: it is what shows whether the
            // throttle holds — two status calls inside the window must leave one line.
            $this->logger->debug('LedgerDirect: ledger synced', [
                'chain' => $chain,
                'destination_account' => $destinationAccount,
                'network' => $network,
                'throttled' => $throttled,
            ]);

            return self::SYNC_DONE;
        } catch (Exception $exception) {
            $this->logger->error('LedgerDirect: ledger sync failed, matching against stored transactions', [
                'chain' => $chain,
                'destination_account' => $destinationAccount,
                'network' => $network,
                'exception' => $exception->getMessage(),
            ]);

            return self::SYNC_FAILED;
        }
    }

    private function intentServiceFor(string $chain): PaymentIntentService|StellarPaymentIntentService
    {
        return match ($chain) {
            ChainCatalog::XRPL => $this->xrplIntents,
            ChainCatalog::STELLAR => $this->stellarIntents,
            ChainCatalog::XAHAU => $this->xahauIntents,
            // The installer only creates methods for chains in HANDLER_BY_CHAIN,
            // so this is a wiring mistake, not a merchant's configuration.
            default => throw new Exception('No payment services for chain ' . $chain),
        };
    }

    private function syncFor(string $chain): SyncService|StellarSyncService
    {
        return match ($chain) {
            ChainCatalog::XRPL => $this->xrplSync,
            ChainCatalog::STELLAR => $this->stellarSync,
            ChainCatalog::XAHAU => $this->xahauSync,
            default => throw new Exception('No payment services for chain ' . $chain),
        };
    }

    /**
     * Every LedgerDirect order transaction that still waits for money on
     * the ledger — what the scheduled task works through. Oldest first, so
     * a backlog is settled in the order it was placed.
     */
    public function findOpenLedgerDirectTransactions(Context $context, int $limit = 500): OrderTransactionCollection
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('paymentMethodId', PaymentMethodInstaller::paymentMethodIds()));
        $criteria->addFilter(new EqualsAnyFilter('stateMachineState.technicalName', PaymentStateService::OPEN_STATES));
        $criteria->addAssociation('stateMachineState');
        $criteria->addSorting(new FieldSorting('createdAt'));
        $criteria->setLimit($limit);

        /** @var OrderTransactionCollection $transactions */
        $transactions = $this->orderTransactionRepository->search($criteria, $context)->getEntities();

        return $transactions;
    }

    /**
     * The payment record stored on an order transaction, or null when the
     * order was never prepared for XRPL.
     *
     * Throws on a record that is not a readable schema v1 PaymentIntent —
     * see the retrofit notes: the plugin was never released, so there is no
     * legacy format to keep reading, and quietly ignoring an unreadable
     * record would hide a real problem behind an "unpaid" order.
     *
     * Unreadable is always an InvalidArgumentException, which is what every
     * caller handles. The core checks that the fields are there, not their
     * types, and hands a stored value straight to a typed constructor: a null
     * or a text where it wants an int is a TypeError there (core 0.12).
     */
    public function readPaymentIntent(OrderTransactionEntity $orderTransaction): ?PaymentIntent
    {
        $paymentIntentData = ($orderTransaction->getCustomFields() ?? [])[self::CUSTOM_FIELDS_KEY] ?? null;

        if (!is_array($paymentIntentData)) {
            return null;
        }

        try {
            return PaymentIntent::fromArray($paymentIntentData);
        } catch (\TypeError $error) {
            throw new InvalidArgumentException('Unreadable payment record: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * Like readPaymentIntent(), but for the quoting path, where an
     * unreadable record simply means "quote from scratch" — the customer is
     * about to be given a fresh destination tag and amount anyway.
     *
     * Not a record of the wrong types: its account and tag may be intact and
     * already paid to, and a refreshed quote keeps them (core INVARIANTS.md,
     * resolveDestination()). Quoting over it would leave such a payment
     * without its order, so the checkout stops on it, as it always did.
     */
    private function readReusablePaymentIntent(OrderTransactionEntity $orderTransaction): ?PaymentIntent
    {
        try {
            return $this->readPaymentIntent($orderTransaction);
        } catch (InvalidArgumentException $error) {
            if ($error->getPrevious() instanceof \TypeError) {
                throw $error;
            }

            return null;
        }
    }

    /**
     * Writes the intent to the order transaction, replacing any previous one
     * wholesale so no field of an older record can survive underneath.
     *
     * Only the record's own key is written. Shopware sets each key of the
     * custom fields it is given and leaves the others as they are stored, so
     * what else is on the transaction is not written back from this entity,
     * which was loaded before the ledger was asked and may be seconds old:
     * the copy of the refunds would be put back as it was then, without a
     * refund booked meanwhile.
     */
    private function persistPaymentIntent(
        OrderTransactionEntity $orderTransaction,
        PaymentIntent $intent,
        Context $context
    ): void {
        $record = $intent->toArray();

        $orderTransaction->setCustomFields([self::CUSTOM_FIELDS_KEY => $record] + ($orderTransaction->getCustomFields() ?? []));

        $this->orderTransactionRepository->upsert([
            [
                'id' => $orderTransaction->getId(),
                'customFields' => [self::CUSTOM_FIELDS_KEY => $record],
            ],
        ], $context);
    }

    /**
     * Writes the copy of the transaction's executed refunds, whole, under its
     * own key; the payment record beside it is not touched.
     *
     * @param array<string, array<string, mixed>> $refunds by refund id, see RefundBooking
     */
    public function persistRefundCopy(OrderTransactionEntity $orderTransaction, array $refunds, Context $context): void
    {
        $orderTransaction->setCustomFields([self::REFUNDS_CUSTOM_FIELDS_KEY => $refunds] + ($orderTransaction->getCustomFields() ?? []));

        $this->orderTransactionRepository->upsert([
            [
                'id' => $orderTransaction->getId(),
                'customFields' => [self::REFUNDS_CUSTOM_FIELDS_KEY => $refunds],
            ],
        ], $context);
    }

    /**
     * @throws Exception
     */
    private function getQuoteCurrency(OrderEntity $order, Context $context): string
    {
        $currency = $this->currencyRepository
            ->search(new Criteria([$order->getCurrencyId()]), $context)
            ->getEntities()
            ->first();

        if (!$currency instanceof CurrencyEntity) {
            throw new Exception('Currency not found for order ' . $order->getId());
        }

        return $currency->getIsoCode();
    }
}
