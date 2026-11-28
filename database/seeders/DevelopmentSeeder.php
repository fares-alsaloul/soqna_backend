<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\Role;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Referrals\Models\ProductCommissionRule;
use Modules\Referrals\Models\ProductCommissionRuleAmount;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use RuntimeException;

/**
 * Sample data for local development only (called by DatabaseSeeder when APP_ENV=local).
 *
 * - Categories and products in Arabic and English, each with one unified price in YER and SAR (D-80).
 * - One product with a fixed commission (YER base, manual SAR amount) and one with a percentage commission (D-89).
 * - One approved reseller with referral links. All prices and amounts are made-up sample values.
 */
class DevelopmentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('DevelopmentSeeder runs only in the local environment.');
        }

        DB::transaction(function (): void {
            $staff = User::factory()->create(['name' => 'Catalog Staff']);

            $kitchen = $this->category('kitchen', 'أدوات المطبخ', 'Kitchen tools', 1);
            $appliances = $this->category('appliances', 'الأجهزة المنزلية', 'Home appliances', 2);

            $products = [
                $this->product('SQ-KT-001', $kitchen, 'طقم أواني طبخ', 'Cookware set', ['YER' => '45000', 'SAR' => '320.00'], $staff),
                $this->product('SQ-KT-002', $kitchen, 'خلاط كهربائي', 'Electric blender', ['YER' => '28000', 'SAR' => '199.00'], $staff),
                $this->product('SQ-AP-001', $appliances, 'مكنسة كهربائية', 'Vacuum cleaner', ['YER' => '95000', 'SAR' => '650.00'], $staff),
            ];

            $warehouse = Warehouse::query()->create(['code' => 'SAN-01', 'name' => 'مستودع صنعاء', 'city' => 'صنعاء', 'is_active' => true]);
            // Opening stock through StockService, so it is a stock_in movement like any other and the stock
            // ledger reconciles (inventory:reconcile, P26). Writing product_stock directly left 50 units unexplained.
            foreach ($products as $product) {
                app(StockService::class)->receive($product, $warehouse, 50, 'opening stock (development data)');
            }

            // Fixed commission per unit: YER base amount plus a manual SAR amount (D-05, D-27 (b)).
            $fixed = new ProductCommissionRule;
            $fixed->forceFill([
                'product_id' => $products[0]->id, 'version' => 1, 'commission_type' => 'fixed',
                'base_amount_yer' => '2500', 'rate_percent' => null, 'is_active' => true, 'created_by' => $staff->id,
            ])->save();
            $amount = new ProductCommissionRuleAmount;
            $amount->forceFill(['rule_id' => $fixed->id, 'currency' => 'SAR', 'amount' => '18.00'])->save();

            // Percentage commission on (price − discount), delivery excluded (D-90).
            $percentage = new ProductCommissionRule;
            $percentage->forceFill([
                'product_id' => $products[2]->id, 'version' => 1, 'commission_type' => 'percentage',
                'base_amount_yer' => null, 'rate_percent' => '5.00', 'is_active' => true, 'created_by' => $staff->id,
            ])->save();

            $this->approvedReseller($staff, [$products[0], $products[2]]);
        });
    }

    private function category(string $slug, string $nameAr, string $nameEn, int $order): Category
    {
        $category = Category::query()->create(['slug' => $slug, 'sort_order' => $order, 'is_active' => true]);
        foreach (['ar' => $nameAr, 'en' => $nameEn] as $locale => $name) {
            CategoryTranslation::query()->create(['category_id' => $category->id, 'locale' => $locale, 'name' => $name]);
        }

        return $category;
    }

    /** @param  array<string, string>  $prices */
    private function product(string $sku, Category $category, string $nameAr, string $nameEn, array $prices, User $staff): Product
    {
        $product = new Product;
        $product->forceFill([
            'sku' => $sku, 'slug' => Str::slug($nameEn).'-'.strtolower($sku), 'category_id' => $category->id,
            'status' => 'active', 'created_by' => $staff->id,
        ])->save();

        foreach (['ar' => $nameAr, 'en' => $nameEn] as $locale => $name) {
            ProductTranslation::query()->create(['product_id' => $product->id, 'locale' => $locale, 'name' => $name]);
        }

        foreach ($prices as $currency => $amount) {
            $price = new ProductPrice;
            $price->forceFill([
                'product_id' => $product->id, 'currency' => $currency, 'amount' => $amount,
                'starts_at' => now()->subDay(), 'created_by' => $staff->id,
            ])->save();
        }

        return $product;
    }

    /** @param  list<Product>  $products */
    private function approvedReseller(User $reviewer, array $products): void
    {
        $user = User::factory()->create(['name' => 'Sample Reseller']);
        $user->roles()->syncWithoutDetaching([Role::query()->where('code', 'reseller')->value('id')]);

        $application = new ResellerApplication;
        $application->forceFill([
            'user_id' => $user->id, 'full_name' => $user->name, 'phone' => $user->phone, 'city' => 'صنعاء',
            'marketing_channels' => ['whatsapp', 'facebook'], 'status' => 'approved',
            'reviewed_by' => $reviewer->id, 'reviewed_at' => now(),
        ])->save();

        $profile = new ResellerProfile;
        $profile->forceFill([
            'user_id' => $user->id, 'application_id' => $application->id, 'status' => 'active', 'approved_at' => now(),
        ])->save();

        foreach ($products as $product) {
            $link = new ReferralLink;
            $link->forceFill([
                'reseller_profile_id' => $profile->id, 'product_id' => $product->id,
                'token' => Str::random(48), 'short_code' => 'SQ-'.strtoupper(Str::random(5)), 'status' => 'active',
            ])->save();
        }
    }
}
