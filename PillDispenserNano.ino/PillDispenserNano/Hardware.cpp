#include "Hardware.h"
#include "Config.h"
#include <Servo.h>

static Servo gateServo;
static Servo carouselServo;

static bool irRaw(uint8_t ch) {
  bool v = digitalRead(IR_PINS[ch]);
  return IR_ACTIVE_LOW ? !v : v;
}

static bool irStable(uint8_t ch) {
  if (!irRaw(ch)) return false;
  delay(5);
  return irRaw(ch);
}

void Hw::begin() {
  for (uint8_t i = 0; i < 7; i++) pinMode(IR_PINS[i], INPUT);
  pinMode(PIN_PILL, INPUT);
  pinMode(PIN_BUZZER, OUTPUT);
  digitalWrite(PIN_BUZZER, LOW);
  gate(false);
}

uint8_t Hw::irMask() {
  uint8_t m = 0;
  for (uint8_t i = 0; i < 7; i++) if (irRaw(i)) m |= (1 << i);
  return m;
}

bool Hw::rotateTo(uint8_t ch) {
  if (ch > 6) return false;
  if (irStable(ch)) return true;                // already aligned

  carouselServo.attach(PIN_CAROUSEL);
  carouselServo.write(CAROUSEL_STOP + CAROUSEL_SPEED);

  bool ok = false;
  uint32_t t0 = millis();
  while (millis() - t0 < ALIGN_TIMEOUT_MS) {
    if (irStable(ch)) { ok = true; break; }
  }
  carouselServo.write(CAROUSEL_STOP);
  delay(150);
  carouselServo.detach();                       // no creeping/jitter when idle
  return ok;
}

bool Hw::home() {
  gate(false);
  return rotateTo(0);
}

void Hw::gate(bool open) {
  if (!gateServo.attached()) gateServo.attach(PIN_GATE);
  gateServo.write(open ? GATE_OPEN_DEG : GATE_CLOSED_DEG);
  delay(GATE_MOVE_MS);
}

bool Hw::pillBeam() {
  bool v = digitalRead(PIN_PILL);
  return PILL_ACTIVE_LOW ? !v : v;
}

uint8_t Hw::releaseOne(uint8_t ch) {
  if (!rotateTo(ch)) return 255;

  uint8_t count = 0;
  for (uint8_t attempt = 0; attempt < 2 && count == 0; attempt++) {
    gate(true);
    uint32_t deadline = millis() + PILL_WAIT_MS;
    bool prev = pillBeam();
    while ((int32_t)(millis() - deadline) < 0) {
      bool now = pillBeam();
      if (now && !prev) {                       // new pill crossed the beam
        count++;
        deadline = millis() + PILL_SETTLE_MS;   // wait briefly for extras
      }
      prev = now;
      delay(2);
    }
    gate(false);
    if (count == 0) delay(300);                 // retry once if nothing fell
  }
  return count;
}

void Hw::beep(uint16_t onMs, uint8_t times, uint16_t offMs) {
  for (uint8_t i = 0; i < times; i++) {
    digitalWrite(PIN_BUZZER, HIGH);
    delay(onMs);
    digitalWrite(PIN_BUZZER, LOW);
    if (i + 1 < times) delay(offMs);
  }
}

void Hw::powerDownServos() {
  gate(false);
  gateServo.detach();
  carouselServo.detach();
}