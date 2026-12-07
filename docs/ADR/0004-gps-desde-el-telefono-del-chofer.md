# ADR-0004: Rastreo GPS desde el teléfono del chofer

- **Estado:** Aceptada
- **Fecha:** 2026-10-24 (ratificada el 2026-11-18)
- **Relacionado con:** BE-07, BE-08, FE-03, FE-07

## Contexto
Los dos camiones de Somos Terranova son **arrendados**. La arrendadora no autoriza instalar dispositivos ni leer el puerto OBD2, así que no hay datos de combustible ni de estado del motor. Aun así, la demo debe mostrar posiciones reales y el panel necesita una **sección de administración de GPS**.

## Decisión
- La posición del camión será la del **teléfono del chofer**, capturada por la app Flutter (`geolocator`) cada 10–15 s **solo mientras la ruta está `en_curso`**.
- Cada ping (`POST /gps/ping`) lleva un `ping_uuid` (idempotente), la ruta, las coordenadas, la velocidad y la precisión; se guarda en `telemetria_gps` asociado a la ruta, el camión y el chofer, y la última posición queda en `camiones`. No hay una tabla de teléfonos: el teléfono se identifica por el chofer con sesión.
- El panel muestra la flota en vivo con `GET /gps/flota` y la traza de cada ruta. La traza se conserva `GPS_RETENCION_DIAS` días (`ecoruta:limpiar-gps`).

## Alternativas consideradas
- **GPS dedicado o lector OBD2 en el camión:** requiere autorización de la arrendadora y costo de hardware. Es la mejora natural si la empresa compra camiones.
- **Plataforma comercial de telemetría:** resuelve el rastreo, pero no la generación de rutas según el llenado.

## Consecuencias
- La calidad del dato depende del teléfono: permisos, ahorro de batería, precisión; la app avisa cuando el GPS está apagado.
- No hay métricas de combustible: el ahorro se mide en kilómetros y visitas evitadas (KPI-06).
- Privacidad: el rastreo se limita a la jornada, y la API rechaza los pings fuera de una ruta en curso.
