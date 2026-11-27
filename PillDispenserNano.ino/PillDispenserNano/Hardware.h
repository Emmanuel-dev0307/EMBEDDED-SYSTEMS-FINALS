#pragma once
#include <Arduino.h>

namespace Hw {
  void    begin();
  uint8_t irMask();                       // bit0 = chamber 1 aligned
  bool    rotateTo(uint8_t ch);           // ch 0..6, false on timeout
  bool    home();                         // rotate to chamber 1
  void    gate(bool open);
  bool    pillBeam();                     // true while beam is interrupted
  uint8_t releaseOne(uint8_t ch);         // pills counted, 255 = carousel fault
  void    beep(uint16_t onMs, uint8_t times = 1, uint16_t offMs = 120);
  void    powerDownServos();
}