# ADR-0005: OpenStreetMap y OSRM en lugar de Google Maps Platform

- **Estado:** Aceptada
- **Fecha:** 2026-11-18
- **Reemplaza a:** la elección inicial de Google Maps Platform
- **Relacionado con:** BE-10, FE-01, FE-11; ADR-0005 del front-end

## Contexto
- El diseño inicial eligió Google Maps Platform. En la práctica, el mapa del panel quedó **simulado** (un dibujo esquemático) porque no se configuró la API key ni la facturación.
- **OpenStreetMap** es gratuito, tiene datos de Temuco y no tiene cuota.
- OSM se había descartado porque había que instalar y mantener un motor de ruteo propio. Hoy OSRM corre en un contenedor Docker con un extracto recortado de la zona.

## Decisión
1. **Mapa en los clientes:** teselas de OpenStreetMap con `flutter_map`, con la atribución "© OpenStreetMap contributors" visible.
2. **Ruteo:** **OSRM** (perfil `car`), cuya URL se configura con `OSRM_BASE_URL`. El ambiente actual usa el servidor público `https://router.project-osrm.org` (sin garantías; basta para la demostración). El servidor propio con un extracto de Geofabrik recortado a Temuco–Padre Las Casas queda como mejora ([`RUTEO_PROPIO_FUTURO.md`](../RUTEO_PROPIO_FUTURO.md)). Se usa `/trip` solo para proponer el orden y `/route` (con `continue_straight`) para el trazado (`polyline`); al iniciar la ruta el orden se mejora con vecino más cercano y 2-opt/Or-opt sobre la matriz `/table`.
3. **Modo degradado:** si OSRM falla o tarda más que `RUTEO_TIMEOUT_SEGUNDOS`, se ordena por vecino más cercano en línea recta y se marca `modo_calculo = "proximidad"`.
4. El acceso a OSRM está en `OsmRouteOptimizerService` y `App\Services\Rutas\*`; `RUTEO_DRIVER=proximidad` fuerza el modo degradado.

## Alternativas consideradas
- **Google Maps Platform:** mejor cartografía y tráfico en vivo, pero requiere cuenta de facturación y API key, que nunca se configuraron.
- **API pública de OSRM (`router.project-osrm.org`):** es un servidor de demostración, sin garantías ni uso intensivo permitido. Es lo que usa hoy el ambiente de la demostración; para operar de verdad hay que pasar a un servidor propio.
- **OpenRouteService o GraphHopper alojados:** tienen planes gratuitos con cuota y requieren API key. Son una alternativa si el servidor no soporta OSRM.

## Consecuencias
- Costo de licencias $0; el mapa y las rutas funcionan con datos reales.
- Sin tráfico en tiempo real: las horas estimadas son de flujo libre. KPI-05 lo absorbe con su tolerancia, y la desviación medida sirve para calibrar.
- Hay que cumplir la política de uso de `tile.openstreetmap.org` (User-Agent identificable, sin descargas masivas). Para producción con más usuarios, evaluar un proveedor de teselas o un servidor propio.
- El OSRM público limita las consultas (máximo 100 coordenadas por `/trip` y `/table`) y no distingue calles solo-bus.
