<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SSOAuthController extends Controller
{
    /**
     * Intercambia el authorization code PKCE contra App Madre desde el servidor (S2S)
     * y emite la cookie cifrada HttpOnly `sso_token` + `XSRF-TOKEN`.
     */
    public function exchange(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:4096',
            'code_verifier' => 'required|string|min:43|max:128',
        ]);

        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');
        $clientId = (string) config('services.app_madre.client_id');
        $redirectUri = (string) config('services.app_madre.redirect_uri');

        if ($motherUrl === '' || $clientId === '' || $redirectUri === '') {
            Log::error('SSO Exchange: Configuración incompleta de APP_MADRE en el servidor.');

            return response()->json([
                'message' => 'Configuración SSO incompleta en el servidor.',
            ], 500);
        }

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->post("{$motherUrl}/oauth/token", [
                    'grant_type' => 'authorization_code',
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $validated['code_verifier'],
                    'code' => $validated['code'],
                ]);

            if ($response->failed()) {
                $oauthError = $response->json();
                Log::warning('SSO Exchange: Falló el canje PKCE con App Madre.', [
                    'status' => $response->status(),
                    'oauth_error' => is_array($oauthError) ? ($oauthError['error'] ?? null) : null,
                    'oauth_hint' => is_array($oauthError) ? ($oauthError['hint'] ?? $oauthError['message'] ?? null) : null,
                ]);

                return response()->json([
                    'message' => 'No se pudo completar el intercambio de credenciales SSO.',
                ], $response->status() === 400 ? 401 : $response->status());
            }

            $tokenData = $response->json();
            $accessToken = $tokenData['access_token'] ?? null;

            if (!is_string($accessToken) || $accessToken === '') {
                return response()->json([
                    'message' => 'Respuesta de autenticación inválida desde App Madre.',
                ], 502);
            }

            $expiresIn = (int) ($tokenData['expires_in'] ?? 43200);
            $minutes = max(1, (int) floor($expiresIn / 60));

            $path = (string) config('session.path', '/');
            $domain = config('session.domain');
            $secure = (bool) config('session.secure', false);
            $sameSite = (string) config('session.same_site', 'lax');

            $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
            $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'inventarioit_xsrf_token');
            $xsrfToken = Str::random(40);

            $ssoCookie = cookie(
                $ssoCookieName,
                $accessToken,
                $minutes,
                $path,
                $domain,
                $secure,
                true,  // HttpOnly
                false,
                $sameSite
            );

            $xsrfCookie = cookie(
                $xsrfCookieName,
                $xsrfToken,
                $minutes,
                $path,
                $domain,
                $secure,
                false, // Legible por Axios para enviar X-XSRF-TOKEN
                false,
                $sameSite
            );

            return response()->json([
                'status' => 'authenticated',
            ])->withCookie($ssoCookie)->withCookie($xsrfCookie);
        } catch (\Throwable $e) {
            Log::error('SSO Exchange: Excepción conectando con App Madre.', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Error interno al validar credenciales SSO.',
            ], 500);
        }
    }

    /**
     * Expira las cookies locales de sesión SSO.
     */
    public function logout()
    {
        $path = (string) config('session.path', '/');
        $domain = config('session.domain');
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'inventarioit_xsrf_token');

        return response()->json(['status' => 'logged_out'])
            ->withCookie(Cookie::forget($ssoCookieName, $path, $domain))
            ->withCookie(Cookie::forget($xsrfCookieName, $path, $domain));
    }

    /**
     * Proxy S2S para autenticar canales privados de Reverb en App Madre
     * sin exponer el JWT al navegador.
     */
    public function broadcastingAuth(Request $request)
    {
        $validated = $request->validate([
            'socket_id' => 'required|string|max:255',
            'channel_name' => 'required|string|max:255',
        ]);

        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
        $token = $request->cookie($ssoCookieName) ?? $request->bearerToken();
        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');

        if (!$token || $motherUrl === '') {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post("{$motherUrl}/api/broadcasting/auth", $validated);

            return response()->json(
                $response->json() ?? ['message' => 'Error autorizando canal'],
                $response->status()
            );
        } catch (\Throwable $e) {
            Log::error('SSO Broadcasting Auth Proxy Error', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Error de comunicación con servidor de sockets.'], 502);
        }
    }

    /**
     * Proxy S2S para renovar la sesión por inactividad en App Madre.
     */
    public function heartbeat(Request $request)
    {
        $validated = $request->validate([
            'session_id' => 'required|string|max:255',
        ]);

        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
        $token = $request->cookie($ssoCookieName) ?? $request->bearerToken();
        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');

        if (!$token || $motherUrl === '') {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post("{$motherUrl}/api/sso/heartbeat", $validated);

            return response()->json(
                $response->json() ?? ['message' => 'Error enviando heartbeat'],
                $response->status()
            );
        } catch (\Throwable $e) {
            Log::error('SSO Heartbeat Proxy Error', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Error renovando sesión con App Madre.'], 502);
        }
    }
}
