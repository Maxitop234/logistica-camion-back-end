<?php

use App\Http\Controllers\Api\V1\AccionMasivaPuntosController;
use App\Http\Controllers\Api\V1\AdministradorController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AvisoPrivacidadController;
use App\Http\Controllers\Api\V1\CamionController;
use App\Http\Controllers\Api\V1\CargaCombustibleController;
use App\Http\Controllers\Api\V1\ChoferController;
use App\Http\Controllers\Api\V1\CuentaController;
use App\Http\Controllers\Api\V1\DatosDelTitularController;
use App\Http\Controllers\Api\V1\DesvioController;
use App\Http\Controllers\Api\V1\DispositivoController;
use App\Http\Controllers\Api\V1\ExportacionController;
use App\Http\Controllers\Api\V1\GeocodificacionController;
use App\Http\Controllers\Api\V1\GpsController;
use App\Http\Controllers\Api\V1\ImportacionController;
use App\Http\Controllers\Api\V1\IotLecturaController;
use App\Http\Controllers\Api\V1\KpiController;
use App\Http\Controllers\Api\V1\LicenciaChoferController;
use App\Http\Controllers\Api\V1\NotificacionChoferController;
use App\Http\Controllers\Api\V1\NotificacionLicenciaController;
use App\Http\Controllers\Api\V1\PuntoController;
use App\Http\Controllers\Api\V1\PuntoPorUbicarController;
use App\Http\Controllers\Api\V1\ReactivacionChoferController;
use App\Http\Controllers\Api\V1\RecuperacionPasswordController;
use App\Http\Controllers\Api\V1\ReporteController;
use App\Http\Controllers\Api\V1\RutaController;
use App\Http\Controllers\Api\V1\RutasMultiplesController;
use App\Http\Controllers\Api\V1\SectorController;
use App\Http\Controllers\Api\V1\SolicitudPuntoController;
use App\Http\Controllers\Api\V1\VinculacionIotController;
use App\Services\Exportaciones\CatalogoDeConjuntos;
use Illuminate\Support\Facades\Route;

// Los ids son numéricos: cualquier otra cosa responde 404 sin llegar a la base.
foreach (['administrador', 'camion', 'chofer', 'desvio', 'dispositivo', 'notificacion', 'punto', 'ruta', 'sector', 'solicitud'] as $parametro) {
    Route::pattern($parametro, '[0-9]{1,18}');
}

