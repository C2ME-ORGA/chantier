<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientNote;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AddClientNote
{
    use InteractsWithClientRelations;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, array $data): ClientNote
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à ajouter une note à ce client.');

        $client = $this->activeClient($client);

        $content = $this->requiredString(
            $data['content'] ?? null,
            'content',
            'Le contenu de la note est obligatoire.',
        );

        $notedAt = $this->notedAt($data['noted_at'] ?? null);

        $note = new ClientNote;
        $note->client_id = $client->getKey();
        $note->user_id = $actor->getKey();
        $note->content = $content;
        $note->noted_at = $notedAt;
        $note->save();

        return $note->refresh();
    }

    private function notedAt(mixed $value): Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return Carbon::now();
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'noted_at' => 'La date de la note est invalide.',
            ]);
        }
    }
}
