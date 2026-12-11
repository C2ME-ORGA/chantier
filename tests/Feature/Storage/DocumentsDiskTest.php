<?php

use Illuminate\Support\Facades\Route;

test('le disque documentaire est local, privé et non servi', function (): void {
    $disk = config('filesystems.disks.documents');

    expect($disk)->toBeArray()
        ->and($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/private/documents'))
        ->and($disk['visibility'])->toBe('private')
        ->and($disk['serve'])->toBeFalse()
        ->and($disk['throw'])->toBeTrue();
});

test('le disque documentaire ne crée aucune route de service', function (): void {
    expect(Route::has('storage.documents'))->toBeFalse()
        ->and(Route::has('storage.documents.upload'))->toBeFalse();
});

test('le disque local conserve exactement sa configuration', function (): void {
    expect(config('filesystems.disks.local'))->toBe([
        'driver' => 'local',
        'root' => storage_path('app/private'),
        'serve' => true,
        'throw' => false,
        'report' => false,
    ]);
});
