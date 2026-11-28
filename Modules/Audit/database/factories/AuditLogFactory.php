<?php

namespace Modules\Audit\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Audit\Models\AuditLog;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    public function definition(): array
    {
        return [
            'actor_id' => null,
            'action' => fake()->lexify(str_repeat('?', 12)),
            'subject_type' => fake()->lexify(str_repeat('?', 12)),
            'subject_id' => null,
            'old_values' => null,
            'new_values' => null,
            'ip_hash' => null,
        ];
    }
}
