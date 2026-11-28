<?php

namespace Tests\Unit\Orders;

use Modules\Orders\Enums\OrderStatus as S;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderStateMachine;
use Tests\TestCase;

/** P13: the transition table matches the order state machine (docs/spec/03-state-machines.md §4). */
class OrderStateMachineTest extends TestCase
{
    /** Every allowed transition in the spec; everything else must be refused. */
    private const SPEC = [
        'pending_payment' => ['confirmed', 'cancelled'],
        'confirmed' => ['preparing', 'cancelled'],
        'preparing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'delivery_refused'],
    ];

    public function test_every_pair_of_statuses(): void
    {
        $machine = app(OrderStateMachine::class);

        foreach (S::cases() as $from) {
            foreach (S::cases() as $to) {
                $order = (new Order)->forceFill(['status' => $from]);
                $expected = in_array($to->value, self::SPEC[$from->value] ?? [], true);
                $this->assertSame($expected, $machine->canTransition($order, $to), "{$from->value} → {$to->value}");
            }
        }
    }

    public function test_final_statuses_have_no_way_out(): void
    {
        foreach (['delivered', 'cancelled', 'delivery_refused'] as $final) {
            $this->assertSame([], OrderStateMachine::TRANSITIONS[$final]);
        }
    }
}
