# Contrato de la API — EcoRuta Temuco (`/api/v1`)

Este documento es el **contrato entre el back-end, la app Flutter y el firmware ESP32**. Si cambias un endpoint, actualízalo en el mismo commit.
Los endpoints ⏳ son contratos propuestos: el cliente Flutter ya consume algunos (se indica en la tabla) y la tarea correspondiente debe respetarlos o, si los cambia, coordinar el cambio con la tarea FE asociada.

## Errores

Todo error responde `{"message": "…"}` en español y apto para mostrar al usuario. Un fallo interno responde `500` con «No pudimos completar la acción. Intenta de nuevo.»; el detalle queda solo en los logs del servidor (`APP_DEBUG=false` en producción). Los errores de validación agregan `errors` por campo, también en español (`lang/es/validation.php`).

## 1. Convenciones

| Tema | Regla |
|---|---|
| URL base | `{APP_URL}/api/v1` (local: `http://localhost/api/v1`; emulador Android: `http://10.0.2.2/api/v1`) |
| Autenticación de usuarios | `Authorization: Bearer <token>` emitido por `POST /auth/login` (Laravel Sanctum) |
| Autenticación de sensores | `X-IoT-Token: <token del dispositivo>` (ADR-0012) |
| Identificación del teléfono | `X-Device-Id: <uuid de instalación>` en `/gps/*` y `/rutas/*` del chofer (BE-08) |
| Formato | JSON UTF-8. `Accept: application/json` obligatorio |
| Respuestas | Recurso o colección envueltos en `{"data": …}`. **Excepción histórica:** `POST /auth/login` responde sin envoltorio |
| Errores | `{"message": "…"}`; en validación (422) también `{"errors": {"campo": ["…"]}}` |
| Fechas | ISO 8601 en UTC (`2026-11-18T14:05:00Z`); fechas sin hora como `AAAA-MM-DD` |
| Coordenadas | WGS84, grados decimales con 7 decimales (`latitud`, `longitud`) |
| Idioma | Campos y mensajes en español |
| Roles | `administrador`, `chofer`, `sysadmin`. Cada grupo de rutas usa `auth:sanctum`, `active` y `role:<rol>` |

**Códigos de estado usados:** 200 OK · 201 creado · 204 sin contenido · 401 sin token o token inválido · 403 rol sin permiso o cuenta desactivada · 404 no existe · 409 conflicto de estado · 422 validación · 429 demasiados intentos.

## 2. Resumen de endpoints

| Método | Ruta | Rol | Estado | Tarea | Lo consume el front |
|---|---|---|---|---|---|
| POST | `/auth/login` | público | ✅ | — | ✅ |
| POST | `/auth/logout` | autenticado | ✅ | — | ✅ |
| GET | `/auth/me` | autenticado | ✅ (`ruta_activa` siempre `null`) | BE-11 | ✅ |
| GET/POST/GET/PUT/DELETE | `/camiones[/{camion}]` | administrador | ✅ | BE-12 (licencia requerida) | ✅ |
| GET/POST/GET/PUT/DELETE | `/choferes[/{chofer}]` | administrador | ✅ (el `motivo` del DELETE se ignora) | BE-02 | ✅ |
| GET/POST/PUT | `/choferes/{chofer}/licencia` | administrador | ⏳ | BE-12 | FE-09 |
| POST | `/choferes/{chofer}/licencia/verificar` | administrador | ⏳ | BE-12 | FE-09 |
| GET/POST/GET/PUT/DELETE | `/sectores[/{sector}]` | administrador | ✅ | BE-03 | FE-05 |
| GET/POST/GET/PUT/DELETE | `/puntos[/{punto}]` | administrador | ✅ | BE-03 | ✅ (`sector` por nombre; FE-05 debe pasar a `sector_id`) |
| POST | `/puntos/{punto}/reactivar`, `/simular-lectura` | administrador | ✅ (`simular-lectura` solo con `APP_DEMO_MODE=true`; `403` si no) | — | ✅ |
| POST | `/puntos/masivo` | administrador | ✅ | BE-03 | ✅ |
| GET | `/chofer/puntos` | chofer | ✅ | — | ✅ |
| POST | `/notificaciones/puntos/{solicitud}/aprobar` | administrador | ✅ (`sector_id` opcional) | — | ✅ |
| POST | `/iot/vinculacion/anunciar`, `/iot/vinculacion/estado` | sensor (código de etiqueta) | ✅ | BE-05 | firmware IOT-01 |
| POST | `/iot/lecturas` | dispositivo (`X-IoT-Token`) | ✅ | BE-06 | firmware IOT-01 |
| GET/PATCH | `/dispositivos[/{dispositivo}]` | administrador | ✅ | BE-05 | FE-06 |
| POST | `/dispositivos/aprobar`, `/{dispositivo}/desvincular\|mover\|desactivar\|reactivar\|rotar-token\|calibrar-vacio` | administrador | ✅ | BE-05 | FE-06 |
| POST | `/dispositivos/simulador/completar` | administrador | ✅ solo con `APP_DEMO_MODE=true` | — | FE-06 |
| POST | `/gps/ping` | chofer | ⏳ | BE-07 | FE-03 |
| GET | `/gps/flota` | administrador | ⏳ | BE-07 | FE-02 |
| GET | `/rutas/{ruta}/traza-gps` | administrador | ⏳ | BE-07 | FE-11 |
| GET | `/gps/dispositivos` | administrador | ⏳ | BE-08 | FE-07 |
| GET | `/comunicaciones/consumo` | administrador | ⏳ | BE-09 | FE-08 |
| POST | `/rutas/generar` | administrador | ⏳ | BE-10 | ✅ (cae a datos de ejemplo con 404, FE-04) |
| GET | `/rutas` | administrador | ⏳ | BE-10 | ✅ (cae a datos de ejemplo con 404, FE-04) |
| GET | `/rutas/{ruta}` | administrador | ⏳ | BE-10 | FE-11 |
| POST | `/rutas/{ruta}/cancelar` | administrador | ⏳ | BE-10 | FE-11 |
| GET | `/chofer/ruta-activa` | chofer | ⏳ | BE-11 | ✅ |
| POST | `/rutas/{ruta}/iniciar` | chofer | ⏳ | BE-11 | ✅ |
| POST | `/rutas/{ruta}/recolectar-punto` | chofer | ⏳ | BE-11 | — |
| POST | `/rutas/{ruta}/sincronizar-lote` | chofer | ⏳ | BE-11 | ✅ |
| POST | `/rutas/{ruta}/finalizar` | chofer | ⏳ | BE-11 | ✅ |
| GET | `/kpis/dashboard` | administrador | ⏳ | BE-13 | ✅ (cae a datos de ejemplo con 404, FE-04/FE-10) |
| GET/PUT | `/kpis/metas` | administrador | ⏳ | BE-13 | FE-10 |
| GET | `/kpis/alertas` | administrador | ⏳ | BE-14 | ✅ |
| GET | `/kpis/exportar` | administrador | ⏳ | BE-14 | ✅ |
| GET | `/reportes`, `/reportes/{tabla}` | administrador | ✅ | BE-20 | pendiente |
| GET | `/auth/aviso-privacidad` | público | ✅ | Ley 21.719 | ✅ |
| POST | `/auth/aviso-privacidad/acuse` | autenticado | ✅ | Ley 21.719 | ✅ |
| GET | `/chofer/mis-datos` | chofer (también inactivo) | ✅ | Ley 21.719 | ✅ |
| POST | `/choferes/{chofer}/anonimizar` | administrador | ✅ | Ley 21.719 | ✅ |
| GET | `/api/user` (sin `v1`) | autenticado | ⚠️ resto del esqueleto; eliminar | BE-02 | — |

