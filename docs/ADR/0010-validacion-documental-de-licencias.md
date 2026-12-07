# ADR-0010: Validación documental de las licencias de conducir

- **Estado:** Aceptada
- **Fecha:** 2026-11-18 (actualizada el 2026-12-07 con lo implementado)
- **Relacionado con:** BE-12, FE-09; Ley 18.290 (Ley de Tránsito), clases de licencia

## Contexto
La clase de licencia declarada por un chofer no tenía respaldo: alguien podría registrar una clase que no tiene y conducir un camión sin habilitación. No se identificó una API pública oficial para consultar licencias en línea.

## Decisión
1. Cada chofer sube **un PDF de su Hoja de Vida del Conductor** (hasta 5 MB, solo PDF). Se guardan su nombre sanitizado y su huella SHA-256 en `choferes` (`licencia_archivo_*`), y el estado de la licencia: `pendiente`, `verificada` o `rechazada`.
2. Un **administrador verifica** el documento: contrasta el PDF, fija la clase de licencia y la marca `verificada`. También puede **rechazarla** con un motivo (se elimina el PDF y se avisa al chofer), **quitar la verificación** (el PDF se conserva) o **destrabar** el documento. Cada acción queda en `audit_logs` y se notifica al chofer (`notificaciones_chofer`).
3. **Reglas que el sistema hace cumplir:** solo un chofer con licencia `verificada` puede recibir una ruta (`CreadorDeRutas::LICENCIA_SIN_VERIFICAR`).
4. Un PDF subido queda **bloqueado**: el chofer no puede reemplazarlo ni borrarlo por su cuenta; debe pedir al administrador habilitar el borrado (`solicitudes_borrado_licencia`).
5. **Almacenamiento:** el contenido del PDF se guarda **cifrado con el cifrado de Laravel (`APP_KEY`) en la base de datos** (tabla `licencias_archivos`, una fila por chofer), no en el disco: el disco de Render es efímero y se borra al reiniciar. Solo el propio chofer (`GET /chofer/licencia/archivo`) y los administradores (`GET /choferes/{id}/licencia/archivo`) pueden leerlo. Los PDF que existieran en el disco se copian a la tabla con la migración `2026_12_07_100000`.

## Alternativas consideradas
- **Solo declarar la clase:** no ofrece ningún respaldo verificable.
- **Integración con el Registro Nacional de Conductores:** sin API pública identificada; fuera de alcance.
- **Disco privado con URL firmadas (propuesta inicial):** no sobrevive a un reinicio de Render. **S3** requeriría otro servicio y credenciales; la base ya está respaldada y cifrar ahí es lo más simple.

## Consecuencias
- Los choferes nuevos quedan `pendiente` hasta cargar y verificar su documento.
- No hay fecha de vencimiento, tabla `licencias_conducir`, ni regla clase ↔ peso del camión: la verificación es manual y la clase la fija el administrador. Eso queda como mejora.
- La base crece con los PDF (hasta ~9 MB por chofer ya cifrados y en base64); `APP_KEY` pasa a ser imprescindible para leerlos: perderla deja los PDF ilegibles.
- Los documentos son datos personales: cifrado, acceso restringido y sin copia en el disco ni en los respaldos de archivos.
