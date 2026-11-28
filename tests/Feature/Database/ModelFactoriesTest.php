<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * P07 acceptance: every model's factory produces a row that passes all database constraints,
 * and every belongsTo relation returns the declared model type.
 */
class ModelFactoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase seeds only on the first migration of a run; seed reference data for every test (rolled back after).
        $this->seed(ReferenceDataSeeder::class);
    }

    /** @return array<string, array{class-string<Model>}> */
    public static function models(): array
    {
        $models = ['User' => [User::class]];
        foreach (glob(dirname(__DIR__, 3).'/Modules/*/app/Models/*.php') as $file) {
            $module = basename(dirname($file, 3));
            $class = 'Modules\\'.$module.'\\Models\\'.basename($file, '.php');
            $models[$module.'\\'.class_basename($class)] = [$class];
        }

        return $models;
    }

    /** @param  class-string<Model>  $class */
    #[DataProvider('models')]
    public function test_factory_creates_a_valid_row_and_relations_resolve(string $class): void
    {
        /** @var Model $model */
        $model = $class::factory()->create();

        if ($model instanceof Pivot) {
            // Composite primary key: look the row up by its foreign-key columns.
            $keys = [];
            foreach ($model->getAttributes() as $column => $value) {
                if (str_ends_with($column, '_id') || $column === 'currency') {
                    $keys[$column] = $value;
                }
            }
            $this->assertDatabaseHas($model->getTable(), $keys);
        } else {
            $this->assertModelExists($model);
        }

        if (in_array('public_id', $model->getFillable(), true) || $model->getAttribute('public_id') !== null) {
            // Uppercase Crockford ULID, as in the contract's PublicId pattern.
            $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $model->getAttribute('public_id'));
        }

        foreach ((new \ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            if ($method->class !== $class || $method->getNumberOfParameters() > 0
                || ! $type instanceof ReflectionNamedType || $type->getName() !== BelongsTo::class) {
                continue;
            }

            $relation = $model->{$method->getName()}();
            $related = $model->{$method->getName()};

            if ($model->getAttribute($relation->getForeignKeyName()) === null) {
                $this->assertNull($related, "{$class}::{$method->getName()} should be null when its key is null.");
            } else {
                $this->assertInstanceOf($relation->getRelated()::class, $related, "{$class}::{$method->getName()}");
            }
        }
    }
}
