<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Service\TransactionStateMachine;
use Hardcastle\LedgerDirect\Tests\Mock\PaymentTransitions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * The way to paid is the one the state machine has from the transaction's
 * state. The transitions below are the ones Shopware 6.6.10.32 and
 * 6.7.16.1 have from each state a payment can set to paid, as their
 * databases list them; the integration test PaymentStateTransitionsTest asks
 * the shop's own state machine the same.
 */
class TransactionStateMachineTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const TX_ID = 'order-transaction-id';

    private const SHOPWARE_66 = [
        'open' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'do_pay' => 'in_progress', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'pay' => 'paid', 'pay_partially' => 'paid_partially', 'process_unconfirmed' => 'unconfirmed', 'remind' => 'reminded'],
        'in_progress' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'pay_partially' => 'paid_partially', 'reopen' => 'open'],
        'unconfirmed' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'reopen' => 'open'],
        'paid_partially' => ['cancel' => 'cancelled', 'chargeback' => 'chargeback', 'do_pay' => 'in_progress', 'pay' => 'paid', 'process_unconfirmed' => 'unconfirmed', 'refund' => 'refunded', 'refund_partially' => 'refunded_partially', 'remind' => 'reminded', 'reopen' => 'open'],
        'reminded' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'do_pay' => 'in_progress', 'pay' => 'paid', 'pay_partially' => 'paid_partially', 'process_unconfirmed' => 'unconfirmed', 'reopen' => 'open'],
    ];

    private const SHOPWARE_67 = [
        'open' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'process' => 'in_progress', 'process_unconfirmed' => 'unconfirmed', 'remind' => 'reminded'],
        'in_progress' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'reopen' => 'open'],
        'unconfirmed' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'fail' => 'failed', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'process' => 'in_progress', 'reopen' => 'open'],
        'paid_partially' => ['cancel' => 'cancelled', 'chargeback' => 'chargeback', 'paid' => 'paid', 'process' => 'in_progress', 'process_unconfirmed' => 'unconfirmed', 'refund' => 'refunded', 'refund_partially' => 'refunded_partially', 'remind' => 'reminded', 'reopen' => 'open'],
        'reminded' => ['authorize' => 'authorized', 'cancel' => 'cancelled', 'paid' => 'paid', 'paid_partially' => 'paid_partially', 'process' => 'in_progress', 'process_unconfirmed' => 'unconfirmed', 'reopen' => 'open'],
    ];

    /**
     * The transition named like the state where there is one, the other
     * transition to the same state where there is not, nothing where none
     * leads there.
     *
     * @param array<string, string> $offered
     */
    #[DataProvider('versions')]
    public function testThePaymentStateIsReachedByTheTransitionTheStateMachineHas(array $offered, string $target, ?string $expected): void
    {
        $context = Context::createDefaultContext();
        /** @var StateMachineRegistry&Mockery\MockInterface $stateMachine */
        $stateMachine = Mockery::mock(StateMachineRegistry::class);
        $stateMachine->shouldReceive('getAvailableTransitions')
            ->once()
            ->with('order_transaction', self::TX_ID, 'stateId', $context)
            ->andReturn(PaymentTransitions::transitions($offered));
        $stateMachine->shouldReceive('transition')
            ->times($expected === null ? 0 : 1)
            ->with(Mockery::on(static fn (Transition $transition): bool => $transition->getEntityName() === 'order_transaction'
                && $transition->getEntityId() === self::TX_ID
                && $transition->getTransitionName() === $expected
                && $transition->getStateFieldName() === 'stateId'), $context)
            ->andReturn(new StateMachineStateCollection());

        $this->assertSame($expected, (new TransactionStateMachine($stateMachine))->moveTo(self::TX_ID, $target, $context));
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string, 2: string|null}>
     */
    public static function versions(): iterable
    {
        $expected = [
            '6.6' => [
                'open' => ['paid', 'paid_partially'],
                'in_progress' => ['paid', 'paid_partially'],
                'unconfirmed' => ['paid', 'paid_partially'],
                'paid_partially' => ['pay', null],
                'reminded' => ['pay', 'pay_partially'],
            ],
            '6.7' => [
                'open' => ['paid', 'paid_partially'],
                'in_progress' => ['paid', 'paid_partially'],
                'unconfirmed' => ['paid', 'paid_partially'],
                'paid_partially' => ['paid', null],
                'reminded' => ['paid', 'paid_partially'],
            ],
        ];

        foreach (['6.6' => self::SHOPWARE_66, '6.7' => self::SHOPWARE_67] as $version => $states) {
            foreach ($states as $from => $offered) {
                foreach (['paid', 'paid_partially'] as $i => $target) {
                    yield "Shopware {$version}, {$from} to {$target}" => [$offered, $target, $expected[$version][$from][$i]];
                }
            }
        }
    }

    /**
     * A transition a shop added, listed before Shopware's own: Shopware's,
     * named like the state, is taken.
     */
    public function testTheTransitionNamedLikeTheStateGoesFirst(): void
    {
        $context = Context::createDefaultContext();
        /** @var StateMachineRegistry&Mockery\MockInterface $stateMachine */
        $stateMachine = Mockery::mock(StateMachineRegistry::class);
        $stateMachine->shouldReceive('getAvailableTransitions')->andReturn(PaymentTransitions::transitions([
            'book_payment' => 'paid', 'cancel' => 'cancelled', 'paid' => 'paid',
        ]));
        $stateMachine->shouldReceive('transition')->once()
            ->with(Mockery::on(static fn (Transition $transition): bool => $transition->getTransitionName() === 'paid'), $context)
            ->andReturn(new StateMachineStateCollection());

        $this->assertSame('paid', (new TransactionStateMachine($stateMachine))->moveTo(self::TX_ID, 'paid', $context));
    }

    public function testOnlyThePaymentStatesAreSetHere(): void
    {
        /** @var StateMachineRegistry&Mockery\MockInterface $stateMachine */
        $stateMachine = Mockery::mock(StateMachineRegistry::class);
        $stateMachine->shouldReceive('getAvailableTransitions')->never();
        $stateMachine->shouldReceive('transition')->never();

        $this->expectException(\InvalidArgumentException::class);

        (new TransactionStateMachine($stateMachine))
            ->moveTo(self::TX_ID, 'refunded', Context::createDefaultContext());
    }
}
