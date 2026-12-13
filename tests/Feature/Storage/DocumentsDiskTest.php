<?php

use Illuminate\Support\Facades\Route;

test('le disque documentaire est local, privé, non servi et couvert par les sauvegardes', function (): void {
    $disk = config('filesystems.disks.documents');

    expect($disk)->toBeArray()
        ->and($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/private/documents'))
        ->and($disk['root'])->toStartWith(storage_path('app/private'))
        ->and($disk['visibility'])->toBe('private')
        ->and($disk['serve'])->toBeFalse()
        ->and($disk['throw'])->toBeTrue()
        ->and($disk['permissions'])->toBe([
            'file' => [
                'public' => 0644,
                'private' => 0640,
            ],
            'dir' => [
                'public' => 0755,
                'private' => 0750,
            ],
        ]);
});

test('aucun disque ne crée de route de service documentaire', function (): void {
    expect(Route::has('storage.documents'))->toBeFalse()
        ->and(Route::has('storage.documents.upload'))->toBeFalse()
        ->and(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
});

test('le disque local ne sert plus de fichiers privés', function (): void {
    expect(config('filesystems.disks.local'))->toBe([
        'driver' => 'local',
        'root' => storage_path('app/private'),
        'serve' => false,
        'throw' => false,
        'report' => false,
    ]);
});