---

## 3. Endpoints implementados

### 3.1 `POST /auth/login`

Sin autenticación. Limitado a 5 intentos fallidos por minuto por combinación de correo e IP.

```json
{ "email": "admin@ecoruta.test", "password": "••••••••", "device_name": "web-chrome" }
```

**200**

```json
{
  "token": "1|q8…",
  "token_type": "Bearer",
  "role": "administrador",
  "user": { "id": 1, "email": "admin@ecoruta.test", "role": "administrador", "is_active": true,
            "perfil": { "id": 1, "nombre": "Administrador de Ejemplo", "cargo": "Jefe de Operaciones", "telefono": "+569…" } }
}
```

Errores: `401 Credenciales inválidas.` · `403 La cuenta está desactivada.` · `429 Demasiados intentos…` · `422` validación. Cada intento queda en `audit_logs` (`login` o `failed_login`).

### 3.2 `POST /auth/logout` · `GET /auth/me`

- `logout` revoca el token actual y responde `200 {"message": "Sesión cerrada."}`.
- `me` responde `{"data": UserResource}`, con `aviso_privacidad: {version_vigente, pendiente}`. Para un chofer agrega `camion` (`{id, patente, estado_operativo}` o `null`) y `ruta_activa`, que hoy es siempre `null` (BE-11).

### 3.2b Seguridad de cuentas y sesiones

- **Sin registro público:** no existen `/register`, `/login`, `/forgot-password` ni otras rutas web de Fortify (solo se usa su TOTP).
- **Vencimiento de tokens:** administrador `SESION_ADMIN_HORAS` (12 h), chofer `SESION_CHOFER_DIAS` (30 días). Vencido → `401`; la app vuelve al login sin tocar la cola offline.
- **Contraseñas:** mínimo 10 caracteres, `password_confirmation`, se rechazan las comunes, repeticiones/secuencias y las que contienen el correo (`422`).
- **Cambio obligatorio:** con `debe_cambiar_password: true` toda ruta protegida responde `403 {code: "cambio_password_requerido"}` salvo `GET /auth/me`, `POST /auth/logout` y `POST /auth/password`.
- **Demo (`APP_DEMO_MODE=true`):** las cuentas sembradas por `DemoSeeder` (`cuenta_protegida`) responden `403 "No disponible en la demostración."` al cambiar contraseña, activar 2FA o restablecerse. Se pueden crear choferes nuevos y restablecer su contraseña.

| Endpoint | Cuerpo / reglas | Respuesta |
|---|---|---|
| `GET /auth/opciones` (público) | — | `{modo_demo, recuperacion_por_correo}` |
| `POST /auth/login` | como antes | Si el administrador tiene 2FA: `200 {requiere_dos_pasos: true, desafio, vence_en_segundos}` (sin token) |
| `POST /auth/dos-pasos/desafio` | `desafio`, y `codigo` (6 dígitos) o `codigo_recuperacion` | `200` como el login; `401` código inválido (5 intentos por minuto; al 5.º fallo el desafío se anula); `429` |
| `POST /auth/password` | `password_actual`, `password`, `password_confirmation` | `200 {message, user}`; revoca las demás sesiones; `422` / `403` demo |
| `GET /auth/dos-pasos` · `POST /auth/dos-pasos/iniciar` · `POST /auth/dos-pasos/confirmar` · `DELETE /auth/dos-pasos` | Solo administrador. `iniciar` → `{secreto, url_otpauth, qr_svg}`; `confirmar {codigo}` → `{activo, codigos_recuperacion[8]}` (única vez); `DELETE {password_actual}` | `403` en cuentas demo protegidas |
| `POST /auth/recuperacion/solicitar` | `email`. Solo con correo real y `PASSWORD_RESET_EMAIL_ENABLED=true`; si no, `404` | `200` neutro siempre; enlace de un solo uso, 60 min, solo administradores; throttle `recuperacion-password` |
| `POST /auth/recuperacion/restablecer` | `email`, `token`, `password`, `password_confirmation` | `200` o `422 "El enlace no es válido o venció."`; revoca todas las sesiones |

`GET /auth/me` y `POST /auth/login` incluyen en `user`: `debe_cambiar_password`, `cuenta_protegida`, `dos_pasos_activo`.

**Administradores** (`role:administrador`, solo `APP_DEMO_MODE=false`; en demo `403`). Toda acción sobre otra cuenta exige `password_actual` (la del que actúa) y se audita:

| Acción | Respuesta |
|---|---|
| `GET /administradores` | `{data: [{id, user_id, nombre, cargo, email, is_active, debe_cambiar_password, dos_pasos_activo}]}` |
| `POST /administradores` `{nombre, email, cargo?, telefono?, password_actual}` | `201 {data, password}` (temporal, única vez, cambio forzado) |
| `POST /administradores/{id}/restablecer-password` | `200 {password}` y revoca sus sesiones |
| `POST /administradores/{id}/desactivar` · `…/reactivar` | `200`; `409` si es el último administrador activo; `422` si es uno mismo |
| `DELETE /administradores/{id}/dos-pasos` | `200`; audita `dos_pasos_desactivado` con `origen: otro_administrador` |

Comandos (solo con acceso al servidor): `php artisan ecoruta:restablecer-admin {email} [--sin-2fa]` y `php artisan ecoruta:crear-admin` (interactivo; se niega con `APP_DEMO_MODE=true`). Ambos dejan contraseña temporal con cambio forzado.

Ambiente real desde una base con datos de demostración: `php artisan ecoruta:preparar-produccion [--dry-run]` (interactivo, una transacción, idempotente; se niega con `APP_DEMO_MODE=true`). Deja tres cuentas con cambio obligatorio de contraseña (`admin@ecoruta.cl` y dos choferes nuevos), los puntos reales sin medición, y borra historial, sensores, camiones, sesiones y cachés; conserva sectores y calendario. Con `APP_ENV=production` el modo demo nunca se activa (`config('app.demo_mode')` es siempre `false`) y los comandos y seeders de demostración se niegan.

`GET /rutas/multiples/disponibles` entrega `sin_medicion_por_calendario` y, por punto, `motivo` (`medicion` o `calendario`) y `tipo_punto` (ADR-0013).

### 3.3 Camiones — `role:administrador`

**Recurso `Camion`**

```json
{
  "id": 3, "patente": "CC3333", "marca": "Mercedes-Benz", "modelo": "Atego", "anio": 2022,
  "capacidad_kg": "10000.00", "estado_operativo": "disponible",
  "chofer_actual": { "id": 3, "nombre": "Luis Ejemplo Muñoz" },
  "ruta_activa": null,
  "ultima_posicion": { "latitud": null, "longitud": null, "velocidad_kmh": "0.00", "actualizada_en": null }
}
```

| Acción | Cuerpo / reglas | Respuesta |
|---|---|---|
| `GET /camiones` | — | `200 {data: Camion[]}` ordenado por patente |
| `POST /camiones` | `patente` (req., ≤ 10, única, se guarda en mayúsculas), `marca`, `modelo`, `anio` (1980 a año+1), `capacidad_kg` (> 0) | `201 {data: Camion}` |
| `GET /camiones/{id}` | — | `200 {data: Camion}` |
| `PUT /camiones/{id}` | Mismos campos opcionales + `estado_operativo` (`disponible`, `en_ruta`, `mantenimiento`, `inactivo`) + `chofer_actual_id` (nullable; un chofer solo puede tener un camión) | `200 {data: Camion}` |
| `DELETE /camiones/{id}` | Cuerpo opcional `{motivo}` (hoy se ignora, BE-02) | `204`; `409` si el camión está `en_ruta`. Baja lógica: `inactivo` y libera al chofer |

