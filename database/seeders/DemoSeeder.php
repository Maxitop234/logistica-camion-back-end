<?php

namespace Database\Seeders;

use App\Console\Commands\GenerarHistorialDemoCommand;
use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\CodigoVinculacion;
use App\Models\Dispositivo;
use App\Models\Punto;
use App\Models\Sector;
use App\Models\User;
use App\Services\Iot\SimuladorDeSensores;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoSeeder extends Seeder
{
    /**
     * Nombres de los puntos de ejemplo, para retirarlos cuando se importen los reales.
     *
     * @var list<string>
     */
    public const NOMBRES_DE_PUNTOS = [
        'Plaza Aníbal Pinto',
        'Hospital Regional de Temuco',
        'Mercado Municipal de Temuco',
        'Portal Temuco',
        'Universidad de La Frontera',
        'Parque Estadio Germán Becker',
        'Villa Los Ríos',
        'Feria Pinto',
        'Sector Santa Rosa',
        'Costanera del Cautín',
        'Condominio Los Pablos',
        'Sector Pueblo Nuevo',
        'Sector Pedro de Valdivia',
        'Municipalidad de Padre Las Casas',
        'Pulmahue Padre Las Casas',
        'Parque Corcolén Padre Las Casas',
    ];

    /**
     * Seeder exclusivo del ambiente de demostración (`APP_DEMO_MODE=true`).
     * Crea una única cuenta administradora («Administración EcoRuta»), los 2
     * choferes de demostración (Nelson Ponce y Maximiliano González), 3 camiones
     * de demostración, los 12 sectores reales (SectorSeeder) y 16 puntos en
     * direcciones reales únicas de Temuco y Padre Las Casas, cada uno asignado
     * al sector real más cercano.
     */
    public function run(): void
    {
        if (! config('app.demo_mode')) {
            throw new RuntimeException(
                'DemoSeeder está bloqueado porque APP_DEMO_MODE=false (o APP_ENV=production). '
                .'Activa APP_DEMO_MODE=true solo en el ambiente de demostración; '
                .'para el ambiente de la empresa usa DatabaseSeeder.'
            );
        }

        $adminEmail = trim((string) config('app.demo.admin_email', ''));
        $adminPassword = (string) config('app.demo.admin_password', '');
        $choferPassword = (string) config('app.demo.chofer_password', '');

        if ($adminEmail === '' || $adminPassword === '' || $choferPassword === '') {
            throw new RuntimeException(
                'Faltan variables de entorno requeridas para el ambiente de demostración: '
                .'define DEMO_ADMIN_EMAIL, DEMO_ADMIN_PASSWORD y DEMO_CHOFER_PASSWORD en .env.'
            );
        }

        $admin = $this->crearAdministradorDemo($adminEmail, $adminPassword);
        $choferes = $this->crearChoferesDemo($choferPassword, $admin->user_id);
        $this->crearCamionesDemo($choferes);
        $this->call(SectorSeeder::class);
        // Con puntos importados ya no se vuelven a sembrar los de ejemplo.
        if (! Punto::whereNotNull('codigo_externo')->exists()) {
            $this->crearPuntosDemo($admin->user);
        }
    }

    private function crearAdministradorDemo(string $email, string $password): Administrador
    {
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => User::NOMBRE_GENERICO_ADMIN,
                'password' => $password,
                'role' => 'administrador',
                'is_active' => true,
                'cuenta_protegida' => true,
                'debe_cambiar_password' => false,
            ],
        );

        return Administrador::updateOrCreate(
            ['user_id' => $user->id],
            [
                'nombre_completo' => 'Administración EcoRuta',
                'cargo' => 'Administración General',
                'telefono' => '+56940000001',
            ],
        );
    }

    /**
     * @return array<int, Chofer>
     */
    private function crearChoferesDemo(string $password, int $verificadoPorUserId): array
    {
        $datos = [
            [
                'email' => 'nelson.ponce@demo.ecoruta.cl',
                'nombre' => 'Nelson Ponce',
                'rut' => '16.458.912-K',
                'licencia' => 'A4',
                'telefono' => '+56940000011',
                'avatar' => [
                    'peinado' => 'corto',
                    'color_pelo' => 'negro',
                    'tono_piel' => 'medio',
                    'lentes' => false,
                ],
            ],
            [
                'email' => 'maximiliano.gonzalez@demo.ecoruta.cl',
                'nombre' => 'Maximiliano González',
                'rut' => '17.892.341-5',
                'licencia' => 'A5',
                'telefono' => '+56940000012',
                'avatar' => [
                    'peinado' => 'ondas',
                    'color_pelo' => 'castano',
                    'tono_piel' => 'medio_claro',
                    'lentes' => true,
                ],
            ],
        ];

        $choferes = [];
        foreach ($datos as $item) {
            $user = User::updateOrCreate(
                ['email' => $item['email']],
                [
                    'name' => $item['nombre'],
                    'password' => $password,
                    'role' => 'chofer',
                    'is_active' => true,
                    'cuenta_protegida' => true,
                    'debe_cambiar_password' => false,
                ],
            );

            $choferes[] = Chofer::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'nombre_cifrado' => $item['nombre'],
                    'rut_hash' => Chofer::hashRut($item['rut']),
                    'licencia_clase' => $item['licencia'],
                    'telefono_cifrado' => $item['telefono'],
                    'disponible' => true,
                    'licencia_estado' => Chofer::LICENCIA_VERIFICADA,
                    'licencia_verificada_por_user_id' => $verificadoPorUserId,
                    'licencia_verificada_en' => now()->subMonths(4),
                    'avatar_config' => $item['avatar'],
                ],
            );
        }

        return $choferes;
    }

    /**
     * @param  array<int, Chofer>  $choferes
     */
    private function crearCamionesDemo(array $choferes): void
    {
        $datos = [
            ['DM1001', 'Hino', '500', 2022, 8000, 4.6, 95000, 'disponible', $choferes[0]->id],
            ['DM2002', 'Isuzu', 'NPR', 2021, 6000, 5.2, 82000, 'disponible', $choferes[1]->id],
            ['DM3003', 'Mercedes-Benz', 'Atego', 2023, 9500, 4.2, 105000, 'disponible', null],
        ];

        foreach ($datos as [$patente, $marca, $modelo, $anio, $capacidad, $rendimiento, $arriendo, $estado, $choferId]) {
            Camion::updateOrCreate(
                ['patente' => $patente],
                [
                    'marca' => $marca,
                    'modelo' => $modelo,
                    'anio' => $anio,
                    'capacidad_kg' => $capacidad,
                    'rendimiento_km_l' => $rendimiento,
                    'arriendo_monto' => $arriendo,
                    'arriendo_periodo' => 'dia',
                    'estado_operativo' => $estado,
                    'chofer_actual_id' => $choferId,
                ],
            );
        }
    }

    private function crearPuntosDemo(User $admin): void
    {
        // 16 puntos en direcciones reales y únicas de Temuco y Padre Las Casas, sin
        // direcciones repetidas, asignados al sector real con el punto más cercano.
        // Los 3 de Padre Las Casas quedan en Amanecer (a unos 2 km): ningún sector
        // real cubre esa comuna.
        $centro = 'Las Quilas, centro';
        $sanMartin = 'S.Martin, Av.Alemania, Thiers, P.Dreves';
        $poniente = 'Poniente';
        $estadio = 'Avenida Estadio, Javierra carrera';
        $puebloNuevo = 'Pueblo Nuevo, Valparaiso, Barros Arana';
        $pedroDeValdivia = 'Pedro de Valdivia';
        $amanecer = 'Amanecer y Amanecer Alto';

        $puntos = [
            ['Plaza Aníbal Pinto', 'Arturo Prat 696, Temuco', Punto::TIPO_CALLE, $centro, -38.7359, -72.5904, 64, 'ESP32-TCO-01'],
            ['Hospital Regional de Temuco', 'Manuel Montt 115, Temuco', Punto::TIPO_CALLE, $centro, -38.7368, -72.5965, 84, 'ESP32-TCO-02'],
            ['Mercado Municipal de Temuco', 'Aldunate 490, Temuco', Punto::TIPO_CALLE, $centro, -38.7386, -72.5878, 92, 'ESP32-TCO-03'],
            ['Portal Temuco', 'Av. Alemania 0671, Temuco', Punto::TIPO_CALLE, $sanMartin, -38.7355, -72.6155, 95, 'ESP32-TCO-04'],
            ['Universidad de La Frontera', 'Av. Francisco Salazar 01145, Temuco', Punto::TIPO_CALLE, $poniente, -38.7480, -72.6170, 88, 'ESP32-TCO-05'],
            ['Parque Estadio Germán Becker', 'Av. Pablo Neruda 01110, Temuco', Punto::TIPO_CALLE, $estadio, -38.7422, -72.6205, 76, 'ESP32-TCO-06'],
            ['Villa Los Ríos', 'Av. San Martín 01200, Temuco', Punto::TIPO_CONDOMINIO, $sanMartin, -38.7415, -72.6060, 58, 'ESP32-TCO-07'],
            ['Feria Pinto', 'Av. Barros Arana 1150, Temuco', Punto::TIPO_CALLE, $puebloNuevo, -38.7400, -72.5765, 94, 'ESP32-TCO-08'],
            ['Sector Santa Rosa', 'Av. Prieto Norte 0850, Temuco', Punto::TIPO_CALLE, $puebloNuevo, -38.7310, -72.5730, 32, 'ESP32-TCO-09'],
            ['Costanera del Cautín', 'Av. Los Poetas 0450, Temuco', Punto::TIPO_CALLE, $puebloNuevo, -38.7510, -72.5785, 22, null],
            ['Condominio Los Pablos', 'Av. Los Pablos 01950, Temuco', Punto::TIPO_CONDOMINIO, $pedroDeValdivia, -38.7180, -72.6050, 91, 'ESP32-TCO-10'],
            ['Sector Pueblo Nuevo', 'Av. Rudecindo Ortega 01650, Temuco', Punto::TIPO_CALLE, $puebloNuevo, -38.7205, -72.5800, 62, 'ESP32-TCO-11'],
            ['Sector Pedro de Valdivia', 'Av. Pedro de Valdivia 01850, Temuco', Punto::TIPO_CONDOMINIO, $pedroDeValdivia, -38.7155, -72.6250, 29, 'ESP32-TCO-12'],
            ['Municipalidad de Padre Las Casas', 'Maquehue 1441, Padre Las Casas', Punto::TIPO_CALLE, $amanecer, -38.7700, -72.5950, 78, 'ESP32-TCO-13'],
            ['Pulmahue Padre Las Casas', 'Villa Alegre 0950, Padre Las Casas', Punto::TIPO_CONDOMINIO, $amanecer, -38.7745, -72.6080, 45, 'ESP32-TCO-14'],
            ['Parque Corcolén Padre Las Casas', 'Av. Guido Beck de Ramberga 0720, Padre Las Casas', Punto::TIPO_CALLE, $amanecer, -38.7662, -72.5872, 18, null],
        ];

        $sectorIds = Sector::query()->pluck('id', 'nombre');

        $ahora = now();
        $simulador = app(SimuladorDeSensores::class);
        foreach ($puntos as [$nombre, $direccion, $tipo, $sector, $lat, $lng, $porcentaje, $sensorCodigo]) {
            $tieneSensor = $sensorCodigo !== null;
            $punto = Punto::updateOrCreate(
                ['nombre' => $nombre],
                [
                    'nombre_automatico' => false,
                    'direccion' => $direccion,
                    'tipo_punto' => $tipo,
                    'sector_id' => $sectorIds[$sector] ?? null,
                    'latitud' => $lat,
                    'longitud' => $lng,
                    'requiere_revision' => false,
                    'estado_llenado' => Punto::clasificarEstado($porcentaje),
                    'porcentaje_llenado' => $porcentaje,
                    'ultima_actualizacion_estado' => $ahora,
                    'origen_actualizacion' => $tieneSensor ? Punto::ORIGEN_SENSOR_IOT : Punto::ORIGEN_MANUAL,
                    'altura_contenedor_cm' => 120.0,
                    'activo' => true,
                ],
            );

            // Los sensores de la demo se vinculan con el mismo flujo que uno físico.
            if ($tieneSensor) {
                // Un dispositivo con este código que no es simulado (p. ej. el que la migración de
                // dispositivos creó desde el antiguo `sensor_codigo` del punto) no tiene token ni
                // simulación: el simulador lo ignoraría y quedaría "sin reportar". Se vuelve a vincular.
                Dispositivo::where('codigo_hardware', $sensorCodigo)->where('es_simulado', false)->delete();
                CodigoVinculacion::where('codigo_hardware', $sensorCodigo)->delete();
            }
            if ($tieneSensor && ! Dispositivo::where('codigo_hardware', $sensorCodigo)->exists()) {
                $simulador->aprovisionar($sensorCodigo, $punto, $admin, [
                    'nivel_inicial' => $porcentaje,
                    'perfil' => in_array($nombre, GenerarHistorialDemoCommand::SENSORES_BATERIA_BAJA, true) ? 'bateria_baja' : 'normal',
                    'desconectado_hasta' => in_array($nombre, GenerarHistorialDemoCommand::SENSORES_SIN_REPORTE, true) ? $ahora->copy()->addDays(2) : null,
                ]);
            }
        }
    }
}