Route::pattern('pendiente', '[0-9]{1,18}');
Route::pattern('tipoImportacion', 'choferes|camiones|puntos');
Route::pattern('tablaReporte', implode('|', array_keys(CatalogoDeConjuntos::TABLAS)));

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::get('opciones', [AuthController::class, 'opciones']);
        Route::get('aviso-privacidad', [AvisoPrivacidadController::class, 'mostrar']);
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('dos-pasos/desafio', [AuthController::class, 'desafioDosPasos']);

        // Recuperación por correo (opcional, solo administradores; 404 si no está configurada).
        Route::post('recuperacion/solicitar', [RecuperacionPasswordController::class, 'solicitar'])
            ->middleware('throttle:recuperacion-password');
        Route::post('recuperacion/restablecer', [RecuperacionPasswordController::class, 'restablecer'])
            ->middleware('throttle:recuperacion-password');

        Route::middleware(['auth:sanctum', 'active:permitir_chofer_inactivo'])->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::post('aviso-privacidad/acuse', [AvisoPrivacidadController::class, 'acusar']);
            Route::post('password', [CuentaController::class, 'cambiarPassword'])->middleware('throttle:cuenta-sensible');
        });

        // Verificación en dos pasos propia (solo administradores).
        Route::middleware(['auth:sanctum', 'active', 'cambio', 'role:administrador'])->prefix('dos-pasos')->group(function () {
            Route::get('/', [CuentaController::class, 'estadoDosPasos']);
            Route::post('iniciar', [CuentaController::class, 'iniciarDosPasos'])->middleware('throttle:cuenta-sensible');
            Route::post('confirmar', [CuentaController::class, 'confirmarDosPasos'])->middleware('throttle:cuenta-sensible');
            Route::delete('/', [CuentaController::class, 'desactivarDosPasos'])->middleware('throttle:cuenta-sensible');
        });
    });

    // Ingesta IoT desde hardware ESP32 autenticado por token de sensor (sin cuenta humana).
    Route::post('iot/lecturas', [IotLecturaController::class, 'store'])
        ->middleware('throttle:120,1');

    // Vinculación del sensor con el código de su etiqueta (anuncio y retiro único del token).
    Route::post('iot/vinculacion/anunciar', [VinculacionIotController::class, 'anunciar'])
        ->middleware('throttle:iot-vinculacion');
    Route::post('iot/vinculacion/estado', [VinculacionIotController::class, 'estado'])
        ->middleware('throttle:iot-vinculacion');

    // Geocodificación inversa (Nominatim) compartida para administrador y chofer activos.
    Route::middleware(['auth:sanctum', 'active', 'cambio', 'role:administrador,chofer'])->group(function () {
        Route::get('geocodificacion/inversa', [GeocodificacionController::class, 'inversa'])
            ->middleware('throttle:60,1');
    });

    // Endpoints restringidos permitidos a un chofer incluso si su cuenta está desactivada.
    Route::middleware(['auth:sanctum', 'active:permitir_chofer_inactivo', 'cambio', 'role:chofer'])->prefix('chofer')->group(function () {
        Route::get('estado-cuenta', [ReactivacionChoferController::class, 'estadoCuenta']);
        Route::post('solicitud-reactivacion', [ReactivacionChoferController::class, 'solicitar']);
        Route::get('notificaciones', [NotificacionChoferController::class, 'index']);
        Route::get('mis-datos', [DatosDelTitularController::class, 'misDatos'])->middleware('throttle:cuenta-sensible');
        Route::post('notificaciones/leer-todas', [NotificacionChoferController::class, 'marcarTodasLeidas']);
        Route::post('notificaciones/{notificacion}/leer', [NotificacionChoferController::class, 'marcarLeida']);
    });

    // Endpoints operativos del chofer (bloqueados con 403 si está inactivo, sin revocar token).
    Route::middleware(['auth:sanctum', 'active', 'cambio', 'role:chofer'])->group(function () {
        Route::prefix('chofer')->group(function () {
            Route::get('licencia', [LicenciaChoferController::class, 'miLicencia']);
            Route::post('licencia', [LicenciaChoferController::class, 'subir']);
            Route::get('licencia/archivo', [LicenciaChoferController::class, 'miArchivo']);
            Route::post('licencia/solicitud-borrado', [LicenciaChoferController::class, 'solicitarBorrado']);
            Route::delete('licencia', [LicenciaChoferController::class, 'eliminarPropia']);
            Route::put('avatar', [ChoferController::class, 'actualizarAvatar']);
            Route::get('puntos', [PuntoController::class, 'indexChofer']);
            Route::post('solicitudes-punto', [SolicitudPuntoController::class, 'store']);
            Route::get('ruta-activa', [RutaController::class, 'rutaActiva']);
            Route::post('cargas-combustible', [CargaCombustibleController::class, 'store'])->middleware('throttle:60,1');
            Route::get('desvios', [DesvioController::class, 'indexChofer']);
            Route::put('desvios/{desvio}/motivo', [DesvioController::class, 'registrarMotivo']);
        });

        Route::post('rutas/{ruta}/iniciar', [RutaController::class, 'iniciar']);
        Route::post('rutas/{ruta}/sincronizar-lote', [RutaController::class, 'sincronizarLote']);
        Route::post('rutas/{ruta}/finalizar', [RutaController::class, 'finalizar']);
        Route::post('gps/ping', [GpsController::class, 'ping'])->middleware('throttle:120,1');
    });

    Route::middleware(['auth:sanctum', 'active', 'cambio', 'role:administrador'])->group(function () {
        Route::get('camiones/{camion}/cargas-combustible', [CargaCombustibleController::class, 'porCamion']);
        Route::patch('camiones/masivo', [CamionController::class, 'actualizarEnMasa']);
        Route::apiResource('camiones', CamionController::class)->parameters(['camiones' => 'camion']);
        Route::get('choferes', [ChoferController::class, 'index'])->middleware('auditar:choferes_listados');
        Route::get('choferes/{chofer}', [ChoferController::class, 'show'])->middleware('auditar:chofer_consultado');
        Route::apiResource('choferes', ChoferController::class)->parameters(['choferes' => 'chofer'])->except(['index', 'show']);
        Route::post('choferes/{chofer}/anonimizar', [ChoferController::class, 'anonimizar'])->middleware('throttle:cuenta-sensible');
        Route::post('choferes/{chofer}/reactivar', [ChoferController::class, 'reactivar']);
        Route::post('choferes/{chofer}/restablecer-password', [ChoferController::class, 'restablecerPassword'])
            ->middleware('throttle:cuenta-sensible');

        // Gestión de administradores: solo en el ambiente real.
        Route::middleware('real')->prefix('administradores')->group(function () {
            Route::get('/', [AdministradorController::class, 'index'])->middleware('auditar:administradores_listados');
            Route::middleware('throttle:cuenta-sensible')->group(function () {
                Route::post('/', [AdministradorController::class, 'store']);
                Route::post('{administrador}/restablecer-password', [AdministradorController::class, 'restablecerPassword']);
                Route::post('{administrador}/desactivar', [AdministradorController::class, 'desactivar']);
                Route::post('{administrador}/reactivar', [AdministradorController::class, 'reactivar']);
                Route::delete('{administrador}/dos-pasos', [AdministradorController::class, 'desactivarDosPasos']);
            });
        });

        Route::apiResource('sectores', SectorController::class)->parameters(['sectores' => 'sector']);
        Route::post('puntos/masivo', AccionMasivaPuntosController::class)->middleware('throttle:60,1');
        Route::apiResource('puntos', PuntoController::class)->parameters(['puntos' => 'punto']);
        Route::post('puntos/{punto}/reactivar', [PuntoController::class, 'reactivar']);
        Route::post('puntos/{punto}/simular-lectura', [PuntoController::class, 'simularLecturaIot'])->middleware('demo');

        // Sensores IoT: vinculación sin manejar tokens, calibración y diagnóstico.
        Route::post('dispositivos/aprobar', [DispositivoController::class, 'aprobar']);
        Route::post('dispositivos/simulador/completar', [DispositivoController::class, 'completarSimulador'])->middleware('demo');
        Route::get('dispositivos', [DispositivoController::class, 'index']);
        Route::get('dispositivos/{dispositivo}', [DispositivoController::class, 'show']);
        Route::patch('dispositivos/{dispositivo}', [DispositivoController::class, 'update']);
        Route::post('dispositivos/{dispositivo}/desvincular', [DispositivoController::class, 'desvincular']);
        Route::post('dispositivos/{dispositivo}/mover', [DispositivoController::class, 'mover']);
        Route::post('dispositivos/{dispositivo}/desactivar', [DispositivoController::class, 'desactivar']);
        Route::post('dispositivos/{dispositivo}/reactivar', [DispositivoController::class, 'reactivar']);
        Route::post('dispositivos/{dispositivo}/rotar-token', [DispositivoController::class, 'rotarToken']);
        Route::post('dispositivos/{dispositivo}/calibrar-vacio', [DispositivoController::class, 'calibrarVacio']);

        Route::get('rutas', [RutaController::class, 'index']);
        Route::get('rutas/avisos', [RutaController::class, 'avisos']);
        Route::post('rutas/generar', [RutaController::class, 'generar']);
        Route::post('rutas/{ruta}/origen', [RutaController::class, 'elegirOrigen']);
        Route::get('rutas/multiples/disponibles', [RutasMultiplesController::class, 'disponibles']);
        Route::post('rutas/multiples/previsualizar', [RutasMultiplesController::class, 'previsualizar']);
        Route::post('rutas/multiples', [RutasMultiplesController::class, 'store']);
        Route::post('rutas/{ruta}/cancelar', [RutaController::class, 'cancelar']);
        Route::get('rutas/{ruta}/traza', [GpsController::class, 'traza'])->middleware('auditar:traza_gps_consultada');
        Route::get('gps/flota', [GpsController::class, 'flota'])->middleware('auditar:flota_gps_consultada');
        Route::get('rutas/{ruta}/desvios', [DesvioController::class, 'porRuta']);
        Route::get('desvios/calles-problematicas', [DesvioController::class, 'callesProblematicas']);

        // Importación desde .xlsx o .csv con vista previa.
        Route::middleware('throttle:30,1')->prefix('importaciones/{tipoImportacion}')->group(function () {
            Route::get('plantilla', [ImportacionController::class, 'plantilla']);
            Route::post('analizar', [ImportacionController::class, 'analizar']);
            Route::post('confirmar', [ImportacionController::class, 'confirmar']);
        });
        Route::get('puntos-por-ubicar', [PuntoPorUbicarController::class, 'index']);
        Route::post('puntos-por-ubicar/{pendiente}/ubicar', [PuntoPorUbicarController::class, 'ubicar']);
        Route::delete('puntos-por-ubicar/{pendiente}', [PuntoPorUbicarController::class, 'destroy']);

        Route::get('kpis/dashboard', [KpiController::class, 'dashboard']);
        Route::get('kpis/alertas', [KpiController::class, 'alertas']);
        Route::get('kpis/parametros', [KpiController::class, 'parametros']);
        Route::put('kpis/parametros', [KpiController::class, 'actualizarParametros']);
        Route::get('kpis/exportar', [KpiController::class, 'exportar']);
        Route::get('exportaciones', ExportacionController::class)->middleware('throttle:20,1');

        // Sección Reportes: las tablas de la exportación con filtros y paginación.
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('reportes', [ReporteController::class, 'index']);
            Route::get('reportes/{tablaReporte}', [ReporteController::class, 'show'])->middleware('auditar:reporte_consultado');
        });

        Route::get('choferes/{chofer}/licencia/archivo', [LicenciaChoferController::class, 'archivoPorAdmin'])->middleware('auditar:licencia_descargada_admin,0');
        Route::post('choferes/{chofer}/licencia/verificar', [LicenciaChoferController::class, 'verificar']);
        Route::post('choferes/{chofer}/licencia/desverificar', [LicenciaChoferController::class, 'desverificar']);
        Route::post('choferes/{chofer}/licencia/rechazar', [LicenciaChoferController::class, 'rechazar']);
        Route::delete('choferes/{chofer}/licencia', [LicenciaChoferController::class, 'destrabarPorAdmin']);

        Route::get('notificaciones/licencias', [NotificacionLicenciaController::class, 'index']);
        Route::post('notificaciones/licencias/{solicitud}/aprobar', [NotificacionLicenciaController::class, 'aprobar']);
        Route::post('notificaciones/licencias/{solicitud}/rechazar', [NotificacionLicenciaController::class, 'rechazar']);

        Route::get('notificaciones/reactivaciones', [ReactivacionChoferController::class, 'listarNotificaciones']);
        Route::post('notificaciones/reactivaciones/{solicitud}/aprobar', [ReactivacionChoferController::class, 'aprobar']);
        Route::post('notificaciones/reactivaciones/{solicitud}/rechazar', [ReactivacionChoferController::class, 'rechazar']);

        Route::get('notificaciones/puntos', [SolicitudPuntoController::class, 'index']);
        Route::post('notificaciones/puntos/{solicitud}/aprobar', [SolicitudPuntoController::class, 'aprobar']);
        Route::post('notificaciones/puntos/{solicitud}/rechazar', [SolicitudPuntoController::class, 'rechazar']);
    });
});
