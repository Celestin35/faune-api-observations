<?php

namespace App\Http\Controllers;

use App\Models\DataCollection;
use App\Models\Observation;
use App\Services\Biodiversity\SearchDefinitionFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CollectionController
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        return response()->json(DataCollection::query()->ownedBy($userId)
            ->with(['taxon', 'imports' => fn ($query) => $query->ownedBy($userId)->latest()])
            ->withCount('observations')->latest()->paginate(25));
    }

    public function store(Request $request, SearchDefinitionFactory $factory): JsonResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:255'], 'is_permanent' => ['sometimes', 'boolean']]);
        $definition = $factory->make($request->all());
        $collection = DataCollection::create([
            'user_id' => $request->user()->id,
            'name' => $request->string('name'), 'taxon_id' => $definition->taxon?->id,
            'date_from' => $definition->dateFrom, 'date_to' => $definition->dateTo,
            'zone_type' => $definition->zoneType(), 'zone_data' => $definition->zone,
            'zone_hash' => $definition->zoneHash(), 'sources' => $definition->sources,
            'is_permanent' => $request->boolean('is_permanent'),
            'taxonomic_reference_version_id' => $definition->taxonomicReferenceVersionId,
            'taxon_scope' => $definition->taxonScope, 'taxon_label_snapshot' => $definition->taxonLabel(),
        ]);

        return response()->json(['data' => $collection], 201);
    }

    public function show(DataCollection $collection): JsonResponse
    {
        return response()->json(['data' => $collection
            ->load([
                'taxon', 'coverages' => fn ($query) => $query->ownedBy($collection->user_id),
                'imports' => fn ($query) => $query->ownedBy($collection->user_id)->latest(),
            ])
            ->loadCount('observations')]);
    }

    public function destroy(DataCollection $collection): JsonResponse
    {
        DB::transaction(function () use ($collection): void {
            $collection = DataCollection::query()->lockForUpdate()->findOrFail($collection->id);
            abort_if($collection->imports()->whereIn('status', ['pending', 'running'])->exists(), 409,
                'Cette recherche possède encore un import en cours. Attendez sa fin ou annulez-le avant de la supprimer.');
            $observationIds = $collection->observations()->pluck('observations.id');
            $collection->delete();
            Observation::deleteOrphans($observationIds);
        });

        return response()->json([], 204);
    }
}
