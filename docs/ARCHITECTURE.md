# Arquitectura — EcoRuta Temuco

Arquitectura vigente del sistema completo (API, clientes Flutter y nodo IoT), vista desde el back-end.
La versión del cliente está en `../logistica_camion_front_end/docs/ARCHITECTURE.md`.

> Los cambios respecto del diseño inicial están en la [sección 7](#7-cambios-respecto-del-diseño-inicial).

## 1. Contexto

```mermaid
flowchart TB
    ADM(["Administrador<br/>jefatura de operaciones de Somos Terranova"])
    CHO(["Chofer<br/>camión recolector arrendado"])
    IOT(["Nodo sensor IoT<br/>ESP32 + sensor ultrasónico"])
    SYS["EcoRuta Temuco"]
    OSM(["OpenStreetMap<br/>teselas y datos viales"])

    ADM -- "supervisa la flota, administra puntos, sensores, choferes y licencias,<br/>genera rutas y revisa KPI" --> SYS
    CHO -- "consulta su ruta, transmite su GPS,<br/>registra los puntos vaciados" --> SYS
    IOT -- "reporta distancia, batería y señal" --> SYS
    SYS -- "calcula rutas con datos viales" --> OSM
```

**Actores:**

| Actor | Tipo | Responsabilidad |
|---|---|---|
| Administrador | Primario humano | Supervisar la flota en vivo, administrar puntos y sensores, despachar la ruta diaria y analizar los KPI. |
| Chofer | Primario humano | Ver su hoja de ruta, transmitir su ubicación desde el teléfono y registrar el vaciado de cada contenedor. |
| Nodo sensor IoT | Primario de sistema | Reportar de forma autónoma el nivel de llenado, la batería y la calidad de señal. |
| OpenStreetMap / OSRM | Secundario externo | Cartografía y cálculo del orden óptimo de paradas. Reemplaza a Google Maps Platform ([ADR-0005](ADR/0005-openstreetmap-y-osrm-en-lugar-de-google-maps.md)). |

## 2. Contenedores

```mermaid
flowchart LR
    subgraph Clientes
        WEB["Panel admin<br/>Flutter web"]
        APP["App chofer<br/>Flutter Android/iOS<br/>Drift: caché + outbox"]
        ESP["Firmware ESP32<br/>C++ / PlatformIO"]
    end
    subgraph Render["Render (Docker)"]
        API["Laravel 13 API<br/>php artisan serve"]
    end
    NETLIFY["Netlify<br/>panel Flutter web"]
    OSRM["OSRM público<br/>router.project-osrm.org"]
    DB[("PostgreSQL + PostGIS<br/>Amazon RDS, SSL")]

    NETLIFY -.->|sirve el panel| WEB
    WEB & APP & ESP -->|HTTPS| API
    API --> DB
    API -->|HTTPS| OSRM
```

En la alternativa de AWS (`docker/aws/`) todo corre en una EC2 con Docker Compose: **Caddy** (HTTPS automático y panel web) → API → PostgreSQL/PostGIS. No hay Nginx, worker de colas ni S3.

| Contenedor | Tecnología | Estado |
|---|---|---|
| API REST | Laravel 13, PHP 8.5, Sanctum | ✅ Render (Dockerfile, `php artisan serve`; migra al arrancar con `MIGRAR_AL_ARRANCAR=true`) |
| Worker y scheduler | `queue:work`, `schedule:run` | ❌ No hay en Render. La limpieza de GPS corre con `ecoruta:limpiar-gps` y una vez al día al finalizar una ruta; el simulador de sensores completa lecturas al consultar |
| Base de datos | PostgreSQL 18 + PostGIS 3.6 (`postgis/postgis:18-3.6-alpine` en Sail y CI) / RDS + PostGIS | ✅ |
| Motor de ruteo | OSRM público (`OSRM_BASE_URL`); servidor propio como mejora ([RUTEO_PROPIO_FUTURO.md](RUTEO_PROPIO_FUTURO.md)) | ✅ |
| Panel admin y app chofer | Flutter (repo hermano): panel en Netlify, APK del chofer en GitHub Releases | ✅ |
| Firmware del nodo | ESP32 DevKit + sensor ultrasónico, PlatformIO | 🔄 Compila; sin probar con hardware (IOT-01) |

## 3. Componentes del back-end

| Módulo | Responsabilidad | Código | Estado | Tarea |
|---|---|---|---|---|
| Autenticación y roles | Login con token Sanctum, `me`, logout, middleware `role:` y `active`, limitación de intentos | `AuthController`, `EnsureUserHasRole`, `EnsureUserIsActive` | ✅ | — |
| Auditoría | Registro de login, logout, fallos y acciones críticas | `AuditLog::registrar` | ✅ (ampliar) | BE-02 |
| Flota | CRUD de camiones y choferes, asignación chofer ↔ camión | `CamionController`, `ChoferController` | ✅ | — |
| Licencias | PDF de la hoja de vida cifrado en `licencias_archivos`, verificación, rechazo, destrabado y bloqueo | `LicenciaChoferController`, `LicenciaArchivo` | ✅ | BE-12 |
| Puntos y sectores | Puntos georreferenciados, sector y día de recolección, estado de llenado | `PuntoController`, `SectorController` | ✅ | BE-03, BE-04 |
| Sensores IoT | Vinculación con el código de la etiqueta, token por dispositivo (tabla `dispositivos`), calibración, batería, señal y alertas | `DispositivoController`, `VinculacionIotController`, `app/Services/Iot/` | ✅ | BE-05 |
| Ingesta IoT | `POST /iot/lecturas`, validación, cálculo de porcentaje y estado; tablas `lecturas_puntos` y `lecturas_invalidas` | `IotLecturaController`, `app/Services/Iot/RecepcionDeLecturas` | ✅ | BE-06 |
| GPS | Ping del teléfono, flota en vivo, traza por ruta y retención (`LimpiezaDeTelemetria`) | `GpsController`, `GpsTelemetryService` | ✅ | BE-07 |
| Administración de GPS y comunicaciones | Estado por teléfono y consumo de datos | — | ❌ No implementado | BE-08, BE-09 |
| Motor de rutas | Seleccionar puntos, ordenar con OSRM y caer a proximidad en línea recta si falla | `app/Services/Rutas/`, `OsmRouteOptimizerService` | ✅ | BE-10 |
| Ejecución de ruta | Ruta activa del chofer, iniciar, sincronizar lote, finalizar, cancelar | `RutaController` | ✅ | BE-11 |
| KPI | Doce KPI con meta, alertas y exportación PDF/XLSX/CSV | `KpiCalculatorService`, `KpiAlertasService`, `KpiExportService` | ✅ | BE-13, BE-14 |

## 4. Flujos principales

### 4.1 Generación de la ruta diaria

```mermaid
sequenceDiagram
    actor A as Administrador
    participant API as API Laravel
    participant DB as PostgreSQL/PostGIS
    participant R as OSRM
    A->>API: POST /rutas/generar {camion_id, chofer_id, fecha_programada}
    API->>API: Valida licencia vigente y verificada del chofer (BE-12)
    API->>DB: Puntos activos de los sectores del día (más de 100 por día)
    API->>API: Incluye alto/lleno vigentes y desconocidos (calendario, ADR-0013); excluye vigentes vacío/bajo/medio
    API->>R: /trip (planta → puntos listos → planta)
    alt OSRM responde
        R-->>API: orden óptimo
        API->>R: /route en ese orden con continue_straight=true (sin media vuelta en las paradas)
        R-->>API: duración y distancia por tramo, geometría (si falla, las del /trip)
    else falla o timeout
        API->>DB: orden por vecino más cercano (ST_Distance)
        Note over API: modo_calculo = "proximidad"
    end
    API->>DB: INSERT rutas + ruta_puntos (horas estimadas)
    API-->>A: 201 {data: ruta}
```

### 4.2 Ejecución en terreno con conectividad intermitente

```mermaid
sequenceDiagram
    actor C as Chofer
    participant APP as App Flutter (Drift)
    participant API as API Laravel
    C->>APP: Abre la jornada
    APP->>API: GET /chofer/ruta-activa
    APP->>APP: Guarda la ruta en caché local
    C->>APP: Iniciar ruta
    APP->>API: POST /rutas/{id}/iniciar
    loop cada 10–15 s mientras la ruta está en curso
        APP->>API: POST /gps/ping
    end
    C->>APP: Marca un punto como vaciado
    APP->>APP: Encola {sync_uuid, punto_id, hora} en el outbox
    alt hay señal
        APP->>API: POST /rutas/{id}/sincronizar-lote
        API-->>APP: 200 (idempotente por sync_uuid)
    else sin señal
        APP->>APP: Reintenta al recuperar conexión
    end
    C->>APP: Finalizar ruta
    APP->>API: POST /rutas/{id}/finalizar
```

### 4.3 Lectura de un sensor

```mermaid
sequenceDiagram
    participant N as Nodo ESP32
    participant API as API Laravel
    participant DB as PostgreSQL
    N->>N: Despierta, toma 5 mediciones y usa la mediana
    N->>API: POST /iot/lecturas (X-IoT-Token) {distancia_cm, bateria_v, rssi_dbm}
    API->>API: % de llenado según altura calibrada → estado
    API->>DB: INSERT lecturas_iot, UPDATE puntos y dispositivos
    API-->>N: 201 {intervalo_segundos}
    N->>N: Deep sleep hasta la próxima lectura
```

## 5. Despliegue

| Entorno | Infraestructura | Uso |
|---|---|---|
| Local | Laravel Sail (`compose.yaml`): `laravel.test` + `pgsql`; usa el OSRM público | Desarrollo y pruebas |
| Ambiente actual (demostración y pruebas en terreno) | **Render** (API, Docker, plan gratuito; el auto-deploy está apagado y se despliega con un deploy hook) + **Netlify** (panel web) + **Amazon RDS** PostgreSQL 18 con PostGIS (SSL obligatorio; el security group solo admite las IP de salida de Render y la de desarrollo) | Pruebas en terreno con teléfonos reales y nodos ESP32 y la demostración final |
| Alternativa AWS | `docker/aws/ecoruta-aws.sh`: EC2 con Docker Compose, **Caddy** (HTTPS automático y panel web), API y PostgreSQL/PostGIS en el mismo host | Despliegue autónomo en el Learner Lab |
| Producción (objetivo) | EC2 + RDS en subred privada, scheduler/worker, OSRM propio, respaldos y monitoreo | Pendiente; ver [ROADMAP](ROADMAP.md) |

**Por qué un servidor público antes de la demo final:** los teléfonos de los choferes y los ESP32 envían datos desde la calle. Con `localhost` no hay datos reales que mostrar.

**OSRM:** hoy se usa el servidor público (sin garantías). Un servidor propio con un recorte del extracto de Chile (Geofabrik, `osmium extract --bbox`) para Temuco–Padre Las Casas queda descrito en [RUTEO_PROPIO_FUTURO.md](RUTEO_PROPIO_FUTURO.md).

## 6. Atributos de calidad y cómo se cumplen

| Atributo (SLA) | Mecanismo |
|---|---|
| Posición GPS ≤ 30 s | Ping cada 10–15 s; el panel consulta `/gps/flota` cada 10–15 s; la última posición se guarda en `camiones` (sin JOIN sobre el histórico). |
| Estado de un punto ≤ 5 min | Nodo con período ≤ 5 min (configurable desde la respuesta de la API) y buffer con reintentos. |
| Ruta ≤ 2 min | OSRM con timeout y modo degradado por proximidad (el OSRM público limita a 100 coordenadas por consulta). |
| P95 ≤ 800 ms | Índices por estado y fecha, respuestas paginadas y caché del tablero de KPI. Se verifica con k6 (BE-17). |
| Cero pérdida de registros offline | Outbox en Drift, `sync_uuid` único y sincronización por lotes. |
| Disponibilidad 95 % | Health check en `/up` y reinicio automático en Render. Sin réplica ni respaldos automáticos en la RDS de demostración. |

## 7. Cambios respecto del diseño inicial

Resumen de lo que cambió respecto del diseño original:

| Tema | Diseño inicial | Vigente | Motivo |
|---|---|---|---|
| Mapas y ruteo | Google Maps Platform (Routes/Directions) | OpenStreetMap + OSRM (público hoy); modo degradado por proximidad | Gratuito y sin cuota ([ADR-0005](ADR/0005-openstreetmap-y-osrm-en-lugar-de-google-maps.md)) |
| Conectividad del sensor | Wi-Fi 802.11 b/g/n (también se consideró LoRaWAN) | Wi-Fi en el piloto; LTE-M o NB-IoT como escalamiento; LoRaWAN solo con gateway justificado | Hay que justificar alcance, gateway, permisos y costos ([ADR-0007](ADR/0007-conectividad-del-nodo-iot.md)) |
| KPI | Seis métricas (tiempos promedio, conteos y ranking) | Doce KPI de resultado contra meta | Un promedio o un conteo es una métrica, no un KPI ([ADR-0009](ADR/0009-kpi-como-resultado-contra-meta.md)) |
| Choferes | Clase de licencia como texto libre | PDF de la hoja de vida cifrado en la base, verificación y bloqueo del documento | La clase declarada no tenía respaldo verificable ([ADR-0010](ADR/0010-validacion-documental-de-licencias.md)) |
| Secciones del panel | Flota, puntos, rutas y KPI | Además: sensores, choferes y licencias, camiones y arriendos, combustible, administradores, importaciones y exportaciones | Secciones necesarias para operar sensores, GPS y comunicaciones |
| Nombres de tablas | `usuarios`, `puntos_reciclaje`, `paradas_ruta`, `telemetria_gps`, `lecturas_sensor_iot` | `users`, `puntos`, `ruta_puntos`, `telemetria_gps`, `lecturas_puntos` | Convención de Laravel; equivalencias en [DATA_MODEL.md](DATA_MODEL.md) |
| Coordenadas | `GEOMETRY(Point/LineString, 4326)` | `decimal(10,7)` en `camiones`; PostGIS habilitado para las columnas geográficas nuevas (BE-01, BE-03) | Los clientes reciben latitud y longitud decimales |
| Panel web | "Aplicación web" sin tecnología explícita | Flutter web (misma base de código que la app) | [ADR-0002 del front-end](../../logistica_camion_front_end/docs/ADR/0002-flutter-base-unica-web-y-movil.md) |

## Orden de las paradas

1. Al generar, OSRM `/trip` propone el orden (respaldo: vecino más cercano en línea recta) y `/route` entrega el trazado.
2. Al iniciar, vecino más cercano desde la posición del chofer sobre la matriz `/table`; luego una mejora local (2-opt y Or-opt, `App\Services\Rutas\MejoraLocalDeOrden`) sobre esa misma matriz, con inicio en el chofer y fin en la planta. El orden mejorado se usa solo si el trazado real de `/route` es más corto.
