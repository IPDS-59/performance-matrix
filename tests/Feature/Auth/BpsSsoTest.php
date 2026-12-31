<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.bps_sso' => ['issuer' => 'https://sso.test/realms/pegawai', 'client_id' => 'kinetik', 'client_secret' => 's3cret']]);
});

function ssoState($test): string
{
    $location = $test->get(route('sso.redirect'))->assertRedirect()->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    expect($query)->toMatchArray(['client_id' => 'kinetik', 'redirect_uri' => route('sso.callback'), 'code_challenge_method' => 'S256']);

    return $query['state'];
}

function fakeSso(string $email): void
{
    Http::preventStrayRequests();
    Http::fake([
        '*/openid-connect/token' => Http::response(['access_token' => 'at']),
        '*/openid-connect/userinfo' => Http::response(['email' => $email]),
    ]);
}

it('signs in the account that has the SSO email', function () {
    $user = User::factory()->create(['email' => 'budi@bps.go.id']);
    fakeSso('Budi@bps.go.id');
    $state = ssoState($this);

    $this->get(route('sso.callback', ['state' => $state, 'code' => 'abc']))->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});

it('creates no account for an unknown SSO email', function () {
    fakeSso('asing@bps.go.id');
    $state = ssoState($this);

    $this->get(route('sso.callback', ['state' => $state, 'code' => 'abc']))->assertRedirect(route('login'))->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

it('refuses a callback with the wrong state without calling the SSO', function () {
    Http::fake();
    ssoState($this);

    $this->get(route('sso.callback', ['state' => 'lain', 'code' => 'abc']))->assertRedirect(route('login'));

    $this->assertGuest();
    Http::assertNothingSent();
});

it('is off without a client id', function () {
    config(['services.bps_sso.client_id' => null]);

    $this->get(route('sso.redirect'))->assertNotFound();
});
