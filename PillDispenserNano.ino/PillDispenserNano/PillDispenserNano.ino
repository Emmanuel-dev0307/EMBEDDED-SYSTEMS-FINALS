#include <Wire.h>
#include <SoftwareSerial.h>
#include <LiquidCrystal_I2C.h>
#include <RTClib.h>
#include "Config.h"
#include "Hardware.h"
#include "Scheduler.h"

// Wire protocol uses numbers: mode 0=AUTO 1=SLEEP 2=MAINT ; state 0=IDLE 1=BUSY 2=FAULT
enum Mode  : uint8_t { MODE_AUTO = 0, MODE_SLEEP = 1, MODE_MAINT = 2 };
enum State : uint8_t { ST_IDLE = 0, ST_BUSY = 1, ST_FAULT = 2 };

SoftwareSerial       esp(PIN_ESP_RX, PIN_ESP_TX);
LiquidCrystal_I2C    lcd(LCD_ADDR, 16, 2);
RTC_DS3231           rtc;

Mode     mode = MODE_AUTO;
State    state = ST_IDLE;
bool     netOk = false;
bool     backlightOn = true;
uint32_t backlightUntil = 0;
int16_t  lastFiredKey = -1;
uint32_t tClock = 0, tStatus = 0;

char     rxBuf[72];
uint8_t  rxLen = 0;
char     lcdMsg[17] = "";
uint32_t lcdMsgUntil = 0;

static const char *MODE_TXT[] = {"AUTO", "SLEEP", "MAINT"};

// ---------- helpers ----------
void lcdRow(uint8_t row, const char *s) {
  char b[17];
  snprintf(b, sizeof(b), "%-16s", s);
  lcd.setCursor(0, row);
  lcd.print(b);
}

void setMsg(const char *s, uint16_t ms) {
  strlcpy(lcdMsg, s, sizeof(lcdMsg));
  lcdMsgUntil = millis() + ms;
  lcdRow(1, lcdMsg);
}

void sendStatus() {
  DateTime n = rtc.now();
  char b[56];
  snprintf(b, sizeof(b), "ST,%u,%u,%u,%04u%02u%02u%02u%02u%02u",
           (unsigned)mode, (unsigned)state, (unsigned)Hw::irMask(),
           (unsigned)n.year(), (unsigned)n.month(), (unsigned)n.day(),
           (unsigned)n.hour(), (unsigned)n.minute(), (unsigned)n.second());
  esp.println(b);
}

void sendDone(uint16_t id, uint8_t ok, uint8_t fail, char src, uint16_t preset) {
  char b[40];
  snprintf(b, sizeof(b), "DONE,%u,%u,%u,%c,%u", id, (unsigned)ok, (unsigned)fail, src, preset);
  esp.println(b);
  sendStatus();
}

void updateLcd() {
  if (mode == MODE_SLEEP && !backlightOn) return;
  DateTime n = rtc.now();
  char l[17];
  snprintf(l, sizeof(l), "%02u:%02u:%02u %s", (unsigned)n.hour(), (unsigned)n.minute(),
           (unsigned)n.second(), MODE_TXT[mode]);
  lcdRow(0, l);

  if (millis() < lcdMsgUntil) return;           // temporary message is showing
  const char *st = (mode == MODE_MAINT) ? "Maint" :
                   (state == ST_BUSY ? "Busy" : (state == ST_FAULT ? "FAULT" : "Ready"));
  snprintf(l, sizeof(l), "%s %s", st, netOk ? "WiFi" : "noNet");
  lcdRow(1, l);
}

void applyMode(Mode m, bool persist) {
  Mode prev = mode;
  mode = m;
  if (persist) Sched::saveMode(m == MODE_MAINT ? MODE_AUTO : m);   // never boot into MAINT

  if (m == MODE_SLEEP) {
    Hw::powerDownServos();
    lcd.noBacklight();
    backlightOn = false;
  } else {
    lcd.backlight();
    backlightOn = true;
    if (m == MODE_MAINT) {
      Hw::beep(80, 2);
    } else if (prev != MODE_AUTO) {              // coming back to AUTO: re-home
      state = ST_BUSY; updateLcd();
      state = Hw::home() ? ST_IDLE : ST_FAULT;
    }
  }
  sendStatus();
}

// ---------- dispensing ----------
void dispenseMask(uint8_t mask, uint8_t &okMask, uint8_t &failMask) {
  okMask = 0; failMask = 0;
  state = ST_BUSY;
  for (uint8_t ch = 0; ch < 7; ch++) {
    if (!(mask & (1 << ch))) continue;
    char m[17];
    snprintf(m, sizeof(m), "Chamber %u", ch + 1);
    setMsg(m, 60000);
    sendStatus();

    uint8_t n = Hw::releaseOne(ch);
    if (n == 255) {                              // carousel fault: abort the rest
      failMask |= (mask & ~okMask);
      state = ST_FAULT;
      break;
    } else if (n == 0) {
      failMask |= (1 << ch);                     // empty or jammed
    } else {
      okMask |= (1 << ch);
    }
  }
  if (state != ST_FAULT) state = ST_IDLE;
  lcdMsgUntil = 0;
  if (failMask) Hw::beep(120, 4); else Hw::beep(700, 1);   // pickup alert
}

void runSchedule(int8_t idx) {
  Schedule s = Sched::get(idx);
  Hw::beep(150, 3);                               // reminder before dispensing
  uint8_t ok, fail;
  dispenseMask(s.chambers, ok, fail);
  sendDone(0, ok, fail, 'S', s.presetId);
}

// ---------- maintenance ----------
static long nextInt() {
  char *t = strtok(NULL, ",");
  return t ? atol(t) : 0;
}

