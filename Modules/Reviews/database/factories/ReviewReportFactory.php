<?php

namespace Modules\Reviews\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Reviews\Enums\ReviewReportStatus;
use Modules\Reviews\Models\ProductReview;
use Modules\Reviews\Models\ReviewReport;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<ReviewReport>
 */
class ReviewReportFactory extends Factory
{
    protected $model = ReviewReport::class;

    public function definition(): array
    {
        return [
            'review_id' => ProductReview::factory(),
            'reported_by' => User::factory(),
            'reason' => fake()->lexify(str_repeat('?', 12)),
            'status' => ReviewReportStatus::cases()[0],
            'handled_by' => null,
            'handled_at' => null,
        ];
    }
}
