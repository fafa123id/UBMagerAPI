<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Token;

class AuthenticatedSessionController extends Controller
{

    /**
     * POST: /api/login
     * 
     * Login a user and return a token.
     * This method authenticates the user and generates a token for API access.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'emailor_username' => 'required|string',
            'password' => 'required|string',
        ]);

        $email = User::where('email', $request->emailor_username)
            ->orWhere('username', $request->emailor_username)
            ->first();

        if (!$email || !Hash::check($request->password, $email->password)) {
            return response()->json(['message' => 'Username/Email atau password salah.'], 401);
        }

        try {
            $tokenResp = $this->getToken($request->emailor_username, $request->password);

            if ($tokenResp->failed()) {
                // Log biar kelihatan kalau Passport balikin error
                Log::warning('PASSPORT FAILED', [
                    'status' => $tokenResp->status(),
                    'body'   => $tokenResp->body(),
                ]);

                return response()->json(
                    $tokenResp->json() ?? ['message' => 'Gagal mendapatkan token dari Passport.'],
                    $tokenResp->status()
                );
            }

            $response_token = $tokenResp->json();

            // GUARD: pastikan key-nya ada
            if (
                !is_array($response_token) ||
                !isset($response_token['access_token'], $response_token['refresh_token'])
            ) {
                Log::error('INVALID TOKEN RESPONSE', ['response' => $response_token]);

                return response()->json([
                    'message' => 'Response token tidak valid.',
                    'raw'     => $response_token,
                ], 500);
            }

            $refreshToken = $response_token['refresh_token'];
            $token        = $response_token['access_token'];

            [$refreshTokenCookie, $accessTokenCookie] = $this->setCookiesForTokens($token, $refreshToken, $response_token['expires_in'] ?? null);

            return response()->json([
                'access_token' => $token,
                'token_type'   => $response_token['token_type'] ?? 'Bearer',
                'refresh_token' => $refreshToken,
                'expires_in'   => $response_token['expires_in'] ?? null,
            ], 200)
                ->withCookie($refreshTokenCookie)
                ->withCookie($accessTokenCookie);
        } catch (\Throwable $e) {
            Log::error('LOGIN EXCEPTION', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Terjadi kesalahan saat meminta token.',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }



    /**
     * POST: /api/logout
     * Revoke token yang sedang dipakai.
     */


    /**
     * GET: /api/user
     * Mendapatkan data user yang sedang login.
     */

    /**
     * POST: /api/logout
     * 
     * Logout the authenticated user and delete their token.
     * This method revokes the user's token, effectively logging them out.
     * @authenticated
     */
    public function destroy(): JsonResponse
    {

        $token = auth()->user()->currentAccessToken();

        $token->revoke();

        $refreshTokenDB = DB::table('oauth_refresh_tokens')
            ->where('access_token_id', $token->id)
            ->first();
        if ($refreshTokenDB) {
            DB::table('oauth_refresh_tokens')
                ->where('access_token_id', $token->id)
                ->update(['revoked' => 1]);
        }
        $cookie = Cookie::forget('refresh_token');
        $accessTokenCookie = Cookie::forget('auth_token');

        return response()->json(['message' => 'Berhasil logout.'])->withCookie($cookie)->withCookie($accessTokenCookie);
    }
    public function refresh(Request $request): JsonResponse
    {
        $refreshToken = $request->cookie('refresh_token');

        if (!$refreshToken) {
            return $this->sessionExpired();
        }

        try {
            $tokenResp = $this->refreshToken($refreshToken);

            if ($tokenResp->failed()) {
                return $this->sessionExpired();
            }

            $response_token = $tokenResp->json();
            [$refreshTokenCookie, $accessTokenCookie] = $this->setCookiesForTokens(
                $response_token['access_token'],
                $response_token['refresh_token'],
                $response_token['expires_in'] ?? null
            );

            return response()->json([
                'token_type' => $response_token['token_type'] ?? 'Bearer',
                'expires_in' => $response_token['expires_in'] ?? null,
            ], 200)->withCookie($refreshTokenCookie)->withCookie($accessTokenCookie);
        } catch (\Throwable $e) {
            Log::error('REFRESH EXCEPTION', ['message' => $e->getMessage()]);

            return response()->json([
                'message' => 'Terjadi kesalahan saat memperbarui sesi.',
            ], 500);
        }
    }

    private function sessionExpired(): JsonResponse
    {
        return response()->json(['message' => 'Sesi telah berakhir, silakan masuk kembali.'], 401)
            ->withCookie(Cookie::forget('refresh_token'))
            ->withCookie(Cookie::forget('auth_token'));
    }
    private function setCookiesForTokens(string $accessToken, string $refreshToken, ?int $expiresIn = null): array
    {
        $accessMinutes = max(1, intdiv($expiresIn ?? 900, 60));
        $refreshTokenCookie = cookie(
            'refresh_token',
            $refreshToken,
            60 * 24 * 7,
            '/',
            config('session.domain'),
            config('session.secure'),
            true,
            false,
            'lax'
        );
        $accessTokenCookie = cookie(
            'auth_token',
            $accessToken,
            $accessMinutes,
            '/',
            config('session.domain'),
            config('session.secure'),
            true,
            false,
            'lax'
        );
        return [$refreshTokenCookie, $accessTokenCookie];
    }
    private function refreshToken(string $refreshToken)
    {
        return Http::asForm()->post(url('/oauth/token'), [
            'grant_type' => 'refresh_token',
            'client_id' => config('services.passport.password_client_id'),
            'client_secret' => config('services.passport.password_client_secret'),
            'refresh_token' => $refreshToken,
            'scope' => '', // atau '*' jika memang perlu
        ]);
    }
    private function getToken(string $email, string $password)
    {
        $resp = Http::asForm()->post(url('/oauth/token'), [
            'grant_type' => 'password',
            'client_id' => config('services.passport.password_client_id'),
            'client_secret' => config('services.passport.password_client_secret'),
            'username' => $email,
            'password' => $password,
            'scope' => '',
        ]);

        Log::info('PASSPORT TOKEN RESP', [
            'status' => $resp->status(),
            'body'   => $resp->body(),
        ]);

        return $resp;
    }
}
