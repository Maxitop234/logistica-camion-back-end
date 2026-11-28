# Cómo cargar los sectores y puntos reales

Los archivos de la empresa **no se guardan en el repositorio**.

## 1. Sectores desde la planilla Excel

La planilla de georreferenciación trae los sectores, su periodicidad semanal, los puntos esperados y un enlace a una lista de Google Maps por sector. **No trae coordenadas**.

```bash
# El archivo debe estar accesible para PHP (con Sail o Docker, cópialo con `docker cp`).
php artisan sectores:importar-planilla /tmp/planilla.xlsx --dry-run   # revisar
php artisan sectores:importar-planilla /tmp/planilla.xlsx             # guardar
```

- Ambiente real: no se asignan días; los define el administrador. Con `--con-dias` se toman los marcados en la planilla (solo para sectores sin días).
- Demostración: los sectores sin días reciben los marcados o un reparto según la periodicidad.
- Los días que ya existen nunca se sobrescriben.

## 2. Puntos desde Google Takeout

Las listas no se extraen automáticamente desde Google Maps (va contra sus términos de uso). La cuenta dueña de las listas las exporta así:

1. En <https://takeout.google.com> elegir solo **Guardado** («Saved») y crear la exportación.
2. El archivo descargado trae un CSV por lista, con las columnas `Title`, `Note`, `URL` y `Comment`.
3. En el panel: **Mapa → Importar puntos**, un CSV a la vez. En «Sector» escribir el nombre del sector tal como aparece en el panel (si se deja vacío se usa el nombre del archivo y, si no coincide con ninguno, se crea un sector nuevo).
4. Revisar la vista previa y confirmar.

Las coordenadas se leen de la URL (`/search/lat,lng`, `@lat,lng`, `?q=lat,lng`, `!3d…!4d…`) o de un título del tipo `-38.7,-72.6`. Muchas URL de lugares guardados no las incluyen: esas filas quedan **Sin ubicación** (se ubican en el mapa con «Ubicar»), o se pueden buscar con la casilla de geocodificación (20 por vez, quedan «por revisar»).

## 3. Qué pasa con los niveles

- Ambiente real: los puntos quedan **sin medición** hasta una lectura o un ajuste manual.
- Demostración: al importar, los puntos de ejemplo se desactivan, los importados reciben niveles aleatorios y los sensores simulados se mueven a ellos. Después conviene ejecutar `php artisan ecoruta:generar-historial --meses=3`.
