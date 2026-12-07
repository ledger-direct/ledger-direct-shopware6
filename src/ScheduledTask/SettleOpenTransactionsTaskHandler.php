<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\ScheduledTask;

use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Port\ShopwareConfigProvider;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * First the refunds: the paying account of every refund that is looked after is read, findings
 * are told and executed refunds booked (RefundFacade::lookAfterWatched()). Before the orders,
 * so that a refund found executed in this run is on its order before a payment is matched to it.
 *
 * Then the configured receiving account of every enabled chain is synced on every run, then one node
 * request per further receiving account and network of the open orders and of the orders with a
 * refund that is followed up, each once. Then the core looks for payments on those orders after
 * their refund and every finding is told (RefundFacade::lookForPaymentsAfter()): it reads the
 * transaction table only, so it comes after the sync. Then every open order is matched against the
 * local transaction table — not one sync per order. Unthrottled: this is the safety net on its own
 * schedule, the throttle is for the payment page that anyone can poll.
 *
 * Which further accounts to sync is read from the open orders themselves, not
 * only from the configuration: a shop with a test phase has orders on both networks,
 * and an order quoted against an earlier receiving address still has to
 * settle after the merchant changed it.
 */
#[AsMessageHandler(handles: SettleOpenTransactionsTask::class)]
final class SettleOpenTransactionsTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly PaymentStateService $paymentState,
        private readonly ShopwareConfigProvider $configProvider,
        private readonly RefundFacade $refunds,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $context = Context::createCLIContext();

        // Nothing in these throws: a refund that cannot be looked after must not keep an order from being settled.
        $refunds = $this->refunds->lookAfterWatched();
        $followedUp = $this->refunds->followedUpOrders($context);

        $transactions = $this->orderTransactionService->findOpenLedgerDirectTransactions($context);

        // The configured receiving account is synced on every run, open orders or not: a
        // payment on an order the merchant has already cancelled would otherwise never
        // reach the transaction table until some other order on the account happened to
        // trigger a sync. One node request.
        $accounts = [];
        foreach (PaymentMethodInstaller::supportedChains() as $chain) {
            $configuredAccount = $this->configProvider->getDestinationAccount($chain->chain);
            if ($configuredAccount !== '') {
                $configuredNetwork = $this->configProvider->getNetwork($chain->chain);
                $accounts[$chain->chain . '|' . $configuredNetwork . '|' . $configuredAccount] = [$chain->chain, $configuredAccount, $configuredNetwork];
            }
        }
        $matchable = [];

        /** @var OrderTransactionEntity $transaction */
        foreach ($transactions as $transaction) {
            $intent = $this->readIntent($transaction);

            if ($intent === null) {
                continue;
            }

            $accounts[$intent->chain . '|' . $intent->network . '|' . $intent->destinationAccount] = [$intent->chain, $intent->destinationAccount, $intent->network];
            $matchable[] = $transaction;
        }

        // A refunded order is closed and not among the open ones; its account is read all the same.
        foreach ($followedUp as $intent) {
            $accounts[$intent->chain . '|' . $intent->network . '|' . $intent->destinationAccount] = [$intent->chain, $intent->destinationAccount, $intent->network];
        }

        foreach ($accounts as [$chain, $account, $network]) {
            $this->orderTransactionService->syncLedger($chain, $account, $network, throttled: false);
        }

        $refunds['payments_after_refund'] = $this->refunds->lookForPaymentsAfter($followedUp);

        $settled = 0;

        foreach ($matchable as $transaction) {
            try {
                $after = $this->paymentState->matchAndApply($transaction, $context);
            } catch (Throwable $exception) {
                // One order must not stop the others; the next run retries it.
                $this->exceptionLogger->error('LedgerDirect: could not settle an open order transaction', [
                    'order_transaction_id' => $transaction->getId(),
                    'exception' => $exception->getMessage(),
                ]);

                continue;
            }

            if (PaymentStateService::stateOf($after) === OrderTransactionStates::STATE_PAID) {
                ++$settled;
            }
        }

        $this->exceptionLogger->info('LedgerDirect: scheduled settlement run', [
            'accounts_synced' => count($accounts),
            'checked' => count($matchable),
            'settled' => $settled,
            'refunds' => $refunds,
        ]);
    }

    private function readIntent(OrderTransactionEntity $transaction): ?\Hardcastle\LedgerDirect\Core\Payment\PaymentIntent
    {
        try {
            return $this->orderTransactionService->readPaymentIntent($transaction);
        } catch (Throwable $exception) {
            $this->exceptionLogger->error('LedgerDirect: open order transaction with an unreadable payment record skipped', [
                'order_transaction_id' => $transaction->getId(),
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
