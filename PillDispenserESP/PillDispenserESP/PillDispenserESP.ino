#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <WiFiClientSecure.h>
#include <WiFiManager.h>
#include <EEPROM.h>

#define POLL_MS    2000
#define CFG_MAGIC  0x42

struct Cfg {
  uint8_t magic;
  char    url[110];     // e.g. https://yourdomain.com/pilldispenser/device_api.php
  char    key[40];      // must equal DEVICE_KEY in device_api.php
} cfg;

String   stParam = "0:0:0:0";   // last status from the Nano (mode:state:ir:rtc)
String   curHash = "";          // schedule hash already pushed to the Nano
String   events[4];
uint8_t  evCount = 0;
String   rxLine;
bool     wantPortal = false;
bool     netUp = false;
uint32_t tPoll = 0, tNet = 0;

// ---------- config storage ----------
void loadCfg() {
  EEPROM.begin(256);
  EEPROM.get(0, cfg);
  if (cfg.magic != CFG_MAGIC) { memset(&cfg, 0, sizeof(cfg)); cfg.magic = CFG_MAGIC; }
}
void saveCfg() { EEPROM.put(0, cfg); EEPROM.commit(); }

// ---------- Wi-Fi + server settings portal ----------
void runPortal(bool force) {
  WiFiManager wm;
  wm.setDebugOutput(false);                       // Serial is the Nano link!
  WiFiManagerParameter pUrl("url", "Server URL (.../device_api.php)", cfg.url, sizeof(cfg.url) - 1);
  WiFiManagerParameter pKey("key", "Device key", cfg.key, sizeof(cfg.key) - 1);
  wm.addParameter(&pUrl);
  wm.addParameter(&pKey);
  wm.setConfigPortalTimeout(180);
  wm.setConnectTimeout(20);

  if (force) wm.startConfigPortal("PillDispenser-Setup");
  else       wm.autoConnect("PillDispenser-Setup");

  strlcpy(cfg.url, pUrl.getValue(), sizeof(cfg.url));
  strlcpy(cfg.key, pKey.getValue(), sizeof(cfg.key));
  saveCfg();
}

// ---------- Nano -> ESP ----------
void handleNano(String &l) {
  l.trim();
  if (l.startsWith("ST,")) {
    stParam = l.substring(3);
    stParam.replace(',', ':');
  } else if (l.startsWith("DONE,")) {
    if (evCount < 4) {
      String e = l.substring(5);
      e.replace(',', ':');
      events[evCount++] = e;
    }
  } else if (l == "WIFICFG") {
    wantPortal = true;
  }
}

void readNano() {
  while (Serial.available()) {
    char c = Serial.read();
    if (c == '\n') { handleNano(rxLine); rxLine = ""; }
    else if (rxLine.length() < 80) rxLine += c;
  }
}

// ---------- poll the server ----------
int fetch(WiFiClient &c, const String &url, String &body) {
  HTTPClient http;
  http.setTimeout(6000);
  if (!http.begin(c, url)) return -1;
  int code = http.GET();
  if (code == 200) body = http.getString();
  http.end();
  return code;
}

void setNet(bool up) {
  if (up != netUp) { netUp = up; Serial.println(up ? "NET,1" : "NET,0"); }
}

void doPoll() {
  if (WiFi.status() != WL_CONNECTED || strlen(cfg.url) < 8) { setNet(false); return; }

  String u = String(cfg.url) + (strchr(cfg.url, '?') ? "&" : "?");
  u += "action=poll&key=" + String(cfg.key) + "&hash=" + curHash + "&st=" + stParam;
  if (evCount) {
    u += "&done=";
    for (uint8_t i = 0; i < evCount; i++) { if (i) u += "."; u += events[i]; }
  }

  String body;
  int code;
  if (u.startsWith("https")) {
    BearSSL::WiFiClientSecure sc;
    sc.setInsecure();                              // encrypted, certificate not pinned
    sc.setBufferSizes(512, 512);
    code = fetch(sc, u, body);
  } else {
    WiFiClient pc;
    code = fetch(pc, u, body);
  }

  if (code != 200 || !body.startsWith("OK")) { setNet(false); return; }
  setNet(true);
  evCount = 0;                                     // server acknowledged our events

  int pos = body.indexOf('\n') + 1;                // skip the "OK" line
  while (pos > 0 && pos < (int)body.length()) {
    int e = body.indexOf('\n', pos);
    if (e < 0) e = body.length();
    String line = body.substring(pos, e);
    line.trim();
    pos = e + 1;
    if (!line.length()) continue;

    if (line.startsWith("SCHHASH,")) { curHash = line.substring(8); continue; }
    Serial.println(line);
    delay(100);                                    // let the Nano process each line
  }
}

void setup() {
  Serial.begin(9600);                              // link to the Nano
  loadCfg();
  WiFi.mode(WIFI_STA);
  runPortal(false);                                // connects, or opens setup AP if no Wi-Fi saved
}

void loop() {
  readNano();
  if (wantPortal) { wantPortal = false; runPortal(true); }

  uint32_t ms = millis();
  if (ms - tPoll >= POLL_MS) { tPoll = ms; doPoll(); }
  if (ms - tNet >= 10000)    { tNet = ms; Serial.println(netUp ? "NET,1" : "NET,0"); }
  delay(5);
}