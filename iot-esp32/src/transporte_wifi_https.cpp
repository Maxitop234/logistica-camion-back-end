#include "transporte_wifi_https.h"

#include <Arduino.h>
#include <HTTPClient.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <time.h>

#include "config.h"
#include "credencial.h"
#include "raices_ca.h"
#include "reloj.h"
#include "secrets.h"

#ifndef FIRMWARE_VERSION
#define FIRMWARE_VERSION "0.2.0"
#endif

namespace {

bool esperarYReintentar(int codigo) {
  return codigo < 0 || codigo == 502 || codigo == 503 || codigo == 504;
}

// Pone en hora el reloj por NTP.
void sincronizarHora() {
  configTime(0, 0, "pool.ntp.org", "time.google.com");
  const uint32_t inicio = millis();
  while (!relojEnHora() && millis() - inicio < TIMEOUT_NTP_MS) {
    delay(100);
  }
}

}  // namespace

bool TransporteWifiHttps::conectar() {
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  const uint32_t inicio = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - inicio < TIMEOUT_WIFI_MS) {
    delay(200);
  }
  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("[wifi] sin conexión");
    return false;
  }
  Serial.printf("[wifi] conectado a %s · IP %s · RSSI %d dBm\n", WIFI_SSID,
                WiFi.localIP().toString().c_str(), WiFi.RSSI());
  sincronizarHora();
  if (!relojEnHora()) {
    Serial.println("[ntp] sin hora: HTTPS no podrá validar el certificado");
  }
  return true;
}

int16_t TransporteWifiHttps::senalDbm() const {
  return WiFi.status() == WL_CONNECTED ? static_cast<int16_t>(WiFi.RSSI()) : 0;
}

uint32_t TransporteWifiHttps::intervaloSeg() const { return intervaloGuardado(); }

bool TransporteWifiHttps::autorizar() {
  token_ = tokenGuardado();
  tokenVinculado_ = token_.length() > 0;
  if (tokenVinculado_) {
    return true;
  }

#if defined(CODIGO_HARDWARE) && defined(CODIGO_VINCULACION)
  // Vinculación como en la web: anunciarse con los códigos de la etiqueta y
  // retirar el token una vez que el administrador lo aprueba. Nunca se
  // imprimen el código de vinculación ni el token.
  char cuerpo[256];
  String respuesta;
  snprintf(cuerpo, sizeof(cuerpo),
           "{\"codigo_hardware\":\"%s\",\"codigo_vinculacion\":\"%s\","
           "\"firmware_version\":\"%s\",\"conectividad\":\"wifi\",\"tipo_sensor\":\"hc_sr04\"}",
           CODIGO_HARDWARE, CODIGO_VINCULACION, FIRMWARE_VERSION);
  const int anuncio = post("/api/v1/iot/vinculacion/anunciar", cuerpo, respuesta);
  Serial.printf("[vinculacion] anuncio -> HTTP %d\n", anuncio);

  snprintf(cuerpo, sizeof(cuerpo), "{\"codigo_hardware\":\"%s\",\"codigo_vinculacion\":\"%s\"}",
           CODIGO_HARDWARE, CODIGO_VINCULACION);
  const int estado = post("/api/v1/iot/vinculacion/estado", cuerpo, respuesta);
  if (estado == 200) {
    guardarIntervalo(valorJson(respuesta, "intervalo_lectura_seg"));
    token_ = valorJson(respuesta, "token");
    if (token_.length() > 0) {
      guardarToken(token_);
      tokenVinculado_ = true;
      Serial.println("[vinculacion] sensor aprobado: token guardado");
      return true;
    }
  }
  Serial.println("[vinculacion] pendiente de aprobación (si ya se aprobó, usar «Rotar token»)");
  return false;
#elif defined(IOT_TOKEN)
  token_ = IOT_TOKEN;  // Token fijo (banco de pruebas).
  return true;
#else
#error "Define en secrets.h CODIGO_HARDWARE y CODIGO_VINCULACION (o IOT_TOKEN)."
#endif
}

