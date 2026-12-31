<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Controller;
use App\Jobs\SyncMemberDataJob;
use App\Kinetik\KipTokenInfo;
use App\Models\MemberKipCredential;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores the kipApp token a member got by signing in to kipApp themselves (sent by the browser extension).
 * Needed because the new BPS SSO has a CAPTCHA, so Kinetik cannot sign in to kipApp for them.
 */
class KipTokenController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = KipTokenInfo::normalize($request->validate(['token' => ['required', 'string', 'max:8000']])['token']);
        /** @var User $user */
        $user = $request->user();
        $employee = $user->employee;

        if ($request->session()->has(ImpersonationController::SESSION_KEY) || $employee === null || ! MemberKipCredential::keyIsConfigured()) {
            return $this->refuse('Akun ini tidak bisa dihubungkan ke kipApp.');
        }

        $info = KipTokenInfo::fromToken($token);
        $own = ($info->email !== null && Str::lower($info->email) === Str::lower($user->email))
            || ($info->nip !== null && $info->nip === $employee->nip_lama);

        if (! $own) {
            return $this->refuse('Token ini milik akun kipApp lain.');
        }

        if ($info->expiresAt === null || $info->expiresAt->isPast()) {
            return $this->refuse('Token kipApp sudah kedaluwarsa. Masuk lagi di kipApp.');
        }

        // The payload is only readable, not proof: kipApp itself has to accept the token.
        try {
            $accepted = Http::baseUrl(config('kinetik.kip.base_url'))->timeout(config('kinetik.kip.timeout'))->acceptJson()
                ->withHeaders(['x-auth' => 'Bearer '.$token])
                ->get('v1/dashboard/rkpegawai', ['niplama' => $employee->nip_lama])->successful();
        } catch (Throwable) {
            return $this->refuse('kipApp tidak dapat dihubungi. Coba lagi.');
        }

        if (! $accepted) {
            return $this->refuse('kipApp menolak token ini. Masuk lagi di kipApp.');
        }

        // Keep a stored SSO password; a member who only uses the extension has an empty one.
        $password = $user->memberKipCredential?->plainPassword() ?? '';
        MemberKipCredential::remember($user, $password, $token, $info->expiresAt);
        SyncMemberDataJob::dispatchAfterResponse($employee->id);

        return response()->json(['message' => 'Terhubung. Data kipApp Anda sedang disinkronkan.']);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