### 3.2c Privacidad (Ley 21.719)

- `GET /auth/aviso-privacidad` (público): `{data: {version, titulo, responsable, contacto, secciones: [{titulo, texto}]}}`. Texto en `config/privacidad.php`; responsable, contacto y proveedores por `PRIVACIDAD_*`. Al cambiar el texto se sube `PRIVACIDAD_VERSION`.
- `POST /auth/aviso-privacidad/acuse` `{version}`: registra el acuse de la versión vigente (`users.aviso_privacidad_*`) y audita `aviso_privacidad_acusado`. `422` si la versión no es la vigente. Es acuse de recibo del deber de información, no consentimiento.
- `GET /chofer/mis-datos` (chofer, aunque esté desactivado; 5/min): descarga JSON (`Content-Disposition: attachment`, `Cache-Control: no-store`) con cuenta, perfil, rutas, traza GPS conservada, cargas de combustible, desvíos, solicitudes, notificaciones y su registro de accesos. El RUT no se devuelve porque solo existe como HMAC. Audita `datos_titular_exportados`.
- `POST /choferes/{chofer}/anonimizar` (administrador, 5/min) `{motivo: solicitud_titular|fin_relacion_laboral|otro, confirmacion: "ANONIMIZAR"}`: irreversible. Exige cuenta desactivada y sin rutas pendientes, planificadas o en curso (`409`); `403` en cuentas demo protegidas. Borra traza GPS, PDF de licencia, notificaciones y solicitudes de borrado/reactivación; vacía los textos libres de desvíos y solicitudes de punto; reemplaza nombre, teléfono, RUT y correo; revoca tokens y passkeys. Conserva rutas, recolecciones y cargas para los KPI. Después, `PUT` y `reactivar` responden `409`. Audita `chofer_anonimizado`.
- **Auditoría de consultas:** `GET /choferes`, `/choferes/{id}`, `/administradores`, `/gps/flota`, `/rutas/{id}/traza` y `/reportes/{tabla}` registran en `audit_logs` (`choferes_listados`, `chofer_consultado`, `administradores_listados`, `flota_gps_consultada`, `traza_gps_consultada`, `reporte_consultado`) una vez por usuario y recurso cada `AUDITORIA_VENTANA_ACCESO_SEGUNDOS` (600). `GET /choferes/{id}/licencia/archivo` registra cada descarga (`licencia_descargada_admin`). Solo respuestas exitosas; los detalles guardan ids, nunca los datos.

### 3.4 Choferes — `role:administrador`

**Recurso `Chofer`**

```json
{
  "id": 1, "user_id": 2, "email": "chofer1@ecoruta.test", "is_active": true,
  "nombre": "Pedro Ejemplo Soto", "telefono": "+56922222220", "licencia_clase": "A4",
  "disponible": true, "camion_actual": { "id": 1, "patente": "AA1111" },
  "ruta_activa": { "id": 55, "estado": "en_curso", "fecha_programada": "2026-11-19" }
}
```

| Acción | Cuerpo / reglas | Respuesta |
|---|---|---|
| `GET /choferes` | — | `200 {data: Chofer[]}` |
| `POST /choferes` | `email` (único), `password` (≥ 10, no común; ver 3.2b), `debe_cambiar_password` (por defecto `true`), `nombre`, `rut` (módulo 11 y único por HMAC; **no se devuelve**), `licencia_clase` (opcional: `A1`–`A5`, `B`–`F`; `null` = pendiente, valor por defecto), `telefono` | `201`; crea `users` (rol `chofer`) y `choferes` en una transacción |
| `PUT /choferes/{id}` | `email` (único; al cambiarlo se revocan sus tokens), `nombre`, `telefono`, `licencia_clase`, `disponible` | `200` |
| `POST /choferes/{id}/restablecer-password` | — | `200 {password, debe_cambiar_password: true}`; la contraseña temporal se entrega **una sola vez**, revoca sus tokens y audita (`chofer_password_restablecida`, sin la clave). `403` si es cuenta demo protegida |
| `DELETE /choferes/{id}` | Cuerpo opcional `{motivo}` (hoy se ignora, BE-02) | `204`; desactiva la cuenta, revoca sus tokens y libera el camión |

### 3.5 Sectores y puntos de reciclaje — `role:administrador` (BE-03)

**Recurso `Sector`**

```json
{
  "id": 9, "nombre": "Las Quilas, centro",
  "dias_recoleccion": [2, 5], "dias_recoleccion_nombres": ["martes", "viernes"],
  "periodicidad_semanal": 2, "dias_coinciden_con_periodicidad": true,
  "puntos_esperados": 31, "puntos_count": 40, "puntos_activos_count": 40,
  "descripcion": null, "activo": true
}
```

`dias_recoleccion` usa días ISO (1 = lunes … 7 = domingo). Si la frecuencia declarada no coincide con los días, **mandan los días** (`dias_coinciden_con_periodicidad = false` lo señala). Los 12 sectores reales de Somos Terranova se cargan con `SectorSeeder` (lo llaman `DatabaseSeeder` y `DemoSeeder`).

| Acción | Cuerpo / reglas | Respuesta |
|---|---|---|
| `GET /sectores` | Filtro opcional `?activo=1` | `200 {data: Sector[]}` ordenados por nombre |
| `POST /sectores` | `nombre` (único), `dias_recoleccion` (arreglo 1–7 sin repetir, al menos uno), `periodicidad_semanal` (1–7), `puntos_esperados`, `descripcion` | `201` |
| `GET /sectores/{id}` | — | `200` |
| `PUT /sectores/{id}` | Los mismos campos, opcionales, y `activo`. Si cambian los días se recalcula la vigencia del estado de sus puntos | `200` |
| `DELETE /sectores/{id}` | Baja lógica (`activo = false`) | `200`; `409` si tiene puntos activos |

**Recurso `Punto`**

```json
{
  "id": 12, "nombre": "Condominio Los Avellanos", "nombre_automatico": false,
  "direccion": "Los Avellanos 1554, Temuco", "tipo_punto": "condominio", "tipo_material": null,
  "sector_id": 9, "sector": "Las Quilas, centro", "sector_resuelto": "Las Quilas, centro",
  "latitud": -38.749784, "longitud": -72.609664,
  "fuente_ubicacion": "manual", "requiere_revision": false, "nota": null, "codigo_externo": null,
  "porcentaje_llenado": 78, "estado_llenado": "alto", "origen_actualizacion": "manual",
  "ultima_actualizacion_estado": "2026-11-23T12:00:00+00:00",
  "estado_vigente": true, "estado_vigente_hasta": "2026-11-25T02:59:59+00:00",
  "altura_contenedor_cm": 120.0, "tiene_sensor": false, "sensor_codigo": null,
  "bateria_voltaje": null, "ultimo_heartbeat_iot": null, "activo": true
}
```

- `estado_llenado` y `porcentaje_llenado` son `null` en un punto **nunca medido** ("sin medición"); nunca se informa como `vacio`.
- `estado_vigente` indica si el estado aún vale (ADR-0013). Si es `false`, el punto cuenta como **desconocido** y entra a la ruta por el calendario de su sector. La vigencia depende de `origen_actualizacion`: `sensor_iot` → `ESTADO_SENSOR_VIGENCIA_HORAS`; `manual` y `chofer` → hasta el fin del siguiente día de recolección del sector; `recoleccion` → hasta el fin de la víspera del siguiente día de recolección. Los días se interpretan en `ZONA_HORARIA_OPERACION` (America/Santiago).
- `sector` es el nombre del sector (o `null`); `sector_resuelto` es el nombre o `"Sin sector"`.

