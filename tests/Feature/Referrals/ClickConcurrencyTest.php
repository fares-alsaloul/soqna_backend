<?php

namespace Tests\Feature\Referrals;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Modules\Auth\Models\Role;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Support\CatalogFixtures;
use Tests\TestCase;

/**
 * P26 load test finding: under 50 clicks a second on one link, 143 of 1,500 visits failed with MySQL deadlocks
 * (1213). Two causes, both in AttributionService: an `user_id = ? OR visitor_id = ?` update that locked every
 * buyer's attributions for the product, and the click insert's shared lock on the link row upgraded to the counter's
 * exclusive lock. Here many visitors click the same link at the same moment, each in its own PHP process and MySQL
 * connection: every visit is recorded, qualified and attributed, and the counter is exact.
 * Same method as tests/Feature/Checkout/CheckoutConcurrencyTest.php.
 */
class ClickConcurrencyTest extends TestCase
{
    use CatalogFixtures;
    use DatabaseTruncation;

    private const VISITORS = 12;

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    public function test_many_visitors_clicking_one_link_at_once_never_deadlock(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::query()->where('code', 'system_admin')->value('id'));
        $this->actingAs($admin);
        $product = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        app(PricingService::class)->setPrice($product, 'YER', '10000');
        $this->giveStock($product);
        app(CommissionRuleService::class)->createVersion($product, Type::Fixed, '500', null, ['SAR' => '3.00', 'USD' => '1.00'], null, null, $admin);

        $marketer = User::factory()->create();
        $marketer->roles()->attach(Role::query()->whereIn('code', ['customer', 'reseller'])->pluck('id'));
        $application = ResellerApplication::factory()->create(['user_id' => $marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $link = app(ReferralLinkService::class)->linkFor($profile, $product);
        $this->app['auth']->forgetGuards();

        $startAt = sprintf('%.6F', microtime(true) + 4.0);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
        $processes = array_map(fn () => Process::path(base_path())->env($env)->timeout(60)
            ->start([PHP_BINARY, 'tests/Support/click-worker.php', (string) $link->id, $startAt]), range(1, self::VISITORS));

        $results = array_map(function ($process) {
            $result = $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($result->output())), fn ($l) => str_starts_with($l, '{')));
            $this->assertNotEmpty($lines, 'Worker printed no result: '.$result->errorOutput());

            return json_decode((string) end($lines), true);
        }, $processes);

        $this->assertSame([], array_values(array_filter($results, fn ($r) => ! $r['ok'])), 'no visit failed');
        $this->assertSame(self::VISITORS, count(array_filter($results, fn ($r) => $r['qualified'])));
        $this->assertSame(self::VISITORS, (int) DB::table('referral_links')->where('id', $link->id)->value('clicks_count'));
        $this->assertSame(self::VISITORS, DB::table('referral_attributions')->where('referral_link_id', $link->id)->where('status', 'active')->count());
    }
}
