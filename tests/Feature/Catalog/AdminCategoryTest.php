<?php

namespace Tests\Feature\Catalog;

use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Tests\Feature\Auth\AuthTestCase;

/** P09 batch 1: admin category tree (categories.manage). */
class AdminCategoryTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private function manager(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['products_manager']));
    }

    /** @return array<string, mixed> */
    private function payload(string $slug, ?int $parent = null): array
    {
        return [
            'slug' => $slug,
            'parent_id' => $parent,
            'translations' => ['ar' => ['name' => 'مطبخ'], 'en' => ['name' => 'Kitchen']],
        ];
    }

    public function test_manager_creates_a_tree_and_lists_it(): void
    {
        $root = $this->manager()->postJson('/api/v1/admin/categories', $this->payload('kitchen'), self::ORIGIN)
            ->assertCreated()
            ->assertJsonPath('data.translations.ar.name', 'مطبخ')
            ->json('data.id');

        $this->postJson('/api/v1/admin/categories', $this->payload('pots', $root), self::ORIGIN)
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $root);

        $this->getJson('/api/v1/admin/categories', self::ORIGIN)->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseHas('audit_logs', ['action' => 'categories.created']);
    }

    public function test_arabic_translation_is_required(): void
    {
        $this->manager()->postJson('/api/v1/admin/categories', [
            'slug' => 'kitchen',
            'translations' => ['en' => ['name' => 'Kitchen']],
        ], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('translations.ar', 'errors');
    }

    public function test_unknown_locale_and_duplicate_slug_are_rejected(): void
    {
        Category::factory()->create(['slug' => 'kitchen']);

        $this->manager()->postJson('/api/v1/admin/categories', $this->payload('kitchen'), self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('slug', 'errors');

        $this->postJson('/api/v1/admin/categories', [
            'slug' => 'other',
            'translations' => ['ar' => ['name' => 'أخرى'], 'xx' => ['name' => 'x']],
        ], self::ORIGIN)->assertUnprocessable();
    }

    public function test_cycles_are_prevented(): void
    {
        $a = Category::factory()->create();
        $b = Category::factory()->create(['parent_id' => $a->id]);
        $c = Category::factory()->create(['parent_id' => $b->id]);

        $this->manager()->patchJson("/api/v1/admin/categories/{$a->id}", ['parent_id' => $a->id], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id', 'errors');
        $this->patchJson("/api/v1/admin/categories/{$a->id}", ['parent_id' => $c->id], self::ORIGIN)
            ->assertUnprocessable();

        $this->assertNull($a->refresh()->parent_id);

        // Moving a leaf to another branch is fine.
        $this->patchJson("/api/v1/admin/categories/{$c->id}", ['parent_id' => $a->id], self::ORIGIN)->assertOk();
    }

    public function test_update_translation_order_and_activation(): void
    {
        $category = Category::factory()->create();

        $this->manager()->patchJson("/api/v1/admin/categories/{$category->id}", [
            'sort_order' => 5,
            'is_active' => false,
            'translations' => ['ar' => ['name' => 'أجهزة']],
        ], self::ORIGIN)
            ->assertOk()
            ->assertJsonPath('data.sort_order', 5)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.translations.ar.name', 'أجهزة');

        $this->assertDatabaseHas('audit_logs', ['action' => 'categories.updated']);
    }

    public function test_only_empty_categories_are_deleted(): void
    {
        $parent = Category::factory()->create();
        Category::factory()->create(['parent_id' => $parent->id]);
        $withProduct = Category::factory()->create();
        Product::factory()->create(['category_id' => $withProduct->id]);
        $empty = Category::factory()->create();

        $this->manager()->deleteJson("/api/v1/admin/categories/{$parent->id}", [], self::ORIGIN)->assertConflict();
        $this->deleteJson("/api/v1/admin/categories/{$withProduct->id}", [], self::ORIGIN)->assertConflict();
        $this->deleteJson("/api/v1/admin/categories/{$empty->id}", [], self::ORIGIN)->assertOk();

        $this->assertDatabaseMissing('categories', ['id' => $empty->id]);
    }

    public function test_access_is_limited_to_categories_manage(): void
    {
        $category = Category::factory()->create();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']))
            ->postJson('/api/v1/admin/categories', $this->payload('x'), self::ORIGIN)
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $this->bearer($this->userWithRoles(['reseller']))
            ->patchJson("/api/v1/admin/categories/{$category->id}", ['is_active' => false])->assertForbidden();

        $this->bearer($this->customer())->getJson('/api/v1/admin/categories')->assertForbidden();
    }
}