void maintCommand() {
  if (mode != MODE_MAINT) return;
  char *sub = strtok(NULL, ",");
  if (!sub) return;
  bool ok = true;
  state = ST_BUSY;
  if      (!strcmp(sub, "HOME"))  ok = Hw::home();
  else if (!strcmp(sub, "GOTO"))  { long n = nextInt(); ok = (n >= 1 && n <= 7) && Hw::rotateTo(n - 1); }
  else if (!strcmp(sub, "GATE"))  Hw::gate(nextInt() == 1);
  else if (!strcmp(sub, "BEEP"))  Hw::beep(200, 2);
  state = ok ? ST_IDLE : ST_FAULT;
  sendStatus();
}

// ---------- serial protocol from the ESP-01 ----------
void handleLine(char *line) {
  char *cmd = strtok(line, ",");
  if (!cmd) return;

  if (!strcmp(cmd, "TIME")) {
    long y = nextInt(), mo = nextInt(), d = nextInt(), h = nextInt(), mi = nextInt(), s = nextInt();
    if (y >= 2024) rtc.adjust(DateTime(y, mo, d, h, mi, s));
  }
  else if (!strcmp(cmd, "MODE")) {
    long m = nextInt();
    if (m >= 0 && m <= 2 && (Mode)m != mode) applyMode((Mode)m, true);
  }
  else if (!strcmp(cmd, "DISP")) {
    uint16_t id = nextInt();
    uint8_t mask = nextInt();
    if (mode != MODE_AUTO || state != ST_IDLE) {
      sendDone(id, 0, mask, 'W', 0);             // rejected: asleep / busy / fault
    } else {
      uint8_t ok, fail;
      dispenseMask(mask, ok, fail);
      sendDone(id, ok, fail, 'W', 0);
    }
  }
  else if (!strcmp(cmd, "SCHB")) { Sched::clear(); }
  else if (!strcmp(cmd, "SCH")) {
    uint8_t idx = nextInt(), hh = nextInt(), mm = nextInt(), days = nextInt(), ch = nextInt();
    uint16_t pid = nextInt();
    Sched::set(idx, hh, mm, days, ch, pid);
  }
  else if (!strcmp(cmd, "MC"))  { maintCommand(); }
  else if (!strcmp(cmd, "NET")) { netOk = (nextInt() == 1); }
}

void readEsp() {
  while (esp.available()) {
    char c = esp.read();
    if (c == '\n') {
      rxBuf[rxLen] = 0;
      if (rxLen) handleLine(rxBuf);
      rxLen = 0;
    } else if (c != '\r') {
      if (rxLen < sizeof(rxBuf) - 1) rxBuf[rxLen++] = c; else rxLen = 0;
    }
  }
}

// ---------- button: short = wake LCD, long = Wi-Fi setup ----------
void handleButton() {
  static bool down = false, longSent = false;
  static uint32_t t0 = 0;
  bool pressed = (digitalRead(PIN_BUTTON) == LOW);

  if (pressed && !down) { down = true; longSent = false; t0 = millis(); }
  if (pressed && down && !longSent && millis() - t0 >= WIFI_HOLD_MS) {
    longSent = true;
    esp.println(F("WIFICFG"));
    setMsg("WiFi setup AP", 8000);
    Hw::beep(100, 2);
  }
  if (!pressed && down) {
    down = false;
    if (!longSent && millis() - t0 > 40) {       // short press
      lcd.backlight(); backlightOn = true;
      backlightUntil = millis() + 10000;
    }
  }
}

// ---------- once-per-second tick ----------
void tick() {
  DateTime n = rtc.now();

  if (mode == MODE_SLEEP && backlightOn && millis() > backlightUntil) {
    lcd.noBacklight(); backlightOn = false;
  }

  // schedule check (once per minute)
  int8_t idx = Sched::due(n.hour(), n.minute(), n.dayOfTheWeek());
  int16_t key = n.dayOfTheWeek() * 1440 + n.hour() * 60 + n.minute();
  if (idx >= 0 && key != lastFiredKey) {
    lastFiredKey = key;
    if (mode == MODE_AUTO) {
      if (state == ST_IDLE) runSchedule(idx);
      else sendDone(0, 0, Sched::get(idx).chambers, 'S', Sched::get(idx).presetId);  // fault
    }                                             // SLEEP / MAINT: skipped on purpose
  }

  // auto-recover from a carousel fault once a minute
  if (mode == MODE_AUTO && state == ST_FAULT && n.second() == 0) {
    state = Hw::home() ? ST_IDLE : ST_FAULT;
  }

  updateLcd();
}

void setup() {
  esp.begin(LINK_BAUD);
  Wire.begin();
  lcd.init();
  lcd.backlight();
  lcdRow(0, "AUTO PILL DISP.");
  lcdRow(1, "Starting...");

  pinMode(PIN_BUTTON, INPUT_PULLUP);
  Hw::begin();
  Sched::begin();

  if (!rtc.begin()) { lcdRow(1, "RTC NOT FOUND"); delay(2000); }

  uint8_t m = Sched::loadMode();
  mode = (m <= 1) ? (Mode)m : MODE_AUTO;
  if (mode == MODE_SLEEP) {
    applyMode(MODE_SLEEP, false);
  } else {
    state = Hw::home() ? ST_IDLE : ST_FAULT;
  }
  sendStatus();
}

void loop() {
  readEsp();
  handleButton();
  uint32_t ms = millis();
  if (ms - tClock  >= 1000) { tClock  = ms; tick(); }
  if (ms - tStatus >= 2000) { tStatus = ms; sendStatus(); }
}