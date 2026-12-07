<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock;

use Hardcastle\LedgerDirect\Service\TransactionStateMachine;
use Mockery;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * The plugin's way to paid, for tests that are about which state a payment
 * calls for rather than about the state machine: over a state machine that
 * offers what Shopware 6.7 offers from every state that waits for money,
 * `paid` to paid and `paid_partially` to paid (partially).
 *
 * Each move is reported to the test's OrderTransactionStateHandler mock as
 * a call of the handler's method for that state, `paid()` or
 * `paidPartially()`: the plugin set the states through the handler before,
 * and these tests say "the transaction was set to paid" that way. The
 * plugin itself goes through the state machine.
 *
 * TransactionStateMachineTest checks the choice of the transition, and the
 * integration test PaymentStateTransitionsTest the shop's own state machine
 * on 6.6 and 6.7.
 */
final class PaymentTransitions
{
    public const SHOPWARE_67 = ['paid' => 'paid', 'paid_partially' => 'paid_partially'];

    /**
     * @param array<string, string> $offered action => the state it leads to,
     *     from whatever state the order transaction is in
     */
    public static function over(OrderTransactionStateHandler $stateHandler, array $offered = self::SHOPWARE_67): TransactionStateMachine
    {
        /** @var StateMachineRegistry&Mockery\MockInterface $stateMachine */
        $stateMachine = Mockery::mock(StateMachineRegistry::class);
        $stateMachine->shouldReceive('getAvailableTransitions')->andReturn(self::transitions($offered));
        $stateMachine->shouldReceive('transition')->andReturnUsing(
            static function (Transition $transition, Context $context) use ($stateHandler, $offered): StateMachineStateCollection {
                $method = $offered[$transition->getTransitionName()] === 'paid' ? 'paid' : 'paidPartially';
                self::report($stateHandler, $method, $transition->getEntityId(), $context);

                return new StateMachineStateCollection();
            }
        );

        return new TransactionStateMachine($stateMachine);
    }

    /**
     * By name: `paidPartially()` is a method of 6.7's handler only, and the
     * test's mock answers it on 6.6 as well.
     */
    private static function report(OrderTransactionStateHandler $stateHandler, string $method, string $orderTransactionId, Context $context): void
    {
        $stateHandler->{$method}($orderTransactionId, $context);
    }

    /**
     * @param array<string, string> $offered action => the state it leads to
     *
     * @return list<StateMachineTransitionEntity> sorted by action, as Shopware's registry lists them
     */
    public static function transitions(array $offered): array
    {
        ksort($offered);
        $transitions = [];

        foreach ($offered as $action => $state) {
            $to = new StateMachineStateEntity();
            $to->setTechnicalName($state);

            $transition = new StateMachineTransitionEntity();
            $transition->setActionName($action);
            $transition->setToStateMachineState($to);
            $transitions[] = $transition;
        }

        return $transitions;
    }
}
