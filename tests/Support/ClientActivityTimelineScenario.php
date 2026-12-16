<?php

namespace Tests\Support;

use App\Domains\Clients\Data\ClientActivityTimelineEntry;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Models\ClientInteraction;
use App\Domains\Clients\Models\ClientNote;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Clients\Services\ClientCommercialConditionActivityRecorder;
use App\Models\User;

/**
 * Jeu de données déterministe partagé entre SQLite et MariaDB.
 *
 * Les identifiants des sources sont explicites afin que les snapshots soient
 * strictement comparables entre les deux moteurs.
 */
final class ClientActivityTimelineScenario
{
    /**
     * @return array{actor: User, client: Client}
     */
    public static function create(): array
    {
        $actor = User::factory()->create(['name' => 'Auteur Timeline']);
        $actor->givePermissionTo([
            'clients.clients.view',
            'clients.contacts.view',
            'clients.interactions.view',
            'clients.conditions_commerciales.view',
            'clients.archives.view',
            'documents.documents.view',
            'documents.versions.view',
        ]);

        $client = Client::factory()->create(['type' => 'company']);
        $activeEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence active']);
        $archivedEstablishment = ClientEstablishment::factory()->for($client)->create(['name' => 'Agence archivée']);
        $activeContact = ClientContact::factory()->for($client)->create([
            'title' => null,
            'first_name' => 'Camille',
            'last_name' => 'Martin',
        ]);
        $archivedContact = ClientContact::factory()->for($client)->create([
            'title' => null,
            'first_name' => 'Contact',
            'last_name' => 'Archivé',
        ]);
        $activeAddress = ClientAddress::factory()->for($client)->create([
            'label' => 'Siège',
            'city' => 'Nantes',
        ]);
        $archivedAddress = ClientAddress::factory()->for($client)->create([
            'label' => 'Agence',
            'city' => 'Rennes',
        ]);

        $archivedEstablishment->archive();
        $archivedContact->archive();
        $archivedAddress->archive();

        $subjects = [
            'client' => [$client->getMorphClass(), (int) $client->getKey()],
            'active_establishment' => [$activeEstablishment->getMorphClass(), (int) $activeEstablishment->getKey()],
            'archived_establishment' => [$archivedEstablishment->getMorphClass(), (int) $archivedEstablishment->getKey()],
            'active_contact' => [$activeContact->getMorphClass(), (int) $activeContact->getKey()],
            'archived_contact' => [$archivedContact->getMorphClass(), (int) $archivedContact->getKey()],
            'active_address' => [$activeAddress->getMorphClass(), (int) $activeAddress->getKey()],
            'archived_address' => [$archivedAddress->getMorphClass(), (int) $archivedAddress->getKey()],
        ];
        $contacts = [
            'active' => (int) $activeContact->getKey(),
            'archived' => (int) $archivedContact->getKey(),
            'none' => null,
        ];

        foreach (self::definitions() as $definition) {
            if ($definition['kind'] === 'log') {
                [$subjectType, $subjectId] = $subjects[$definition['subject']];

                ClientActivityLog::query()->forceCreate([
                    'id' => $definition['id'],
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'action' => $definition['action'],
                    'actor_user_id' => $definition['actor'] ? $actor->getKey() : null,
                    'occurred_at' => $definition['occurred_at'],
                    'context' => $definition['context'],
                ]);
            } elseif ($definition['kind'] === 'note') {
                ClientNote::query()->forceCreate([
                    'id' => $definition['id'],
                    'client_id' => $client->getKey(),
                    'user_id' => $definition['actor'] ? $actor->getKey() : null,
                    'content' => 'Note scénario '.$definition['id'],
                    'noted_at' => $definition['occurred_at'],
                ]);
            } else {
                ClientInteraction::query()->forceCreate([
                    'id' => $definition['id'],
                    'client_id' => $client->getKey(),
                    'contact_id' => $contacts[$definition['contact']],
                    'category' => ClientInteraction::CATEGORY_CALL,
                    'title' => 'Interaction scénario '.$definition['id'],
                    'description' => null,
                    'occurred_at' => $definition['occurred_at'],
                    'actor_user_id' => $definition['actor'] ? $actor->getKey() : null,
                ]);
            }
        }

        return ['actor' => $actor, 'client' => $client];
    }

    /**
     * @return list<array{
     *     kind: string,
     *     id: int,
     *     occurred_at: string,
     *     category: string,
     *     rank: int
     * }>
     */
    public static function expectedSignature(): array
    {
        $definitions = self::definitions();

        usort($definitions, static function (array $left, array $right): int {
            $timeComparison = strcmp($right['occurred_at'], $left['occurred_at']);

            if ($timeComparison !== 0) {
                return $timeComparison;
            }

            $leftRank = self::rankFor($left['kind']);
            $rightRank = self::rankFor($right['kind']);

            if ($leftRank !== $rightRank) {
                return $leftRank <=> $rightRank;
            }

            return $right['id'] <=> $left['id'];
        });

        return array_map(static fn (array $definition): array => [
            'kind' => $definition['kind'],
            'id' => $definition['id'],
            'occurred_at' => $definition['occurred_at'],
            'category' => $definition['category'],
            'rank' => self::rankFor($definition['kind']),
        ], $definitions);
    }

