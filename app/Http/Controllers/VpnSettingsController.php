<?php

namespace App\Http\Controllers;

use App\Services\Accounts\AccountManager;
use App\Services\Biodiversity\VpnProbe;
use App\Services\Biodiversity\VpnSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VpnSettingsController
{
    public function show(VpnSettings $settings, VpnProbe $probe): JsonResponse
    {
        $sources = [];
        foreach (VpnSettings::SOURCES as $source) {
            $sources[$source] = $settings->enabled($source);
        }

        return response()->json(['sources' => $sources, 'probe' => $probe->latest()]);
    }

    public function update(Request $request, VpnSettings $settings, VpnProbe $probe, AccountManager $accounts): JsonResponse
    {
        $rules = ['sources' => ['required', 'array:'.implode(',', VpnSettings::SOURCES), 'min:1']];
        foreach (VpnSettings::SOURCES as $source) {
            $rules['sources.'.$source] = ['sometimes', 'required', 'boolean'];
        }

        $sources = $request->validate($rules)['sources'];
        $accounts->administer($request->user()->id, fn () => $settings->save($sources));
        $accounts->audit('vpn_settings_changed', $request->user()->id, details: ['sources' => array_keys($sources)]);

        return $this->show($settings, $probe);
    }

    public function test(VpnProbe $probe): JsonResponse
    {
        $result = $probe->run();

        return $result === null
            ? response()->json(['message' => 'Attendez une minute entre deux tests de connexion.'], 429)
            : response()->json(['probe' => $result]);
    }
}
