<?php

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Services\ClientReferenceGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('generates sequential client references with six digits', function (): void {
    $generator = new ClientReferenceGenerator;

    expect($generator->generate())->toBe('CLI-000001')
        ->and($generator->generate())->toBe('CLI-000002')
        ->and($generator->generate())->toBe('CLI-000003');
});

it('does not truncate references after six digits', function (): void {
    DB::table('client_reference_sequences')
        ->where('name', 'client')
        ->update(['next_value' => 1000000]);

    expect((new ClientReferenceGenerator)->generate())->toBe('CLI-1000000');
});

it('fails explicitly when the client sequence is missing', function (): void {
    DB::table('client_reference_sequences')->where('name', 'client')->delete();

    expect(fn () => (new ClientReferenceGenerator)->generate())
        ->toThrow(RuntimeException::class, 'La séquence des références clients est introuvable.');
});


it('generates the client reference automatically when creating a client', function (): void {
    $client = Client::factory()->create(['reference' => 'CLI-999999']);

    expect($client->reference)->toBe('CLI-000001');
});

it('prevents changing a client reference after creation', function (): void {
    $client = Client::factory()->create();

    expect(fn () => $client->update(['reference' => 'CLI-999999']))
        ->toThrow(ValidationException::class);

    expect($client->fresh()->reference)->toBe('CLI-000001');
});
