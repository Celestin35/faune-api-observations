<?php

namespace Tests\Unit;

use App\Services\Biodiversity\OutboundProxy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class OutboundProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_sources_ignore_the_proxy_configuration(): void
    {
        config(['biodiversity.vpn.proxy_url' => 'invalid']);

        $this->assertSame([], OutboundProxy::options('gbif'));
        $this->assertSame([], OutboundProxy::options('ign'));
    }

    public function test_proxy_is_selected_per_source(): void
    {
        config([
            'biodiversity.vpn.proxy_url' => 'http://vpn-proxy:8888',
            'biodiversity.vpn.enabled.gbif' => true,
        ]);

        $this->assertSame(['proxy' => 'http://vpn-proxy:8888'], OutboundProxy::options('gbif'));
        $this->assertSame([], OutboundProxy::options('inaturalist'));
    }

    public function test_invalid_proxy_fails_when_the_source_is_enabled(): void
    {
        config([
            'biodiversity.vpn.proxy_url' => '',
            'biodiversity.vpn.enabled.geo-api' => true,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VPN_PROXY_URL');
        OutboundProxy::options('geo-api');
    }
}
