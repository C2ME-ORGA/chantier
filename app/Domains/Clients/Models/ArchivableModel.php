<?php

namespace App\Domains\Clients\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property Carbon|null $archived_at
 */
abstract class ArchivableModel extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('active', fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('archived_at')));
        static::deleting(function (Model $model): void {
            throw new LogicException(sprintf('Physical deletion is disabled for %s; archive the record instead.', $model::class));
        });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithArchived(Builder $query): Builder
    {
        return $query->withoutGlobalScope('active');
    }

    /** @param Builder<static> $query
     * @return Builder<static>
     */
    public function scopeOnlyArchived(Builder $query): Builder
    {
        return $query->withoutGlobalScope('active')->whereNotNull($query->getModel()->qualifyColumn('archived_at'));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Le guard est exécuté dans save() et non dans un événement Eloquent :
     * saveQuietly(), updateQuietly() et les sauvegardes effectuées sous
     * withoutEvents() passent donc aussi par ce contrôle. Les écritures
     * Query Builder et SQL direct restent hors de sa portée.
     */
    public function save(array $options = [])
    {
        $this->assertArchivedStateAllowsSave();
        $this->assertParentAllowsMutation();

        if ($this->exists && $this->getOriginal('archived_at') !== null && $this->archived_at === null) {
            $this->assertCanBeRestored();
        }

        $this->assertAdditionalMutationAllowed();

        return parent::save($options);
    }

    public function archive(): bool
    {
        if ($this->archived_at !== null) {
            return false;
        }

        $this->forceFill(['archived_at' => now()]);

        return $this->save();
    }

    public function restoreArchived(): bool
    {
        if ($this->archived_at === null) {
            return false;
        }

        $this->forceFill(['archived_at' => null]);

        return $this->save();
    }

    protected function assertArchivedStateAllowsSave(): void
    {
        if (! $this->exists) {
            return;
        }

        $originalArchivedAt = $this->getOriginal('archived_at');
        $dirty = array_keys($this->getDirty());

        if ($originalArchivedAt === null) {
            if ($this->archived_at !== null && $dirty !== ['archived_at']) {
                throw new LogicException('L’archivage d’une entité ne peut pas enregistrer d’autres modifications en même temps.');
            }

            return;
        }

        if ($this->archived_at !== null) {
            throw new LogicException('Une entité archivée ne peut pas être modifiée.');
        }

        if ($dirty !== ['archived_at']) {
            throw new LogicException('La restauration d’une entité archivée ne peut modifier que son état d’archivage.');
        }
    }

    protected function assertCanBeRestored(): void {}

    protected function assertParentAllowsMutation(): void {}

    protected function assertAdditionalMutationAllowed(): void {}
}
