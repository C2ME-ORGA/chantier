<?php

/**
 * @return array<string, array<string, mixed>>
 */
function c2meThemeManifest(): array
{
    $path = public_path('build/manifest.json');

    if (! is_file($path)) {
        test()->markTestSkipped('Manifest Vite absent : exécutez `npm run build` avant ce test.');
    }

    $manifest = json_decode((string) file_get_contents($path), true);

    expect($manifest)->toBeArray();

    return $manifest;
}

test('le manifest Vite Plus expose le thème Filament C2ME avec un fichier physique', function (): void {
    $manifest = c2meThemeManifest();

    expect($manifest)->toHaveKey('resources/css/filament/admin/theme.css');

    $entry = $manifest['resources/css/filament/admin/theme.css'];
    $path = public_path('build/'.$entry['file']);

    expect($entry['isEntry'] ?? false)->toBeTrue()
        ->and($path)->toBeFile()
        ->and(filesize($path))->toBeGreaterThan(0);
});

test('le thème compilé contient les tokens C2ME, les surcharges Filament et les utilitaires des composants', function (): void {
    $manifest = c2meThemeManifest();
    $css = (string) file_get_contents(public_path('build/'.$manifest['resources/css/filament/admin/theme.css']['file']));

    expect($css)
        ->toContain('--color-c2me-600:')
        ->toContain('#2c617b')
        ->toContain('--c2me-surface')
        ->toContain('--c2me-space-1:.25rem')
        ->toContain('bg-c2me-surface')
        ->toContain('text-c2me-text-muted')
        ->toContain('rounded-c2me-lg')
        ->toContain('fi-sidebar-item.fi-active')
        ->toContain('fi-simple-layout')
        ->toContain('prefers-reduced-motion')
        ->toContain('bg-emerald-50')
        ->toContain('bg-amber-50')
        ->toContain('bg-rose-50')
        ->toContain('bg-sky-50');
});
