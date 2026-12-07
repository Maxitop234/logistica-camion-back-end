# ADR-0009: KPI definidos como resultado contra una meta

- **Estado:** Aceptada
- **Fecha:** 2026-11-18
- **Reemplaza a:** la definición inicial de KPI-01 a KPI-06 (promedios y conteos) y, en su versión vigente, a la tabla de seis KPI de 2026-11-18
- **Relacionado con:** BE-13, BE-14, FE-10

## Contexto
Los seis indicadores iniciales eran **métricas**, no KPI: "tiempo de ruta" o "tiempo promedio de ruta" describen un valor, pero no dicen si es bueno o malo. Un KPI compara un resultado con un estándar o meta. Varios objetivos estaban además "a definir con la empresa".

## Decisión
Cada KPI compara un **resultado con una meta** y entrega valor, meta, semáforo (cumple / no cumple) y su fórmula. Los seis KPI iniciales (proporciones de tiempos y paradas) se reemplazaron durante la implementación por **doce KPI** en cinco categorías, calculados por `App\Services\KpiCalculatorService` y servidos por `GET /kpis/dashboard`:

| ID | Categoría | KPI | Meta inicial |
|---|---|---|---|
| KPI-01 | Costos | Costo operativo por punto vaciado | ≤ $12.000 / punto |
| KPI-02 | Costos | Ahorro frente a la ruta fija | ≥ 25 % de visitas evitadas |
| KPI-03 | Costos | Uso de la flota arrendada | ≥ 75 % de horas arrendadas |
| KPI-04 | Nivel de servicio | Efectividad de las visitas | ≥ 85 % visitas útiles |
| KPI-05 | Nivel de servicio | Riesgo de desborde | ≥ 90 % vaciados en ≤ 12 h |
| KPI-06 | Nivel de servicio | Dimensionamiento de contenedores | ≥ 80 % bien dimensionados |
| KPI-07 | Operación | Cumplimiento de la planificación | ≥ 85 % de confiabilidad |
| KPI-08 | Operación | Confiabilidad de datos de sensores | ≥ 90 % puntos con dato confiable |
| KPI-09 | Operación | Flota necesaria para mañana (proyección) | Acierto de proyección > 85 % |
| KPI-10 | Choferes | Índice de desempeño del chofer | ≥ 80 pts promedio |
| KPI-11 | Choferes | Costo extra atribuible a la conducción | ≤ $15.000 en el período |
| KPI-12 | Costos | Rendimiento real de combustible (km/L) | Rendimiento de referencia |

Las fórmulas exactas viajan en cada KPI (`formula`) y están en el servicio. Los parámetros editables por el administrador (precio del combustible, horas de jornada, umbral de visita útil, límite de velocidad, rendimiento y arriendo de referencia) se guardan en `parametros_operativos` (`GET/PUT /kpis/parametros`). El costo usa las cargas de combustible y los arriendos por período registrados (`cargas_combustible`, `camion_arriendos`); sin esos datos, el KPI lo informa en lugar de inventarlos.

**Línea base de KPI-02:** las visitas que habría hecho la ruta fija (puntos de los sectores programados). En el piloto casi todos los puntos entran por calendario (ADR-0013), así que KPI-04 muestra cuántas de esas visitas eran innecesarias.

Reglas:
- Si el denominador es 0, el KPI se informa como "sin datos" (`null`), nunca como 0 % ni como 100 %.
- Las metas son **propuestas iniciales** que se validan con Somos Terranova y se ajustan tras una línea base; hoy están en el código del servicio y los parámetros que las alimentan se editan en `parametros_operativos`.
- Los KPI se pueden filtrar por chofer o camión, pero se usan para gestionar la operación, no para sancionar (art. 5° del Código del Trabajo).

## Alternativas consideradas
- **Mantener promedios y conteos:** no permiten saber si la operación cumple o no.
- **KPI de combustible o costo por km:** no hay datos (camiones arrendados, sin OBD2).

## Consecuencias
- La app del chofer pide el **nivel observado** al registrar la recolección (para KPI-04).
- El tablero del front (FE-10) muestra los doce KPI con su meta y semáforo.
