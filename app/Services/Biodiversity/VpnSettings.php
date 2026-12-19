<?php

namespace App\Services\Biodiversity;

use Illuminate\Support\Facades\DB;

final class VpnSettings
{
    public const SOURCES = ['faune-france', 'gbif', 'inaturalist', 'obis', 'ign', 'geo-api'];

    /** @var array<string, bool>|null */
    private ?array $overrides = null;

    public function override(string $source): ?bool
    {
        $this->overrides ??= DB::table('vpn_settings')->whereIn('name', self::SOURCES)
            ->pluck('value', 'name')->map(fn (string $value): bool => (bool) json_decode($value, true))->all();

        return $this->overrides[$source] ?? null;
    }

    public function enabled(string $source): bool
    {
        return $this->override($source) ?? (bool) config('biodiversity.vpn.enabled.'.$source, false);
    }

    /** @param array<string, bool> $sources */
    public function save(array $sources): void
    {
        DB::table('vpn_settings')->upsert(
            array_map(fn (string $source): array => [
                'name' => $source,
                'value' => json_encode((bool) $sources[$source]),
            ], array_keys($sources)),
            ['name'],
            ['value'],
        );

        $this->overrides = null;
    }
}
