# Modelo de datos — EcoRuta Temuco

Base de datos relacional en **PostgreSQL** con la extensión **PostGIS** (habilitada por la migración `enable_postgis_extension`), normalizada en 3FN.
Las tablas ✅ existen en `database/migrations/`. Las ⏳ son el diseño objetivo que deben implementar las tareas indicadas.

## 1. Convenciones

- Nombres en español, snake_case, tablas en plural (`camiones`, `ruta_puntos`). Claves primarias `id` (`bigIncrements`) y foráneas `<entidad>_id`.
- Fechas y horas en UTC. Las columnas nuevas usan `timestampTz` (las existentes usan `timestamp`).
- Coordenadas WGS84 con `decimal(10,7)` (`latitud`, `longitud`). Con PostGIS se agrega una columna `ubicacion geography(Point, 4326)` con índice GiST en `puntos` (BE-01, BE-03).
- Enumeraciones con `string` + validación en PHP (enum de PHP en `app/Enums/`) para no depender de tipos `ENUM` difíciles de migrar. Las tablas existentes usan `enum()` de Laravel; se mantiene así.
- Bajas lógicas con `activo`/`is_active`, nunca `DELETE` físico de datos operativos.
- Datos personales cifrados con el cast `encrypted` (AES-256 con `APP_KEY`); identificadores sensibles como HMAC-SHA256.

## 2. Diagrama entidad-relación (objetivo)

```mermaid
erDiagram
    users ||--o| administradores : "perfil"
    users ||--o| choferes : "perfil"
    users ||--o{ audit_logs : "genera"
    choferes ||--o| licencias_archivos : "PDF cifrado"
    choferes |o--o| camiones : "chofer_actual"
    sectores ||--o{ puntos : "agrupa"
    puntos ||--o| dispositivos : "monitoreado por"
    dispositivos ||--o{ lecturas_puntos : "envía"
    camiones ||--o{ rutas : "ejecuta"
    choferes ||--o{ rutas : "conduce"
    rutas ||--|{ ruta_puntos : "paradas"
    puntos ||--o{ ruta_puntos : "visitado en"
    rutas ||--o{ telemetria_gps : "traza"
    camiones ||--o{ telemetria_gps : "posiciones"
    choferes ||--o{ telemetria_gps : "captura"
```

## 3. Equivalencia con el diseño inicial

| Diseño inicial | Implementación | Comentario |
|---|---|---|
| `usuarios` (rol `admin`/`chofer`, `nombre_cifrado`) | `users` + `administradores` + `choferes` | Perfil separado por rol; el nombre cifrado vive en `choferes` |
| `camiones` | `camiones` | Además guarda la última posición GPS (sin JOIN para el mapa) |
| `puntos_reciclaje` (`nombre_sector`, `ubicacion_geom`) | `puntos` + `sectores` | El sector pasa a tabla propia con sus días de recolección |
| `rutas` (`trazado_geom`, `modo_calculo`) | `rutas` | `encoded_polyline` (texto) en lugar de `LineString`; `modo_calculo` = `osrm` o `proximidad` |
| `paradas_ruta` (`uuid_sincronizacion`) | `ruta_puntos` (`sync_uuid`) | Mismo propósito: idempotencia offline |
| `telemetria_gps` | `telemetria_gps` | Agrega `ruta_id`, `camion_id`, `chofer_id`, `precision_m` y `ping_uuid` (idempotencia) |
| `lecturas_sensor_iot` (`mac_esp32`) | `dispositivos` + `lecturas_puntos` | El dispositivo pasa a ser una entidad administrable (kits de sensores) |
| — | `licencias_archivos`, `parametros_operativos`, `cargas_combustible`, `camion_arriendos`, `desvios_ruta`, `notificaciones_chofer` | Nuevas en el diseño vigente. No existen `licencias_conducir`, `dispositivos_moviles`, `consumo_comunicaciones`, `metas_kpi` ni `alertas` (las alertas de KPI se calculan al consultar) |

## 4. Tablas implementadas ✅

