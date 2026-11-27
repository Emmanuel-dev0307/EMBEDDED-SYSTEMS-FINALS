#include "Scheduler.h"
#include "Config.h"
#include <EEPROM.h>

#define EE_MAGIC       0xA5
#define EE_MAGIC_ADDR  0
#define EE_MODE_ADDR   1
#define EE_TABLE_ADDR  8

static Schedule table[MAX_SCHEDULES];

static void writeSlot(uint8_t i) {
  EEPROM.put(EE_TABLE_ADDR + i * sizeof(Schedule), table[i]);   // only changed bytes are written
}

void Sched::clear() {
  memset(table, 0xFF, sizeof(table));
  for (uint8_t i = 0; i < MAX_SCHEDULES; i++) writeSlot(i);
}

void Sched::begin() {
  if (EEPROM.read(EE_MAGIC_ADDR) != EE_MAGIC) {
    EEPROM.update(EE_MAGIC_ADDR, EE_MAGIC);
    EEPROM.update(EE_MODE_ADDR, 0);
    clear();
    return;
  }
  for (uint8_t i = 0; i < MAX_SCHEDULES; i++)
    EEPROM.get(EE_TABLE_ADDR + i * sizeof(Schedule), table[i]);
}

bool Sched::set(uint8_t idx, uint8_t hh, uint8_t mm, uint8_t days, uint8_t chambers, uint16_t presetId) {
  if (idx >= MAX_SCHEDULES || hh > 23 || mm > 59) return false;
  table[idx] = {hh, mm, days, chambers, presetId};
  writeSlot(idx);
  return true;
}

int8_t Sched::due(uint8_t hh, uint8_t mm, uint8_t dow) {
  for (uint8_t i = 0; i < MAX_SCHEDULES; i++) {
    const Schedule &s = table[i];
    if (s.hh == 0xFF || !s.chambers) continue;
    if (s.hh == hh && s.mm == mm && (s.days & (1 << dow))) return i;
  }
  return -1;
}

Schedule Sched::get(uint8_t idx) { return table[idx < MAX_SCHEDULES ? idx : 0]; }

uint8_t Sched::loadMode()        { return EEPROM.read(EE_MODE_ADDR); }
void    Sched::saveMode(uint8_t m) { EEPROM.update(EE_MODE_ADDR, m); }