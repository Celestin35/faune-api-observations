<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Biodiversity\OutboundProxy;
use App\Services\Biodiversity\VpnSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\InteractsWithAccounts;
use Tests\TestCase;

final class VpnSettingsTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private const URL = '/api/admin/vpn';

    private const TRACE_URL = 'https://www.cloudflare.com/cdn-cgi/trace';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'biodiversity.vpn.proxy_url' => 'http://vpn-proxy:8888',
            'biodiversity.vpn.enabled' => array_fill_keys(VpnSettings::SOURCES, false),
        ]);
        Http::preventStrayRequests();
    }

    public function test_only_authenticated_administrators_can_manage_vpn(): void
    {
        Http::fake();

        $this->getJson(self::URL)->assertUnauthorized();
        $this->withToken('test-bot-token')->patchJson(self::URL, ['sources' => ['gbif' => true]])->assertUnauthorized();
        $this->postJson(self::URL.'/test')->assertUnauthorized();
        $this->signInAs($this->account());
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL, ['sources' => ['gbif' => true]])->assertForbidden();
        $this->postJson(self::URL.'/test')->assertForbidden();

        Http::assertNothingSent();
        $this->assertDatabaseCount('vpn_settings', 1);
    }

    public function test_sources_are_disabled_by_default_and_overrides_are_independent(): void
    {
        config(['biodiversity.vpn.enabled.ign' => true]);
        $this->signInAs($this->account('administrateur', User::ROLE_ADMIN));
        $this->getJson(self::URL)
            ->assertOk()->assertJsonPath('probe', null)
            ->assertJsonPath('sources.gbif', false)->assertJsonPath('sources.ign', true);

        $this->patchJson(self::URL, ['sources' => ['unknown' => true]])->assertUnprocessable();
        $this->patchJson(self::URL, ['sources' => ['gbif' => true, 'ign' => false]])
            ->assertOk()->assertJsonPath('sources.gbif', true)->assertJsonPath('sources.ign', false);

        $this->app->forgetScopedInstances();
        $this->getJson(self::URL)->assertJsonPath('sources.gbif', true)
            ->assertJsonPath('sources.ign', false)->assertJsonPath('sources.inaturalist', false);
    }

    public function test_running_operation_keeps_its_snapshot_until_the_worker_resets_its_scope(): void
    {
        (new VpnSettings)->save(['gbif' => true]);
        self::assertSame(['proxy' => 'http://vpn-proxy:8888'], OutboundProxy::options('gbif'));

        (new VpnSettings)->save(['gbif' => false]);
        self::assertSame(['proxy' => 'http://vpn-proxy:8888'], OutboundProxy::options('gbif'));

        $this->app->forgetScopedInstances();
        self::assertSame([], OutboundProxy::options('gbif'));
    }

    public function test_probe_uses_the_proxy_and_persists_results_with_a_shared_cooldown(): void
    {
        Http::fake([self::TRACE_URL => Http::sequence()
            ->push("ip=1.1.1.1\r\nloc=NL\r\n")
            ->pushFailedConnection('private diagnostics')]);
        Http::globalMiddleware(fn ($next) => function ($request, $options) use ($next) {
            self::assertSame(self::TRACE_URL, (string) $request->getUri());
            self::assertSame('http://vpn-proxy:8888', $options['proxy']);
            self::assertFalse($options['allow_redirects']);

            return $next($request, $options);
        });

        $this->signInAs($this->account('administrateur', User::ROLE_ADMIN));
        $this->getJson(self::URL)->assertOk();
        Http::assertNothingSent();

        $this->postJson(self::URL.'/test')->assertOk()
            ->assertJsonPath('probe.available', true)
            ->assertJsonPath('probe.ip', '1.1.1.1')->assertJsonPath('probe.country', 'NL')
            ->assertJsonStructure(['probe' => ['checked_at']]);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('probe.ip', '1.1.1.1');
        $this->postJson(self::URL.'/test')->assertTooManyRequests();
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->postJson(self::URL.'/test')->assertOk()
            ->assertJsonPath('probe.available', false)->assertJsonPath('probe.ip', null)
            ->assertDontSee('private diagnostics');
    }
}
