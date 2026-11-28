<?php

namespace Modules\Assistant\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Assistant\Enums\AiAssistantUsageQueryType;
use Modules\Assistant\Models\AiAssistantUsage;

/**
 * Minimal valid row for tests. Reference data (languages ar/en, currencies) comes from ReferenceDataSeeder.
 *
 * @extends Factory<AiAssistantUsage>
 */
class AiAssistantUsageFactory extends Factory
{
    protected $model = AiAssistantUsage::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'query_type' => AiAssistantUsageQueryType::cases()[0],
            'query_text' => null,
            'image_file_id' => null,
            'provider' => null,
            'result_product_ids' => null,
            'cost_amount' => null,
            'cost_currency' => null,
            'suggested_special_request_id' => null,
        ];
    }
}
