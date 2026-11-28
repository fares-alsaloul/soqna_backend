<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Modules\Auth\Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Auth\Models\Role;
use Tests\Feature\Auth\AuthTestCase;

/**
 * P26 task 3: every admin endpoint, with every role, against docs/security/permissions-matrix.md.
 *
 * Three sources must agree: the matrix document, the seeded role grants (RolesAndPermissionsSeeder::GRANTS) and
 * the `permission:` middleware on each route, which is also the contract's `x-permission`. Then each of the seven
 * staff roles calls every admin route: 403 exactly where the role lacks the permission, and never 401/403 where it
 * has it. Customers, marketers and guests are refused on every admin route.
 */
class PermissionMatrixTest extends AuthTestCase
{
    private const MATRIX = __DIR__.'/../../../../docs/security/permissions-matrix.md';

    private const CONTRACT = __DIR__.'/../../../../docs/api/openapi-v1.yaml';

    /** Matrix columns, in order. */
    private const ROLES = ['system_admin', 'store_admin', 'products_manager', 'orders_officer', 'warehouse_staff', 'finance_staff', 'customer_service'];

    /**
     * Admin routes open to any staff member, without a permission (matrix §2 note). Report exports are the
     * requester's own only: another staff member gets 404 (ownership, not a role permission).
     */
    private const STAFF_ONLY = ['post /admin/auth/login', 'post /admin/auth/logout', 'get /admin/me', 'get /admin/report-exports/{}'];