    /**
     * @param  iterable<int, ClientActivityTimelineEntry>  $entries
     * @return list<array{
     *     kind: string,
     *     id: int,
     *     occurred_at: string,
     *     category: string,
     *     rank: int
     * }>
     */
    public static function signatureOf(iterable $entries): array
    {
        $signature = [];

        foreach ($entries as $entry) {
            if ($entry->log !== null) {
                $kind = 'log';
                $id = (int) $entry->log->getKey();
            } elseif ($entry->note !== null) {
                $kind = 'note';
                $id = (int) $entry->note->getKey();
            } else {
                $kind = 'interaction';
                $id = (int) $entry->interaction?->getKey();
            }

            $signature[] = [
                'kind' => $kind,
                'id' => $id,
                'occurred_at' => $entry->occurredAt()->format('Y-m-d H:i:s'),
                'category' => $entry->category,
                'rank' => $entry->sortRank(),
            ];
        }

        return $signature;
    }

    private static function rankFor(string $kind): int
    {
        return match ($kind) {
            'log' => 0,
            'note' => 1,
            default => 2,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function definitions(): array
    {
        $tieTimestamp = '2026-04-10 12:00:00';
        $definitions = [
            ['kind' => 'log', 'id' => 8001, 'occurred_at' => $tieTimestamp, 'category' => 'Client', 'subject' => 'client', 'action' => ClientActivityRecorder::ACTION_CLIENT_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8002, 'occurred_at' => $tieTimestamp, 'category' => 'Établissement', 'subject' => 'active_establishment', 'action' => ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8003, 'occurred_at' => $tieTimestamp, 'category' => 'Contact', 'subject' => 'active_contact', 'action' => ClientActivityRecorder::ACTION_CONTACT_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8004, 'occurred_at' => $tieTimestamp, 'category' => 'Adresse', 'subject' => 'active_address', 'action' => ClientActivityRecorder::ACTION_ADDRESS_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8005, 'occurred_at' => $tieTimestamp, 'category' => 'Établissement', 'subject' => 'archived_establishment', 'action' => ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8006, 'occurred_at' => $tieTimestamp, 'category' => 'Contact', 'subject' => 'archived_contact', 'action' => ClientActivityRecorder::ACTION_CONTACT_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'log', 'id' => 8007, 'occurred_at' => $tieTimestamp, 'category' => 'Adresse', 'subject' => 'archived_address', 'action' => ClientActivityRecorder::ACTION_ADDRESS_UPDATED, 'actor' => true, 'context' => []],
            ['kind' => 'note', 'id' => 8101, 'occurred_at' => $tieTimestamp, 'category' => 'Note', 'actor' => true],
            ['kind' => 'note', 'id' => 8102, 'occurred_at' => $tieTimestamp, 'category' => 'Note', 'actor' => true],
            ['kind' => 'interaction', 'id' => 8201, 'occurred_at' => $tieTimestamp, 'category' => 'Interaction', 'actor' => true, 'contact' => 'active'],
            ['kind' => 'interaction', 'id' => 8202, 'occurred_at' => $tieTimestamp, 'category' => 'Interaction', 'actor' => true, 'contact' => 'archived'],
            ['kind' => 'log', 'id' => 8008, 'occurred_at' => '2026-04-09 08:15:00', 'category' => 'Document', 'subject' => 'client', 'action' => ClientActivityRecorder::ACTION_DOCUMENT_CREATED, 'actor' => true, 'context' => ['document_title' => 'Contrat']],
            ['kind' => 'log', 'id' => 8009, 'occurred_at' => '2026-04-09 08:15:00', 'category' => 'Client', 'subject' => 'client', 'action' => ClientCommercialConditionActivityRecorder::ACTION_CREATED, 'actor' => true, 'context' => []],
            ['kind' => 'note', 'id' => 8103, 'occurred_at' => '2026-04-08 08:15:00', 'category' => 'Note', 'actor' => false],
            ['kind' => 'interaction', 'id' => 8203, 'occurred_at' => '2026-04-08 08:15:00', 'category' => 'Interaction', 'actor' => false, 'contact' => 'none'],
            ['kind' => 'log', 'id' => 8010, 'occurred_at' => '2026-04-08 08:15:00', 'category' => 'Client', 'subject' => 'client', 'action' => 'archived', 'actor' => false, 'context' => []],
        ];

        foreach (range(1, 28) as $day) {
            $occurredAt = sprintf('2026-03-%02d 09:00:00', $day);
            $definitions[] = [
                'kind' => 'log',
                'id' => 8020 + $day,
                'occurred_at' => $occurredAt,
                'category' => 'Client',
                'subject' => 'client',
                'action' => ClientActivityRecorder::ACTION_CLIENT_UPDATED,
                'actor' => true,
                'context' => [],
            ];
        }

        foreach (range(1, 10) as $day) {
            $occurredAt = sprintf('2026-03-%02d 09:00:00', $day);
            $definitions[] = [
                'kind' => 'note',
                'id' => 8110 + $day,
                'occurred_at' => $occurredAt,
                'category' => 'Note',
                'actor' => true,
            ];
            $definitions[] = [
                'kind' => 'interaction',
                'id' => 8210 + $day,
                'occurred_at' => $occurredAt,
                'category' => 'Interaction',
                'actor' => true,
                'contact' => 'active',
            ];
        }

        return $definitions;
    }
}
