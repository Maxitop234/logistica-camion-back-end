// Respuestas del servidor y credencial del sensor guardadas en NVS: el token
// entregado al aprobarlo en el panel y el intervalo de lectura configurado.
#pragma once

#include <Arduino.h>
#include <stdint.h>

// Valor de texto o número de `clave` en un JSON plano; "" si no está o es null.
String valorJson(const String& json, const char* clave);

String tokenGuardado();
void guardarToken(const String& token);
void olvidarToken();

// 0 si el servidor aún no indicó un intervalo.
uint32_t intervaloGuardado();
// Guarda el intervalo solo si cambió y está en un rango razonable.
void guardarIntervalo(const String& valor);
