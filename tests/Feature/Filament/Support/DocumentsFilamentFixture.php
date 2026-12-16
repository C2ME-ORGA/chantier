<?php

namespace Tests\Feature\Filament\Support;

use App\Domains\Clients\Models\Client;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Support\Str;

final class DocumentsFilamentFixture
{
    public static function director(): User
    {
        $user = User::factory()->create();
        $user->assignRole('DIR');
        $user->saveAppAuthenticationSecret('test-totp-secret');

        return $user;
    }

    public static function user(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_merge(
            ['identity.admin_panel.access'],
            array_values($permissions),
        ));
        $user->saveAppAuthenticationSecret('test-totp-secret');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function document(Client $client, array $attributes = []): Document
    {
        if (! array_key_exists('category_id', $attributes)) {
            $type = is_string($attributes['type'] ?? null) ? trim($attributes['type']) : 'plan';
            $code = $type === '' ? 'plan' : $type;
            $category = DocumentCategory::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name' => Str::headline($code),
                    'description' => null,
                    'is_active' => true,
                    'sort_order' => 0,
                ],
            );

            $attributes['category_id'] = $category->getKey();
            $attributes['type'] = $category->code;
        }

        return Document::factory()
            ->forClient($client->getKey())
            ->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function version(
        Document $document,
        int $versionNumber,
        array $attributes = [],
    ): DocumentVersion {
        return DocumentVersion::factory()
            ->forDocument($document)
            ->create(array_merge([
                'version_number' => $versionNumber,
            ], $attributes));
    }
}