    /** @return array<string, list<string>> permission => roles, from the matrix document */
    private function matrix(): array
    {
        $out = [];
        foreach (file(self::MATRIX, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\| `([a-z_]+\.[a-z_]+)` \|(.*)$/u', $line, $m)) {
                $cells = array_map('trim', array_slice(explode('|', $m[2]), 0, count(self::ROLES)));
                $out[$m[1]] = array_values(array_filter(self::ROLES, fn (string $r, int $i) => ($cells[$i] ?? '') === '✅', ARRAY_FILTER_USE_BOTH));
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, string> "get /admin/products/{}" => x-permission */
    private function contract(): array
    {
        $out = [];
        $path = $op = null;
        foreach (file(self::CONTRACT, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('#^  "(/[^"]*)":\s*$#', $line, $m)) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('#^    (get|post|put|patch|delete):\s*$#', $line, $m)) {
                $op = $m[1].' '.self::normalise($path);
            } elseif ($op !== null && preg_match('#^      x-permission:\s*"?([^"]+)"?\s*$#', $line, $m)) {
                $out[$op] = trim($m[1]);
            } elseif (preg_match('#^[a-z]#', $line)) {
                $path = $op = null;
            }
        }

        return $out;
    }

    private static function normalise(string $path): string
    {
        return '/'.trim((string) preg_replace('#\{[^}]+\}#', '{}', $path), '/');
    }

    /** @return list<array{key: string, method: string, uri: string, permission: ?string, route: LaravelRoute}> */
    private function adminRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/admin/')) {
                continue;
            }
            $permission = null;
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $permission = substr($middleware, strlen('permission:'));
                }
            }
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $out[] = [
                    'key' => strtolower($method).' '.self::normalise(substr($route->uri(), strlen('api/v1'))),
                    'method' => $method,
                    'uri' => $route->uri(),
                    'permission' => $permission,
                    'route' => $route,
                ];
            }
        }

        return $out;
    }

    /** A URL for the route: real ids where the route binds a model (bindings run before the permission check). */
    private function url(LaravelRoute $route, User $someone): string
    {
        return '/'.preg_replace_callback('#\{([^}:?]+)(?::[^}]+)?\??\}#', function (array $m) use ($route, $someone): string {
            $name = $m[1];

            return match (true) {
                $name === 'role' => (string) Role::query()->value('id'),
                $name === 'user' => (string) $someone->public_id,
                in_array($name, ['code'], true) => 'ZZZ',
                isset($route->wheres[$name]) && $route->wheres[$name] === '[0-9]+' => '999999',
                default => '01AAAAAAAAAAAAAAAAAAAAAAAA',
            };
        }, $route->uri());
    }

    public function test_the_matrix_document_matches_the_seeded_grants(): void
    {
        $seeded = ['system_admin'];
        $expected = [];
        foreach (RolesAndPermissionsSeeder::GRANTS as $permission => $roles) {
            $expected[$permission] = array_values(array_filter(self::ROLES, fn (string $r) => $r === 'system_admin' || in_array($r, $roles, true)));
        }
        ksort($expected);
        $this->assertNotEmpty($seeded);
        $this->assertSame($expected, $this->matrix(), 'docs/security/permissions-matrix.md differs from RolesAndPermissionsSeeder::GRANTS');

        // And the database after seeding says the same.
        foreach ($expected as $permission => $roles) {
            $holders = Role::query()->whereHas('permissions', fn ($q) => $q->where('code', $permission))->pluck('code')->sort()->values()->all();
            $this->assertSame(collect($roles)->sort()->values()->all(), $holders, "Seeded holders of {$permission}");
        }
    }

    public function test_every_admin_route_is_guarded_by_its_contract_permission(): void
    {
        $contract = $this->contract();
        $known = array_keys(RolesAndPermissionsSeeder::GRANTS);
        $routes = $this->adminRoutes();
        $this->assertGreaterThan(100, count($routes));

        foreach ($routes as $r) {
            if (in_array($r['key'], self::STAFF_ONLY, true)) {
                continue;
            }
            $this->assertNotNull($r['permission'], "{$r['key']} has no permission middleware");
            $this->assertContains($r['permission'], $known, "{$r['key']} uses an unknown permission");
            $this->assertSame($r['permission'], $contract[$r['key']] ?? null, "{$r['key']}: route and contract x-permission differ");
        }
    }

    public function test_every_staff_role_on_every_admin_route(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $someone = $this->userWithRoles(['store_admin']);
        $grants = RolesAndPermissionsSeeder::GRANTS;
        $mismatches = [];

        foreach (self::ROLES as $role) {
            $user = $this->userWithRoles([$role]);
            foreach ($this->adminRoutes() as $r) {
                if ($r['key'] === 'post /admin/auth/login' || $r['key'] === 'post /admin/auth/logout') {
                    continue;
                }
                $allowed = $r['permission'] === null || $role === 'system_admin' || in_array($role, $grants[$r['permission']] ?? [], true);
                $status = $this->actingAsStaff($user)->json($r['method'], $this->url($r['route'], $someone))->status();
                if ($allowed && in_array($status, [401, 403], true)) {
                    $mismatches[] = "{$role} {$r['key']}: expected access, got {$status}";
                } elseif (! $allowed && $status !== 403) {
                    $mismatches[] = "{$role} {$r['key']}: expected 403, got {$status}";
                }
            }
        }

        $this->assertSame([], $mismatches);
    }

    public function test_customers_marketers_and_guests_are_refused_on_every_admin_route(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $someone = $this->userWithRoles(['store_admin']);
        $customer = $this->customer();
        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $mismatches = [];

        foreach ($this->adminRoutes() as $r) {
            if ($r['key'] === 'post /admin/auth/login') {
                continue;
            }
            $url = $this->url($r['route'], $someone);
            foreach (['customer (session)' => $customer, 'marketer (session)' => $marketer] as $who => $user) {
                $status = $this->actingAsStaff($user)->json($r['method'], $url)->status();
                if (! in_array($status, [401, 403], true)) {
                    $mismatches[] = "{$who} {$r['key']}: {$status}";
                }
            }
            // A mobile token never reaches the panel API (D-41).
            $status = $this->bearer($marketer)->json($r['method'], $url)->status();
            if (! in_array($status, [401, 403], true)) {
                $mismatches[] = "marketer (token) {$r['key']}: {$status}";
            }
            $this->app['auth']->forgetGuards();
            $status = $this->withHeaders(['Authorization' => ''])->json($r['method'], $url)->status();
            if (! in_array($status, [401, 403, 419], true)) {
                $mismatches[] = "guest {$r['key']}: {$status}";
            }
        }

        $this->assertSame([], $mismatches);
    }
}
