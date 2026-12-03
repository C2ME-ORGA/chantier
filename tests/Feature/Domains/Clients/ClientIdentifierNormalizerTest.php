<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientContactMethod;
use App\Domains\Clients\Services\ClientIdentifierNormalizer;
use App\Domains\Clients\Services\InseeSireneVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

it('normalizes and validates all supported client identifier fields', function (): void {
    $result = (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 320',
        'siret' => '732 829 320 00074',
        'vat_number' => 'fr44 732.829.320',
        'email' => '  Contact@C2ME.FR ',
        'phone' => '02 51 00 12 34',
        'legal_name' => 'C2ME',
    ]);

    expect($result)->toMatchArray([
        'siren' => '732829320',
        'siret' => '73282932000074',
        'vat_number' => 'FR44732829320',
        'email' => 'contact@c2me.fr',
        'phone' => '+33251001234',
        'legal_name' => 'C2ME',
    ]);
});

it('validates the SIRET against the normalized SIREN', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 320',
        'siret' => '123 456 789 00015',
    ]))->toThrow(ValidationException::class);
});

it('rejects invalid identifiers after normalization', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => '732 829 321',
    ]))->toThrow(ValidationException::class);
});

it('rejects invalid email and phone values with field validation errors', function (): void {
    try {
        (new ClientIdentifierNormalizer)->normalizeAndValidate([
            'email' => 'contact@@c2me.fr',
        ]);
        test()->fail('An invalid email should be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('email');
    }

    try {
        (new ClientIdentifierNormalizer)->normalizeAndValidate([
            'phone' => '02 51 ABC',
        ]);
        test()->fail('An invalid phone should be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('phone');
    }
});

it('keeps absent and empty optional fields nullable and preserves unrelated attributes', function (): void {
    $result = (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'email' => '',
        'phone' => null,
        'legal_name' => 'C2ME',
    ]);

    expect($result)->toMatchArray([
        'email' => null,
        'phone' => null,
        'legal_name' => 'C2ME',
    ]);
});

it('treats whitespace-only optional values as null', function (): void {
    $result = (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'email' => '   ',
        'phone' => "\t ",
        'siren' => ' ',
    ]);

    expect($result)->toMatchArray([
        'email' => null,
        'phone' => null,
        'siren' => null,
    ]);
});

it('rejects non-string identifier values as validation errors', function (): void {
    expect(fn () => (new ClientIdentifierNormalizer)->normalizeAndValidate([
        'siren' => 732829320,
    ]))->toThrow(ValidationException::class);
});

it('normalizes and validates company identifiers before persisting company details', function (): void {
    $client = Client::factory()->create();

    $details = $client->companyDetails()->create([
        'legal_name' => 'C2ME',
        'siren' => '732 829 320',
        'vat_number' => 'fr44 732.829.320',
    ]);

    expect($details->fresh()->siren)->toBe('732829320')
        ->and($details->fresh()->vat_number)->toBe('FR44732829320');
});

it('rejects invalid company identifiers when persisting company details', function (): void {
    $client = Client::factory()->create();

    expect(fn () => $client->companyDetails()->create([
        'legal_name' => 'C2ME',
        'siren' => '732829321',
    ]))->toThrow(ValidationException::class);
});

it('normalizes and validates SIRET before persisting an establishment', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'C2ME',
        'siren' => '732829320',
    ]);

    $establishment = $client->establishments()->create([
        'name' => 'Siège',
        'siret' => '732 829 320 00074',
    ]);

    expect($establishment->fresh()->siret)->toBe('73282932000074');
});

it('rejects an establishment SIRET inconsistent with the company SIREN', function (): void {
    $client = Client::factory()->create();
    $client->companyDetails()->create([
        'legal_name' => 'C2ME',
        'siren' => '732829320',
    ]);

    expect(fn () => $client->establishments()->create([
        'name' => 'Établissement secondaire',
        'siret' => '12345678900015',
    ]))->toThrow(ValidationException::class);
});

it('normalizes and validates email and phone contact methods before persistence', function (): void {
    $contact = ClientContact::factory()->create();

    $email = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => '  Contact@C2ME.FR ',
    ]);
    $phone = ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '02 51 00 12 34',
    ]);

    expect($email->fresh()->value)->toBe('contact@c2me.fr')
        ->and($phone->fresh()->value)->toBe('+33251001234');
});

it('rejects invalid email and phone contact methods before persistence', function (): void {
    $contact = ClientContact::factory()->create();

    expect(fn () => ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 'contact@@c2me.fr',
    ]))->toThrow(ValidationException::class);

    expect(fn () => ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'phone',
        'value' => '02 51 ABC',
    ]))->toThrow(ValidationException::class);
});

it('rejects non-string contact method values with a validation error', function (): void {
    $contact = ClientContact::factory()->create();

    expect(fn () => ClientContactMethod::factory()->for($contact, 'contact')->create([
        'channel' => 'email',
        'value' => 12345,
    ]))->toThrow(ValidationException::class);
});

it('rejects company details for an individual client', function (): void {
    $client = Client::factory()->individual()->create();

    expect(fn () => $client->companyDetails()->create([
        'legal_name' => 'Données société interdites',
    ]))->toThrow(ValidationException::class);
});

it('rejects individual details for a company client', function (): void {
    $client = Client::factory()->create();

    expect(fn () => $client->individualDetails()->create([
        'first_name' => 'Alex',
        'last_name' => 'Exemple',
    ]))->toThrow(ValidationException::class);
});

it('does not make client persistence dependent on INSEE availability', function (): void {
    config([
        'services.insee.sirene_base_url' => 'https://api.insee.fr/api-sirene/3.11',
        'services.insee.sirene_api_key' => 'test-api-key',
    ]);
    Http::fake(['*' => Http::response([], 503)]);

    $verification = (new InseeSireneVerifier)->verifySiren('732829320');

    expect($verification->isUnavailable())->toBeTrue();

    $client = Client::factory()->create();
    $details = $client->companyDetails()->create([
        'legal_name' => 'C2ME',
        'siren' => '732829320',
    ]);

    expect($details->exists)->toBeTrue()
        ->and($details->fresh()->siren)->toBe('732829320');
});