int TransporteWifiHttps::postUnaVez(const char* ruta, const char* cuerpo, uint32_t timeoutMs,
                                    String& respuesta) {
  const String url = String(API_URL) + ruta;
  const bool https = url.startsWith("https://");

  WiFiClientSecure seguro;
  WiFiClient plano;
  if (https) {
#ifdef TEST_ONLY
    seguro.setInsecure();  // Solo banco de pruebas: no valida el certificado.
#else
    seguro.setCACert(RAICES_CA);
#endif
  }

  HTTPClient http;
  http.setConnectTimeout(static_cast<int32_t>(timeoutMs));
  http.setTimeout(static_cast<uint16_t>(timeoutMs));  // uint16_t: <= 65 s.
  const bool listo = https ? http.begin(seguro, url) : http.begin(plano, url);
  if (!listo) {
    return HTTPC_ERROR_CONNECTION_REFUSED;
  }
  http.addHeader("Content-Type", "application/json");
  http.addHeader("Accept", "application/json");
  if (token_.length() > 0) {
    http.addHeader("Authorization", String("Bearer ") + token_);
  }
  const int codigo = http.POST(String(cuerpo));
  respuesta = codigo > 0 ? http.getString() : String("");
  http.end();
  return codigo;
}

int TransporteWifiHttps::post(const char* ruta, const char* cuerpo, String& respuesta) {
  // HTTPClient no admite timeouts sobre 65 s: para esperar hasta 90 s a que el
  // servidor despierte se reintenta dentro del plazo.
  const uint32_t inicio = millis();
  int codigo = 0;
  for (uint8_t intento = 1; intento <= MAX_INTENTOS_HTTP; intento++) {
    const uint32_t usado = millis() - inicio;
    if (usado >= TIMEOUT_HTTP_MS) {
      break;
    }
    const uint32_t restante = TIMEOUT_HTTP_MS - usado;
    codigo = postUnaVez(ruta, cuerpo,
                        restante < TIMEOUT_INTENTO_MAX_MS ? restante : TIMEOUT_INTENTO_MAX_MS, respuesta);
    if (codigo <= 0) {
      Serial.printf("[http] error %d (%s)\n", codigo, HTTPClient::errorToString(codigo).c_str());
    }
    if (!esperarYReintentar(codigo) || millis() - inicio + PAUSA_REINTENTO_MS >= TIMEOUT_HTTP_MS) {
      break;
    }
    delay(PAUSA_REINTENTO_MS);
  }
  return codigo;
}

ResultadoEnvio TransporteWifiHttps::enviar(const Lectura& l) {
  char cuerpo[256];
  lecturaAJson(l, cuerpo, sizeof(cuerpo));
  String respuesta;
  // Reenviar es seguro: el servidor ignora un `lectura_uuid` repetido.
  const int codigo = post("/api/v1/iot/lecturas", cuerpo, respuesta);
  Serial.printf("[http] %s -> HTTP %d\n", l.uuid, codigo);

  if (codigo == 200 || codigo == 201) {
    guardarIntervalo(valorJson(respuesta, "intervalo_lectura_seg"));
    return ResultadoEnvio::Aceptada;  // 200 = duplicada, ya estaba registrada.
  }
  if (codigo == 422) {
    return ResultadoEnvio::Descartar;
  }
  if (codigo == 401 && tokenVinculado_) {
    olvidarToken();  // Rotado en el panel: se retira de nuevo en el próximo ciclo.
  }
  // Red caída (<0), 401, 403/409 sensor desactivado, 429 límite de envíos, 5xx.
  return ResultadoEnvio::Reintentar;
}

void TransporteWifiHttps::apagar() {
  WiFi.disconnect(true);
  WiFi.mode(WIFI_OFF);
}
