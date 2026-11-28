// Transporte por Wi-Fi + HTTPS (HTTP si API_URL empieza con http://).
#pragma once

#include <Arduino.h>

#include "transporte.h"

class TransporteWifiHttps : public Transporte {
 public:
  bool conectar() override;
  bool autorizar() override;
  int16_t senalDbm() const override;
  uint32_t intervaloSeg() const override;
  ResultadoEnvio enviar(const Lectura& lectura) override;
  void apagar() override;
  const char* nombre() const override { return "Wi-Fi + HTTPS"; }

 private:
  // Un intento de POST a `ruta` que espera a lo sumo `timeoutMs`. Devuelve el
  // código HTTP o un error negativo de HTTPClient; `respuesta` recibe el cuerpo.
  int postUnaVez(const char* ruta, const char* cuerpo, uint32_t timeoutMs, String& respuesta);

  // POST con reintentos mientras el servidor despierta.
  int post(const char* ruta, const char* cuerpo, String& respuesta);

  String token_;
  // El token se retiró por vinculación (se puede volver a pedir si lo rechazan).
  bool tokenVinculado_ = false;
};