| Acción | Cuerpo / reglas | Respuesta |
|---|---|---|
| `GET /puntos` | Filtros (listas separadas por coma): `estado_llenado=alto,lleno` (también `sin_medicion`; con este filtro solo se devuelven activos salvo que se indique `activo`), `sector_id=2,5`, `activo`, `con_dispositivo`, `requiere_revision`, `estado_vigente` (`0` = desconocidos), `solo_activos` | `200`; `422` con un valor de filtro no válido |
| `POST /puntos` | `nombre`, `direccion`, `tipo_punto` (`condominio`, `calle`), `latitud` y `longitud` **dentro de la zona de operación** (`ZONA_*`, Temuco con Labranza y Padre Las Casas), sector por `sector_id` o por nombre en `sector` (sin distinguir mayúsculas). Opcionales: `tipo_material` (`plastico`, `vidrio`, `carton`, `mixto`), `nota`, `porcentaje_llenado` o `estado_llenado`, `altura_contenedor_cm`, `sensor_codigo` | `201`. Sin nivel, el punto queda sin medición. Sin sector, se asigna el del punto activo más cercano y queda con `requiere_revision = true`. `422` si las coordenadas están fuera de la zona o el sector no existe |
| `GET /puntos/{id}` | — | `200` con sus últimas 15 `lecturas` |
| `PUT /puntos/{id}` | Datos del punto, `sector_id`/`sector`, `requiere_revision`, o ajuste manual del nivel: `porcentaje_llenado` (el estado se deriva) o solo `estado_llenado`. Queda con `origen_actualizacion = manual` y la hora actual. Mover el punto deja `fuente_ubicacion = manual` | `200` |
| `DELETE /puntos/{id}` | Baja lógica (`activo = false`) | `200`; `409` si está en una ruta `en_curso` |

`ubicacion` (PostGIS `geography(Point, 4326)`) se calcula en la base de datos a partir de `latitud` y `longitud`; no se expone.

---

### 3.6 Desvíos de ruta y calles problemáticas

La traza real ya se guarda en `telemetria_gps` (`POST /gps/ping`, `GET /rutas/{id}/traza`). Al finalizar una ruta (y al consultar los desvíos de una ruta en curso) se compara con `encoded_polyline`: un **desvío** es un tramo con lecturas a más de `DESVIO_UMBRAL_M` (40 m) de lo planificado que recorre al menos `DESVIO_LONGITUD_MINIMA_M` (100 m) fuera de ruta.

| Endpoint | Rol | Descripción |
|---|---|---|
| `GET /rutas/{ruta}/desvios` | administrador | Desvíos de la ruta: `inicio_en`, `fin_en`, `distancia_m`, `max_separacion_m`, `geometria_real` y `geometria_planificada` (polilíneas 1e5), motivo. |
| `GET /chofer/desvios` | chofer | Sus desvíos pendientes de revisión (`?todos=1` incluye los ya revisados). |
| `PUT /chofer/desvios/{id}/motivo` | chofer | `{motivo_codigo?, motivo_texto?, omitir?}`; el motivo es opcional, pero se debe enviar al menos un campo (o `omitir: true`). Códigos: `calle_otro_sentido`, `calle_cerrada_obras`, `no_pasa_camion`, `atajo_mas_rapido`, `otro`. `403` si el desvío es de otro chofer. |
| `GET /desvios/calles-problematicas?umbral=3&dias=90` | administrador | Tramos con al menos `umbral` desvíos (por defecto `DESVIO_UMBRAL_REPORTE`): cantidad, rutas y choferes distintos, motivos, comentarios y geometrías. |

Un tramo se identifica por la celda (~100 m) donde empieza y termina el desvío sobre la ruta planificada; es una aproximación (un mismo desvío cerca del borde de una celda puede quedar partido en dos claves).

## 4. Endpoints pendientes (contrato propuesto)

### 4.1 Licencias de conducir (BE-12)

`GET /choferes/{chofer}/licencia` → `{data: Licencia | null}`.
`POST /choferes/{chofer}/licencia` (multipart) crea una licencia nueva y deja la anterior como histórica:

| Campo | Regla |
|---|---|
| `clase` | `A1`–`A5`, `B`, `C`, `D`, `E`, `F` |
| `numero` | Opcional; en Chile suele coincidir con el RUT |
| `fecha_ultimo_control` | Fecha |
| `fecha_proximo_control` | Fecha futura (vencimiento) |
| `municipalidad` | Texto |
| `documento_licencia` | Archivo PDF, JPG o PNG ≤ `LICENCIAS_MAX_KB` (fotografía de ambas caras) |
| `certificado_hoja_vida` | Opcional, PDF del Registro Civil (hoja de vida del conductor) |

`POST /choferes/{chofer}/licencia/verificar` `{ "licencia_clase": "A4" }` (clase obligatoria; el rechazo usa `/licencia/rechazar`). Registra quién y cuándo verificó, y deja un registro en `audit_logs`.

**Recurso `Licencia`:** `{id, clase, fecha_proximo_control, municipalidad, estado: "pendiente"|"verificada"|"rechazada"|"vencida", verificada_por: {id, nombre}|null, verificada_en, observacion, documentos: {licencia_url, certificado_url}}`. Las URL son temporales y firmadas (5 min).

**Reglas de negocio:** no se puede asignar un camión (`PUT /camiones/{id}` con `chofer_actual_id`) ni generar una ruta para un chofer cuya licencia no esté `verificada`, esté vencida o no cubra el camión (por ejemplo, un camión con peso bruto vehicular sobre 3.500 kg requiere clase A4 o A5). En esos casos se responde `422` con un mensaje explícito.

### 4.2 Sectores y puntos de reciclaje (BE-03)

Implementado: ver §3.5.

### 4.3 Sensores IoT: vinculación y administración (BE-05)

Nadie maneja tokens: cada sensor trae una etiqueta con `codigo_hardware` y un **código de vinculación** secreto (QR). Las etiquetas se generan por lote con `php artisan iot:generar-etiquetas {cantidad} --lote= --prefijo= --salida=etiquetas.csv` (columnas `codigo_hardware,codigo,qr`; el código solo se ve en ese CSV, la base guarda su HMAC). El contrato completo para el firmware está en [IOT_FIRMWARE_CONTRATO.md](IOT_FIRMWARE_CONTRATO.md).

**Endpoints públicos del sensor** (límite `throttle:iot-vinculacion`: 10/min por IP; `429` al excederlo):

- `POST /iot/vinculacion/anunciar` `{codigo_hardware, codigo_vinculacion, firmware_version?, conectividad?: wifi|lte_m|nb_iot|lorawan, tipo_sensor?: hc_sr04|jsn_sr04t}` → `201` (nuevo) o `200` (ya anunciado) `{estado: "pendiente", ...}`. `403` si el código no coincide (mismo mensaje que si el hardware no existe), o si el sensor está desactivado; `409` si ya está activo.
- `POST /iot/vinculacion/estado` `{codigo_hardware, codigo_vinculacion}` → `{estado: "pendiente"|"activo"|"desactivado", token: string|null, intervalo_lectura_seg, endpoint_lecturas, hora_servidor}`. `token` llega **una sola vez**, en la primera consulta posterior a la aprobación (o a una rotación o reactivación); después es `null`. `404` si aún no se anunció.

