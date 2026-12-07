# Medidas de seguridad aplicadas

Resumen verificable por pruebas (`tests/Feature/SeguridadInyeccionTest.php`, `AuditoriaAccesoTest.php`, `SeguridadCuentasTest.php`, `ErroresDeApiTest.php`). El marco general está en `SECURITY.md`.

| Riesgo | Medida |
|---|---|
| Inyección SQL | Todo pasa por Eloquent; las pocas expresiones `*Raw` son constantes o usan parámetros (`?`). Sin concatenar entradas. |
| XSS | La app Flutter dibuja texto, no interpreta HTML. El PDF usa Blade con `{{ }}` (escapado); dompdf sin PHP ni recursos remotos. |
| Asignación masiva | Todos los modelos declaran `#[Fillable]` y los controladores usan `validated()`. |
| Entradas | `FormRequest`/`validate` con tipos, rangos y largos máximos; subida de licencia solo PDF (extensión, MIME y cabecera, 5 MB). |
| Fórmulas en CSV/Excel | `App\Support\CeldaSegura` antepone `'` a textos que empiezan con `= + - @`. |
| Fuerza bruta y abuso | Login: 5 fallos/min por correo+IP y 30/min por IP; límites en cuenta, recuperación, IoT y GPS; tope general de 600/min. |
| CORS | Solo los orígenes de `CORS_ALLOWED_ORIGINS`; sin cookies ni credenciales. |
| Cabeceras | La API envía `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy` y CSP restrictiva; Caddy agrega HSTS y `Permissions-Policy` y quita `Server`. |
| Errores | Respuestas genéricas sin trazas ni SQL; `APP_DEBUG=false` en producción. |
| Secretos | Solo por variables de entorno; ningún secreto en el repositorio. |

Pendiente conocido: CSP del panel sin `script-src` (el build web de Flutter requiere revisarlo en el despliegue). La retención de la traza GPS (`ecoruta:limpiar-gps`) y la auditoría inmutable por trigger ya están implementadas (ver `SECURITY.md`).
