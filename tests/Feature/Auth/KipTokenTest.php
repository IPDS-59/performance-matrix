<?php

use App\Jobs\SyncMemberDataJob;
use App\Models\Employee;
use App\Models\MemberKipCredential;
use App\Models\User;
use App\Services\Kinetik\MemberKipToken;
use App\Services\Kinetik\MemberLoginRequiredException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    seedRolesAndPermissions();
    config(['kinetik.kip.credential_key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    Bus::fake();
    $this->user = User::factory()->create(['email' => 'budi@bps.go.id']);
    Employee::factory()->create(['user_id' => $this->user->id, 'nip_lama' => '340000001']);
});

function kipJwt(string $email, int $ttl = 3600): string
{
    return 'h.'.rtrim(strtr(base64_encode(json_encode(['email' => $email, 'exp' => time() + $ttl])), '+/', '-_'), '=').'.s';
}

it('stores the member own token that kipApp accepts', function () {
    Http::fake(['*' => Http::response([])]);
    $token = kipJwt('budi@bps.go.id');

    $this->actingAs($this->user)->postJson(route('kip.connect.token'), ['token' => "Bearer {$token}"])->assertOk();

    expect(app(MemberKipToken::class)->for($this->user->fresh()))->toBe($token);
    Http::assertSent(fn ($r) => $r->header('x-auth')[0] === "Bearer {$token}");
    Bus::assertDispatchedAfterResponse(SyncMemberDataJob::class);
});

it('refuses a token of another account, an expired one, and one kipApp rejects', function (string $email, int $ttl, int $status) {
    Http::fake(['*' => Http::response([], $status)]);

    $this->actingAs($this->user)->postJson(route('kip.connect.token'), ['token' => kipJwt($email, $ttl)])->assertUnprocessable();

    expect(MemberKipCredential::count())->toBe(0);
})->with([['lain@bps.go.id', 3600, 200], ['budi@bps.go.id', -60, 200], ['budi@bps.go.id', 3600, 401]]);

it('never sends an empty password to SSO when an extension token has expired', function () {
    Http::fake();
    MemberKipCredential::remember($this->user, '', kipJwt('budi@bps.go.id'), now()->subMinute());

    expect(fn () => app(MemberKipToken::class)->for($this->user->fresh()))->toThrow(MemberLoginRequiredException::class);
    Http::assertNothingSent();
});

it('never signs in to SSO once SSO password sign-in is off', function () {
    Http::fake();
    config(['kinetik.kip.sso_login' => false]);
    MemberKipCredential::remember($this->user, 'rahasia', kipJwt('budi@bps.go.id'), now()->subMinute());

    expect(fn () => app(MemberKipToken::class)->for($this->user->fresh()))->toThrow(MemberLoginRequiredException::class);
    Http::assertNothingSent();
});
