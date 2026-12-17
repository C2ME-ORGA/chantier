<?php

namespace Database\Factories;

use App\Domains\Documents\Models\DocumentAlertSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentAlertSetting>
 */
class DocumentAlertSettingFactory extends Factory
{
    protected $model = DocumentAlertSetting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scope_key' => DocumentAlertSetting::GLOBAL_SCOPE_KEY,
            'category_id' => null,
            'is_enabled' => true,
            'in_app_notifications_enabled' => true,
            'email_notifications_enabled' => true,
            'effective_from' => now()->toDateString(),
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['is_enabled' => false]);
    }
}