### `users`
`id`, `name` (genérico: `Administrador` o `Chofer`; el nombre real vive cifrado en `administradores.nombre_completo` y `choferes.nombre_cifrado`), `email` (único), `email_verified_at`, `password` (bcrypt), `remember_token`, `role` (`administrador` \| `chofer` \| `sysadmin`, índice, por defecto `chofer`), `is_active` (bool), `debe_cambiar_password` (bool), `cuenta_protegida` (bool; cuentas de DemoSeeder), `password_cambiada_en`, columnas de 2FA de Fortify (`two_factor_*`), `aviso_privacidad_version` (string 32, nullable) y `aviso_privacidad_acusado_en` (timestampTz) con el último acuse del aviso de privacidad, timestamps.

### `administradores`
`id`, `user_id` (único → `users`, cascade), `nombre_completo` (text), `cargo`, `telefono`, timestamps.

### `choferes`
`id`, `user_id` (único → `users`, cascade), `nombre_cifrado` (text, `encrypted`), `rut_hash` (único, HMAC-SHA256 del RUT normalizado con `APP_KEY`), `licencia_clase` (nullable: `null` = pendiente; se fija al crear o al verificar), `telefono_cifrado` (`encrypted`), `disponible` (bool), `anonimizado_en` (timestampTz, nullable; al anonimizar, `rut_hash` pasa a `anonimizado:<id>` y el correo a `chofer-anonimizado-<id>@anonimizado.invalid`), timestamps.
> `licencia_clase` queda en `null` hasta que el administrador verifica la licencia y la fija (ver «Licencias»).

### `camiones`
`id`, `patente` (único, 10), `marca`, `modelo`, `anio`, `capacidad_kg` (decimal 8,2), `estado_operativo` (`disponible` \| `en_ruta` \| `mantenimiento` \| `inactivo`, índice), `chofer_actual_id` (→ `choferes`, nullOnDelete, único por regla de validación), `ultima_latitud`, `ultima_longitud` (decimal 10,7), `velocidad_actual_kmh` (decimal 5,2), `ultima_actualizacion_gps`, timestamps.

### `audit_logs`
`id`, `user_id` (nullable), `accion` (`login`, `logout`, `failed_login`; BE-02 agrega `camion_desactivado`, `chofer_desactivado`, `licencia_verificada`, `ruta_generada`, `ruta_cancelada`, `token_iot_rotado`), `ip_address`, `user_agent`, `detalles` (jsonb, **sin datos personales**: `AuditLog::registrar` pasa los detalles por `AuditLog::depurarDetalles`, que guarda los correos como `<clave>_huella` (HMAC-SHA256 con `APP_KEY`, comparable con `AuditLog::huella`), los textos libres como `con_<campo>` y descarta nombres de archivo; en pruebas lanza una excepción si llega un dato personal), `created_at`. Índice `(user_id, created_at)`. **Inmutable:** un trigger de PostgreSQL (`audit_logs_inmutable`) rechaza `UPDATE` y `DELETE` (solo deja pasar el `ON DELETE SET NULL` de `user_id` al eliminar una cuenta). `TRUNCATE` sigue permitido y lo usa `ecoruta:preparar-produccion`. Única excepción: la migración `2026_12_10_110000_depurar_datos_personales_de_audit_logs` desactivó el trigger dentro de su transacción para depurar los registros antiguos y dejó constancia en `auditoria_depurada`.

### Tablas del framework
`personal_access_tokens` (Sanctum; `name` = `device_name`), `password_reset_tokens`, `sessions`, `cache`, `jobs`, `passkeys` (Fortify, sin uso en la API; evaluar en BE-02).

### `sectores` (BE-03)
| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `nombre` | string(150), único | Nombre del sector que usa Somos Terranova |
| `dias_recoleccion` | jsonb | Arreglo ISO 1–7 (1 = lunes), normalizado (sin repetir, ordenado). Ej. `[2, 4]` = martes y jueves |
| `periodicidad_semanal` | smallint | Visitas por semana declaradas (1–7). Si no coincide con los días, mandan los días |
| `puntos_esperados` | smallint null | Número de puntos que debería tener el sector (sirve para conciliar la importación) |
| `descripcion` | text null | |
| `activo` | bool | Baja lógica; no se desactiva con puntos activos |
| `created_at`, `updated_at` | timestampTz | |

Los 12 sectores reales (planilla de georreferenciación, cierre de mayo de 2026) se cargan con `SectorSeeder`.