**`Dispositivo`** (respuesta del administrador, nunca incluye el token ni su hash):
`{id, codigo_hardware, estado: "pendiente"|"activo"|"desactivado", estado_conexion: "en_linea"|"sin_reportar"|"esperando_lectura"|"bateria_baja"|"pendiente"|"desactivado", punto: {id, nombre, direccion, porcentaje_llenado, estado_llenado}|null, sin_lecturas, tipo_sensor, conectividad, firmware_version, altura_contenedor_cm, distancia_lleno_cm, zona_ciega_cm, intervalo_lectura_seg, bateria_voltaje, bateria_porcentaje, bateria_baja, rssi_dbm, ultima_conexion_en, ultima_lectura_en, ultima_distancia_cm, minutos_sin_reportar, lecturas_invalidas_seguidas, token_por_retirar, anunciado_en, vinculado_en, es_simulado, notas}`.

`estado_conexion`: `sin_reportar` cuando pasan más de `IOT_INTERVALOS_SIN_REPORTE` (2) intervalos del sensor desde su última conexión; `esperando_lectura` cuando el sensor está activo y aún no envió ninguna lectura propia (`sin_lecturas: true`; el `punto.porcentaje_llenado` y `estado_llenado` salen `null`, porque el llenado del punto no es del sensor); `bateria_baja` bajo `IOT_BATERIA_MINIMA_V` (3,40 V).

**Administrador** (`auth:sanctum`, `active`, `role:administrador`; todas las acciones quedan en `audit_logs` sin tokens ni códigos):

| Método y ruta | Cuerpo | Respuesta |
|---|---|---|
| `GET /dispositivos?estado=` | — | `{data: [Dispositivo]}`; con `estado=pendiente` son los "sensores nuevos por vincular" |
| `GET /dispositivos/{id}` | — | `{data: Dispositivo + lecturas}`; `lecturas` son las últimas 15 (válidas e inválidas): `{valida, medido_en, distancia_cm, porcentaje_llenado, motivo, bateria_voltaje, rssi_dbm}`. El cliente lo consulta cada pocos segundos como "lectura en vivo" |
| `PATCH /dispositivos/{id}` | `tipo_sensor?`, `altura_contenedor_cm?` (30–500), `distancia_lleno_cm?` (0–200), `intervalo_lectura_seg?` (60–86400), `notas?` | `{data}`; recalcula el estado del punto con la última lectura |
| `POST /dispositivos/aprobar` | `codigo_hardware`, `codigo_vinculacion` (de la etiqueta), y `punto_id` **o** `punto: {nombre, direccion, tipo_punto, latitud, longitud, sector_id?}` para crearlo ahí mismo | `201 {data}` con `token_por_retirar: true`. `404` si el sensor no se anunció, `403` si el código no coincide, `422` si el punto ya tiene sensor |
| `POST /dispositivos/{id}/desvincular` | — | deja el sensor sin punto (sus lecturas se rechazan con `409`) |
| `POST /dispositivos/{id}/mover` | `punto_id` | `422` si el destino ya tiene sensor |
| `POST /dispositivos/{id}/desactivar` | — | invalida el token; el sensor recibe `403` |
| `POST /dispositivos/{id}/reactivar` | — | genera un token nuevo que el sensor retira solo (`409` si no estaba desactivado) |
| `POST /dispositivos/{id}/rotar-token` | — | invalida el token vigente y deja uno nuevo para el sensor (`409` si no está activo) |
| `POST /dispositivos/{id}/calibrar-vacio` | — | usa `ultima_distancia_cm` como altura del contenedor vacío (0 %). `422` si no hay lectura válida o cae en la zona ciega |

Acciones de auditoría: `dispositivo_vinculado`, `dispositivo_desvinculado`, `dispositivo_movido`, `dispositivo_desactivado`, `dispositivo_reactivado`, `token_iot_rotado`, `dispositivo_calibrado`, `dispositivo_actualizado`.

**Solo demostración** (`APP_DEMO_MODE=true`; con `false` responden `403`): `POST /dispositivos/simulador/completar` envía de inmediato las lecturas que los sensores simulados no mandaron (`{data: {sensores, lecturas}}`) y `POST /puntos/{punto}/simular-lectura`. El comando `ecoruta:simular-sensores` hace lo mismo y también está bloqueado fuera de la demo. En demo, `GET /dispositivos[/{id}]`, `/puntos`, `/chofer/puntos` y `/kpis/dashboard|alertas` completan las lecturas pendientes (como mucho una vez cada `IOT_SIMULADOR_ESPERA_SEG`).

> El endpoint `POST /puntos/{punto}/sensor-token` se eliminó: el token ya no se entrega al administrador. Un token por punto anterior se migró a un dispositivo con el mismo hash y sigue funcionando.

### 4.4 Lecturas IoT (BE-06)

`POST /iot/lecturas` con el token propio del dispositivo en `X-IoT-Token` (también se acepta `Authorization: Bearer`). Límite: 120 peticiones por minuto por IP.

```json
{
  "distancia_cm": 41.5,
  "bateria_voltaje": 3.87,
  "rssi_dbm": -67,
  "firmware_version": "0.3.0",
  "medido_en": "2026-11-18T13:55:00Z",
  "lectura_uuid": "0b0c5f3e-5d0e-4d62-9c0b-2f2f0d1c8a11"
}
```

- `distancia_cm` es obligatoria salvo que se envíe `error` (p. ej. `"error": "sin_eco"` cuando la medición falló, con `distancia_cm: null`). `medido_en` es la hora del nodo (si falta, la del servidor). `lectura_uuid` hace idempotente el reintento desde el buffer sin conexión.
- El porcentaje usa la calibración del dispositivo: `clamp((altura − distancia) / (altura − distancia_lleno) × 100, 0, 100)`.
- Una lectura **imposible** no cambia el punto ni cuenta como 100 %: se guarda aparte con su `motivo` (`sin_eco`, `zona_ciega` si es menor que la zona ciega del modelo —HC-SR04 2 cm, JSN-SR04T 20 cm—, `fuera_de_rango` si supera el alcance o el fondo declarado más `IOT_TOLERANCIA_FONDO_CM`) y suma a `lecturas_invalidas_seguidas`.

**201** (lectura nueva; **200** con `duplicada: true` si el `lectura_uuid` ya existía):

```json
{ "data": { "id": 12, "porcentaje_llenado": 78, "estado_llenado": "alto", "...": "(recurso Punto)" },
  "lectura": { "id": 90, "porcentaje_llenado": 78, "distancia_cm": 41.5, "...": "..." },
  "valida": true, "motivo_invalido": null, "duplicada": false,
  "configuracion": { "intervalo_lectura_seg": 3600 },
  "hora_servidor": "2026-11-18T13:55:02Z" }
```

Con una lectura inválida: `201` con `valida: false`, `motivo_invalido` y `lectura: null`.
`401` token ausente o inválido (el sensor debe volver a `/iot/vinculacion/estado`) · `403` dispositivo desactivado o punto inactivo · `409` sensor sin punto asignado · `422` cuerpo inválido.

### 4.5 GPS (BE-07, BE-08)

`POST /gps/ping` (chofer, con `X-Device-Id`). Se rechaza con `409` si el chofer no tiene una ruta `en_curso` (rastreo solo durante la jornada). Excepción: con una ruta `pendiente_ubicacion`, la primera posición válida (precisión ≤ 50 m, tomada como máximo 10 minutos antes de crear la ruta, no simulada fuera de la demo; puede llegar tarde desde la cola sin señal) calcula la ruta y la deja `planificada`: no se guarda como telemetría, solo como origen. Responde `201` con `data.ruta_generada`.

