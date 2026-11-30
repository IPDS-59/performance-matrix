<?php

namespace App\Http\Requests\Auth;

use App\Actions\Kinetik\ConnectKipAccountAction;
use App\Models\User;
use App\Services\Kinetik\KipLoginException;
use App\Services\Kinetik\KipOtpChallenge;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! $this->attempt()) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Staff with a BPS SSO username sign in with their SSO password. Until they
     * connect it, the default password still works once (never sent to BPS, so
     * it cannot lock their SSO account). Admins and accounts without an SSO
     * username keep their local password.
     */
    private function attempt(): bool
    {
        $identifier = Str::lower(trim($this->string('email')));
        $domain = (string) config('kinetik.kip.real_email_domain', 'bps.go.id');
        $email = str_contains($identifier, '@') ? $identifier : $identifier.'@'.$domain;
        $password = $this->string('password')->toString();
        $user = User::where('email', $email)->first();

        if (! $user || ! $user->usesKipSso()) {
            return Auth::attempt(['email' => $email, 'password' => $password], $this->boolean('remember'));
        }

        if ($user->needsKipConnection() && ConnectKipAccountAction::defaultPasswordOpen() && Hash::check($password, $user->password)) {
            Auth::login($user, $this->boolean('remember'));

            return true;
        }

        try {
            app(ConnectKipAccountAction::class)->handle($user, $password);
        } catch (KipLoginException $e) {
            if ($e->needsOtp()) {
                throw new HttpResponseException(app(KipOtpChallenge::class)->start($e->pending, $user, $password, $this->boolean('remember'), 'login'));
            }
            if ($e->rejected) {
                Log::info('kipApp SSO login rejected', ['email' => $email, 'first_time' => $user->needsKipConnection()]);
                if ($user->needsKipConnection()) {
                    // First sign in: the usual causes are the Kinetik password typed instead of the SSO one, or an SSO
                    // username that differs from the part of the email before the @ (which is what Kinetik sends).
                    throw ValidationException::withMessages(['email' => 'SSO BPS menolak login ini. Masuk dengan kata sandi akun SSO BPS Anda (bukan kata sandi Kinetik). Kinetik memakai username SSO "'.$user->kipUsername().'" (bagian email sebelum @). Bila username SSO Anda berbeda, hubungi admin.']);
                }

                return false;
            }
            Log::warning('kipApp SSO login unavailable', ['email' => $email, 'reason' => $e->getMessage()]);

            // SSO accepted the password but kipApp gave no token: the member is verified, only the kipApp link is missing.
            if ($e->ssoAccepted) {
                Auth::login($user, $this->boolean('remember'));

                return true;
            }

            // SSO is down: accept the password only if an earlier SSO login already synced it.
            return $user->memberKipCredential()->exists()
                && Auth::attempt(['email' => $email, 'password' => $password], $this->boolean('remember'));
        }

        Auth::login($user, $this->boolean('remember'));

        return true;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