### `puntos` (BE-03; columnas de importación para BE-04)
| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `sector_id` | FK null → `sectores` | restrictOnDelete; índice. `null` solo en datos antiguos o importaciones por revisar |
| `nombre`, `nombre_automatico` | string, bool | `nombre_automatico` = el nombre viene de la geocodificación inversa |
| `direccion` | string | |
| `tipo_punto` | string | `condominio`, `calle` (enum `TipoPunto`) |
| `tipo_material` | string(16) null | `plastico`, `vidrio`, `carton`, `mixto` (confirmar con la empresa) |
| `latitud`, `longitud` | decimal(10,7) | Dentro de la caja de la zona de operación (`config/ecoruta.php`, `ZONA_*`) |
| `ubicacion` | geography(Point,4326) | **Columna generada** por PostgreSQL desde `latitud`/`longitud` (siempre sincronizada); índice GiST |
| `fuente_ubicacion` | string(16) | `coordenadas` o `geocodificada` (importación BE-04), `manual` (por defecto; también al mover el punto en el panel, y entonces una reimportación conserva su ubicación) |
| `requiere_revision` | bool | Coordenada dudosa, sector sugerido automáticamente, punto dado de baja en terreno o fuera de la zona |
| `nota` | text null | Nota libre (importación o propuesta del chofer) |
| `codigo_externo` | string(64) null, único | Identificador estable de la fila en el archivo de importación (BE-04): SHA-256 de sector + nombre + dirección normalizados, con `#n` cuando la misma combinación se repite en el sector con otra ubicación. `null` en los puntos creados desde la API |
| `estado_llenado` | string null | `vacio`, `bajo`, `medio`, `alto`, `lleno` (enum `EstadoLlenado`); `null` = nunca medido |
| `porcentaje_llenado` | smallint 0–100 null | `null` = nunca medido o estado ajustado sin porcentaje |
| `peso_actual_kg` | decimal(6,2) null | |
| `origen_actualizacion` | string(24) | `manual`, `chofer` (observación en terreno), `sensor_iot`, `recoleccion` (enum `OrigenEstado`); null mientras el punto nunca se ha medido |
| `ultima_actualizacion_estado` | timestamp null | |
| `estado_vigente_hasta` | timestampTz null | La calcula `VigenciaDeEstado` al guardar; después de esa hora el estado cuenta como desconocido y el punto entra por calendario ([ADR-0013](ADR/0013-estado-de-puntos-sin-sensor.md)) |
| `altura_contenedor_cm` | decimal(6,2) | Calibración del sensor ultrasónico (por defecto 120) |
| `sensor_codigo`, `sensor_token_hash` | string null | Código del ESP32 (único) y SHA-256 de su token |
| `bateria_voltaje`, `ultimo_heartbeat_iot` | decimal(4,2) null, timestamp null | |
| `activo` | bool | Baja lógica; no se desactiva si está en una ruta `en_curso` |

Índices: `(activo, estado_llenado)`, `sector_id`, GiST sobre `ubicacion`.

> Las migraciones vacías `2026_10_28_165602_puntos.php` y `2026_10_28_165616_dispositivo.php` se eliminaron en BE-03.

### `dispositivos` — sensores IoT (BE-05, implementada)
| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `punto_id` | FK → `puntos`, único, null, nullOnDelete | Un sensor por punto |
| `codigo_hardware` | string(64) único | Código de la etiqueta (p. ej. `ECO-0001`) |
| `tipo_sensor` | string | `hc_sr04`, `jsn_sr04t` (zona ciega 2 y 20 cm; `config/iot.php`) |
| `conectividad` | string | `wifi`, `lte_m`, `nb_iot`, `lorawan` (ADR-0007) |
| `firmware_version` | string null | |
| `altura_contenedor_cm`, `distancia_lleno_cm` | decimal(6,2) | Calibración: distancia con el contenedor vacío y con el contenedor lleno |
| `intervalo_lectura_seg` | int | Se devuelve al nodo en cada respuesta |
| `estado` | string | `pendiente`, `activo`, `desactivado` (la conexión —en línea, sin reportar, batería baja— se calcula) |
| `token_hash` | string(64) único null | SHA-256 del token; nunca se devuelve |
| `token_pendiente_cifrado` | text null | Token cifrado que espera ser retirado por el sensor; se borra en la primera entrega |
| `token_entregado_en`, `anunciado_en`, `vinculado_en` | timestampTz null | |
| `aprobado_por_user_id` | FK → `users` null | |
| `ultima_conexion_en`, `ultima_lectura_en` | timestampTz null | |
| `ultima_distancia_cm`, `bateria_voltaje`, `rssi_dbm` | null | Última lectura válida / último reporte |
| `lecturas_invalidas_seguidas` | smallint | Se reinicia con una lectura válida |
| `es_simulado`, `simulacion` | bool, text cifrado | Solo demo: la memoria (token, perfil) del sensor simulado |
| `notas` | text null | |