```json
{
  "ruta_id": 55,
  "posiciones": [
    { "latitud": -38.7359000, "longitud": -72.5904000, "velocidad_kmh": 32.5, "rumbo_grados": 180,
      "precision_m": 8.0, "capturado_en": "2026-11-18T14:05:00Z" }
  ],
  "bateria_porcentaje": 64,
  "version_app": "1.2.0",
  "plataforma": "android",
  "permiso_ubicacion": "siempre"
}
```

`posiciones` admite el lote acumulado sin señal (máximo 100). Responde `201 {data: {guardadas: 1}}`.

`GET /gps/flota` (administrador, para polling cada 10–15 s):

```json
{ "data": [ {
  "camion": { "id": 1, "patente": "AA1111" }, "chofer": { "id": 1, "nombre": "Pedro …" },
  "estado_operativo": "en_ruta", "posicion": { "latitud": -38.73, "longitud": -72.59, "velocidad_kmh": 32.5, "rumbo_grados": 180 },
  "actualizada_en": "2026-11-18T14:05:00Z", "segundos_desde_ultimo_ping": 9,
  "ruta": { "id": 55, "paradas_completadas": 3, "paradas_totales": 8 }
} ], "generado_en": "2026-11-18T14:05:09Z" }
```

`GET /rutas/{ruta}/traza-gps` → `{data: [{latitud, longitud, velocidad_kmh, capturado_en}]}` en orden cronológico.

`GET /gps/dispositivos` (administración de GPS) → por teléfono: `{id, chofer, camion, plataforma, modelo, version_app, permiso_ubicacion, ultimo_ping_en, ultima_precision_m, ultima_bateria_porcentaje, pings_hoy, estado: "transmitiendo"|"sin_senal"|"inactivo"}`.

### 4.6 Comunicaciones (BE-09)

`GET /comunicaciones/consumo?desde=2026-11-01&hasta=2026-11-30&tipo=iot|movil` →

```json
{ "data": [ {
  "origen": { "tipo": "dispositivo_iot", "id": 4, "nombre": "ESP32-A1B2C3 · Condominio Los Pablos" },
  "peticiones": 2880, "bytes_entrada": 1474560, "bytes_salida": 576000,
  "promedio_bytes_por_peticion": 712, "rssi_promedio_dbm": -66, "errores": 3,
  "estimacion_mensual_mb": 2.1
} ], "nota_medicion": "Bytes de cuerpo HTTP medidos en el servidor; no incluye cabeceras TLS/TCP (ver ADR-0007)." }
```

### 4.7 Rutas (BE-10, BE-11)

**`Ruta`** (formato que ya consume `RutaActiva.fromJson` en el front):

```json
{
  "id": 55, "fecha_programada": "2026-11-19", "estado": "planificada",
  "camion": { "id": 1, "patente": "AA1111" }, "chofer": { "id": 1, "nombre": "Pedro …" },
  "modo_calculo": "osrm", "total_puntos_evaluados": 20, "puntos_incluidos_count": 8, "puntos_excluidos_count": 12,
  "distancia_estimada_km": 23.4, "duracion_estimada_min": 95, "encoded_polyline": "…",
  "hora_inicio_real": null, "hora_termino_real": null,
  "paradas": [ {
    "id": 301, "orden_parada": 1, "estado_parada": "pendiente", "estado_llenado_inicial": "lleno",
    "hora_estimada_llegada": "2026-11-19T11:20:00Z", "hora_real_recoleccion": null, "observaciones": null,
    "punto": { "id": 12, "nombre": "Condominio Los Pablos", "direccion": "…", "latitud": -38.73, "longitud": -72.62 }
  } ]
}
```

`encoded_polyline` usa el formato *Encoded Polyline* (precisión 5), el mismo que devuelve OSRM con `geometries=polyline`.

| Acción | Cuerpo | Reglas |
|---|---|---|
| `POST /rutas/generar` | `{camion_id, chofer_id, fecha_programada, sector_ids?: [..], incluir_punto_ids?: [..], excluir_punto_ids?: [..], cantidad?: n, criterio?: llenos\|cercanos, manual?: bool, punto_ids?: [..], origen?: {tipo: gps\|manual, latitud?, longitud?}, destino?: {tipo: planta\|manual, latitud?, longitud?}}` | Sin `sector_ids`, usa los sectores del día que aún no están en otra ruta de esa fecha (hay dos camiones por día). Inclusión según [ADR-0013](ADR/0013-estado-de-puntos-sin-sensor.md): estado vigente alto o lleno, o estado desconocido (calendario); los ajustes manuales del administrador quedan registrados. Origen: por defecto `gps`, la última posición válida del chofer (precisión ≤ 50 m, últimos 10 minutos); si no hay, la ruta se crea `pendiente_ubicacion` (puntos reservados, sin orden ni kilómetros). `manual` exige coordenadas. Destino: la planta salvo que se elija un punto; el recorrido termina ahí. La respuesta trae `origen` y `destino` (`{tipo, latitud, longitud, nombre}`) y `activada_en`. Responde `422` si el camión tiene otro chofer asignado o el chofer tiene otro camión. Licencia verificada y vigente (BE-12). `422` si el chofer o el camión ya tienen una ruta `pendiente_ubicacion`, `planificada` o `en_curso` de cualquier fecha (el mensaje indica su número). `cantidad` (entero ≥ 1) limita la ruta a los puntos más llenos: `lleno` antes que `alto`, mayor porcentaje y, en empate, la lectura más antigua; sin ella van todos los disponibles. `409` si hay menos disponibles que los pedidos o si cambiaron los más llenos. `criterio` (por defecto `llenos`): con `cercanos` van los más próximos en línea recta (empate: la regla de los más llenos) a la referencia, que es el origen `manual` o la posición GPS reciente o última conocida del chofer; `422` si no tiene ninguna. Con `manual: true` la ruta lleva exactamente `punto_ids`; sin `manual`, `punto_ids` es la selección que vio el usuario y debe coincidir con la del criterio (`409` si cambió). `201` en ≤ 2 min |
| `GET /rutas` | `?fecha_programada=AAAA-MM-DD&estado=&chofer_id=&camion_id=&limite=` (`estado` admite varios separados por coma, p. ej. `planificada,en_curso`; `limite` 1–500) | `{data: Ruta[]}` con `paradas`, de la más reciente a la más antigua |
| `GET /chofer/ruta-activa` | — | `{data: Ruta}` del día para el chofer autenticado; `{data: null}` si no tiene |
| `POST /rutas/{id}/iniciar` | `{latitud?, longitud?}` (posición del chofer al iniciar; van juntas) | `planificada → en_curso`, `hora_inicio_real`, camión `en_ruta`. El orden de visita se decide aquí: primero la parada más cercana al chofer y luego, desde cada parada, la siguiente más cercana, terminando en el destino de la ruta (distancia por calles de OSRM `/table` y trazado `/route`; sin OSRM, línea recta). Un origen elegido a mano se respeta; si no, parte de la posición enviada, de la posición GPS reciente, del origen guardado o de la planta. Recalcula `orden_parada`, tramos, horas estimadas, `distancia_estimada_km`, `duracion_estimada_min` y `encoded_polyline`; auditoría `ruta_iniciada` con `orden_desde` y `fuente_ruteo` (sin coordenadas). `422` si el estado no corresponde |
| `POST /rutas/{id}/origen` | `{latitud, longitud}` | Administrador. Fija a mano el origen de una ruta `pendiente_ubicacion` y la calcula al instante; `409` si ya no está pendiente |
| `GET /rutas/avisos` | — | Administrador. Rutas que el GPS del chofer calculó en las últimas 24 h |
| `POST /rutas/{id}/recolectar-punto` | `{punto_id, sync_uuid, hora_real_recoleccion, nivel_observado?, observaciones?}` | Idempotente por `sync_uuid` |
| `POST /rutas/{id}/sincronizar-lote` | `{recolecciones: [{punto_id, sync_uuid, hora_real_recoleccion, nivel_observado?, observaciones?}]}` | Idempotente por elemento; responde `{data: {aplicadas: n, duplicadas: m}}` |
| `POST /rutas/{id}/finalizar` | — | `en_curso → completada`; paradas pendientes pasan a `omitido`; camión `disponible` |
| `POST /rutas/{id}/cancelar` | `{motivo}` (obligatorio, 3–500) | Administrador. `pendiente_ubicacion`, `planificada` o `en_curso` → `cancelada` (`409` en cualquier otro estado, p. ej. `completada`). Conserva las paradas ya recolectadas; las pendientes quedan libres para otras rutas. El camión `en_ruta` vuelve a `disponible`. Una ruta cancelada sigue aceptando `sincronizar-lote` (recolecciones hechas sin señal antes de la cancelación). Guarda `motivo_cancelacion`, `cancelada_en` y auditoría `ruta_cancelada`. `GET /chofer/ruta-activa` devuelve `{data: null, cancelada: {id, motivo, cancelada_en}}` durante 24 h para avisar al chofer |

