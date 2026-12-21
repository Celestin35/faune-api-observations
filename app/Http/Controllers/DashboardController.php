<?php

namespace App\Http\Controllers;

use App\Models\ImportJob;
use App\Models\MonitoringRule;
use App\Models\Observation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardController
{
    public function __invoke(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $observations = Observation::query()->visibleTo($userId);

        return response()->json([
            'observations' => (clone $observations)->count(),
            'active_monitoring' => MonitoringRule::query()->ownedBy($userId)->where('is_active', true)->count(),
            'running_imports' => ImportJob::query()->ownedBy($userId)->whereIn('status', ['pending', 'running'])->count(),
            'sources' => $observations->join('observation_sources', 'observations.id', '=', 'observation_sources.observation_id')
                ->selectRaw('observation_sources.source, count(distinct observations.id) as count')
                ->groupBy('observation_sources.source')->pluck('count', 'source'),
        ]);
    }
}