### `codigos_vinculacion` (BE-05)
`id`, `codigo_hardware` (único), `codigo_hash` (HMAC-SHA256 del código con `APP_KEY`; el código no se guarda), `lote`, `usado_en`, timestamps. Un sensor solo puede anunciarse con un par válido.

### `lecturas_puntos` (lecturas válidas) y `lecturas_invalidas`
`lecturas_puntos` agrega `dispositivo_id` (FK null) y `rssi_dbm`; es la única fuente de los KPI. `lecturas_invalidas`: `dispositivo_id`, `punto_id`, `lectura_uuid` (único), `distancia_cm`, `motivo` (`sin_eco`, `zona_ciega`, `fuera_de_rango`, `error_sensor`), `bateria_voltaje`, `rssi_dbm`, `medido_en`. Las lecturas imposibles no cambian el estado del punto.

> Los puntos conservan `sensor_codigo`, `bateria_voltaje` y `ultimo_heartbeat_iot` como reflejo del dispositivo asignado (los leen KPI y mapas); `sensor_token_hash` solo queda para tokens anteriores aún no migrados.

## 5. Tablas pendientes ⏳

### `rutas` (BE-10)
`id`, `camion_id` (FK restrict), `chofer_id` (FK restrict), `creada_por_user_id` (FK null), `fecha_programada` (date), `estado` (`pendiente_ubicacion`, `planificada`, `en_curso`, `completada`, `cancelada`), `modo_calculo` (`osrm`, `proximidad`), `total_puntos_evaluados`, `puntos_incluidos_count`, `puntos_excluidos_count` (smallint), `distancia_estimada_km` (decimal 6,2), `duracion_estimada_min` (smallint), `encoded_polyline` (text), `hora_inicio_real`, `hora_termino_real` (timestampTz null), `motivo_cancelacion` (text null), `cancelada_en` (timestampTz null), `cancelada_por_admin_id` (FK null → `administradores`), `origen_tipo` y `destino_tipo` (`gps`, `manual`, `planta`), `origen_latitud/longitud/nombre`, `destino_latitud/longitud/nombre` (null mientras se espera el GPS y en rutas antiguas), `activada_en` (timestampTz null: cuando el GPS calculó la ruta), timestamps.
Índices: `(fecha_programada, estado)`, `chofer_id`, `camion_id`. Restricción: una ruta no cancelada por camión y fecha.
Las columnas `seleccion_criterio`, `seleccion_cantidad`, `seleccion_priorizar_lleno`, `seleccion_intentada_en` y `aviso_seleccion` (null) existen en la base, pero el código no las usa.

### `ruta_puntos` — paradas (BE-10, BE-11)
`id`, `ruta_id` (FK cascade), `punto_id` (FK restrict), `orden_parada` (smallint), `estado_llenado_inicial` (null si era desconocido), `motivo_inclusion` (`sensor`, `manual`, `observacion`, `calendario`), `estado_parada` (`pendiente`, `recolectado`, `omitido`), `hora_estimada_llegada` (timestampTz), `duracion_estimada_tramo_seg` (int), `hora_real_recoleccion` (timestampTz null, hora del teléfono), `nivel_observado` (string null), `sync_uuid` (uuid único null), `sincronizado_offline` (bool), `observaciones` (text null), timestamps.
Índices únicos: `sync_uuid`, `(ruta_id, orden_parada)`.

### `telemetria_gps` (BE-07)
`id`, `ruta_id` (FK cascade), `camion_id` (FK cascade), `chofer_id` (FK cascade), `ping_uuid` (uuid único, idempotencia), `latitud`, `longitud` (decimal 10,7), `velocidad_kmh` (decimal 6,2), `precision_m` (decimal 6,2 null), `es_simulado` (bool), `capturado_en`, timestamps.
Índices: `(ruta_id, capturado_en)`, `(camion_id, capturado_en)`. Retención: `GPS_RETENCION_DIAS` (90 por defecto): `ecoruta:limpiar-gps` borra lo más antiguo en lotes de 5.000; sin scheduler (Render) se ejecuta una vez al día, un lote, al finalizar una ruta (`LimpiezaDeTelemetria`); `0` desactiva la limpieza y el modo demostración no la ejecuta sola.

