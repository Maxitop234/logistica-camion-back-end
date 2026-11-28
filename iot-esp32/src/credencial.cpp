#include "credencial.h"

#include <Preferences.h>

#include "config.h"

namespace {

constexpr const char* NVS_ESPACIO = "ecoruta";
constexpr const char* NVS_TOKEN = "token";
constexpr const char* NVS_INTERVALO = "intervalo";

}  // namespace

String valorJson(const String& json, const char* clave) {
  const String marca = String("\"") + clave + "\":";
  int i = json.indexOf(marca);
  if (i < 0) {
    return "";
  }
  i += marca.length();
  while (i < static_cast<int>(json.length()) && json[i] == ' ') {
    i++;
  }
  if (i >= static_cast<int>(json.length())) {
    return "";
  }
  if (json[i] == '"') {
    const int fin = json.indexOf('"', i + 1);
    return fin < 0 ? String("") : json.substring(i + 1, fin);
  }
  int fin = i;
  while (fin < static_cast<int>(json.length()) && isDigit(json[fin])) {
    fin++;
  }
  return json.substring(i, fin);
}

String tokenGuardado() {
  Preferences prefs;
  String token;
  if (prefs.begin(NVS_ESPACIO, true)) {
    token = prefs.getString(NVS_TOKEN, "");
    prefs.end();
  }
  return token;
}

void guardarToken(const String& token) {
  Preferences prefs;
  if (prefs.begin(NVS_ESPACIO, false)) {
    prefs.putString(NVS_TOKEN, token);
    prefs.end();
  }
}

void olvidarToken() {
  Preferences prefs;
  if (prefs.begin(NVS_ESPACIO, false)) {
    prefs.remove(NVS_TOKEN);
    prefs.end();
  }
}

uint32_t intervaloGuardado() {
  Preferences prefs;
  uint32_t intervalo = 0;
  if (prefs.begin(NVS_ESPACIO, true)) {
    intervalo = prefs.getUInt(NVS_INTERVALO, 0);
    prefs.end();
  }
  return intervalo;
}

void guardarIntervalo(const String& valor) {
  const long segundos = valor.toInt();
  if (segundos < INTERVALO_MINIMO_SEG || segundos > INTERVALO_MAXIMO_SEG ||
      static_cast<uint32_t>(segundos) == intervaloGuardado()) {
    return;
  }
  Preferences prefs;
  if (prefs.begin(NVS_ESPACIO, false)) {
    prefs.putUInt(NVS_INTERVALO, static_cast<uint32_t>(segundos));
    prefs.end();
  }
}
