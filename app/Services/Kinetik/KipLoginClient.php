<?php

namespace App\Services\Kinetik;

use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Logs in to kipApp through BPS SSO (Keycloak) with plain HTTP, no browser.
 * Flow verified on 2026-10-07: see docs/kinetik/spec-planning.md section 6.
 */
class KipLoginClient
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /**
     * @throws KipLoginException
     */
    public function login(string $username, string $password): KipLoginResult
    {
        $jar = new CookieJar;
        $base = rtrim((string) config('kinetik.kip.base_url'), '/');
        $timeout = (int) config('kinetik.kip.login_timeout', 30);

        try {
            $page = $this->http($jar)->timeout($timeout)->get($base.'/login');

            if (! preg_match('/<form[^>]*\baction="([^"]+)"/i', $page->body(), $form)) {
                $title = preg_match('/<title>\s*([^<]{0,80})/i', $page->body(), $t) ? trim($t[1]) : substr(strip_tags($page->body()), 0, 80);

                throw KipLoginException::unavailable('SSO login form not found (HTTP '.$page->status().', '.$title.', '.$page->effectiveUri().')');
            }

            $submit = $this->http($jar)->withoutRedirecting()->timeout($timeout)
                ->asForm()->post(html_entity_decode($form[1]), [
                    'username' => $username,
                    'password' => $password,
                    'credentialId' => '',
                ]);

            // Keycloak shows a form again (200): the one-time code form for accounts
            // with OTP, the login form when the credentials are wrong.
            if ($submit->status() === 200) {
                throw $this->hasOtpForm($submit->body())
                    ? KipLoginException::otpRequired($this->pending($submit->body(), $jar))
                    : KipLoginException::rejected();
            }

            return $this->finish($jar, $submit, $timeout);
        } catch (KipLoginException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw KipLoginException::unavailable($e::class);
        }
    }

    /**
     * Second step for accounts with OTP: sends the code to the form that login() stopped at.
     *
     * @param  array{action: string, cookies: array<int, array<string, mixed>>}  $pending
     *
     * @throws KipLoginException
     */
    public function loginWithOtp(array $pending, string $code): KipLoginResult
    {
        $jar = new CookieJar(false, $pending['cookies']);
        $timeout = (int) config('kinetik.kip.login_timeout', 30);

        try {
            $submit = $this->http($jar)->withoutRedirecting()->timeout($timeout)
                ->asForm()->post($pending['action'], ['otp' => $code, 'login' => 'Log In']);

            if ($submit->status() === 200) {
                throw $this->hasOtpForm($submit->body())
                    ? KipLoginException::otpInvalid($this->pending($submit->body(), $jar, $pending['action']))
                    : KipLoginException::unavailable('SSO answered the one-time code with an unknown form');
            }

            return $this->finish($jar, $submit, $timeout);
        } catch (KipLoginException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw KipLoginException::unavailable($e::class);
        }
    }

    /**
     * The BPS WAF blocks "curl/" User-Agents and Cloudflare in front of SSO answers 403 "Just a
     * moment..." to Laravel's default JSON Accept/Content-Type headers (verified on the prod host
     * 2026-11-02), so the SSO calls look like a browser page load.
     */
    private function http(CookieJar $jar): PendingRequest
    {
        return Http::withOptions(['cookies' => $jar])->withUserAgent(self::USER_AGENT)
            ->withHeaders(['Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'id,en;q=0.8'])
            ->bodyFormat('body');
    }

    private function hasOtpForm(string $html): bool
    {
        return (bool) preg_match('/<input[^>]*\bname="otp"/i', $html);
    }

    /** @return array{action: string, cookies: array<int, array<string, mixed>>} */
    private function pending(string $html, CookieJar $jar, ?string $fallbackAction = null): array
    {
        $action = preg_match('/<form[^>]*\baction="([^"]+)"/i', $html, $form) ? html_entity_decode($form[1]) : $fallbackAction;

        if ($action === null) {
            throw KipLoginException::unavailable('SSO one-time code form has no action');
        }

        return ['action' => $action, 'cookies' => $jar->toArray()];
    }

    /** Follows the SSO redirect into kipApp and reads the token from the callback. */
    private function finish(CookieJar $jar, Response $submit, int $timeout): KipLoginResult
    {
        try {
            if (! $submit->redirect() || $submit->header('Location') === '') {
                throw KipLoginException::unavailable('SSO answered '.$submit->status());
            }

            $callback = $this->http($jar)->withoutRedirecting()->timeout($timeout)
                ->get($submit->header('Location'));
        } catch (KipLoginException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw KipLoginException::unavailable($e::class);
        }

        if (! preg_match('/[#?&]t=([\w-]+\.[\w-]+\.[\w-]+)/', $callback->header('Location'), $m)) {
            $kipHost = (string) parse_url((string) config('kinetik.kip.base_url'), PHP_URL_HOST);
            $accepted = $kipHost !== '' && str_contains($submit->header('Location'), $kipHost);
            // Status and path only: the query and fragment can hold codes.
            $where = strtok($callback->header('Location'), '?#') ?: '-';

            throw KipLoginException::noToken('HTTP '.$callback->status().', '.$where, $accepted);
        }

        $claims = json_decode((string) base64_decode(strtr(explode('.', $m[1])[1], '-_', '+/')), true) ?: [];

        return new KipLoginResult(
            $m[1],
            isset($claims['exp']) ? CarbonImmutable::createFromTimestamp((int) $claims['exp']) : now()->addHours(24)->toImmutable(),
        );
    }
}