### `desvios_ruta`

Tramos en que el camión se alejó de la ruta planificada (ver `docs/API.md` §3.6). Una fila por (`ruta_id`, `inicio_en`): `chofer_id`, `camion_id`, `fin_en`, `distancia_m`, `max_separacion_m`, `geometria_real` y `geometria_planificada` (polilíneas), `clave_tramo` (celdas de inicio y fin para agrupar repeticiones), `centro_latitud/longitud`, `motivo_codigo` y `motivo_texto` (opcionales, los informa el chofer) y `revisado_en`.

### Licencias (BE-12)
`choferes` guarda `licencia_estado` (`pendiente`, `verificada`, `rechazada`), `licencia_archivo_path` (identificador opaco del documento), `licencia_archivo_nombre`, `licencia_archivo_sha256`, `licencia_subida_en`, `licencia_verificada_por_user_id/en`, `licencia_borrado_habilitado`, `licencia_motivo_rechazo` y `licencia_rechazada_por_user_id/en`.

### `licencias_archivos`
`id`, `chofer_id` (FK único, cascade), `contenido` (text; PDF cifrado con el cast `encrypted` de Laravel), timestamps. Reemplaza al disco privado, que en Render se borra al reiniciar (ADR-0010).

### KPI y alertas (BE-13, BE-14)
No hay tablas de metas ni de alertas: los doce KPI, sus metas y las alertas se calculan al consultar (`KpiCalculatorService`, `KpiAlertasService`). Los parámetros editables (precio del combustible, jornada, umbrales) están en `parametros_operativos`.

## 6. Estados y transiciones

| Entidad | Estados | Transiciones |
|---|---|---|
| Punto (`estado_llenado`) | sin medición (`null`) · vacio → bajo → medio → alto → lleno | Por porcentaje (umbrales 10/40/70/89, `EstadoLlenado::desdePorcentaje`); la recolección lo devuelve a `vacio` con 0 % y origen `recoleccion`; al pasar `estado_vigente_hasta` vuelve a contar como desconocido (ADR-0013) |
| Camión | disponible ⇄ en_ruta; disponible ⇄ mantenimiento; * → inactivo | `en_ruta` solo por iniciar/finalizar ruta |
| Ruta | pendiente_ubicacion → planificada → en_curso → completada; pendiente_ubicacion o planificada → cancelada | Iniciar y finalizar las hace el chofer; cancelar, el administrador |
| Parada | pendiente → recolectado; pendiente → omitido (al finalizar) | Idempotente por `sync_uuid` |
| Dispositivo IoT | activo ⇄ sin_reporte / bateria_baja; * → falla / inactivo | `sin_reporte` lo calcula el scheduler con `IOT_MINUTOS_SIN_REPORTE` |
| Licencia | pendiente → verificada / rechazada; verificada → vencida | `vencida` la marca el scheduler al pasar `fecha_proximo_control` |

## camion_arriendos

`camion_id` (cascade), `arrendado`, `monto` (nullable), `periodo` (`dia`|`semana`|`mes`), `vigente_desde` (null = desde siempre), `vigente_hasta` (null = vigente; inclusiva). Único por `camion_id` + `vigente_desde`. `camiones.arrendado`, `arriendo_monto` y `arriendo_periodo` guardan la condición actual (en el historial, un camión de baja figura como no arrendado). `camiones.costo_arriendo_diario` y `camion_arriendos.costo_diario` quedan sin uso.

## cargas_combustible

`sync_uuid` (único), `chofer_id`, `camion_id`, `ruta_id` (nullable), `tipo`, `precio_litro`, `monto` (CLP), `litros`, `cargada_en`.

## puntos_por_ubicar

Filas importadas sin coordenadas (`nombre`, `direccion`, `sector_id`, `tipo_punto`, `tipo_material`, `nota`, `url`, `codigo_externo` único). Pasan a `puntos` al ubicarlas en el mapa. Un sector creado por importación puede tener `dias_recoleccion` vacío hasta que el administrador los defina.

## ruta_puntos.fecha_activa

Copia de la fecha de la ruta mientras esta está pendiente, planificada o en curso (la mantienen triggers; no se escribe desde la aplicación). Índice único parcial (`punto_id`, `fecha_activa`).