`nivel_observado` (`vacio`, `bajo`, `medio`, `alto`, `lleno`) es lo que el chofer ve al llegar; **obligatorio en la app**. Permite medir si la ruta visitó puntos que realmente lo necesitaban (KPI-04, ADR-0009 y ADR-0013).

Cada parada del recurso `Ruta` incluye además `motivo_inclusion`: `sensor`, `manual`, `observacion` o `calendario`.

### 4.8 KPI (BE-13, BE-14)

> **Día de negocio:** la base y la API siguen en UTC, pero «hoy», los filtros de fecha, el fin del período por defecto (hoy), la proyección de «mañana» y el historial demo se calculan en `ZONA_HORARIA_OPERACION` (por defecto `America/Santiago`) con `App\Support\DiaDeNegocio`. A las 22:30 de Chile (ya es el día siguiente en UTC) «hoy» sigue siendo el día de Chile.

`GET /kpis/dashboard?fecha_inicio=2026-11-01&fecha_fin=2026-11-30&agrupacion=semana|mes|trimestre|semestre|anio&chofer_id=&camion_id=`

```json
{
  "data": {
    "periodo": { "desde": "2026-11-01", "hasta": "2026-11-30", "agrupacion": "semana" },
    "kpis": [ {
      "id": "KPI-01", "nombre": "Rutas completadas dentro del tiempo planificado",
      "formula": "rutas con duración real ≤ duración estimada × 1,15 / rutas completadas × 100",
      "numerador": 17, "denominador": 20, "valor": 85.0, "unidad": "%",
      "meta": 80.0, "comparador": ">=", "cumple": true,
      "serie": [ { "periodo": "2026-W45", "valor": 82.0, "cumple": true } ]
    } ],
    "metricas": {
      "tiempo_promedio_ruta_min": 128.4, "tiempo_promedio_entre_puntos_min": 11.2,
      "puntos_vaciados": 154, "desviacion_promedio_min": 6.3,
      "ranking_choferes": [ { "id": 1, "nombre": "Pedro …", "puntos": 48 } ],
      "ranking_camiones": [ { "id": 1, "patente": "AA1111", "puntos": 81 } ]
    },
    "datos_suficientes": true
  }
}
```

Las definiciones, fórmulas y metas de KPI-01 a KPI-06 están en [ADR-0009](ADR/0009-kpi-como-resultado-contra-meta.md). Con `denominador = 0`, `valor` y `cumple` son `null`: nunca se inventa un valor.

- `GET /kpis/metas` / `PUT /kpis/metas/{kpi_id}` `{meta, comparador, tolerancia}`: metas editables por el administrador.
- `GET /kpis/alertas?fecha_inicio&fecha_fin` → `{data: [{id, tipo: "desborde"|"parada_omitida"|"desviacion_eta"|"sensor_sin_reporte"|"bateria_baja", severidad: "alta"|"media"|"baja", titulo, detalle, recomendacion, kpi, gravedad}]}`. `gravedad` es un número para comparar alertas del mismo tipo (veces superado el límite de 12 h, paradas omitidas, minutos de desvío, horas sin reporte o volts bajo el mínimo). Los KPI con serie de otra unidad que su valor (KPI-03 en horas, KPI-09 en %) indican `unidad` en cada punto de `series_linea`.
- `GET /kpis/exportar?…&formato=pdf|csv` → archivo con `Content-Disposition: attachment; filename="kpi_2026-11.pdf"`.

## Arriendo de camiones

`camiones` incluye `arrendado` (bool, por defecto `true`), `arriendo_monto` (entero en pesos o `null`) y `arriendo_periodo` (`dia`, `semana` o `mes`; por defecto `dia`). Un camión propio (`arrendado: false`) queda sin monto.

`PATCH /camiones/masivo` (administrador): `{ "camion_ids": [..], "capacidad_kg"?, "arriendo_monto"?, "arriendo_periodo"?, "arrendado"? }` (al menos un dato; monto y periodo van juntos). Responde la lista de camiones.

Cada cambio de condición, monto o periodo (y cada baja o reactivación) queda en `camion_arriendos` con vigencia desde/hasta. Los KPI cuentan todos los días del período en que el camión estuvo arrendado y activo, con la tarifa vigente en cada fecha: diaria = monto; semanal = monto ÷ 7; mensual = monto ÷ días de ese mes.

## Cargas de combustible

`POST /chofer/cargas-combustible` (chofer; idempotente por `sync_uuid`): `{ "sync_uuid", "tipo": "diesel|gasolina_93|gasolina_95|gasolina_97", "precio_litro", "monto", "cargada_en" }`. El servidor calcula `litros = monto / precio_litro` y elige el camión (el de la ruta de ese día; si no hay, el asignado). `201`; `200` si ya existía; `422` sin camión.

`GET /camiones/{camion}/cargas-combustible` (administrador): últimas 100 cargas.

KPI: KPI-01/02 usan el gasto real de las cargas de cada camión y solo sin registros estiman con los parámetros de referencia; KPI-11 usa el precio real promedio; KPI-12 es el rendimiento real (km GPS ÷ litros cargados).

## Exportaciones

`GET /exportaciones` (administrador): `conjuntos` (separados por coma: `choferes, camiones, puntos, rutas, recolecciones, lecturas, combustible, desvios, contenedores, rendimiento_choferes, rendimiento_camiones, kpis`), `formato` (`pdf|xlsx|csv`), `fecha_inicio`, `fecha_fin` (`Y-m-d`) y `kpis` opcional (`KPI-01,…`; vacío = todos). El archivo incluye período y fecha de generación; con varias tablas en CSV entrega un `.zip`. Choferes, camiones y puntos son la foto actual; el resto se filtra por período. No incluye RUT ni teléfonos. El PDF muestra hasta 500 filas por tabla. Excel requiere la extensión `zip` de PHP.

