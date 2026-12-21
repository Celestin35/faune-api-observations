<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\InteractsWithAccounts;
use Tests\TestCase;

final class AccountAuthenticationTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private const PASSWORD = 'Une phrase de passe réservée aux tests.';

    public function test_private_routes_require_a_session_and_responses_are_not_cacheable(): void
    {
        foreach (['dashboard', 'collections', 'monitoring', 'imports', 'observations', 'panels/feed', 'admin/vpn', 'admin/users'] as $path) {
            $this->get('/api/'.$path)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->getJson('/api/auth/session')->assertOk()->assertJsonPath('user', null);
        $this->getJson('/api/bot/jobs/next')->assertUnauthorized();
        $this->withToken('test-bot-token')->getJson('/api/bot/jobs/next')->assertOk();
    }

    public function test_registration_requires_approval_and_never_grants_privileged_fields(): void
    {
        $body = [
            'username' => ' Naturaliste ', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            'role' => 'admin', 'approved_at' => now()->toIso8601String(), 'is_active' => false,
        ];
        $first = $this->postJson('/api/auth/register', $body)->assertAccepted();
        $this->postJson('/api/auth/register', $body)->assertAccepted()->assertExactJson($first->json());
        $registered = User::where('username', 'naturaliste')->sole();

        self::assertNull($registered->approved_at);
        self::assertTrue($registered->is_active);
        self::assertSame('user', $registered->role);
        self::assertSame('argon2id', password_get_info($registered->password)['algoName']);
        self::assertTrue(Hash::check(self::PASSWORD, $registered->password));

        $pending = $this->requestFromBrowser('POST', '/api/auth/login', $body)->assertUnauthorized();
        $this->requestFromBrowser('POST', '/api/auth/login', ['username' => 'absent', 'password' => self::PASSWORD])
            ->assertUnauthorized()->assertExactJson($pending->json());

        $this->signInAs($this->account('administrateur', User::ROLE_ADMIN));
        $this->patchJson('/api/admin/users/'.$registered->id, ['approve' => true])->assertNoContent();

        $login = $this->requestFromBrowser('POST', '/api/auth/login', $body)->assertOk()
            ->assertJsonPath('user.role', 'user')->assertJsonMissingPath('user.password');
        $this->requestFromBrowser('GET', '/api/admin/users', cookies: $this->cookies($login))->assertForbidden();
    }

    public function test_free_registration_and_login_rate_limits(): void
    {
        config(['accounts.require_approval' => false]);
        $this->postJson('/api/auth/register', [
            'username' => 'nouveau', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertAccepted();
        self::assertNotNull(User::where('username', 'nouveau')->sole()->approved_at);

        for ($i = 0; $i < 5; $i++) {
            $this->requestFromBrowser('POST', '/api/auth/login', ['username' => 'Nouveau', 'password' => 'incorrect'])
                ->assertUnauthorized();
        }
        $this->requestFromBrowser('POST', '/api/auth/login', ['username' => 'nouveau', 'password' => self::PASSWORD])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->requestFromBrowser('POST', '/api/auth/login', ['username' => 'nouveau', 'password' => self::PASSWORD])
            ->assertOk();
    }

    public function test_csrf_session_regeneration_and_logout_with_real_cookies(): void
    {
        $user = $this->account();
        config(['session.secure' => true]);
        $this->app->instance('env', 'local');

        $guest = $this->requestFromBrowser('GET', '/api/auth/session');
        $cookies = $this->cookies($guest);
        $credentials = ['username' => $user->username, 'password' => 'Un mot de passe de test unique.'];
        $this->requestFromBrowser('POST', '/api/auth/login', $credentials, $cookies, false)->assertStatus(419);

        $login = $this->requestFromBrowser('POST', '/api/auth/login', $credentials, $cookies)->assertOk();
        $session = $login->getCookie(config('session.cookie'), false);
        self::assertTrue($session->isSecure());
        self::assertTrue($session->isHttpOnly());
        self::assertSame('lax', $session->getSameSite());
        self::assertNotSame($guest->getCookie(config('session.cookie'))->getValue(), $login->getCookie(config('session.cookie'))->getValue());

        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $cookies)->assertUnauthorized();
        $cookies = $this->cookies($login);
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $cookies)->assertOk();
        $this->requestFromBrowser('POST', '/api/auth/logout', cookies: $cookies)->assertNoContent();
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $cookies)->assertUnauthorized();
    }

    public function test_revocation_removes_other_sessions_and_remember_cookies_and_keeps_current_session(): void
    {
        $user = $this->account();
        $password = 'Un mot de passe de test unique.';
        $body = ['username' => $user->username, 'password' => $password, 'remember' => true];
        $first = $this->cookies($this->requestFromBrowser('POST', '/api/auth/login', $body)->assertOk());
        $second = $this->cookies($this->requestFromBrowser('POST', '/api/auth/login', $body)->assertOk());
        $remember = Auth::guard('web')->getRecallerName();
        self::assertArrayHasKey($remember, $second);
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: [$remember => $second[$remember]])->assertOk();

        $result = $this->requestFromBrowser('DELETE', '/api/account/other-sessions', ['current_password' => $password], $first)
            ->assertNoContent();
        $first = $this->cookies($result);
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $first)->assertOk();
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $second)->assertUnauthorized();
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: [$remember => $second[$remember]])->assertUnauthorized();
        self::assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_temporary_passwords_force_a_change_and_admin_revocation_takes_effect(): void
    {
        $admin = $this->account('administrateur', User::ROLE_ADMIN);
        $this->signInAs($admin);
        $temporary = $this->postJson('/api/admin/users', ['username' => 'titulaire', 'role' => 'admin'])
            ->assertCreated()->json('temporary_password');
        $target = User::where('username', 'titulaire')->sole();

        $session = $this->cookies($this->requestFromBrowser('POST', '/api/auth/login', [
            'username' => 'titulaire', 'password' => $temporary,
        ])->assertOk()->assertJsonPath('user.must_change_password', true)->assertJsonPath('user.role', 'user'));
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $session)->assertForbidden();
        $this->requestFromBrowser('PATCH', '/api/account/password', [
            'current_password' => 'incorrect', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ], $session)->assertUnprocessable();
        $changed = $this->requestFromBrowser('PATCH', '/api/account/password', [
            'current_password' => $temporary, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ], $session)->assertOk()->assertJsonPath('user.must_change_password', false);
        $session = $this->cookies($changed);
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $session)->assertOk();
        $this->requestFromBrowser('PATCH', '/api/account', [
            'username' => 'titulaire-renomme', 'map_background' => 'relief', 'role' => 'admin',
        ], $session)->assertOk()->assertJsonPath('user.role', 'user')->assertJsonPath('user.map_background', 'relief');

        $adminCookies = $this->cookies($this->requestFromBrowser('POST', '/api/auth/login', [
            'username' => $admin->username, 'password' => 'Un mot de passe de test unique.',
        ])->assertOk());
        $this->requestFromBrowser('DELETE', '/api/admin/users/'.$target->id.'/sessions', cookies: $adminCookies)
            ->assertNoContent();
        $this->requestFromBrowser('GET', '/api/dashboard', cookies: $session)->assertUnauthorized();
        $this->requestFromBrowser('PATCH', '/api/admin/users/'.$admin->id, ['role' => 'user'], $adminCookies)->assertConflict();
        $this->requestFromBrowser('PATCH', '/api/admin/users/'.$admin->id, ['is_active' => false], $adminCookies)->assertConflict();
        $this->requestFromBrowser('DELETE', '/api/admin/users/'.$admin->id, ['confirmed' => true], $adminCookies)->assertConflict();

        $reset = $this->requestFromBrowser('POST', '/api/admin/users/'.$target->id.'/password', cookies: $adminCookies)
            ->assertOk()->json('temporary_password');
        self::assertTrue(Hash::check($reset, $target->fresh()->password));
        self::assertFalse(Hash::check(self::PASSWORD, $target->fresh()->password));
        $this->requestFromBrowser('PATCH', '/api/admin/users/'.$target->id, ['is_active' => false], $adminCookies)->assertNoContent();
        $this->requestFromBrowser('POST', '/api/auth/login', ['username' => 'titulaire-renomme', 'password' => $reset])
            ->assertUnauthorized();
        $this->requestFromBrowser('DELETE', '/api/admin/users/'.$target->id, cookies: $adminCookies)->assertUnprocessable();
        $this->requestFromBrowser('DELETE', '/api/admin/users/'.$target->id, ['confirmed' => true], $adminCookies)->assertNoContent();
        $this->assertModelMissing($target);
    }

    private function requestFromBrowser(string $method, string $url, array $data = [], array $cookies = [], bool $csrf = true): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['cookie']->flushQueuedCookies();
        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTPS' => 'on'];
        if ($csrf && isset($cookies['XSRF-TOKEN'])) {
            $headers['HTTP_X_XSRF_TOKEN'] = $cookies['XSRF-TOKEN'];
        }

        return $this->call($method, $url, [], $cookies, [], $headers, json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function cookies(TestResponse $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $cookies;
    }
}
