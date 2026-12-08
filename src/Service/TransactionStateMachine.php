<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * Moves an order transaction to "paid" or "paid (partially)" by a transition
 * the state machine has from the state the transaction is in.
 *
 * Shopware 6.6 and 6.7 differ here. On 6.7 every state that waits for money
 * goes to paid by `paid` and to paid (partially) by `paid_partially`. On 6.6
 * those two exist from open, in progress and unconfirmed only; from paid
 * (partially) and reminded the way is `pay` and `pay_partially`. And
 * OrderTransactionStateHandler::paidPartially() exists on 6.7 only (6.6 has
 * `payPartially()`, which 6.7 deprecates). So neither the handler nor a
 * fixed action name serves both versions: which transitions exist is asked
 * of the state machine, not kept as a list here, because they differ between
 * versions and a shop can add its own.
 *
 * Of several transitions to the same state, the one named like the state is
 * taken, as Shopware's handler names it; otherwise the first the state
 * machine lists.
 *
 * Only from the states the caller names. The state machine answers for the
 * state the transaction is in now, which is not always the one the caller
 * loaded: a merchant may have cancelled it meanwhile, and Shopware goes to
 * paid from cancelled, failed and chargeback as well. A transition whose
 * from-state is not loaded is not taken.
 */
class TransactionStateMachine
{
    private const PAYMENT_STATES = [
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
    ];

    public function __construct(private readonly StateMachineRegistry $stateMachine)
    {
    }

    /**
     * @param string $state OrderTransactionStates::STATE_PAID or STATE_PARTIALLY_PAID
     * @param list<string> $fromStates the states the transaction may be moved from
     *
     * @return string|null the action that took the transaction there, or null
     *     when the state machine has no transition there from its state, or
     *     its state is not one of $fromStates
     */
    public function moveTo(string $orderTransactionId, string $state, array $fromStates, Context $context): ?string
    {
        if (!in_array($state, self::PAYMENT_STATES, true)) {
            throw new \InvalidArgumentException('A payment moves an order transaction to paid or paid_partially, not to ' . $state);
        }

        $actions = $this->actionsTo($orderTransactionId, $state, $fromStates, $context);
        $action = in_array($state, $actions, true) ? $state : ($actions[0] ?? null);

        if ($action !== null) {
            $this->stateMachine->transition(
                new Transition(OrderTransactionDefinition::ENTITY_NAME, $orderTransactionId, $action, 'stateId'),
                $context
            );
        }

        return $action;
    }

    /**
     * The actions of the transitions from the transaction's current state
     * that end in the given one, in the state machine's order (by action);
     * none when the current state is not one of $fromStates.
     *
     * @param list<string> $fromStates
     *
     * @return list<string>
     */
    private function actionsTo(string $orderTransactionId, string $state, array $fromStates, Context $context): array
    {
        $available = $this->stateMachine->getAvailableTransitions(
            OrderTransactionDefinition::ENTITY_NAME,
            $orderTransactionId,
            'stateId',
            $context
        );

        $actions = [];

        foreach ($available as $transition) {
            $from = $transition->getFromStateMachineState()?->getTechnicalName();

            if ($from === null || !in_array($from, $fromStates, true)) {
                continue;
            }

            if ($transition->getToStateMachineState()?->getTechnicalName() === $state) {
                $actions[] = $transition->getActionName();
            }
        }

        return $actions;
    }
}
