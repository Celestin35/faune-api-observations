<?php

namespace App\Http\Controllers;

use App\Models\Observation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PanelFeedController
{
    public function __invoke(Request $request): JsonResponse
    {
        $detections = DB::table('monitoring_rule_observations')
            ->join('monitoring_rules', 'monitoring_rules.id', '=', 'monitoring_rule_id')
            ->where('monitoring_rules.user_id', $request->user()->id)->where('monitoring_rules.is_active', true)
            ->selectRaw('observation_id, max(detected_at) as detected_at')->groupBy('observation_id');
        $items = Observation::query()->joinSub($detections, 'detections', 'observations.id', '=', 'detections.observation_id')
            ->select('observations.*')
            ->with(['taxon:id,scientific_name,vernacular_name', 'sources:id,observation_id,source'])
            ->latest('detections.detected_at')->limit(20)->get()
            ->makeHidden(['first_imported_at', 'last_seen_at', 'retain_until', 'created_at', 'updated_at']);

        return response()->json(['generated_at' => now(), 'data' => $items]);
    }
}
