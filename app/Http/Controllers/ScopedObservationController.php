<?php

namespace App\Http\Controllers;

use App\Http\Resources\ObservationHistoryResource;
use App\Models\DataCollection;
use App\Models\MonitoringRule;
use App\Models\Observation;
use App\Models\TaxonomicReferenceVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ScopedObservationController
{
    public function collection(Request $request, DataCollection $collection): JsonResponse
    {
        return $this->paginate($request, $this->collectionQuery($collection));
    }

    public function collectionMap(DataCollection $collection): JsonResponse
    {
        return $this->map($this->collectionMapQuery($collection));
    }

    public function monitoring(Request $request, MonitoringRule $monitoring): JsonResponse
    {
        return $this->paginate($request, $this->monitoringQuery($monitoring));
    }

    public function monitoringMap(MonitoringRule $monitoring): JsonResponse
    {
        return $this->map($this->monitoringMapQuery($monitoring));
    }

    private function collectionQuery(DataCollection $collection): Builder
    {
        return Observation::query()
            ->whereHas('collections', fn (Builder $query) => $query->whereKey($collection->id))
            ->addSelect(['history_at' => DB::table('collection_observations')
                ->select('attached_at')
                ->whereColumn('observation_id', 'observations.id')
                ->where('data_collection_id', $collection->id)
                ->limit(1)]);
    }

    private function monitoringQuery(MonitoringRule $monitoring): Builder
    {
        $cutoff = now()->subMonths((int) config('biodiversity.monitoring_history_months', 2));

        return Observation::query()
            ->whereHas('monitoringRules', fn (Builder $query) => $query
                ->whereKey($monitoring->id)
                ->where('monitoring_rule_observations.detected_at', '>=', $cutoff))
            ->addSelect(['history_at' => DB::table('monitoring_rule_observations')
                ->select('detected_at')
                ->whereColumn('observation_id', 'observations.id')
                ->where('monitoring_rule_id', $monitoring->id)
                ->where('detected_at', '>=', $cutoff)
                ->limit(1)]);
    }

    private function collectionMapQuery(DataCollection $collection): QueryBuilder
    {
        return DB::table('observations')
            ->join('collection_observations as history', 'history.observation_id', '=', 'observations.id')
            ->where('history.data_collection_id', $collection->id)
            ->leftJoin('taxa', 'taxa.id', '=', 'observations.taxon_id')
            ->select($this->mapColumns('history.attached_at'));
    }

    private function monitoringMapQuery(MonitoringRule $monitoring): QueryBuilder
    {
        $cutoff = now()->subMonths((int) config('biodiversity.monitoring_history_months', 2));

        return DB::table('observations')
            ->join('monitoring_rule_observations as history', 'history.observation_id', '=', 'observations.id')
            ->where('history.monitoring_rule_id', $monitoring->id)
            ->where('history.detected_at', '>=', $cutoff)
            ->leftJoin('taxa', 'taxa.id', '=', 'observations.taxon_id')
            ->select($this->mapColumns('history.detected_at'));
    }

    /** @return list<string> */
    private function mapColumns(string $historyColumn): array
    {
        return [
            'observations.id',
            'observations.taxon_id',
            'observations.observed_at',
            'observations.latitude',
            'observations.longitude',
            'observations.elevation_m',
            'observations.validation_status',
            'taxa.scientific_name as taxon_scientific_name',
            'taxa.accepted_scientific_name as taxon_accepted_scientific_name',
            'taxa.preferred_french_name as taxon_preferred_french_name',
            'taxa.vernacular_name as taxon_vernacular_name',
            'taxa.taxonomic_status as taxon_taxonomic_status',
            'taxa.rank as taxon_rank',
            'taxa.rank_code as taxon_rank_code',
            'taxa.classification as taxon_classification',
            $historyColumn.' as history_at',
        ];
    }

    private function paginate(Request $request, Builder $query): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 50);

        return ObservationHistoryResource::collection(
            $query->with([
                'taxon',
                'sources' => fn ($sourceQuery) => $sourceQuery->select(['id', 'observation_id', 'source']),
            ])->orderByDesc('history_at')->paginate($perPage),
        )->response();
    }

    private function map(QueryBuilder $query): JsonResponse
    {
        $maximum = (int) config('biodiversity.map_observation_limit', 30000);
        $rows = $query->whereNotNull('observations.latitude')->whereNotNull('observations.longitude')
            ->orderByDesc('history_at')->limit($maximum + 1)->get();
        $truncated = $rows->count() > $maximum;
        $rows = $rows->take($maximum);
        $sources = $this->mapSources($rows->pluck('id')->all());
        [$groups, $translatedClasses] = $this->mapGroups($rows->pluck('taxon_id')->filter()->unique()->all(), $rows);
        $data = [];

        foreach ($rows as $row) {
            $scientificName = $row->taxon_accepted_scientific_name ?: $row->taxon_scientific_name;
            $frenchName = $row->taxon_preferred_french_name;
            if (! $frenchName && $row->taxon_taxonomic_status !== 'local_unresolved') {
                $frenchName = $row->taxon_vernacular_name;
            }
            $taxonGroup = $this->taxonGroup($row, $groups, $translatedClasses);
            $observedAt = $row->observed_at === null
                ? null
                : Carbon::parse((string) $row->observed_at)->toIso8601String();

            $data[] = [
                'id' => (int) $row->id,
                'taxon' => $row->taxon_id === null ? null : [
                    'frenchName' => $frenchName ?: null,
                    'scientificName' => $scientificName,
                    'vernacular_name' => $frenchName ?: null,
                    'scientific_name' => $scientificName,
                ],
                'observedAt' => $observedAt,
                'observed_at' => $observedAt,
                'latitude' => (float) $row->latitude,
                'longitude' => (float) $row->longitude,
                'elevationM' => $row->elevation_m === null ? null : (float) $row->elevation_m,
                'validation_status' => $row->validation_status,
                'taxonGroup' => $taxonGroup,
                'sources' => $sources[(int) $row->id] ?? [],
            ];
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'returned' => count($data),
                'truncated' => $truncated,
                'limit' => $maximum,
            ],
        ]);
    }

    /** @param list<int> $observationIds
     *  @return array<int, list<array{source: string}>>
     */
    private function mapSources(array $observationIds): array
    {
        $sources = [];
        foreach (DB::table('observation_sources')->whereIn('observation_id', $observationIds)
            ->orderBy('id')->cursor(['observation_id', 'source']) as $source) {
            $sources[(int) $source->observation_id][] = ['source' => $source->source];
        }

        return $sources;
    }

    /** @param list<int> $taxonIds
     *  @return array{\Illuminate\Support\Collection, \Illuminate\Support\Collection}
     */
    private function mapGroups(array $taxonIds, \Illuminate\Support\Collection $rows): array
    {
        $groups = DB::table('taxon_paths as paths')
            ->join('taxa as groups', 'groups.id', '=', 'paths.ancestor_taxon_id')
            ->whereIn('paths.descendant_taxon_id', $taxonIds)
            ->where('groups.rank_code', 'class')
            ->orderBy('paths.depth')
            ->get([
                'paths.descendant_taxon_id', 'groups.id', 'groups.scientific_name',
                'groups.preferred_french_name', 'groups.vernacular_name',
            ])->unique('descendant_taxon_id')->keyBy('descendant_taxon_id');

        $fallbackClassNames = $rows->filter(fn ($row): bool => ! $groups->has($row->taxon_id))
            ->map(fn ($row): ?string => $this->className($row))->filter()->unique()->values();
        $translatedClasses = DB::table('taxa as groups')
            ->join('taxonomic_reference_versions as versions', 'versions.id', '=', 'groups.taxref_version_id')
            ->where('versions.provider', 'taxref')
            ->where('versions.status', TaxonomicReferenceVersion::STATUS_ACTIVE)
            ->where('groups.rank_code', 'class')
            ->whereIn('groups.scientific_name', $fallbackClassNames)
            ->get(['groups.scientific_name', 'groups.preferred_french_name', 'groups.vernacular_name'])
            ->keyBy('scientific_name');

        return [$groups, $translatedClasses];
    }

    private function taxonGroup(object $row, $groups, $translatedClasses): array
    {
        $group = $groups->get($row->taxon_id);
        if ($group !== null) {
            return [
                'id' => $group->id,
                'key' => $group->scientific_name,
                'label' => $group->preferred_french_name ?: $group->vernacular_name ?: $group->scientific_name,
            ];
        }

        $scientificName = $this->className($row);
        $translated = $translatedClasses->get($scientificName);

        return [
            'id' => null,
            'key' => $scientificName ?: 'other',
            'label' => $translated?->preferred_french_name
                ?: $translated?->vernacular_name
                ?: $scientificName
                ?: 'Autres taxons',
        ];
    }

    private function className(object $row): ?string
    {
        if ($row->taxon_rank_code === 'class' || $row->taxon_rank === 'class') {
            return $row->taxon_scientific_name;
        }
        $classification = is_array($row->taxon_classification)
            ? $row->taxon_classification
            : json_decode((string) $row->taxon_classification, true);

        return is_array($classification) ? ($classification['class'] ?? $classification['classe'] ?? null) : null;
    }
}
