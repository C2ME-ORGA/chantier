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
}
