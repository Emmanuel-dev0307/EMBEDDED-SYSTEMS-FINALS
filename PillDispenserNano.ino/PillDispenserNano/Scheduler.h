#pragma once
#include <Arduino.h>

struct Schedule {
  uint8_t  hh;        // 0xFF = empty slot
  uint8_t  mm;
  uint8_t  days;      // bit0 = Sunday ... bit6 = Saturday
  uint8_t  chambers;  // bit0 = chamber 1 ... bit6 = chamber 7
  uint16_t presetId;  // preset id on the website
};

namespace Sched {
  void     begin();
  void     clear();
  bool     set(uint8_t idx, uint8_t hh, uint8_t mm, uint8_t days, uint8_t chambers, uint16_t presetId);
  int8_t   due(uint8_t hh, uint8_t mm, uint8_t dow);   // index or -1
  Schedule get(uint8_t idx);
  uint8_t  loadMode();
  void     saveMode(uint8_t m);
}