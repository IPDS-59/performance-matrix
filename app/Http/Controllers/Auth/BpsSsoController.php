<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign in with the official BPS SSO client (OpenID Connect, authorization code with PKCE).
 * It only signs in to Kinetik: it gives no kipApp token, so the kipApp connection stays as it is.
 */
class BpsSsoController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        abort_unless((bool) config('services.bps_sso.client_id'), 404);

        $state = Str::random(40);
        $verifier = Str::random(64);
        $request->session()->put('bps_sso', compact('state', 'verifier'));

        return redirect()->away($this->endpoint('auth').'?'.http_build_query([
            'client_id' => config('services.bps_sso.client_id'),
            'redirect_uri' => route('sso.callback'),
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless((bool) config('services.bps_sso.client_id'), 404);

        $sent = $request->session()->pull('bps_sso');

        if (! $sent || ! hash_equals($sent['state'], $request->string('state')->toString()) || ! $request->filled('code')) {
            return $this->fail('Masuk dengan SSO BPS dibatalkan atau sudah kedaluwarsa. Coba lagi.');
        }

        try {
            $token = Http::asForm()->timeout(30)->post($this->endpoint('token'), [
                'grant_type' => 'authorization_code',
                'client_id' => config('services.bps_sso.client_id'),
                'client_secret' => config('services.bps_sso.client_secret'),
                'redirect_uri' => route('sso.callback'),
                'code' => $request->string('code')->toString(),
                'code_verifier' => $sent['verifier'],
            ])->throw()->json('access_token');

            // Asked from the SSO server itself over TLS, so no token signature to check here.
            $claims = Http::withToken((string) $token)->timeout(30)->get($this->endpoint('userinfo'))->throw()->json();
        } catch (Throwable $e) {
            Log::warning('BPS SSO sign-in failed', ['reason' => $e::class]);

            return $this->fail('SSO BPS tidak dapat dihubungi. Coba lagi, atau masuk dengan kata sandi.');
        }

        $email = Str::lower((string) ($claims['email'] ?? ''));
        $user = $email === '' ? null : User::where('email', $email)->first();

        if (! $user) {
            return $this->fail('Akun SSO BPS Anda belum terdaftar di Kinetik. Hubungi admin.');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function endpoint(string $name): string
    {
        return rtrim((string) config('services.bps_sso.issuer'), '/').'/protocol/openid-connect/'.$name;
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
