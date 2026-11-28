<?php

namespace Tests\Feature\Cart;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Catalog\Models\Product;
use Tests\Feature\Auth\AuthTestCase;

/** D-166: old guest carts are deleted daily; account carts and recent guest carts stay. */
class PruneGuestCartsTest extends AuthTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function guestCart(string $token, string $updatedAt): Cart
    {
        $cart = new Cart;
        $cart->forceFill(['user_id' => null, 'guest_token_hash' => hash('sha256', $token), 'currency' => 'YER'])->save();
        CartItem::query()->forceCreate(['cart_id' => $cart->id, 'product_id' => Product::factory()->create()->id, 'quantity' => 1]);
        DB::table('carts')->where('id', $cart->id)->update(['updated_at' => $updatedAt, 'created_at' => $updatedAt]);

        return $cart;
    }

    public function test_only_guest_carts_older_than_the_retention_are_deleted(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $old = $this->guestCart(str_repeat('a', 40), '2026-08-01 10:00:00');
        $recent = $this->guestCart(str_repeat('b', 40), '2026-11-20 10:00:00');
        $account = Cart::factory()->create(['user_id' => $this->customer()->id]);
        DB::table('carts')->where('id', $account->id)->update(['updated_at' => '2026-01-01 10:00:00']);

        $this->artisan('carts:prune-guests')->assertSuccessful();

        $this->assertNull(Cart::query()->find($old->id));
        $this->assertSame(0, CartItem::query()->where('cart_id', $old->id)->count());
        $this->assertNotNull(Cart::query()->find($recent->id));
        $this->assertNotNull(Cart::query()->find($account->id));

        config(['souqna.cart.guest_retention_days' => 5]);
        $this->artisan('carts:prune-guests')->assertSuccessful();
        $this->assertNull(Cart::query()->find($recent->id));
    }

    public function test_it_runs_daily(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'carts:prune-guests'));
        $this->assertCount(1, $events);
        $this->assertSame('30 3 * * *', $events->first()->expression);
    }
}
