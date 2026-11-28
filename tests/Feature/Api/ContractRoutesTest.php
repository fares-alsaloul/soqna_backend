<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * P20 acceptance (D-158): every route under /api/v1 is documented in docs/api/openapi-v1.yaml, and every
 * documented operation has a route. Path parameters are compared by position only ({id} = {productId}).
 */
class ContractRoutesTest extends TestCase
{
    private const CONTRACT = __DIR__.'/../../../../docs/api/openapi-v1.yaml';

    /** @return array<string, true> "get /admin/products/{}" */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/_test')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $out[strtolower($method).' '.self::normalise(substr($uri, strlen('api/v1')))] = true;
                }
            }
        }

        return $out;
    }

    /** @return array<string, true> */
    private function documented(): array
    {
        $this->assertFileExists(self::CONTRACT);
        $out = [];
        $path = null;
        foreach (file(self::CONTRACT, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('#^  "(/[^"]*)":\s*$#', $line, $m)) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('#^    (get|post|put|patch|delete):\s*$#', $line, $m)) {
                $out[$m[1].' '.self::normalise($path)] = true;
            } elseif (preg_match('#^[a-z]#', $line)) {
                $path = null; // left the paths section
            }
        }

        return $out;
    }

    private static function normalise(string $path): string
    {
        return '/'.trim((string) preg_replace('#\{[^}]+\}#', '{}', $path), '/');
    }

    public function test_every_route_is_documented_and_every_operation_has_a_route(): void
    {
        $routes = $this->routes();
        $documented = $this->documented();
        $this->assertNotEmpty($routes);
        $this->assertGreaterThan(200, count($documented));

        $this->assertSame([], array_keys(array_diff_key($routes, $documented)), 'Routes missing from the contract');
        $this->assertSame([], array_keys(array_diff_key($documented, $routes)), 'Contract operations without a route');
    }
}