Una tabla de Reportes tal como se ve: en lugar de `conjuntos`, `tabla` (una de las de `GET /reportes`) con los mismos `filtros[clave]`, `orden` y `direccion` que `GET /reportes/{tabla}`, sin paginar. `fecha_inicio` y `fecha_fin` solo son obligatorias si la tabla usa período. Los filtros aplicados quedan en el resumen del Excel, en el encabezado del CSV y del PDF, y el archivo se llama `{tabla}_{inicio}_{fin}[_filtrado].{formato}`. `422` si se envían `tabla` y `conjuntos` juntos, o `filtros`/`orden` sin `tabla`. La auditoría guarda solo las claves de los filtros usados.

## Reportes

`GET /reportes` (administrador): tablas que se pueden consultar. Cada una trae `clave`, `nombre`, `conjunto` (el de `/exportaciones` que la contiene; `paradas` está en `rutas`), `usa_periodo`, `columnas`, `ordenables` (etiquetas de columna) y `filtros` `[{clave, etiqueta, tipo: seleccion|booleano|texto, opciones: [{valor, etiqueta}]}]`.

`GET /reportes/{choferes|camiones|puntos|rutas|paradas|recolecciones|lecturas|combustible|desvios}` (administrador, 60 por minuto): `fecha_inicio` y `fecha_fin` (`Y-m-d`, obligatorias si `usa_periodo`), `filtros[clave]=valor` (solo los declarados por la tabla; booleanos como `1`/`0`), `orden` (una de `ordenables`) y `direccion` (`asc|desc`; las celdas vacías quedan al final), `pagina` y `por_pagina` (por defecto 50, máximo 200). Responde `{data: {clave, nombre, columnas, filas}, meta: {pagina, por_pagina, total, ultima_pagina}}`. Las filas son las mismas del Excel; las fechas van como `Y-m-d` y los instantes en ISO 8601 UTC. El chofer se filtra por ID porque el nombre está cifrado. `422` con filtros, opciones u orden no válidos; `404` si la tabla no existe.

## Importación desde el panel

`POST /importaciones/{choferes|camiones|puntos}/analizar` y `…/confirmar` (administrador, multipart): `archivo` (`.xlsx` o `.csv`, ≤ 5 MB, ≤ 3000 filas), `mapeo` (JSON `{campo: índice de columna | -1}`, opcional), `sector` (solo puntos; por defecto el nombre del archivo si no hay columna de sector) y `geocodificar` (solo al confirmar; máximo 20 consultas a Nominatim a 1 por segundo, el punto queda por revisar).

`analizar` no guarda: devuelve columnas, mapeo, filas con estado (`valida`, `sin_ubicacion`, `duplicada`, `error`) y resumen. `confirmar` guarda solo las válidas; para choferes devuelve `credenciales` una sola vez (contraseña temporal con cambio obligatorio). Los sectores nuevos se crean sin días de recolección.

`GET /importaciones/{choferes|camiones|puntos}/plantilla` (administrador): `.xlsx` vacío (`plantilla_{tipo}.xlsx`). La primera hoja trae solo los encabezados, que `analizar` reconoce sin mapeo manual, y la segunda (`Instrucciones`) dice si cada columna es obligatoria y cómo llenarla. No incluye filas de ejemplo.

`GET /puntos-por-ubicar`, `POST /puntos-por-ubicar/{id}/ubicar` `{latitud, longitud}`, `DELETE /puntos-por-ubicar/{id}`: filas importadas sin coordenadas.

## Rutas para varios choferes

`GET /rutas/multiples/disponibles?fecha_programada=AAAA-MM-DD` (administrador): `{data: {activos, alto, lleno, en_otra_ruta, puntos: [{id, nombre, latitud, longitud, estado_llenado, porcentaje_llenado, lectura_en}], no_disponibles: [{id, nombre, latitud, longitud, motivo}], origenes_gps: [{chofer_id, latitud, longitud}], ultimas_posiciones: [{chofer_id, latitud, longitud, capturado_en}]}}`. `puntos` son los Alto y Lleno que no están en una ruta activa de esa fecha. El panel los reparte entre los choferes elegidos.

`POST /rutas/multiples/previsualizar`: mismo cuerpo que la creación (acepta un camión aún sin chofer, para la vista previa de una sola ruta); no crea nada y devuelve por ruta `chofer_id`, `punto_ids` en orden de visita, `distancia_km`, `duracion_min`, `encoded_polyline` `pendiente_ubicacion` (sin cifras si el chofer debe salir desde su GPS y no hay posición reciente) y `fuente` (`osrm` o respaldo local).

`POST /rutas/multiples`: `{ "fecha_programada", "rutas": [{ "chofer_id", "camion_id", "punto_ids": [], "cantidad"?, "origen"?, "destino"? }] }` (mismo formato que en `/rutas/generar`). Cada camión debe estar asignado a su chofer. Crea todas o ninguna; `409` con un mensaje si un punto ya quedó en otra ruta o dejó de estar en Alto o Lleno. Con `cantidad` (en todas las rutas o en ninguna; igual al largo de `punto_ids`, `422` si no), los puntos enviados deben ser los más llenos disponibles según la regla de `/rutas/generar`; si cambiaron, `409`.

Cada elemento de `rutas` acepta además `criterio` (`llenos` por defecto o `cercanos`) y `manual`, como en `/rutas/generar`. Las listas `manual` se usan tal cual; después, las rutas `cercanos` toman por turnos, en el orden enviado, su punto libre más cercano hasta completar su cantidad, y las `llenos` se reparten los más llenos de lo que queda. `punto_ids` puede omitirse si va `cantidad` (el servidor aplica el criterio); si va en una ruta no manual, debe coincidir con lo que resulte (`409`).

**Un punto nunca está en dos rutas pendientes, planificadas o en curso de la misma fecha**: la generación individual y la múltiple excluyen los ya asignados, verifican dentro de una transacción con bloqueo y la base lo impone con un índice único (`ruta_puntos.fecha_activa`, mantenida por triggers).

## Puntos «en ruta»

Un punto está en ruta si tiene una parada no recolectada en una ruta pendiente, planificada o en curso. `GET /puntos` y `GET /puntos/{id}` incluyen `en_ruta` (`ruta_id`, `estado`, `fecha_programada`, `chofer_id`, `chofer`, `camion_id`, `patente`) o `null`.

Mientras está en ruta, editar, ajustar el nivel (incluida la lectura simulada), desactivar y mover o quitar su sensor responden `409` con «En la ruta #N de (chofer)…». Las lecturas de sensores siguen actualizando el nivel. `GET /chofer/puntos` no entrega los puntos que están en la ruta de otro chofer.

## Acciones masivas sobre puntos

`POST /puntos/masivo` (administrador): `{ "accion", "punto_ids": [..], "sector_id"?, "tipo_punto"?, "desactivar_con_historial"?, "simular"? }`. `accion`: `desactivar`, `reactivar`, `eliminar`, `cambiar_sector` (exige `sector_id` activo) o `cambiar_tipo` (exige `tipo_punto`). Todo ocurre en una transacción y cada cambio queda en la auditoría con `masivo: true`.

Responde `{data: {accion, simulado, aplicados: [ids], desactivados: [ids], omitidos: [{id, nombre, activo, codigo, motivo}]}}`. `codigo`: `en_ruta` (ruta planificada o en curso: excluido de cualquier acción), `con_historial` o `sin_cambios`. Con `simular: true` no modifica nada y sirve para la confirmación.

`eliminar` borra de verdad solo los puntos sin historial: nunca en una ruta (y por tanto sin recolecciones ni desvíos), sin lecturas, sin solicitud asociada y sin sensor vinculado. Con `desactivar_con_historial: true` desactiva los que no se pueden borrar (van en `desactivados`).
