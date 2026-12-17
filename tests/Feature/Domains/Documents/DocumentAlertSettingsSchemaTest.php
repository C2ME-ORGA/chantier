<?php

use App\Domains\Documents\Data\DocumentAlertType;
use App\Domains\Documents\Models\DocumentAlertRule;
use App\Domains\Documents\Models\DocumentAlertSetting;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('expose les tables et colonnes de configuration des alertes documentaires', function (): void {
    expect(Schema::hasTable('document_alert_settings'))->toBeTrue()
        ->and(Schema::hasTable('document_alert_rules'))->toBeTrue()
        ->and(Schema::hasTable('document_alert_recipients'))->toBeTrue()
        ->and(Schema::hasColumns('document_alert_settings', [
            'id',
            'scope_key',
            'category_id',
            'is_enabled',
            'in_app_notifications_enabled',
            'email_notifications_enabled',
            'effective_from',
            'created_at',
            'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('document_alert_rules', [
            'id',
            'document_alert_setting_id',
            'alert_type',
            'slot',
            'days_before',
            'is_enabled',
            'created_at',
            'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('document_alert_recipients', [
            'id',
            'document_alert_setting_id',
            'user_id',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $settingColumns = collect(Schema::getColumns('document_alert_settings'))->keyBy('name');
    $ruleColumns = collect(Schema::getColumns('document_alert_rules'))->keyBy('name');

    expect($settingColumns['scope_key']['nullable'])->toBeFalse()
        ->and($settingColumns['category_id']['nullable'])->toBeTrue()
        ->and($settingColumns['effective_from']['nullable'])->toBeFalse()
        ->and($ruleColumns['days_before']['nullable'])->toBeTrue();
});

it('déclare les contraintes d’unicité et les clés étrangères attendues', function (): void {
    $settingIndexes = collect(Schema::getIndexes('document_alert_settings'))->keyBy('name');
    $ruleIndexes = collect(Schema::getIndexes('document_alert_rules'))->keyBy('name');
    $recipientIndexes = collect(Schema::getIndexes('document_alert_recipients'))->keyBy('name');

    expect($settingIndexes['document_alert_settings_scope_effective_unique']['unique'])->toBeTrue()
        ->and($settingIndexes['document_alert_settings_scope_effective_unique']['columns'])->toBe(['scope_key', 'effective_from'])
        ->and($settingIndexes)->toHaveKey('document_alert_settings_category_id_index')
        ->and($ruleIndexes['document_alert_rules_setting_type_slot_unique']['unique'])->toBeTrue()
        ->and($ruleIndexes['document_alert_rules_setting_type_slot_unique']['columns'])->toBe(['document_alert_setting_id', 'alert_type', 'slot'])
        ->and($recipientIndexes['document_alert_recipients_setting_user_unique']['unique'])->toBeTrue()
        ->and($recipientIndexes['document_alert_recipients_setting_user_unique']['columns'])->toBe(['document_alert_setting_id', 'user_id']);

    $ruleForeignKeys = collect(Schema::getForeignKeys('document_alert_rules'))->keyBy(
        static fn (array $foreignKey): string => implode(',', $foreignKey['columns']),
    );
    $recipientForeignKeys = collect(Schema::getForeignKeys('document_alert_recipients'))->keyBy(
        static fn (array $foreignKey): string => implode(',', $foreignKey['columns']),
    );

    expect($ruleForeignKeys['document_alert_setting_id']['foreign_table'])->toBe('document_alert_settings')
        ->and($recipientForeignKeys['document_alert_setting_id']['foreign_table'])->toBe('document_alert_settings')
        ->and($recipientForeignKeys['user_id']['foreign_table'])->toBe('users');
});

it('crée un instantané global pour une date donnée et en refuse un second', function (): void {
    $setting = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-12-17',
    ]);

    expect($setting->scope_key)->toBe(DocumentAlertSetting::GLOBAL_SCOPE_KEY)
        ->and($setting->category_id)->toBeNull()
        ->and($setting->effective_from->toDateString())->toBe('2026-12-17');

    expect(fn () => DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-12-17',
    ]))->toThrow(QueryException::class);

    expect(DocumentAlertSetting::query()->where('effective_from', '2026-12-17')->count())->toBe(1);
});

it('autorise un autre instantané global à une autre date et une autre portée à la même date', function (): void {
    DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-12-17',
    ]);

    $nextDay = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-12-18',
    ]);
    $category = DocumentCategory::factory()->create();
    $categorySetting = DocumentAlertSetting::factory()->create([
        'scope_key' => 'category:'.$category->id,
        'category_id' => $category->id,
        'effective_from' => '2026-12-17',
    ]);

    expect($nextDay->scope_key)->toBe(DocumentAlertSetting::GLOBAL_SCOPE_KEY)
        ->and($categorySetting->scope_key)->toBe('category:'.$category->id)
        ->and(DocumentAlertSetting::query()->count())->toBe(3);
});

it('hydrate les relations, les enum et les dates de la configuration', function (): void {
    $setting = DocumentAlertSetting::factory()->create([
        'effective_from' => '2026-12-17',
        'is_enabled' => false,
    ]);
    $rule = DocumentAlertRule::factory()->for($setting, 'setting')->create([
        'alert_type' => DocumentAlertType::BeforeExpiration,
        'slot' => 2,
        'days_before' => 15,
        'is_enabled' => false,
    ]);
    $recipient = User::factory()->create();
    $setting->recipients()->attach($recipient);

    $fresh = DocumentAlertSetting::query()->with(['rules', 'recipients'])->findOrFail($setting->id);

    expect($fresh->is_enabled)->toBeFalse()
        ->and($fresh->effective_from->toDateString())->toBe('2026-12-17')
        ->and(DB::table('document_alert_settings')->where('id', $setting->id)->value('effective_from'))->toBe('2026-12-17')
        ->and($fresh->rules)->toHaveCount(1)
        ->and($fresh->rules->first()->alert_type)->toBe(DocumentAlertType::BeforeExpiration)
        ->and($fresh->rules->first()->days_before)->toBe(15)
        ->and($fresh->rules->first()->is_enabled)->toBeFalse()
        ->and($fresh->recipients->pluck('id')->all())->toBe([$recipient->id])
        ->and($rule->setting->is($setting))->toBeTrue();
});

it('refuse deux règles de même type et de même emplacement pour un instantané', function (): void {
    $setting = DocumentAlertSetting::factory()->create();
    DocumentAlertRule::factory()->for($setting, 'setting')->create([
        'alert_type' => DocumentAlertType::BeforeExpiration,
        'slot' => 1,
    ]);

    expect(fn () => DocumentAlertRule::factory()->for($setting, 'setting')->create([
        'alert_type' => DocumentAlertType::BeforeExpiration,
        'slot' => 1,
    ]))->toThrow(QueryException::class);
});

it('supprime en cascade les règles et destinataires d’un instantané', function (): void {
    $setting = DocumentAlertSetting::factory()->create();
    DocumentAlertRule::factory()->for($setting, 'setting')->create();
    $recipient = User::factory()->create();
    $setting->recipients()->attach($recipient);

    DB::table('document_alert_settings')->where('id', $setting->id)->delete();

    expect(DB::table('document_alert_rules')->where('document_alert_setting_id', $setting->id)->count())->toBe(0)
        ->and(DB::table('document_alert_recipients')->where('document_alert_setting_id', $setting->id)->count())->toBe(0);
});
