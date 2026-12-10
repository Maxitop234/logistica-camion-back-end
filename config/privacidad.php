<?php

/*
|--------------------------------------------------------------------------
| Aviso de privacidad (Ley 21.719, deber de información)
|--------------------------------------------------------------------------
|
| Texto que la app muestra a cada usuario antes de operar. Al cambiar el
| contenido, sube `version`: todos deberán volver a leerlo y acusar recibo.
| El responsable, el contacto y los proveedores se configuran por ambiente; sin contacto, el
| aviso remite al administrador de la plataforma.
|
*/

$responsable = (string) env('PRIVACIDAD_RESPONSABLE', 'Somos Terranova');
$contacto = trim((string) env('PRIVACIDAD_CONTACTO', ''));
$retencionGps = (int) env('GPS_RETENCION_DIAS', 90);
$proveedores = (string) env('PRIVACIDAD_PROVEEDORES', 'Render (API) y Amazon Web Services (base de datos)');
$canal = $contacto !== '' ? "escribiendo a {$contacto}" : 'a través del administrador de la plataforma';

return [
    'version' => (string) env('PRIVACIDAD_VERSION', '2026-12-10'),
    'responsable' => $responsable,
    'contacto' => $contacto !== '' ? $contacto : null,
    'titulo' => 'Aviso de privacidad de EcoRuta',
    'secciones' => [
        [
            'titulo' => 'Quién trata tus datos',
            'texto' => "{$responsable} es responsable de los datos personales que se tratan en EcoRuta, conforme a la Ley 19.628 y la Ley 21.719 sobre protección de datos personales.",
        ],
        [
            'titulo' => 'Qué datos se recolectan',
            'texto' => 'Correo y contraseña de acceso (guardada como hash); nombre, teléfono y RUT (el nombre y el teléfono cifrados, el RUT solo como huella irreversible); clase y documento de tu licencia de conducir (cifrado); la ubicación GPS del teléfono solo mientras tienes una ruta en curso; las recolecciones, cargas de combustible y desvíos registrados en tus rutas; y el registro de accesos (fecha, IP y dispositivo).',
        ],
        [
            'titulo' => 'Para qué se usan',
            'texto' => 'Para planificar y ejecutar las rutas de recolección, verificar la habilitación para conducir, coordinar la flota y calcular indicadores operativos. La ubicación no se recolecta fuera de la jornada ni se usa para evaluar disciplinariamente a una persona (art. 5° del Código del Trabajo).',
        ],
        [
            'titulo' => 'Cuánto tiempo se conservan',
            'texto' => "La traza GPS detallada se borra a los {$retencionGps} días. Los demás datos se conservan mientras exista la relación de trabajo; después, la cuenta puede anonimizarse a tu solicitud. El registro de accesos se conserva como medida de seguridad.",
        ],
        [
            'titulo' => 'Quién más los recibe',
            'texto' => "Los datos se alojan en servidores de {$proveedores}, fuera de Chile. Para mostrar direcciones, la app envía coordenadas (sin tu nombre) al servicio de mapas de OpenStreetMap (Nominatim). No se venden ni se ceden a terceros con otros fines.",
        ],
        [
            'titulo' => 'Tus derechos',
            'texto' => "Puedes acceder a tus datos y descargarlos en formato JSON desde la app (Mis datos), y pedir su rectificación, supresión, oposición o bloqueo {$canal}. Si no recibes respuesta, puedes reclamar ante la Agencia de Protección de Datos Personales.",
        ],
    ],
];
