<?php

namespace Database\Factories;

use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DocumentVersion> */
class DocumentVersionFactory extends Factory
{
    protected $model = DocumentVersion::class;

    public function definition(): array
    {
        $token = (string) Str::uuid();

        return [
            'document_id' => Document::factory(),
            'original_name' => fake()->word().'.pdf',
            'version_number' => 1,
            'storage_name' => fn (array $attributes): string => (string) $attributes['version_number'].'-'.$token.'.pdf',
            'storage_path' => fn (array $attributes): string => (string) $attributes['document_id'].'/'.(string) $attributes['storage_name'],
            'mime_type' => 'application/pdf',
            'size_bytes' => fake()->numberBetween(1, 5_000_000),
            'checksum_sha256' => hash('sha256', $token),
            'storage_operation_id' => (string) Str::uuid(),
            'uploaded_by_user_id' => null,
            'issued_at' => null,
            'expires_at' => null,
        ];
    }

    public function initial(): static
    {
        return $this->state(fn (): array => ['version_number' => 1]);
    }

    /**
     * Définit explicitement le numéro de version fourni par l'appelant.
     *
     * Cette factory ne calcule pas la prochaine version disponible en base :
     * la logique métier de numérotation sera portée par les Actions dédiées.
     */
    public function next(int $versionNumber = 2): static
    {
        return $this->state(fn (): array => ['version_number' => $versionNumber]);
    }

    public function forDocument(Document $document): static
    {
        return $this->state(fn (): array => ['document_id' => $document->getKey()]);
    }

    public function uploadedBy(User $user): static
    {
        return $this->state(fn (): array => ['uploaded_by_user_id' => $user->getKey()]);
    }

    public function withoutUploader(): static
    {
        return $this->state(fn (): array => ['uploaded_by_user_id' => null]);
    }

    public function issued(): static
    {
        return $this->state(fn (): array => ['issued_at' => now()]);
    }

    public function expiresOn(string $date): static
    {
        return $this->state(fn (): array => ['expires_at' => $date]);
    }
}
