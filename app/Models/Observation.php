<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Observation extends Model
{
    protected $guarded = [];

    protected $hidden = ['geometry'];

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'first_imported_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'retain_until' => 'immutable_datetime',
            'geography_resolved_at' => 'immutable_datetime',
            'latitude' => 'float', 'longitude' => 'float',
            'coordinate_uncertainty_m' => 'float',
            'elevation_m' => 'float',
            'elevation_resolved_at' => 'immutable_datetime',
            'geography_enrichment_attempted_at' => 'immutable_datetime',
        ];
    }

    #[Scope]
    protected function visibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->whereHas('owners', fn (Builder $owners) => $owners->whereKey($userId))
            ->orWhereHas('collections', fn (Builder $collections) => $collections->ownedBy($userId))
            ->orWhereHas('monitoringRules', fn (Builder $rules) => $rules->ownedBy($userId)));
    }

    public static function deleteOrphans(iterable $ids): void
    {
        foreach (collect($ids)->chunk(500) as $chunk) {
            // Call inside the transaction that removes the history links. A fresh
            // statement rechecks ownership after concurrent result writers commit.
            $observations = self::query()->whereKey($chunk->all());
            (clone $observations)->orderBy('id')->lockForUpdate()->pluck('id');
            $observations->whereDoesntHave('collections')->whereDoesntHave('monitoringRules')
                ->whereDoesntHave('owners')->delete();
        }
    }

    public function owners(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_observations');
    }

    public function taxon(): BelongsTo
    {
        return $this->belongsTo(Taxon::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ObservationSource::class);
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(DataCollection::class, 'collection_observations')->withPivot('attached_at');
    }

    public function monitoringRules(): BelongsToMany
    {
        return $this->belongsToMany(MonitoringRule::class, 'monitoring_rule_observations')->withPivot('detected_at');
    }
}
