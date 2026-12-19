<?php

namespace App\Services\Biodiversity;

use RuntimeException;

final class OutboundProxy
{
    /** @return array<string, mixed> */
    public static function options(string $source): array
    {
        if (! app(VpnSettings::class)->enabled($source)) {
            return [];
        }

        return self::requiredOptions();
    }

    /** @return array{proxy: string} */
    public static function requiredOptions(): array
    {
        $url = trim((string) config('biodiversity.vpn.proxy_url'));
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? null) !== 'http'
            || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! preg_match('/^http:\/\/[a-z0-9.-]+(?::[0-9]+)?\/?$/iD', $url)
            || ($parts['port'] ?? 80) < 1) {
            throw new RuntimeException('VPN_PROXY_URL doit désigner un proxy HTTP sans identifiants.');
        }

        // A string makes Guzzle use this proxy for every request, independently of NO_PROXY.
        return ['proxy' => $url];
    }
}
