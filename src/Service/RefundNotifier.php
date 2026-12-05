<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Throwable;

/**
 * Tells the administration what about a refund should not go unseen, through
 * Shopware's own notifications (the bell in the administration) and the log.
 *
 * - **A finding:** a transaction of the paying account that concerns a
 *   refund and is not its execution (paid without the tag, in another
 *   amount, twice, after a cancellation, refused by the ledger). A finding
 *   is news exactly once: the core hands it out in the pass that found it
 *   and stores it on the refund, and a later pass does not name it again.
 *   So whoever gets a pass's result has to tell somebody, or the merchant
 *   learns of the finding only by opening that order. Told is everybody who
 *   may read orders.
 * - **A destination somebody entered:** a refund that does not go back to
 *   the account the payment came from goes where a user of the shop said.
 *   Whoever may change orders may enter one, so everybody who may change
 *   orders is told who did, for which order and where to.
 * - **A payment on an order with a refund:** while a refund of an order's
 *   money is open or executed, no payment sets the order to paid, because
 *   the sum it would settle with still contains the refunded money. The
 *   merchant decides what a payment is that arrives in that time, so
 *   everybody who may read orders is told of each one.
 *
 * The row is written to the `notification` entity directly: the service in
 * front of it lives in another namespace in Shopware 6.6 than in 6.7 and is
 * internal in both. It is written as the system, not as the user of the
 * request, who may read orders and nothing else. A shop without the
 * administration has no such entity; the log entry is what remains then.
 *
 * A notification that cannot be written never fails what it reports on: the
 * finding and the destination are stored on the refund either way.
 *
 * **A message is never longer than 255 characters.** Shopware 6.6.5 keeps a
 * notification's message in a field of that length and refuses a longer
 * one, and a refused notification is one nobody reads. An order number and
 * a login name are as long as the shop lets them be, so both are cut for
 * the message; the record and the log keep them whole. The account, the
 * tag, the finding and the hash are never cut.
 *
 * **A message is HTML, a name is not.** Shopware removes what looks like a
 * tag when it stores a message and shows the rest as HTML. A login name
 * such as `a<b` would take the rest of the sentence with it, the
 * destination included, so a name and a number are written as HTML text.
 */
class RefundNotifier
{
    /** Who may read orders may read what happened to an order's refund. */
    private const FINDING_PRIVILEGES = ['order:read'];

    /** Who may change orders may enter a destination, and sees who else did. */
    private const DESTINATION_PRIVILEGES = ['order:update'];

    /**
     * With these two, the longest message is 251 characters (a finding),
     * 248 (an entered destination with a tag of ten digits) or 231 (a
     * payment on an order with a refund).
     */
    private const MAX_ORDER_NUMBER_LENGTH = 24;
    private const MAX_USER_NAME_LENGTH = 64;

    /**
     * @param EntityRepository|null $notifications null in a shop without the administration
     */
    public function __construct(
        private readonly ?EntityRepository $notifications,
        private readonly EntityRepository $orderTransactions,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function finding(Refund $refund, RefundFinding $finding): void
    {
        $this->logger->warning('LedgerDirect: finding on a refund', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'network' => $refund->network,
            'order_transaction' => $refund->platformReference,
            'finding' => $finding->code,
            'hash' => $finding->hash,
            'result' => $finding->result,
        ]);

        $this->notify($refund, 'warning', self::FINDING_PRIVILEGES, static fn (?string $orderNumber): string => sprintf(
            'LedgerDirect: a transaction of the paying account concerns a refund%s and did not execute it (%s, %s). Open the order to see what happened.',
            $orderNumber === null ? '' : ' of order ' . self::fit($orderNumber, self::MAX_ORDER_NUMBER_LENGTH),
            $finding->code,
            $finding->hash
        ));
    }

    /**
     * A payment arrived on an order this refund holds. The order was not set
     * to paid by it, whether the payment would have settled it or not.
     *
     * @param string $hash the newest transaction that paid towards the order
     */
    public function paymentOnHeldOrder(Refund $refund, string $hash): void
    {
        $this->logger->warning('LedgerDirect: payment on an order with a refund, the order is not set to paid by itself', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'network' => $refund->network,
            'order_transaction' => $refund->platformReference,
            'hash' => $hash,
        ]);

