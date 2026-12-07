# BE-20 · Sección Reportes: tablas con filtros, Excel e importación

| Campo | Valor |
|---|---|
| Estado | Hecha |
| Prioridad | P1 |
| Responsable sugerido | Maximiliano |
| Depende de | Exportaciones e importación desde el panel (ya implementadas) |
| Origen | Pedido del panel de administración: ver los datos de las tablas con filtros, descargarlos y cargar planillas |

## Objetivo
Una sección **Reportes** en el panel del administrador donde se ve cada tabla de la exportación página por página, con filtros y orden; se descarga a Excel exactamente lo filtrado y se importan planillas con plantilla.

## Alcance
- Reutiliza el catálogo de `GET /exportaciones` (mismas columnas, sin RUT ni teléfonos) y la importación en dos pasos de `/importaciones/{tipo}`.
- Tablas: choferes, camiones, puntos, rutas, paradas, recolecciones, lecturas, combustible y desvíos. Los conjuntos agregados (contenedores, rendimiento, KPI) siguen solo en la exportación.
- Fuera de alcance por ahora: importar tablas distintas de choferes, camiones y puntos.

## Fases
1. [x] Cada listado del catálogo es una consulta (`ConjuntoTabular::consulta()`) más el formato de su fila; la exportación no cambia.
2. [x] `GET /reportes` y `GET /reportes/{tabla}` con filtros, orden y paginación en la base de datos (`docs/API.md` § Reportes).
3. [x] `GET /exportaciones` acepta los mismos filtros y orden para descargar lo que se ve.
4. [x] `GET /importaciones/{tipo}/plantilla` entrega un `.xlsx` vacío con los encabezados esperados.
5. [x] Front: sección Reportes en `admin_shell_screen.dart` (`lib/features/reportes/` del cliente Flutter).

## Criterios de aceptación
- [x] Leer una tabla completa o página por página da las mismas filas, en el mismo orden.
- [x] Los filtros se aplican en SQL; el chofer se filtra por ID (el nombre está cifrado) y la búsqueda de texto no acepta comodines del usuario.
- [x] Filtros, columnas de orden y tablas desconocidas responden `422` o `404`; el chofer recibe `403`.
- [x] El Excel descargado con filtros coincide con la vista.
- [x] La plantilla de cada tipo se importa sin cambios de mapeo.

## Pruebas
`tests/Feature/ConjuntosDeReporteTest.php`, `tests/Feature/ExportacionesTest.php` y `tests/Feature/PlantillaDeImportacionTest.php`.

## Archivos
`app/Services/Exportaciones/Conjuntos/`, `app/Services/Exportaciones/CatalogoDeConjuntos.php`, `app/Services/Reportes/ConsultorDeReportes.php`, `app/Http/Controllers/Api/V1/ReporteController.php`, `app/Http/Requests/Reportes/`, `app/Services/Importaciones/PlantillaDeImportacion.php`.
