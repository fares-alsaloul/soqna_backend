<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Closure;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductPrice;
use Modules\Commissions\Models\Commission;
use Modules\Inventory\Models\ProductStock;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Payments\Models\Payment;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Models\ResellerWallet;
use Tests\TestCase;

/**
 * P07 acceptance: the database itself rejects invalid data (foreign keys, unique keys, CHECK constraints),
 * and no table or column lets a reseller sell or price products (D-80 to D-86).
 */
class DatabaseConstraintsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase seeds only on the first migration of a run; seed reference data for every test (rolled back after).
        $this->seed(ReferenceDataSeeder::class);
    }

    private const FK_VIOLATION = 1452;

    private const DUPLICATE_KEY = 1062;

    private const CHECK_VIOLATION = 3819;

    private function assertRejected(int $mysqlError, Closure $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertSame($mysqlError, $e->errorInfo[1] ?? null, $e->getMessage());

            return;
        }

        $this->fail("Expected MySQL error {$mysqlError}, but the write succeeded.");
    }

    // ---------------------------------------------------------------- foreign keys

    public function test_foreign_key_rejects_a_missing_reference(): void
    {
        $this->assertRejected(self::FK_VIOLATION, fn () => ProductImage::factory()->create(['product_id' => 999999]));
    }

    public function test_foreign_key_rejects_an_unknown_currency(): void
    {
        $this->assertRejected(self::FK_VIOLATION, fn () => ProductPrice::factory()->create(['currency' => 'EUR']));
    }

    // ---------------------------------------------------------------- unique keys

    public function test_idempotency_key_cannot_repeat(): void
    {
        // payments.idempotency_key is nullable (COD payments have none) but unique when set.
        Payment::factory()->create(['idempotency_key' => 'checkout-42']);

        $this->assertRejected(self::DUPLICATE_KEY, fn () => Payment::factory()->create(['idempotency_key' => 'checkout-42']));
    }

    public function test_one_translation_per_locale(): void
    {
        $category = Category::factory()->create();
        CategoryTranslation::factory()->create(['category_id' => $category->id, 'locale' => 'ar']);

        $this->assertRejected(self::DUPLICATE_KEY, fn () => CategoryTranslation::factory()->create(['category_id' => $category->id, 'locale' => 'ar']));
    }

    public function test_one_commission_per_order_item(): void
    {
        $first = Commission::factory()->create();

        $this->assertRejected(self::DUPLICATE_KEY, fn () => Commission::factory()->create(['order_item_id' => $first->order_item_id]));
    }

    public function test_referral_link_token_and_short_code_are_unique(): void
    {
        $first = ReferralLink::factory()->create();

        $this->assertRejected(self::DUPLICATE_KEY, fn () => ReferralLink::factory()->create(['token' => $first->token]));
        $this->assertRejected(self::DUPLICATE_KEY, fn () => ReferralLink::factory()->create(['short_code' => $first->short_code]));
    }

    public function test_one_wallet_per_reseller_and_currency(): void
    {
        $profile = ResellerProfile::factory()->create();
        ResellerWallet::factory()->create(['reseller_profile_id' => $profile->id, 'currency' => 'YER']);

        $this->assertRejected(self::DUPLICATE_KEY, fn () => ResellerWallet::factory()->create(['reseller_profile_id' => $profile->id, 'currency' => 'YER']));
    }

    // ---------------------------------------------------------------- CHECK constraints

    public function test_negative_stock_quantity_is_rejected(): void
    {
        $this->assertRejected(self::CHECK_VIOLATION, fn () => ProductStock::factory()->create(['quantity_on_hand' => -1]));
    }

    public function test_negative_or_zero_price_is_rejected(): void
    {
        $this->assertRejected(self::CHECK_VIOLATION, fn () => ProductPrice::factory()->create(['amount' => '-5.00']));
    }

    public function test_returned_quantity_cannot_exceed_ordered_quantity(): void
    {
        $item = OrderItem::factory()->create();

        $this->assertRejected(self::CHECK_VIOLATION, fn () => DB::table('order_items')
            ->where('id', $item->id)
            ->update(['returned_quantity' => $item->quantity + 1]));
    }

    public function test_commission_rule_end_must_be_after_start(): void
    {
        $this->assertRejected(self::CHECK_VIOLATION, fn () => ProductCommissionRule::factory()->create([
            'starts_at' => now(),
            'ends_at' => now()->subDay(),
        ]));
    }

    public function test_commission_rule_cannot_have_both_types(): void
    {
        // Exactly one commission type per rule (D-89).
        $this->assertRejected(self::CHECK_VIOLATION, fn () => ProductCommissionRule::factory()->create([
            'base_amount_yer' => '2500.00',
            'rate_percent' => '5.00',
        ]));
    }

    public function test_order_grand_total_must_match_its_parts(): void
    {
        $this->assertRejected(self::CHECK_VIOLATION, fn () => Order::factory()->create(['grand_total' => '1.00']));
    }

    // ---------------------------------------------------------------- business rules in the schema

    public function test_no_table_or_column_lets_a_reseller_sell_or_price(): void
    {
        $pattern = '/(reseller|marketer|merchant)_?(price|store|shop|sale|selling)|wholesale|purchase_price|cost_price|selling_price/';

        $names = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())
            ->get(['table_name', 'column_name'])
            ->flatMap(fn ($row) => [(array) $row])
            ->map(fn (array $row) => array_change_key_case($row))
            ->flatMap(fn (array $row) => [$row['table_name'], $row['table_name'].'.'.$row['column_name']])
            ->unique();

        $this->assertEmpty($names->filter(fn (string $name) => preg_match($pattern, $name) === 1)->values()->all());
    }

    public function test_sensitive_fields_are_not_mass_assignable(): void
    {
        $user = new User;
        $user->fill(['name' => 'A', 'phone' => '+967700000001', 'status' => 'suspended', 'password' => 'x', 'public_id' => 'X']);
        $this->assertNull($user->status);
        $this->assertNull($user->password);
        $this->assertNull($user->public_id);
        $this->assertSame('A', $user->name);

        // Financial records have no fillable fields at all: any mass assignment throws.
        foreach ([ResellerWallet::class, Payment::class, Commission::class, Order::class, OrderItem::class] as $class) {
            $this->assertSame([], (new $class)->getFillable(), "{$class} must be written by its service only.");
        }
        $this->expectException(MassAssignmentException::class);
        (new ResellerWallet)->fill(['available_balance' => '1000000.00']);

    }

    public function test_status_and_reviewer_fields_are_not_mass_assignable(): void
    {
        $profile = new ResellerProfile;
        $profile->fill(['status' => 'active', 'suspended_at' => now(), 'suspended_by' => 1, 'suspension_reason' => 'x']);
        $this->assertNull($profile->status);
        $this->assertNull($profile->suspended_at);
        $this->assertNull($profile->suspended_by);
    }
}