        $this->notify($refund, 'warning', self::FINDING_PRIVILEGES, static fn (?string $orderNumber): string => sprintf(
            'LedgerDirect: a payment arrived%s, which has a refund. The order was not set to paid by itself (%s). Open the order to see what arrived.',
            $orderNumber === null ? ' for an order' : ' for order ' . self::fit($orderNumber, self::MAX_ORDER_NUMBER_LENGTH),
            $hash
        ));
    }

    /**
     * A refund was created to a destination a user entered. Nothing is told
     * for a refund back to the sender: that address is the ledger's.
     */
    public function destinationEntered(Refund $refund): void
    {
        if ($refund->destination->origin !== RefundDestination::ORIGIN_STATED) {
            return;
        }

        $this->logger->notice('LedgerDirect: refund created to an entered destination', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'network' => $refund->network,
            'order_transaction' => $refund->platformReference,
            'destination' => $refund->destination->account,
            'with_tag' => $refund->destination->tag !== null,
            'created_by' => $refund->createdBy,
        ]);

        $this->notify($refund, 'info', self::DESTINATION_PRIVILEGES, static fn (?string $orderNumber): string => sprintf(
            'LedgerDirect: %s created a refund%s to a destination entered by hand: %s, %s. It is not paid yet.',
            self::fit((string) $refund->createdBy, self::MAX_USER_NAME_LENGTH),
            $orderNumber === null ? '' : ' of order ' . self::fit($orderNumber, self::MAX_ORDER_NUMBER_LENGTH),
            $refund->destination->account,
            $refund->destination->tag === null ? 'without a destination tag' : 'destination tag ' . $refund->destination->tag
        ));
    }

    /**
     * One sentence, in English: a notification is stored once and shown as
     * stored, to every user in whatever language they work in. The details
     * are on the order.
     *
     * @param list<string> $privileges
     * @param callable(?string): string $message for the order's number, or null when the order is gone
     */
    private function notify(Refund $refund, string $status, array $privileges, callable $message): void
    {
        if ($this->notifications === null) {
            return;
        }

        // The system's context, source and scope: not the context of whoever asked.
        $context = Context::createCLIContext();

        try {
            $this->notifications->create([[
                'id' => Uuid::randomHex(),
                'status' => $status,
                'message' => $message($this->orderNumber($refund, $context)),
                'adminOnly' => false,
                'requiredPrivileges' => $privileges,
            ]], $context);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: a notification about a refund could not be written', [
                'refund' => $refund->id,
                'exception' => $error->getMessage(),
            ]);
        }
    }

    /**
     * The text as HTML, in at most $length characters: when it is longer,
     * as much of its beginning as fits, and "…". The length is that of what
     * is stored, so `<` counts as the four characters of `&lt;`.
     */
    private static function fit(string $text, int $length): string
    {
        $html = self::html($text);

        for ($keep = $length - 1; mb_strlen($html) > $length; --$keep) {
            $html = self::html(mb_substr($text, 0, $keep)) . '…';
        }

        return $html;
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The number the merchant knows the order by. Null when the order
     * transaction is gone or cannot be read; the notification is written
     * without it then, not left out.
     */
    private function orderNumber(Refund $refund, Context $context): ?string
    {
        if (!Uuid::isValid($refund->platformReference)) {
            return null;
        }

        $criteria = new Criteria([$refund->platformReference]);
        $criteria->addAssociation('order');

        try {
            $orderTransaction = $this->orderTransactions->search($criteria, $context)->getEntities()->first();
        } catch (Throwable $error) {
            $this->logger->warning('LedgerDirect: the order of a refund could not be read for its notification', [
                'refund' => $refund->id,
                'order_transaction' => $refund->platformReference,
                'exception' => $error->getMessage(),
            ]);

            return null;
        }

        return $orderTransaction instanceof OrderTransactionEntity ? $orderTransaction->getOrder()?->getOrderNumber() : null;
    }
}
