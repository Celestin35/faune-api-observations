<?php

namespace App\Services\Biodiversity;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class VpnProbe
{
    private const URL = 'https://www.cloudflare.com/cdn-cgi/trace';

    public function latest(): ?array
    {
        $value = DB::table('vpn_settings')->where('name', 'probe')->value('value');

        return $value === null ? null : json_decode($value, true);
    }

    public function run(): ?array
    {
        $now = now('UTC');
        $reserved = DB::table('vpn_settings')->where('name', 'probe')
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
            ->update(['next_check_at' => $now->copy()->addMinute()]);

        if ($reserved !== 1) {
            return null;
        }

        $result = $this->check();
        $result['checked_at'] = now()->toIso8601String();
        DB::table('vpn_settings')->where('name', 'probe')->update(['value' => json_encode($result, JSON_THROW_ON_ERROR)]);

        return $result;
    }

    private function check(): array
    {
        try {
            $options = OutboundProxy::requiredOptions();
        } catch (RuntimeException) {
            return $this->failure('L’adresse du proxy VPN est mal configurée.');
        }

        try {
            $response = Http::withOptions($options)->withoutRedirecting()
                ->connectTimeout(3)->timeout(8)->get(self::URL);
        } catch (ConnectionException) {
            return $this->failure('Le proxy VPN ou sa sortie Internet est inaccessible.');
        }

        if (! $response->ok()) {
            return $this->failure('La destination de test a répondu avec le statut HTTP '.$response->status().'.');
        }

        $body = $response->body();
        if (! preg_match('/^ip=([^\r\n]+)\r?$/m', $body, $ip)
            || ! filter_var(trim($ip[1]), FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return $this->failure('La destination de test n’a pas renvoyé d’adresse IP publique valide.');
        }

        $country = preg_match('/^loc=([A-Z]{2})\r?$/m', $body, $location) && $location[1] !== 'XX'
            ? $location[1] : null;

        return ['available' => true, 'ip' => trim($ip[1]), 'country' => $country, 'error' => null];
    }

    private function failure(string $error): array
    {
        return ['available' => false, 'ip' => null, 'country' => null, 'error' => $error];
    }
}
