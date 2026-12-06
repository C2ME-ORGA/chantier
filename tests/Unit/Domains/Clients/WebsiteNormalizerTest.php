<?php

use App\Domains\Clients\Normalizers\WebsiteNormalizer;

it('normalise un site internet sans protocole ni préfixe www', function (): void {
    $normalizer = new WebsiteNormalizer;

    expect($normalizer->normalize(' HTTPS://WWW.Example.COM/ '))->toBe('example.com')
        ->and($normalizer->normalize('http://example.com'))->toBe('example.com')
        ->and($normalizer->normalize('https://example.com/'))->toBe('example.com');
});

it('conserve le chemin significatif et retire le slash final', function (): void {
    $normalizer = new WebsiteNormalizer;

    expect($normalizer->normalize('https://www.example.com/contact/'))->toBe('example.com/contact');
});

it('conserve les sous-domaines distincts', function (): void {
    $normalizer = new WebsiteNormalizer;

    expect($normalizer->normalize('https://blog.example.com'))->toBe('blog.example.com')
        ->and($normalizer->normalize('https://blog.example.com'))->not->toBe($normalizer->normalize('https://example.com'));
});

it('retourne null pour une valeur vide ou invalide', function (?string $value): void {
    expect((new WebsiteNormalizer)->normalize($value))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'spaces' => ['   '],
    'scheme only' => ['https://'],
    'www only' => ['www.'],
    'internal space' => ['example .com'],
]);
