<?php

use App\Domains\Clients\Contracts\ClientAvailability;
use App\Domains\Clients\Models\Client;

it('expose le contrat de disponibilité client sans modèle Eloquent', function (): void {
    $reflection = new ReflectionClass(ClientAvailability::class);
    $publicTypes = [];

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $returnType = $method->getReturnType();

        if ($returnType instanceof ReflectionNamedType) {
            $publicTypes[] = $returnType->getName();
        }

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType) {
                $publicTypes[] = $type->getName();
            }
        }
    }

    expect($reflection->isFinal())->toBeTrue()
        ->and($reflection->getNamespaceName())->toBe('App\Domains\Clients\Contracts')
        ->and($publicTypes)->not->toContain(Client::class);
});

it('garde les contrats Clients indépendants des modèles Eloquent', function (): void {
    expect('App\Domains\Clients\Contracts')
        ->not->toUse('App\Domains\Clients\Models');
});
