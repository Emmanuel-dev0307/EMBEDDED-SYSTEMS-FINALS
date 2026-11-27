#pragma once
#include <Arduino.h>

// ---- Pins (match your wiring diagram) ----
#define PIN_ESP_RX      2      // Nano RX  <- ESP TX
#define PIN_ESP_TX      3      // Nano TX  -> ESP RX (through divider)
#define PIN_GATE        9
#define PIN_CAROUSEL    10
#define PIN_BUZZER      A0
#define PIN_PILL        A1
#define PIN_BUTTON      A2     // to GND, INPUT_PULLUP

static const uint8_t IR_PINS[7] = {4, 5, 6, 7, 8, 11, 12};  // chamber 1..7

// ---- Sensor polarity: 1 = sensor outputs LOW when triggered ----
#define IR_ACTIVE_LOW    1
#define PILL_ACTIVE_LOW  1

// ---- Servo tuning ----
#define GATE_CLOSED_DEG   0
#define GATE_OPEN_DEG     90
#define GATE_MOVE_MS      450
#define CAROUSEL_STOP     90    // neutral of the continuous servo (trim if it creeps)
#define CAROUSEL_SPEED    12    // added to STOP; lower = slower/more accurate
                                // use a NEGATIVE number to reverse direction

// ---- Timing ----
#define ALIGN_TIMEOUT_MS  9000
#define PILL_WAIT_MS      3500  // wait for a pill after opening the gate
#define PILL_SETTLE_MS    350   // keep gate open this long after the last pill

// ---- Misc ----
#define LCD_ADDR          0x27  // try 0x3F if the LCD stays blank
#define MAX_SCHEDULES     8
#define LINK_BAUD         9600
#define WIFI_HOLD_MS      3000