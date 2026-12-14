<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Auth;

class ValidateSSO
{
    public function handle(Request $request, Closure $next): Response
    {
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'inventarioit_xsrf_token');

        $cookieToken = $request->cookie($ssoCookieName);
        $bearerToken = $request->bearerToken();
        $usingCookie = is_string($cookieToken) && $cookieToken !== '';
        $token = $usingCookie ? $cookieToken : $bearerToken;

        if (!$token) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // Protección CSRF cuando la autenticación proviene de cookie HttpOnly
        if ($usingCookie && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $xsrfCookie = (string) $request->cookie($xsrfCookieName, '');
            $xsrfHeader = urldecode((string) $request->header('X-XSRF-TOKEN', ''));

            if ($xsrfCookie === '' || $xsrfHeader === '' || !hash_equals($xsrfCookie, $xsrfHeader)) {
                return response()->json(['message' => 'CSRF token inválido o ausente.'], 419);
            }
        }

        try {
            $publicKeyPath = storage_path('oauth-public.key');

            if (!file_exists($publicKeyPath)) {
                throw new \Exception("Falta llave pública en servidor hijo");
            }

            $publicKey = file_get_contents($publicKeyPath);
            JWT::$leeway = 60; // Margen de error para relojes desincronizados

            // 1. Decodificar Token con RS256 para validación básica e ID
            $decoded = JWT::decode($token, new Key($publicKey, 'RS256'));

            // Llave de caché/sincronización condicional basada en el parámetro 'sync'
            $shouldSync = $request->query('sync') === 'true';
            $userId = $decoded->sub;
            $existingUser = \App\Models\User::find($userId);
            $needsAgencyBackfill = $existingUser && $request->is('api/me') && $existingUser->agencia_id === null && $existingUser->nombre_agencia === null;

            if ($shouldSync || !$existingUser || $needsAgencyBackfill) {
                // 2. Sincronización con la Madre (Solo en Login o Usuario Nuevo)
                $motherUrl = rtrim((string) config('services.app_madre.url', 'http://localhost:8000'), '/');
                $response = \Illuminate\Support\Facades\Http::withToken($token)
                    ->acceptJson()
                    ->timeout(10)
                    ->get("{$motherUrl}/api/me");

                if ($response->failed()) {
                    \Illuminate\Support\Facades\Log::error("SSO Validation Failed", [
                        'status' => $response->status(),
                        'user_id' => $userId,
                    ]);
                    throw new \Exception("No se pudo validar la sesión con la Madre: " . $response->status());
                }

                $userData = $response->json();

                if (isset($userData['data'])) {
                    $userData = $userData['data']; // Desempaquetar si viene en un Resource
                }

                // 3. CRÍTICO: "Aplanar" Arrays de Objetos Spatie -> Strings puros
                if (isset($userData['roles']) && is_array($userData['roles'])) {
                    $userData['roles'] = array_map(function ($r) {
                        return is_array($r) ? ($r['name'] ?? $r) : (is_object($r) ? ($r->name ?? $r) : $r);
                    }, $userData['roles']);
                }
                if (isset($userData['permisos']) && is_array($userData['permisos'])) {
                    $userData['permisos'] = array_map(function ($p) {
                        return is_array($p) ? ($p['name'] ?? $p) : (is_object($p) ? ($p->name ?? $p) : $p);
                    }, $userData['permisos']);
                }
                if (isset($userData['permissions']) && is_array($userData['permissions'])) {
                    $userData['permissions'] = array_map(function ($p) {
                        return is_array($p) ? ($p['name'] ?? $p) : (is_object($p) ? ($p->name ?? $p) : $p);
                    }, $userData['permissions']);
                }

                // 4. Sincronización por Espejo (Mirroring) en BD Local
                try {
                    $user = \App\Models\User::find($userId);

                    $needsSave = !$user;

                    if (!$user) {
                        $user = new \App\Models\User();
                        $user->id = $userId;
                    }

                    // Extraer valores nuevos
                    $newUsername = $userData['username'] ?? null;
                    $newName = $userData['name'] ?? null;
                    $newAvatar = ($userData['avatar'] ?? $userData['foto'] ?? null);
                    $newPuesto = (isset($userData['puesto']['name']) ? $userData['puesto']['name'] : (is_string($userData['puesto'] ?? null) ? $userData['puesto'] : null));
                    $newAgenciaId = $userData['agencia_id'] ?? $userData['idagencia'] ?? ($userData['agencia']['id'] ?? null);
                    $newAgenciaId = is_numeric($newAgenciaId) ? (int) $newAgenciaId : null;
                    $newNombreAgencia = $userData['agencia']['nombre']
                        ?? $userData['agencia']['name']
                        ?? $userData['nombre_agencia']
                        ?? ($newAgenciaId ? \App\Models\Agencia::where('agencia_madre_id', $newAgenciaId)->value('nombre') : null);
                    $newRoles = $userData['roles'] ?? [];
                    $newPermisos = $userData['permissions'] ?? $userData['permisos'] ?? [];

                    // Validar cambios antes de persistir para evitar escrituras en disco innecesarias
                    if ($user->username !== $newUsername) {
                        $user->username = $newUsername;
                        $needsSave = true;
                    }
                    if ($user->name !== $newName) {
                        $user->name = $newName;
                        $needsSave = true;
                    }
                    if ($user->avatar !== $newAvatar) {
                        $user->avatar = $newAvatar;
                        $needsSave = true;
                    }
                    if ($user->puesto !== $newPuesto) {
                        $user->puesto = $newPuesto;
                        $needsSave = true;
                    }
                    if ($user->agencia_id !== $newAgenciaId) {
                        $user->agencia_id = $newAgenciaId;
                        $needsSave = true;
                    }
                    if ($user->nombre_agencia !== $newNombreAgencia) {
                        $user->nombre_agencia = $newNombreAgencia;
                        $needsSave = true;
                    }
                    if ($user->roles_list !== $newRoles) {
                        $user->roles_list = $newRoles;
                        $needsSave = true;
                    }
                    if ($user->permisos_list !== $newPermisos) {
                        $user->permisos_list = $newPermisos;
                        $needsSave = true;
                    }

                    if ($needsSave) {
                        $user->save();
                    }

                    Auth::setUser($user);
                } catch (\Exception $dbEx) {
                    \Illuminate\Support\Facades\Log::error("SSO Mirroring Database Error", [
                        'error' => $dbEx->getMessage(),
                        'user_id' => $userId
                    ]);
                    throw $dbEx;
                }
            } else {
                // 5. Autenticación Local Pasiva (Rápida y Offline en Navegación Cotidiana)
                $user = \App\Models\User::find($userId);

                if (!$user) {
                    throw new \Exception("El usuario local no existe, se requiere sincronización inicial.");
                }

                Auth::setUser($user);
            }

            // 6. Control de Acceso Exclusivo para Administradores (Super Admin)
            $roles = is_array($user->roles_list) ? $user->roles_list : [];
            if (!in_array('Super Admin', $roles, true)) {
                return response()->json([
                    'message' => 'Acceso denegado. Se requiere el rol Super Admin.',
                ], 403);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning("SSO Unauthorized Access", [
                'error' => $e->getMessage(),
                'ip' => $request->ip()
            ]);
            return response()->json(['message' => 'Sesión inválida o expirada.'], 401);
        }

        return $next($request);
    }
}