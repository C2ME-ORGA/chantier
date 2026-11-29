<?php

use App\Domains\Identity\Actions\RecordSecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('applique le schéma du journal de sécurité sur MariaDB', function () {
    expect(Schema::hasColumns('user_security_events', [
        'id',
        'user_id',
        'user_device_id',
        'event',
        'channel',
        'ip_address',
        'user_agent',
        'context',
        'occurred_at',
        'created_at',
    ]))->toBeTrue();
});

test('persiste un événement de sécurité et ses relations sur MariaDB', function () {
    $user = User::factory()->create();
    $device = $user->devices()->create([
        'uuid' => '550e8400-e29b-41d4-a716-446655440013',
    ]);

    $event = app(RecordSecurityEvent::class)->handle(
        event: 'device.registered',
        channel: 'web',
        user: $user,
        device: $device,
        context: ['source' => 'login'],
    );

    expect($event->exists)->toBeTrue()
        ->and($user->securityEvents()->sole()->is($event))->toBeTrue()
        ->and($device->securityEvents()->sole()->is($event))->toBeTrue();
});


test('expose les index et clés étrangères Identity attendus sur MariaDB', function () {
    $indexes = DB::select(
        'SELECT INDEX_NAME AS index_name, SEQ_IN_INDEX AS sequence, COLUMN_NAME AS column_name '
        .'FROM information_schema.STATISTICS '
        .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME IN (?, ?, ?) '
        .'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [
            'user_security_events',
            'user_security_events_user_id_occurred_at_index',
            'user_security_events_user_device_id_occurred_at_index',
            'user_security_events_event_occurred_at_index',
        ],
    );

    $indexColumns = collect($indexes)
        ->groupBy('index_name')
        ->map(fn ($rows) => $rows->pluck('column_name')->all())
        ->all();

    expect($indexColumns)->toBe([
        'user_security_events_event_occurred_at_index' => ['event', 'occurred_at'],
        'user_security_events_user_device_id_occurred_at_index' => ['user_device_id', 'occurred_at'],
        'user_security_events_user_id_occurred_at_index' => ['user_id', 'occurred_at'],
    ]);

    $foreignKeys = DB::select(
        'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, '
        .'REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column '
        .'FROM information_schema.KEY_COLUMN_USAGE '
        .'WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL '
        .'AND ((TABLE_NAME = ? AND COLUMN_NAME IN (?, ?)) '
        .'OR (TABLE_NAME = ? AND COLUMN_NAME = ?) '
        .'OR (TABLE_NAME = ? AND COLUMN_NAME = ?))',
        [
            'user_security_events', 'user_id', 'user_device_id',
            'sessions', 'device_id',
            'personal_access_tokens', 'device_id',
        ],
    );

    $foreignKeyMap = collect($foreignKeys)
        ->mapWithKeys(fn (object $row) => [
            $row->table_name.'.'.$row->column_name => [
                $row->referenced_table,
                $row->referenced_column,
            ],
        ])
        ->all();
    ksort($foreignKeyMap);

    $expectedForeignKeyMap = [
        'user_security_events.user_id' => ['users', 'id'],
        'user_security_events.user_device_id' => ['user_devices', 'id'],
        'sessions.device_id' => ['user_devices', 'id'],
        'personal_access_tokens.device_id' => ['user_devices', 'id'],
    ];
    ksort($expectedForeignKeyMap);

    expect($foreignKeyMap)->toBe($expectedForeignKeyMap);
});

test('applique ON DELETE SET NULL aux références d appareil sur MariaDB', function () {
    $user = User::factory()->create();
    $device = $user->devices()->create([
        'uuid' => '550e8400-e29b-41d4-a716-446655440023',
    ]);

    DB::table('sessions')->insert([
        'id' => 'identity-device-fk-mariadb-test',
        'user_id' => $user->getKey(),
        'device_id' => $device->getKey(),
        'ip_address' => null,
        'user_agent' => null,
        'payload' => 'payload',
        'last_activity' => time(),
    ]);

    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->getKey(),
        'name' => 'identity-device-fk-mariadb-test',
        'token' => hash('sha256', 'identity-device-fk-mariadb-test'),
        'abilities' => json_encode(['*'], JSON_THROW_ON_ERROR),
        'device_id' => $device->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('user_devices')->where('id', $device->getKey())->delete();

    expect(DB::table('sessions')->where('id', 'identity-device-fk-mariadb-test')->value('device_id'))
        ->toBeNull()
        ->and(DB::table('personal_access_tokens')
            ->where('name', 'identity-device-fk-mariadb-test')
            ->value('device_id'))->toBeNull();
});
