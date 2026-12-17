<?php

use App\Domains\Documents\Data\DocumentAlertRuleData;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Services\DocumentAlertSettingsReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function documentAlertMariaDbColumns(string $table): array
{
    $columns = DB::select(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE '
        .'FROM information_schema.COLUMNS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    );

    return collect($columns)->keyBy(static fn (object $column): string => $column->COLUMN_NAME)->all();
}

it('expose le schéma des alertes documentaires sur MariaDB', function (): void {
    $settings = documentAlertMariaDbColumns('document_alert_settings');
    $rules = documentAlertMariaDbColumns('document_alert_rules');
    $recipients = documentAlertMariaDbColumns('document_alert_recipients');

    expect($settings['scope_key']->COLUMN_TYPE)->toBe('varchar(64)')
        ->and($settings['scope_key']->IS_NULLABLE)->toBe('NO')
        ->and($settings['effective_from']->DATA_TYPE)->toBe('date')
        ->and($settings['effective_from']->IS_NULLABLE)->toBe('NO')
        ->and($settings['category_id']->IS_NULLABLE)->toBe('YES')
        ->and($settings['category_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($settings['is_enabled']->DATA_TYPE)->toBe('tinyint')
        ->and($settings['in_app_notifications_enabled']->DATA_TYPE)->toBe('tinyint')
        ->and($settings['email_notifications_enabled']->DATA_TYPE)->toBe('tinyint')
        ->and($rules['alert_type']->COLUMN_TYPE)->toBe('varchar(30)')
        ->and($rules['days_before']->IS_NULLABLE)->toBe('YES')
        ->and($rules['days_before']->COLUMN_TYPE)->toContain('unsigned')
        ->and($recipients['document_alert_setting_id']->COLUMN_TYPE)->toContain('bigint')
        ->and($recipients['user_id']->COLUMN_TYPE)->toContain('bigint');
});

it('déclare les index uniques et clés étrangères des alertes sur MariaDB', function (): void {
    $indexes = DB::select(
        'SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX '
        .'FROM information_schema.STATISTICS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME IN (?, ?, ?) '
        .'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [
            'document_alert_settings_scope_effective_unique',
            'document_alert_rules_setting_type_slot_unique',
            'document_alert_recipients_setting_user_unique',
        ],
    );

    $indexMap = collect($indexes)->groupBy('INDEX_NAME')->map(
        static fn ($rows): array => [
            'columns' => $rows->pluck('COLUMN_NAME')->all(),
            'unique' => (int) $rows->first()->NON_UNIQUE === 0,
        ],
    )->all();

    expect($indexMap['document_alert_settings_scope_effective_unique']['columns'])->toBe(['scope_key', 'effective_from'])
        ->and($indexMap['document_alert_settings_scope_effective_unique']['unique'])->toBeTrue()
        ->and($indexMap['document_alert_rules_setting_type_slot_unique']['columns'])->toBe(['document_alert_setting_id', 'alert_type', 'slot'])
        ->and($indexMap['document_alert_rules_setting_type_slot_unique']['unique'])->toBeTrue()
        ->and($indexMap['document_alert_recipients_setting_user_unique']['columns'])->toBe(['document_alert_setting_id', 'user_id'])
        ->and($indexMap['document_alert_recipients_setting_user_unique']['unique'])->toBeTrue();

    $foreignKeys = DB::select(
        'SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE '
        .'FROM information_schema.KEY_COLUMN_USAGE k '
        .'INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
        .'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        .'WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN (?, ?, ?)',
        ['document_alert_settings', 'document_alert_rules', 'document_alert_recipients'],
    );

    $foreignKeyMap = collect($foreignKeys)->keyBy(
        static fn (object $foreignKey): string => $foreignKey->TABLE_NAME.'.'.$foreignKey->COLUMN_NAME,
    );

    expect($foreignKeyMap['document_alert_settings.category_id']->REFERENCED_TABLE_NAME)->toBe('document_categories')
        ->and($foreignKeyMap['document_alert_settings.category_id']->DELETE_RULE)->toBe('CASCADE')
        ->and($foreignKeyMap['document_alert_rules.document_alert_setting_id']->REFERENCED_TABLE_NAME)->toBe('document_alert_settings')
        ->and($foreignKeyMap['document_alert_rules.document_alert_setting_id']->DELETE_RULE)->toBe('CASCADE')
        ->and($foreignKeyMap['document_alert_recipients.document_alert_setting_id']->REFERENCED_TABLE_NAME)->toBe('document_alert_settings')
        ->and($foreignKeyMap['document_alert_recipients.user_id']->REFERENCED_TABLE_NAME)->toBe('users');
});

it('refuse deux instantanés globaux pour la même date sur MariaDB', function (): void {
    $setting = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-03-01',
    ]);

    expect(fn () => DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-03-01',
    ]))->toThrow(QueryException::class);

    $nextDay = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-03-02',
    ]);
    $category = DocumentCategory::factory()->create();
    $categorySetting = DocumentAlertSetting::factory()->create([
        'scope_key' => 'category:'.$category->id,
        'category_id' => $category->id,
        'effective_from' => '2026-03-01',
    ]);

    expect(DocumentAlertSetting::query()->where('effective_from', '2026-03-01')->count())->toBe(2)
        ->and($nextDay->scope_key)->toBe(DocumentAlertSetting::GLOBAL_SCOPE_KEY)
        ->and($categorySetting->scope_key)->toBe('category:'.$category->id)
        ->and($setting->effective_from->toDateString())->toBe('2026-03-01');
});

it('résout la configuration applicable à une date sur MariaDB', function (): void {
    $older = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-01-01',
        'is_enabled' => false,
    ]);
    DocumentAlertRule::factory()->for($older, 'setting')->create([
        'slot' => 1,
        'days_before' => 30,
        'is_enabled' => true,
    ]);
    DocumentAlertRule::factory()->for($older, 'setting')->create([
        'slot' => 2,
        'days_before' => 15,
        'is_enabled' => false,
    ]);
    DocumentAlertRule::factory()->for($older, 'setting')->create([
        'slot' => 3,
        'days_before' => 7,
        'is_enabled' => false,
    ]);

    $newer = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-02-01',
        'is_enabled' => true,
    ]);
    DocumentAlertRule::factory()->for($newer, 'setting')->create([
        'slot' => 1,
        'days_before' => 45,
        'is_enabled' => true,
    ]);
    DocumentAlertRule::factory()->for($newer, 'setting')->create([
        'slot' => 2,
        'days_before' => 20,
        'is_enabled' => true,
    ]);
    DocumentAlertRule::factory()->for($newer, 'setting')->create([
        'slot' => 3,
        'days_before' => 5,
        'is_enabled' => true,
    ]);

    $reader = app(DocumentAlertSettingsReader::class);
    $january = $reader->forDate(CarbonImmutable::parse('2026-01-15'));
    $february = $reader->forDate(CarbonImmutable::parse('2026-02-01'));

    expect($january->isEnabled)->toBeFalse()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $january->beforeExpirationRules))
        ->toBe([30, 15, 7])
        ->and($february->isEnabled)->toBeTrue()
        ->and(array_map(static fn (DocumentAlertRuleData $rule): int => $rule->daysBefore, $february->beforeExpirationRules))
        ->toBe([45, 20, 5]);
});
