<?php

use App\Domains\Clients\Normalizers\EmailNormalizer;
use App\Domains\Clients\Normalizers\PhoneNormalizer;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Normalizers\VatNumberNormalizer;

it('normalise les SIREN en supprimant les séparateurs de présentation', function (): void {
    expect(new SirenNormalizer()->normalize(' 732 829 320 '))->toBe('732829320');
});

it('refuse les caractères non numériques dans un SIREN', function (): void {
    new SirenNormalizer()->normalize('732A29320');
})->throws(InvalidArgumentException::class);

it('normalise les SIRET en supprimant les séparateurs de présentation', function (): void {
    expect(new SiretNormalizer()->normalize('732 829 320 00074'))->toBe('73282932000074');
});

it('refuse les caractères non numériques dans un SIRET', function (): void {
    new SiretNormalizer()->normalize('7328293200007A');
})->throws(InvalidArgumentException::class);

it('normalise un numéro de TVA en majuscules sans séparateurs', function (): void {
    expect(new VatNumberNormalizer()->normalize(' fr  40-732.829.320 '))
        ->toBe('FR40732829320');
});

it('refuse un numéro de TVA sans préfixe pays', function (): void {
    new VatNumberNormalizer()->normalize('40732829320');
})->throws(InvalidArgumentException::class);

it('normalise une adresse e-mail en supprimant les espaces et en passant en minuscules', function (): void {
    expect(new EmailNormalizer()->normalize('  Contact@C2ME.FR '))
        ->toBe('contact@c2me.fr');
});

it('refuse une adresse e-mail invalide après normalisation', function (): void {
    new EmailNormalizer()->normalize(' contact@@c2me.fr ');
})->throws(InvalidArgumentException::class);

it('convertit un téléphone français national au format E.164', function (): void {
    expect(new PhoneNormalizer()->normalize('02 51 00 12 34'))
        ->toBe('+33251001234');
});

it('normalise un téléphone international en conservant son indicatif', function (): void {
    expect(new PhoneNormalizer()->normalize('+44 (0)20 7946 0958'))
        ->toBe('+442079460958');
});

it('conserve les parenthèses de présentation des indicatifs régionaux internationaux', function (): void {
    expect(new PhoneNormalizer()->normalize('+1 (202) 555-0123'))
        ->toBe('+12025550123');
});

it('convertit le préfixe international 00 en signe plus', function (): void {
    expect(new PhoneNormalizer()->normalize('0033 2 51 00 12 34'))
        ->toBe('+33251001234');
});

it('refuse un téléphone sans indicatif international ou format national français', function (): void {
    new PhoneNormalizer()->normalize('251001234');
})->throws(InvalidArgumentException::class);

it('refuse un téléphone contenant des lettres ou une extension', function (): void {
    new PhoneNormalizer()->normalize('02 51 00 12 34 poste 4');
})->throws(InvalidArgumentException::class);

it('refuse un téléphone qui ne respecte pas la longueur E.164', function (): void {
    new PhoneNormalizer()->normalize('+1');
})->throws(InvalidArgumentException::class);
