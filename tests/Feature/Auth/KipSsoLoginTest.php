<?php

namespace Tests\Feature\Auth;

use App\Kinetik\Contracts\KipActivitySource;
use App\Kinetik\Sources\MockKipActivitySource;
use App\Models\Employee;
use App\Models\KipActivity;
use App\Models\KipCredential;
use App\Models\MemberKipCredential;
use App\Models\User;
use App\Services\Kinetik\KipLoginClient;
use App\Services\Kinetik\KipLoginException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class KipSsoLoginTest extends TestCase
{
    use RefreshDatabase;

    private const SSO_FORM = 'https://sso.bps.go.id/auth/realms/pegawai-bps/login-actions/authenticate?session_code=a&amp;execution=b';

    protected function setUp(): void
    {
        parent::setUp();
        seedRolesAndPermissions();
        config(['kinetik.kip.credential_key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    private function staff(): User
    {
        $user = User::factory()->create(['email' => 'sukma@bps.go.id', 'password' => 'password']);
        Employee::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    private function fakeSso(string $outcome, bool $unitAdmin = false, bool $kipToken = true): void
    {
        $payload = ['exp' => time() + 86400, 'nip' => '340060924', 'email' => 'sukma@bps.go.id'];
        if ($unitAdmin) {
            $payload['roles'] = ['0' => ['wilayahid' => '7200_11', 'unitkerjaid' => '42'], '3' => ['wilayahid' => '7200_11', 'unitkerjaid' => '100']];
        }
        $jwt = 'h.'.rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=').'.s';

        Http::fake([
            '*/login' => Http::response('<form id="kc-form-login" action="'.self::SSO_FORM.'">', 200),
            'sso.bps.go.id/*' => match ($outcome) {
                'ok' => Http::response('', 302, ['Location' => 'https://kipapp.bps.go.id/api/login?code=x']),
                'rejected' => Http::response('<form action="x">Invalid username or password.', 200),
                default => Http::response('boom', 503),
            },
            'kipapp.bps.go.id/api/login?*' => Http::response('', 302, ['Location' => $kipToken ? 'https://kipapp.bps.go.id/#/auth/process?t='.$jwt : 'https://kipapp.bps.go.id/#/auth/error']),
        ]);
    }

    public function test_staff_log_in_with_their_sso_password_and_the_credential_is_stored_encrypted(): void
    {
        $this->fakeSso('ok');
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $stored = MemberKipCredential::firstWhere('user_id', $user->id);
        $this->assertSame('sso-secret', $stored->plainPassword());
        $this->assertNotNull($stored->plainToken());
        $this->assertStringNotContainsString('sso-secret', (string) json_encode($stored->getRawOriginal()));
        $this->assertStringNotContainsString('sso-secret', $stored->toJson());
    }

    public function test_first_login_with_the_default_password_works_without_calling_bps_and_asks_to_connect(): void
    {
        Http::fake();
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma@bps.go.id', 'password' => 'password'])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        Http::assertNothingSent();
        $this->get('/dashboard')->assertRedirect(route('kip.connect'));
        $this->get(route('kip.connect'))->assertOk();
    }

    public function test_connecting_stores_the_sso_password_and_retires_the_default_one(): void
    {
        $this->fakeSso('ok');
        $user = $this->staff();
        $this->actingAs($user);

        $this->post(route('kip.connect.store'), ['password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame('sso-secret', $user->memberKipCredential->plainPassword());
        $this->get('/dashboard')->assertOk();
        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('sso-secret', $fresh->password));
        $this->assertFalse(Hash::check('password', $fresh->password));
        $this->assertFalse($fresh->needsKipConnection());
    }

    public function test_connecting_runs_the_first_sync_of_the_member(): void
    {
        config(['kinetik.kip.source' => 'mock']);
        $this->app->bind(KipActivitySource::class, MockKipActivitySource::class);
        $this->fakeSso('ok');
        $user = $this->staff();
        $user->employee->update(['nip_lama' => '340099999']);

        $this->actingAs($user)->post(route('kip.connect.store'), ['password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame(3, KipActivity::where('employee_id', $user->employee->id)->count());
    }

    public function test_a_failing_first_sync_never_blocks_the_connection(): void
    {
        $this->app->bind(KipActivitySource::class, fn () => new class implements KipActivitySource
        {
            public function fetchActivities(string $nipLama, ?string $pegawaiId = null): Collection
            {
                throw new RuntimeException('kipApp down');
            }

            public function fetchPlans(string $nipLama): Collection
            {
                throw new RuntimeException('kipApp down');
            }

            public function fetchYearlyRks(string $pegawaiId): Collection
            {
                throw new RuntimeException('kipApp down');
            }
        });
        $this->fakeSso('ok');
        $user = $this->staff();
        $user->employee->update(['nip_lama' => '340099999']);

        $this->actingAs($user)->post(route('kip.connect.store'), ['password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertNotNull(MemberKipCredential::firstWhere('user_id', $user->id));
        $this->assertSame(0, KipActivity::count());
    }

    public function test_a_wrong_sso_password_is_rejected_on_the_connect_page(): void
    {
        $this->fakeSso('rejected');
        $user = $this->staff();

        $this->actingAs($user)->post(route('kip.connect.store'), ['password' => 'nope'])->assertSessionHasErrors('password');

        $this->assertFalse($user->memberKipCredential()->exists());
    }

    public function test_after_the_deadline_the_default_password_is_refused(): void
    {
        config(['kinetik.kip.default_password_until' => now()->subDay()->toDateString()]);
        $this->fakeSso('rejected');
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_connected_staff_and_admins_are_not_redirected(): void
    {
        $this->fakeSso('ok');
        $user = $this->staff();
        $this->actingAs($user)->post(route('kip.connect.store'), ['password' => 'sso-secret']);

        $this->actingAs(adminUser())->get('/dashboard')->assertOk();
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
    }

    public function test_a_synced_password_still_works_when_sso_is_down(): void
    {
        $this->fakeSso('ok');
        $user = $this->staff();
        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        $this->post('/logout');

        $this->fakeSso('down');
        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_unsynced_account_cannot_log_in_when_sso_is_down(): void
    {
        $this->fakeSso('down');
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_admins_never_use_sso_even_with_an_sso_style_login(): void
    {
        Http::fake();
        $admin = adminUser();
        $admin->update(['email' => 'boss@bps.go.id']);
        Employee::factory()->create(['user_id' => $admin->id]);

        $this->post('/login', ['email' => 'boss@bps.go.id', 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($admin);
        Http::assertNothingSent();
    }

    public function test_accounts_without_an_sso_username_keep_their_local_password(): void
    {
        Http::fake();
        $admin = User::factory()->create(['email' => 'admin@bpssulteng.id']);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($admin);
        Http::assertNothingSent();
    }

    private const OTP_FORM = 'https://sso.bps.go.id/auth/realms/pegawai-bps/login-actions/authenticate?session_code=c&amp;execution=d';

    private function fakeOtpSso(string $codeOutcome, bool $kipToken = true): void
    {
        $jwt = 'h.'.rtrim(strtr(base64_encode(json_encode(['exp' => time() + 86400])), '+/', '-_'), '=').'.s';

        Http::fake([
            '*/login' => Http::response('<form id="kc-form-login" action="'.self::SSO_FORM.'">', 200),
            '*session_code=a*' => Http::response('<form action="'.self::OTP_FORM.'"><input name="otp">', 200),
            '*session_code=c*' => $codeOutcome === 'ok'
                ? Http::response('', 302, ['Location' => 'https://kipapp.bps.go.id/api/login?code=x'])
                : Http::response('<form action="'.self::OTP_FORM.'"><input name="otp">', 200),
            'kipapp.bps.go.id/api/login?*' => Http::response('', 302, ['Location' => $kipToken ? 'https://kipapp.bps.go.id/#/auth/process?t='.$jwt : 'https://kipapp.bps.go.id/#/auth/error']),
        ]);
    }

    public function test_an_otp_account_is_asked_for_the_code_then_logged_in_and_connected(): void
    {
        $this->fakeOtpSso('ok');
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret'])->assertRedirect(route('kip.otp'));
        $this->assertGuest();
        $this->get(route('kip.otp'))->assertOk();

        $this->post(route('kip.otp.store'), ['otp' => '123456'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('sso-secret', $user->memberKipCredential->plainPassword());
        $this->assertNotNull($user->memberKipCredential->plainToken());
    }

    public function test_an_otp_login_still_works_when_kipapp_gives_no_token(): void
    {
        $this->fakeOtpSso('ok', kipToken: false);
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret'])->assertRedirect(route('kip.otp'));
        $this->post(route('kip.otp.store'), ['otp' => '123456'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_plain_login_still_works_when_kipapp_gives_no_token(): void
    {
        $this->fakeSso('ok', kipToken: false);
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_otp_code_can_be_retried_and_does_not_log_in(): void
    {
        $this->fakeOtpSso('bad');
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        $this->post(route('kip.otp.store'), ['otp' => '000000'])->assertSessionHasErrors('otp');

        $this->assertGuest();
        $this->get(route('kip.otp'))->assertOk();
    }

    public function test_too_many_wrong_otp_codes_send_the_member_back_to_login(): void
    {
        $this->fakeOtpSso('bad');
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        for ($i = 0; $i < 4; $i++) {
            $this->post(route('kip.otp.store'), ['otp' => '000000'])->assertSessionHasErrors('otp');
        }
        $this->post(route('kip.otp.store'), ['otp' => '000000'])->assertRedirect(route('login'));
        $this->get(route('kip.otp'))->assertRedirect(route('login'));
    }

    public function test_the_otp_page_without_a_started_login_goes_to_login(): void
    {
        $this->get(route('kip.otp'))->assertRedirect(route('login'));
    }

    public function test_connecting_with_an_otp_account_goes_through_the_code_step(): void
    {
        $this->fakeOtpSso('ok');
        $user = $this->staff();
        $this->actingAs($user);

        $this->post(route('kip.connect.store'), ['password' => 'sso-secret'])->assertRedirect(route('kip.otp'));
        $this->post(route('kip.otp.store'), ['otp' => '123456'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertFalse($user->fresh()->needsKipConnection());
    }

    public function test_with_sso_login_switched_off_staff_use_their_local_password_and_bps_is_never_called(): void
    {
        config(['kinetik.kip.sso_login' => false]);
        Http::fake();
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk();
        Http::assertNothingSent();
    }

    public function test_a_kipapp_unit_admin_stores_the_shared_sync_token_only_when_none_is_valid(): void
    {
        config(['kinetik.kip.wilayah_id' => '7200_11', 'kinetik.kip.unitkerja_id' => '100']);
        $this->fakeSso('ok', unitAdmin: true);
        $user = $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        $this->assertSame(1, KipCredential::count());
        $this->assertSame($user->id, KipCredential::current()->updated_by);
        $this->assertSame('340060924', KipCredential::current()->account_nip);
        $this->assertFalse($user->fresh()->hasRole('admin'));

        // A valid token stays.
        $this->post('/logout');
        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        $this->assertSame(1, KipCredential::count());

        // An expired one is replaced.
        KipCredential::current()->update(['expires_at' => now()->subHour()]);
        $this->post('/logout');
        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);
        $this->assertSame(2, KipCredential::count());
        $this->assertFalse(KipCredential::current()->isExpired());
    }

    public function test_a_unit_admin_of_another_office_never_touches_the_shared_sync_token(): void
    {
        config(['kinetik.kip.wilayah_id' => '7200_11', 'kinetik.kip.unitkerja_id' => '999']);
        $this->fakeSso('ok', unitAdmin: true);
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);

        $this->assertSame(0, KipCredential::count());
    }

    public function test_a_plain_member_never_touches_the_shared_sync_token(): void
    {
        $this->fakeSso('ok');
        $this->staff();

        $this->post('/login', ['email' => 'sukma', 'password' => 'sso-secret']);

        $this->assertSame(0, KipCredential::count());
    }

    public function test_sso_calls_identify_as_a_browser_so_the_waf_lets_them_through(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        try {
            app(KipLoginClient::class)->login('sukma', 'secret');
        } catch (KipLoginException) {
        }

        Http::assertSent(fn ($request) => str_starts_with($request->header('User-Agent')[0] ?? '', 'Mozilla/5.0')
            && ! str_contains($request->header('User-Agent')[0], 'curl/')
            && str_starts_with($request->header('Accept')[0], 'text/html')
            && $request->header('Content-Type') === []);
    }

    public function test_a_first_time_sso_rejection_tells_which_username_was_used(): void
    {
        config(['kinetik.kip.default_password_until' => now()->subDay()->toDateString()]);
        $this->fakeSso('rejected');
        $this->staff();

        $response = $this->post('/login', ['email' => 'sukma', 'password' => 'wrong']);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('username SSO "sukma"', session('errors')->first('email'));
        $this->assertGuest();
    }
}
