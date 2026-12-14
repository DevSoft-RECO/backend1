<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AgencySyncController;
use App\Http\Controllers\AgenciaController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\IncidenteController;
use App\Http\Controllers\InventarioSoftwareController;
use App\Http\Controllers\Eventos\EventCategoryController;
use App\Http\Controllers\Eventos\EventController;
use App\Http\Controllers\SSOAuthController;
use App\Http\Controllers\UserController;

// Rutas SSO con Cookies HttpOnly (canje PKCE S2S y cierre de sesión)
Route::post('/sso/exchange', [SSOAuthController::class, 'exchange']);
Route::post('/sso/logout', [SSOAuthController::class, 'logout']);

// Asegúrate de que el middleware 'sso' esté registrado en bootstrap/app.php
Route::middleware('sso')->group(function () {
    Route::get('/me', function (Request $request) {
        $user = $request->user()?->load('agencia');
        $response = response()->json($user);

        // Auto-regenera la cookie CSRF prefijada si el usuario entró con cookie HttpOnly pero falta XSRF
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'inventarioit_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'inventarioit_xsrf_token');

        if ($request->cookie($ssoCookieName) && !$request->cookie($xsrfCookieName)) {
            $response->withCookie(cookie(
                $xsrfCookieName,
                \Illuminate\Support\Str::random(40),
                (int) config('session.lifetime', 120),
                (string) config('session.path', '/'),
                config('session.domain'),
                (bool) config('session.secure', false),
                false,
                false,
                (string) config('session.same_site', 'lax')
            ));
        }

        return $response;
    });

    // Proxies S2S hacia App Madre (Sockets Reverb y Heartbeat de Inactividad)
    Route::post('/broadcasting/auth', [SSOAuthController::class, 'broadcastingAuth']);
    Route::post('/sso/heartbeat', [SSOAuthController::class, 'heartbeat']);

    Route::get('/users', [UserController::class, 'index']);


    // Agencias
    Route::post('/sincronizar-agencias', [AgencySyncController::class, 'sync']);
    Route::get('/agencias', [AgenciaController::class, 'index']);

    // Módulos de Inventario
    Route::get('/inventarios/exportar', [InventarioController::class, 'export']);
    Route::apiResource('categorias', CategoriaController::class);
    Route::apiResource('inventarios', InventarioController::class);
    Route::apiResource('inventario-software', InventarioSoftwareController::class);
    Route::apiResource('incidentes', IncidenteController::class);

    // Módulo Calendario (Eventos)
    Route::apiResource('event-categories', EventCategoryController::class);
    Route::apiResource('events', EventController::class);

    // Ruta personalizada para historial de incidentes
    Route::get('/inventarios/{id}/incidentes', [IncidenteController::class, 'byInventario'])
        ->whereNumber('id');
});

// === BACKUP SYSTEM ===
// Rutas internas de respaldo llamadas por la APP_MADRE (Firmadas con HMAC)
Route::post('/internal/backup', [\App\Http\Controllers\InternalBackupController::class, 'generate']);
Route::delete('/internal/backup', [\App\Http\Controllers\InternalBackupController::class, 'deleteFile']);
Route::get('/internal/download-backup', [\App\Http\Controllers\InternalBackupController::class, 'download']);
