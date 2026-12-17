<?php

namespace Database\Factories;

use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentAlertRule>
 */
class DocumentAlertRuleFactory extends Factory
{
    protected $model = DocumentAlertRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_alert_setting_id' => DocumentAlertSetting::factory(),
            'alert_type' => DocumentAlertType::BeforeExpiration->value,
            'slot' => 1,
            'days_before' => 30,
            'is_enabled' => true,
        ];
    }

    public function onExpiration(): static
    {
        return $this->state(fn (): array => [
            'alert_type' => DocumentAlertType::OnExpiration->value,
            'slot' => 1,
            'days_before' => null,
        ]);
    }

    public function afterExpiration(): static
    {
        return $this->state(fn (): array => [
            'alert_type' => DocumentAlertType::AfterExpiration->value,
            'slot' => 1,
            'days_before' => null,
        ]);
    }
}
