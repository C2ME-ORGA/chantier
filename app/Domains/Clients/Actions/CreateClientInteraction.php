<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreateClientInteraction
{
    use InteractsWithClientRelations;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, array $data): ClientInteraction
    {
        $this->authorize(
            $actor,
            'clients.interactions.create',
            'Vous n’êtes pas autorisé à ajouter une interaction à ce client.',
        );

        $category = $this->category($data['category'] ?? null);
        $title = $this->requiredString(
            $data['title'] ?? null,
            'title',
            'Le titre de l’interaction est obligatoire.',
        );

        if (mb_strlen($title) > 255) {
            throw ValidationException::withMessages([
                'title' => 'Le titre de l’interaction ne peut pas dépasser 255 caractères.',
            ]);
        }

        $description = $this->stringOrNull($data['description'] ?? null);
        $occurredAt = $this->occurredAt($data['occurred_at'] ?? null);
        $contactId = $this->optionalIdentifier(
            $data['contact_id'] ?? null,
            'contact_id',
            'L’identifiant du contact est invalide.',
        );

        return DB::transaction(function () use ($actor, $client, $category, $title, $description, $occurredAt, $contactId): ClientInteraction {
            $lockedClient = $this->lockActiveClient($client);
            $contact = $this->resolveInteractionContact($lockedClient, $contactId);

            $interaction = new ClientInteraction;
            $interaction->client_id = $lockedClient->getKey();
            $interaction->contact_id = $contact?->getKey();
            $interaction->category = $category;
            $interaction->title = $title;
            $interaction->description = $description;
            $interaction->occurred_at = $occurredAt;
            $interaction->actor_user_id = $actor->getKey();
            $interaction->save();

            return $interaction->refresh();
        }, attempts: 3);
    }

    private function category(mixed $value): string
    {
        $category = $this->stringOrNull($value);

        if ($category === null) {
            throw ValidationException::withMessages([
                'category' => 'Le type d’interaction est obligatoire.',
            ]);
        }

        if (! in_array($category, ClientInteraction::CATEGORIES, true)) {
            throw ValidationException::withMessages([
                'category' => 'Le type d’interaction sélectionné est invalide.',
            ]);
        }

        return $category;
    }

    private function occurredAt(mixed $value): Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                'occurred_at' => 'La date de l’interaction est obligatoire.',
            ]);
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'occurred_at' => 'La date de l’interaction est invalide.',
            ]);
        }
    }

    private function resolveInteractionContact(Client $client, ?int $contactId): ?ClientContact
    {
        if ($contactId === null) {
            return null;
        }

        $contact = ClientContact::withArchived()->whereKey($contactId)->first();

        if (! $contact instanceof ClientContact) {
            throw $this->invalidContact();
        }

        if ($contact->client_id !== null) {
            if ((int) $contact->client_id !== (int) $client->getKey()) {
                throw $this->invalidContact();
            }
        } elseif ($contact->client_establishment_id !== null) {
            $establishment = ClientEstablishment::withArchived()
                ->whereKey($contact->client_establishment_id)
                ->where('client_id', $client->getKey())
                ->first();

            if (! $establishment instanceof ClientEstablishment) {
                throw $this->invalidContact();
            }

            if ($establishment->archived_at !== null) {
                throw ValidationException::withMessages([
                    'contact_id' => 'L’établissement du contact sélectionné est archivé.',
                ]);
            }
        } else {
            throw $this->invalidContact();
        }

        if ($contact->archived_at !== null) {
            throw ValidationException::withMessages([
                'contact_id' => 'Le contact sélectionné est archivé.',
            ]);
        }

        return $contact;
    }

    private function invalidContact(): ValidationException
    {
        return ValidationException::withMessages([
            'contact_id' => 'Le contact est introuvable, archivé ou n’appartient pas à ce client.',
        ]);
    }
}
