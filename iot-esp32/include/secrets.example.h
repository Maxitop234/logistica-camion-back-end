// Copia este archivo como include/secrets.h y completa los valores.
// include/secrets.h está ignorado por git: nunca subas credenciales reales.
#pragma once

#define WIFI_SSID "nombre-de-la-red"
#define WIFI_PASSWORD "clave-de-la-red"

// Sin barra final. Ejemplos: https://<servicio>.onrender.com · http://192.168.1.50
#define API_URL "https://ejemplo.onrender.com"

// Códigos de la etiqueta del sensor (php artisan iot:generar-etiquetas). Con
// ellos el nodo se anuncia, aparece en «Sensores» del panel y, al aprobarlo,
// retira y guarda solo su token (ver README, "Vinculación").
#define CODIGO_HARDWARE "ECO-0000"
#define CODIGO_VINCULACION "XXXX-XXXX-XXXX"

// Alternativa solo para un banco de pruebas: token fijo en vez de los códigos.
// #define IOT_TOKEN "eco_iot_reemplazar"

// Segundos entre lecturas mientras el servidor no indique el intervalo
// configurado para el sensor.
#define INTERVALO_SEG 300

// HTTPS siempre valida el certificado del servidor con las raíces de
// include/raices_ca.h. Solo para un banco de pruebas sin salida: descomentar
// TEST_ONLY desactiva esa validación. Nunca en un sensor instalado.
// #define TEST_ONLY
