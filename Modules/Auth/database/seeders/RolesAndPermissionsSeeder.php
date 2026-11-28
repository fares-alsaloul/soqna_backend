<?php

namespace Modules\Auth\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;

/**
 * Ready-made roles and their permissions (D-58), from docs/security/permissions-matrix.md (approved in P03).
 *
 * - The seven admin roles are editable; the System Admin can create more.
 * - system_admin always holds every permission.
 * - payment_transfers.verify is granted to system_admin only: other roles are open question P-7.
 * - customer and reseller are system roles with no admin permissions (BR-012).
 *
 * Re-running adds missing roles, permissions and grants; it never removes grants an admin added later.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    /** @var array<string, array{name: string, is_system: bool}> */
    public const ROLES = [
        'system_admin' => ['name' => 'مدير النظام', 'is_system' => true],
        'store_admin' => ['name' => 'مدير المتجر', 'is_system' => false],
        'products_manager' => ['name' => 'مدير المنتجات', 'is_system' => false],
        'orders_officer' => ['name' => 'مسؤول الطلبات', 'is_system' => false],
        'warehouse_staff' => ['name' => 'موظف المستودع', 'is_system' => false],
        'finance_staff' => ['name' => 'المحاسب', 'is_system' => false],
        'customer_service' => ['name' => 'خدمة العملاء', 'is_system' => false],
        'customer' => ['name' => 'العميل', 'is_system' => true],
        'reseller' => ['name' => 'المسوّق', 'is_system' => true],
    ];

    /**
     * Permission => roles other than system_admin that hold it.
     *
     * @var array<string, list<string>>
     */
    public const GRANTS = [
        'affiliate_stats.view' => ['finance_staff'],
        'audit.view' => [],
        'categories.manage' => ['store_admin', 'products_manager'],
        'commission_rules.manage' => [],
        'commission_rules.view' => ['finance_staff'],
        'commissions.review' => ['finance_staff'],
        'commissions.view' => ['finance_staff'],
        'customers.manage' => [],
        'customers.view' => ['store_admin', 'customer_service'],
        'delivery_zones.manage' => ['store_admin'],
        'disputes.manage' => ['customer_service'],
        'exchange_rates.manage' => ['finance_staff'],
        'inventory.manage' => ['warehouse_staff'],
        'inventory.view' => ['store_admin', 'products_manager', 'orders_officer', 'warehouse_staff'],
        'orders.cancel' => ['store_admin', 'orders_officer'],
        'orders.update_status' => ['store_admin', 'orders_officer'],
        'orders.view' => ['store_admin', 'orders_officer', 'warehouse_staff', 'finance_staff', 'customer_service'],
        'payment_transfers.verify' => ['finance_staff'], // D-104
        'payment_transfers.view' => ['finance_staff', 'orders_officer'], // D-104
        'payment_wallets.manage' => ['finance_staff'],
        'payments.collect_cod' => ['orders_officer'],
        'payout_fees.manage' => ['finance_staff'],
        'payouts.approve' => ['finance_staff'],
        'payouts.pay' => ['finance_staff'],
        'payouts.view' => ['finance_staff'],
        'prices.manage' => ['store_admin', 'products_manager'],
        'product_imports.manage' => ['store_admin', 'products_manager'],
        'products.manage' => ['store_admin', 'products_manager'],
        'promotions.manage' => ['store_admin', 'products_manager'], // D-162
        'products.view' => ['store_admin', 'products_manager', 'orders_officer', 'warehouse_staff', 'customer_service'],
        'reels.manage' => ['store_admin', 'products_manager'],
        'referral_links.disable' => [],
        'referral_links.view' => [],
        'refunds.manage' => ['finance_staff'],
        'reports.finance' => ['finance_staff'],
        'reports.view' => ['store_admin'],
        'reseller_applications.review' => [],
        'resellers.manage' => [],
        'resellers.view' => ['finance_staff'],
        'returns.manage' => ['store_admin', 'customer_service'],
        'reviews.moderate' => ['store_admin', 'customer_service'],
        'roles.manage' => [],
        'settings.manage' => [],
        'shipping.manage' => ['store_admin', 'orders_officer', 'warehouse_staff'],
        'special_requests.manage' => ['store_admin', 'customer_service', 'products_manager'], // D-141
        'warehouses.manage' => [],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $roles = [];
            foreach (self::ROLES as $code => $attributes) {
                $roles[$code] = Role::query()->firstOrCreate(['code' => $code], $attributes);
            }

            foreach (self::GRANTS as $code => $holders) {
                $permission = Permission::query()->firstOrCreate(['code' => $code]);

                foreach (['system_admin', ...$holders] as $roleCode) {
                    $roles[$roleCode]->permissions()->syncWithoutDetaching([$permission->getKey()]);
                }
            }
        });

        // Cached permissions must not outlive a re-seed.
        app(PermissionService::class)->flush();
    }
}
