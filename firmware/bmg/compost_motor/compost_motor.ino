// =====================================================================
// compost_motor.ino — SYNAPSE BMG motor-enabled controller (ESP32-S3)
//
// Core 1 (setup/loop)  — sole owner of motor GPIOs (4/5/6), DS3231 RTC
//                        (I2C 8/9), 5-second safety countdown, and
//                        scheduled/manual rotation state machine.
// Core 0 (networkTask) — sole owner of Wi-Fi, NTP, and SYNAPSE HTTP API:
//   GET  /api/v1/devices/bmg/schedule
//   GET  /api/v1/devices/bmg/commands
//   POST /api/v1/devices/bmg/commands/ack
//   POST /api/v1/devices/bmg/heartbeat
//   POST /api/v1/devices/bmg/runs
//
// Serial Monitor (115200): 'i' status, 'x' local stop (no serial start).
// =====================================================================
#include <Arduino.h>
#include <esp_arduino_version.h>
#include <Wire.h>
#include <RTClib.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <Preferences.h>
#include <ArduinoJson.h>
#include <driver/gpio.h>
#include <esp_mac.h>
#include <mbedtls/sha256.h>
#include <time.h>
#include <sys/time.h>
#include "motor_policy.h"
#include "device_config.h"  // Private generated header; never commit.

#if ESP_ARDUINO_VERSION_MAJOR != 3 || ESP_ARDUINO_VERSION_MINOR != 3 || ESP_ARDUINO_VERSION_PATCH != 3
#error "Use Espressif Arduino ESP32 core 3.3.3"
#endif

#if ARDUINOJSON_VERSION_MAJOR != 7 || ARDUINOJSON_VERSION_MINOR != 4 || ARDUINOJSON_VERSION_REVISION != 2
#error "Install ArduinoJson 7.4.2"
#endif

namespace {
constexpr const char *FIRMWARE_VERSION = "bmg-motor-1.0.0";
constexpr const char *API_PATH = "/api/v1/devices/bmg";

// Hardware pins (ESP32-S3)
constexpr uint8_t I2C_SDA_PIN  = 8;
constexpr uint8_t I2C_SCL_PIN  = 9;
constexpr uint8_t MOTOR_IN1    = 4;
constexpr uint8_t MOTOR_IN2    = 5;
constexpr uint8_t MOTOR_ENABLE = 6;

// Motor & safety timing
constexpr uint8_t  DEFAULT_PWM       = 180;    // used when schedule/command pwm is null
constexpr uint8_t  DEFAULT_ROTATIONS = 7;
constexpr uint8_t  MAX_SLOTS         = 8;
constexpr uint32_t START_DELAY_MS    = 5000UL; // 5-second safety countdown before ANY run
constexpr uint32_t TURN_ON_MS        = 1200UL; // continuous drive duration per rotation (no pause between turns)
constexpr uint32_t SLOT_CATCHUP_MIN  = 5UL;
constexpr uint32_t MANILA_OFFSET_S   = 8UL * 3600UL;
constexpr uint32_t MIN_VALID_EPOCH   = 1700000000UL;

// Network cadence
constexpr uint32_t WIFI_CONNECT_MS   = 15000UL;
constexpr uint32_t WIFI_BACKOFF_MS   = 20000UL;
constexpr uint32_t HTTP_TIMEOUT_MS   = 5000UL;
constexpr size_t   MAX_BODY          = 16384;
constexpr uint32_t CMD_POLL_RUN_MS   = 1200UL; // fast polling while running so stop lands quickly
constexpr uint32_t CMD_POLL_IDLE_MS  = 2500UL;
constexpr uint32_t HEARTBEAT_MS      = 60000UL;
constexpr uint32_t SCHEDULE_POLL_MS  = 60000UL;
constexpr uint32_t RTC_CHECK_MS      = 30000UL;
constexpr uint32_t RUN_RETRY_MS      = 15000UL;
constexpr int32_t  RTC_DRIFT_S       = 5;
constexpr uint8_t  MAX_PENDING_RUNS  = 8;
constexpr size_t   MAX_CMD_BATCH     = 20;

enum class MotorState : uint8_t { IDLE, COUNTDOWN, TURNING };
enum class CmdKind : uint8_t { RUN_NOW, STOP };

struct ScheduleCfg {
  uint32_t version;
  bool     enabled;
  uint8_t  count;
  uint16_t slotMin[MAX_SLOTS];
  uint16_t rotations;
  uint8_t  pwm;
};

struct CoreCmd {
  uint64_t id;
  CmdKind  kind;
  uint16_t rotations;
  uint8_t  pwm;
};

struct CmdAckEvt {
  uint64_t id;
  bool     accepted;
  char     message[96];
};

struct RunReportEvt {
  char     uid[48];
  char     motorState[16]; // turned_normal | interrupted | stopped | failed
  uint16_t rotations;
  uint32_t occurredEpoch;  // UTC epoch
};

struct ActiveRun {
  bool     scheduled;
  bool     motorStarted;
  char     uid[48];
  uint16_t targetRotations;
  uint16_t turnsDone;
  uint8_t  pwm;
  uint32_t armedMs;
  uint32_t phaseStartMs;
  uint32_t startEpoch;
  uint32_t lastCountdownSec;
};

struct AckJournal {
  uint32_t format;
  uint8_t  binding[32];
  uint64_t lastId;
  uint8_t  pending;
  uint8_t  pendingAccepted;
  uint8_t  reserved[6];
  uint64_t pendingId;
  char     pendingMsg[96];
};

// Shared inter-core state
QueueHandle_t     g_cmdQueue  = nullptr;
QueueHandle_t     g_ackQueue  = nullptr;
QueueHandle_t     g_runQueue  = nullptr;
SemaphoreHandle_t g_schedMx   = nullptr;
SemaphoreHandle_t g_clockMx   = nullptr;

ScheduleCfg   g_sched          = {};
ScheduleCfg   g_schedNext      = {};
volatile bool g_schedNextReady = false;
volatile bool g_isRunning      = false;
volatile bool g_rtcValid       = false;
volatile bool g_ntpSynced      = false;
volatile uint32_t g_appliedScheduleVersion = 0;

// Fallback Manila clock derived from server_time when DS3231 + NTP are absent
uint32_t g_serverEpochBase = 0;
uint32_t g_serverEpochAtMs = 0;

// Core 1 state
RTC_DS3231 rtc;
bool       rtcFound       = false;
MotorState mState         = MotorState::IDLE;
ActiveRun  activeRun      = {};
uint32_t   firedDay[MAX_SLOTS] = {};
bool       slotsInited    = false;
uint32_t   lastSlotTickMs = 0;
uint32_t   lastRtcTickMs  = 0;

// Core 0 state
bool         configured = false;
Preferences  prefs;
AckJournal   journal = {};
bool         journalReady = false;
RunReportEvt pendingRuns[MAX_PENDING_RUNS] = {};
bool         pendingRunUsed[MAX_PENDING_RUNS] = {};
uint32_t     lastRunRetryMs = 0;
uint8_t      g_httpFailureStreak = 0;
uint32_t     g_lastHttpFailureMs = 0;

// ---------------------------------------------------------------------
// Motor helpers (Core 1 only)
// ---------------------------------------------------------------------
void outputsOff() {
  analogWrite(MOTOR_ENABLE, 0);
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_ENABLE), LOW);
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_IN1), LOW);
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_IN2), LOW);
  digitalWrite(MOTOR_IN1, LOW);
  digitalWrite(MOTOR_IN2, LOW);
}

void startMotor(uint8_t pwm) {
  if (pwm == 0) pwm = DEFAULT_PWM;
  digitalWrite(MOTOR_IN1, HIGH);
  digitalWrite(MOTOR_IN2, LOW);
  analogWrite(MOTOR_ENABLE, pwm);
}

// ---------------------------------------------------------------------
// Clock helpers (UTC epoch + Asia/Manila formatting)
// ---------------------------------------------------------------------
void updateServerClock(const char *manilaTimestamp) {
  // Never trust an unauthenticated cleartext HTTP server_time to seed system time or the DS3231.
  if (!motor_policy::isHttpsOrigin(API_BASE_URL)) return;
  if (!manilaTimestamp || strlen(manilaTimestamp) != 19) return;
  int Y = 0, M = 0, D = 0, h = 0, m = 0, s = 0;
  if (sscanf(manilaTimestamp, "%d-%d-%d %d:%d:%d", &Y, &M, &D, &h, &m, &s) != 6) return;
  if (!motor_policy::validDateTimeParts(Y, M, D, h, m, s)) return;
  DateTime dt(Y, M, D, h, m, s);
  uint32_t utc = dt.unixtime() - MANILA_OFFSET_S;
  if (utc < MIN_VALID_EPOCH) return;
  if (xSemaphoreTake(g_clockMx, pdMS_TO_TICKS(50)) == pdTRUE) {
    g_serverEpochBase = utc;
    g_serverEpochAtMs = millis();
    xSemaphoreGive(g_clockMx);
  }
  // If system clock has not been set yet, seed it so time(nullptr) is valid too.
  if (static_cast<uint32_t>(time(nullptr)) < MIN_VALID_EPOCH) {
    struct timeval tv = { static_cast<time_t>(utc), 0 };
    settimeofday(&tv, nullptr);
  }
}

uint32_t currentUtcEpoch() {
  if (g_rtcValid && rtcFound) {
    // Only Core 1 touches I2C; Core 0 falls through to system/server clock.
    if (xPortGetCoreID() == 1) {
      uint32_t r = rtc.now().unixtime();
      if (r >= MIN_VALID_EPOCH) return r;
    }
  }
  uint32_t sys = static_cast<uint32_t>(time(nullptr));
  if (sys >= MIN_VALID_EPOCH) return sys;
  uint32_t epoch = 0;
  if (xSemaphoreTake(g_clockMx, pdMS_TO_TICKS(50)) == pdTRUE) {
    if (g_serverEpochBase >= MIN_VALID_EPOCH) {
      epoch = g_serverEpochBase + ((millis() - g_serverEpochAtMs) / 1000UL);
    }
    xSemaphoreGive(g_clockMx);
  }
  return epoch;
}

void formatManilaTime(uint32_t utcEpoch, char *out, size_t cap) {
  DateTime local(utcEpoch + MANILA_OFFSET_S);
  snprintf(out, cap, "%04u-%02u-%02u %02u:%02u:%02u",
           local.year(), local.month(), local.day(),
           local.hour(), local.minute(), local.second());
}

void rtcTick() {
  if (!rtcFound) { g_rtcValid = false; return; }
  uint32_t sys = static_cast<uint32_t>(time(nullptr));
  bool sysOk = sys >= MIN_VALID_EPOCH;
  bool trustedSys = g_ntpSynced || motor_policy::isHttpsOrigin(API_BASE_URL);
  bool lost = rtc.lostPower();
  uint32_t r = rtc.now().unixtime();
  if (sysOk && trustedSys) {
    int32_t drift = static_cast<int32_t>(r - sys);
    if (lost || drift > RTC_DRIFT_S || drift < -RTC_DRIFT_S) {
      rtc.adjust(DateTime(sys));
      Serial.printf("RTC: adjusted from %s (drift %ld s)\n",
                    g_ntpSynced ? "NTP" : "HTTPS server", static_cast<long>(drift));
      lost = rtc.lostPower();
      r = rtc.now().unixtime();
    }
  }
  g_rtcValid = !lost && r >= MIN_VALID_EPOCH;
}

bool parseHHMM(const char *s, uint16_t &minutes) {
  if (!s || strlen(s) != 5 || s[2] != ':') return false;
  for (uint8_t idx : {0, 1, 3, 4}) {
    if (s[idx] < '0' || s[idx] > '9') return false;
  }
  int h = (s[0] - '0') * 10 + (s[1] - '0');
  int m = (s[3] - '0') * 10 + (s[4] - '0');
  if (h > 23 || m > 59) return false;
  minutes = static_cast<uint16_t>(h * 60 + m);
  return true;
}

// ---------------------------------------------------------------------
// Core 1 Run State Machine
// ---------------------------------------------------------------------
void emitAck(uint64_t id, bool accepted, const char *msg) {
  if (id == 0) return;
  CmdAckEvt ev = {};
  ev.id = id;
  ev.accepted = accepted;
  snprintf(ev.message, sizeof(ev.message), "%s", msg);
  xQueueSend(g_ackQueue, &ev, 0);
}

void emitRunReport(const char *uid, const char *motorState, uint16_t rotations, uint32_t epoch) {
  RunReportEvt ev = {};
  snprintf(ev.uid, sizeof(ev.uid), "%s", uid);
  snprintf(ev.motorState, sizeof(ev.motorState), "%s", motorState);
  ev.rotations = rotations;
  ev.occurredEpoch = epoch;
  xQueueSend(g_runQueue, &ev, 0);
}

bool beginRun(bool scheduled, uint16_t rotations, uint8_t pwm) {
  if (mState != MotorState::IDLE) return false;
  if (rotations < 1) rotations = DEFAULT_ROTATIONS;
  if (rotations > 100) rotations = 100;
  if (pwm == 0) pwm = DEFAULT_PWM;

  memset(&activeRun, 0, sizeof(activeRun));
  activeRun.scheduled = scheduled;
  activeRun.targetRotations = rotations;
  activeRun.pwm = pwm;
  activeRun.armedMs = millis();
  activeRun.lastCountdownSec = 0xFFFFFFFFUL;
  uint32_t e = currentUtcEpoch();
  snprintf(activeRun.uid, sizeof(activeRun.uid), "run-%lu-%08lx",
           static_cast<unsigned long>(e), static_cast<unsigned long>(esp_random()));

  mState = MotorState::COUNTDOWN;
  g_isRunning = true;
  Serial.printf("RUN ARMED (%s): %u rotations @ PWM %u — 5s safety countdown\n",
                scheduled ? "scheduled" : "manual", rotations, pwm);
  return true;
}

void finishRun(const char *motorState, const char *reason) {
  outputsOff();
  uint32_t nowEpoch = currentUtcEpoch();
  if (activeRun.motorStarted) {
    uint32_t reportEpoch = nowEpoch >= MIN_VALID_EPOCH ? nowEpoch : activeRun.startEpoch;
    Serial.printf("RUN %s: %u/%u rotations (%s)\n",
                  motorState, activeRun.turnsDone, activeRun.targetRotations, reason);
    emitRunReport(activeRun.uid, motorState, activeRun.turnsDone, reportEpoch);
  } else {
    Serial.printf("RUN CANCELLED during countdown (%s)\n", reason);
  }
  mState = MotorState::IDLE;
  g_isRunning = false;
}

void handleCoreCmd(const CoreCmd &cmd) {
  if (cmd.kind == CmdKind::STOP) {
    if (mState != MotorState::IDLE) {
      finishRun("interrupted", "web stop command");
      emitAck(cmd.id, true, "Motor stopped by web command");
    } else {
      outputsOff();
      emitAck(cmd.id, true, "Motor already idle; outputs LOW");
    }
    return;
  }

  // CmdKind::RUN_NOW — allowed even when a schedule is enabled.
  uint16_t rots = cmd.rotations > 0 ? cmd.rotations : (g_sched.rotations > 0 ? g_sched.rotations : DEFAULT_ROTATIONS);
  uint8_t  pwm  = cmd.pwm > 0 ? cmd.pwm : (g_sched.pwm > 0 ? g_sched.pwm : DEFAULT_PWM);
  if (beginRun(false, rots, pwm)) {
    char msg[96];
    snprintf(msg, sizeof(msg), "Run armed (%u rotations, PWM %u, 5s countdown)", rots, pwm);
    emitAck(cmd.id, true, msg);
  } else {
    Serial.printf("COMMAND #%llu run_now ignored: motor already active\n",
                  static_cast<unsigned long long>(cmd.id));
    emitAck(cmd.id, false, "Motor already running");
  }
}

void runMachine(uint32_t now) {
  switch (mState) {
    case MotorState::IDLE:
      break;

    case MotorState::COUNTDOWN: {
      uint32_t elapsed = now - activeRun.armedMs;
      if (elapsed >= START_DELAY_MS) {
        activeRun.motorStarted = true;
        activeRun.startEpoch = currentUtcEpoch();
        activeRun.turnsDone = 0;
        activeRun.phaseStartMs = now;
        startMotor(activeRun.pwm);
        mState = MotorState::TURNING;
        Serial.printf("MOTOR START: continuous %u rotations (%lu ms) @ PWM %u\n",
                      activeRun.targetRotations,
                      static_cast<unsigned long>(activeRun.targetRotations) * TURN_ON_MS,
                      activeRun.pwm);
      } else {
        uint32_t secs = (START_DELAY_MS - elapsed + 999UL) / 1000UL;
        if (secs != activeRun.lastCountdownSec) {
          activeRun.lastCountdownSec = secs;
          Serial.printf("SAFETY COUNTDOWN: %lus\n", static_cast<unsigned long>(secs));
        }
      }
      break;
    }

    case MotorState::TURNING: {
      uint32_t elapsed = now - activeRun.phaseStartMs;
      uint32_t totalMs = static_cast<uint32_t>(activeRun.targetRotations) * TURN_ON_MS;
      uint16_t completed = static_cast<uint16_t>(elapsed / TURN_ON_MS);
      if (completed > activeRun.targetRotations) completed = activeRun.targetRotations;
      if (completed > activeRun.turnsDone && completed < activeRun.targetRotations) {
        activeRun.turnsDone = completed;
        Serial.printf("MOTOR: rotation %u/%u (continuous) @ PWM %u\n",
                      activeRun.turnsDone + 1, activeRun.targetRotations, activeRun.pwm);
      }
      if (elapsed >= totalMs) {
        activeRun.turnsDone = activeRun.targetRotations;
        finishRun("turned_normal", "completed");
      }
      break;
    }
  }
}

void applyScheduleIfPending() {
  if (!g_schedNextReady) return;
  if (xSemaphoreTake(g_schedMx, pdMS_TO_TICKS(50)) == pdTRUE) {
    if (g_schedNextReady) {
      g_sched = g_schedNext;
      g_schedNextReady = false;
      g_appliedScheduleVersion = g_sched.version;
      slotsInited = false;
      Serial.printf("SCHEDULE applied v%lu: %s, %u slot(s), %u rotations @ PWM %u\n",
                    static_cast<unsigned long>(g_sched.version),
                    g_sched.enabled ? "ENABLED" : "DISABLED",
                    g_sched.count, g_sched.rotations, g_sched.pwm);
    }
    xSemaphoreGive(g_schedMx);
  }
}

void scheduleTick(uint32_t now) {
  if (now - lastSlotTickMs < 1000UL) return;
  lastSlotTickMs = now;
  if (!g_sched.enabled || g_sched.count == 0) return;
  uint32_t utc = currentUtcEpoch();
  if (utc < MIN_VALID_EPOCH) return;

  uint32_t local = utc + MANILA_OFFSET_S;
  uint32_t day = local / 86400UL;
  uint32_t minute = (local % 86400UL) / 60UL;

  if (!slotsInited) {
    for (uint8_t i = 0; i < g_sched.count; i++) {
      firedDay[i] = (g_sched.slotMin[i] <= minute) ? day : 0;
    }
    slotsInited = true;
  }

  for (uint8_t i = 0; i < g_sched.count; i++) {
    if (firedDay[i] == day || minute < g_sched.slotMin[i]) continue;
    if (minute > g_sched.slotMin[i] + SLOT_CATCHUP_MIN) {
      firedDay[i] = day;
      continue;
    }
    if (mState == MotorState::IDLE) {
      firedDay[i] = day;
      Serial.printf("SCHEDULE slot %02u:%02u due\n", g_sched.slotMin[i] / 60, g_sched.slotMin[i] % 60);
      beginRun(true, g_sched.rotations, g_sched.pwm);
      break;
    }
  }
}

void pollSerial() {
  while (Serial.available()) {
    char c = static_cast<char>(Serial.read());
    if (c == 'x' || c == 'X') {
      Serial.println("SERIAL: local stop requested");
      if (mState != MotorState::IDLE) finishRun("interrupted", "serial stop");
      else outputsOff();
    } else if (c == 'i' || c == 'I') {
      Serial.printf("STATUS | fw=%s | state=%u | wifi=%s | rtc=%s | sched=v%lu(%s)\n",
                    FIRMWARE_VERSION, static_cast<unsigned>(mState),
                    WiFi.status() == WL_CONNECTED ? "up" : "down",
                    g_rtcValid ? "valid" : "unverified",
                    static_cast<unsigned long>(g_sched.version),
                    g_sched.enabled ? "on" : "off");
    }
  }
}

// ---------------------------------------------------------------------
// Core 0 Networking & SYNAPSE API
// ---------------------------------------------------------------------
class BoundedBody : public Stream {
 public:
  String text;
  bool overflow = false;
  BoundedBody() { text.reserve(MAX_BODY); }
  size_t write(uint8_t byte) override { return write(&byte, 1); }
  size_t write(const uint8_t *data, size_t size) override {
    if (size > MAX_BODY - text.length()) { overflow = true; return 0; }
    if (!text.concat(reinterpret_cast<const char *>(data), size)) { overflow = true; return 0; }
    return size;
  }
  int available() override { return 0; }
  int read() override { return -1; }
  int peek() override { return -1; }
  void flush() override {}
};

bool configValid() {
#ifdef BMG_ROOT_CA_PEM
  const bool hasRootCa = strlen(BMG_ROOT_CA_PEM) > 0;
#else
  const bool hasRootCa = false;
#endif
#ifdef BMG_ALLOW_HTTP
  const bool allowHttp = (BMG_ALLOW_HTTP == true);
#else
  const bool allowHttp = false;
#endif
  return motor_policy::validConfig(WIFI_SSID, DEVICE_TOKEN, API_BASE_URL, hasRootCa, allowHttp);
}

bool saveJournal() {
  if (!journalReady) return false;
  if (prefs.putBytes("ack", &journal, sizeof(journal)) == sizeof(journal)) return true;
  journalReady = false;
  Serial.println("NVS failure: command journal disabled");
  return false;
}

bool loadJournal() {
  uint8_t binding[32];
  String identity = String(API_BASE_URL) + "\n" + DEVICE_TOKEN;
  if (mbedtls_sha256(reinterpret_cast<const unsigned char *>(identity.c_str()),
                     identity.length(), binding, 0) != 0) return false;
  if (!prefs.begin("bmgmotor", false)) return false;
  const size_t length = prefs.getBytesLength("ack");
  if (length == sizeof(journal)
      && prefs.getBytes("ack", &journal, sizeof(journal)) == sizeof(journal)
      && journal.format == 2
      && journal.pending <= 1
      && journal.pendingAccepted <= 1
      && memcmp(binding, journal.binding, sizeof(binding)) == 0) {
    return true;
  }
  journal = {};
  journal.format = 2;
  memcpy(journal.binding, binding, sizeof(binding));
  return prefs.putBytes("ack", &journal, sizeof(journal)) == sizeof(journal);
}

bool apiRequest(const char *path, const String *payload, JsonDocument &doc, int *outStatus = nullptr) {
  WiFiClient plain;
  WiFiClientSecure tls;
  HTTPClient http;
  String url = String(API_BASE_URL) + API_PATH + path;
  http.setConnectTimeout(HTTP_TIMEOUT_MS);
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.setFollowRedirects(HTTPC_DISABLE_FOLLOW_REDIRECTS);

  bool begun = false;
  if (url.startsWith("https://")) {
#ifdef BMG_ROOT_CA_PEM
    tls.setCACert(BMG_ROOT_CA_PEM);
    tls.setHandshakeTimeout(5);
    begun = http.begin(tls, url);
#endif
  } else {
#ifdef BMG_ALLOW_HTTP
    if (BMG_ALLOW_HTTP == true) begun = http.begin(plain, url);
#endif
  }
  if (!begun) return false;

  http.addHeader("X-Device-Token", DEVICE_TOKEN);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");

  int status = payload ? http.POST(*payload) : http.GET();
  if (outStatus) *outStatus = status;
  bool ok = (status == 200 || status == 201);
  if (ok) {
    BoundedBody body;
    ok = http.getSize() <= static_cast<int>(MAX_BODY) && http.writeToStream(&body) >= 0 && !body.overflow;
    if (ok) ok = !deserializeJson(doc, body.text, DeserializationOption::NestingLimit(12)) && doc.is<JsonObject>();
  }
  http.end();
  if (ok) {
    g_httpFailureStreak = 0;
    if (doc["server_time"].is<const char *>()) {
      updateServerClock(doc["server_time"].as<const char *>());
    }
  } else {
    if (g_httpFailureStreak < 16) ++g_httpFailureStreak;
    g_lastHttpFailureMs = millis();
    Serial.printf("API %s HTTP %d failed (streak %u)\n", path, status, g_httpFailureStreak);
  }
  return ok;
}

uint64_t parseCommandId(JsonVariantConst v) {
  if (v.is<const char *>()) return motor_policy::decimalId(v.as<const char *>());
  if (!v.is<uint64_t>()) return 0;
  const uint64_t id = v.as<uint64_t>();
  return id <= static_cast<uint64_t>(INT64_MAX) ? id : 0;
}

uint32_t parseBoundedU32(JsonVariantConst v, uint32_t maxAllowed) {
  if (v.is<const char *>()) return motor_policy::boundedDecimal(v.as<const char *>(), maxAllowed);
  if (v.is<uint64_t>()) {
    const uint64_t n = v.as<uint64_t>();
    return n <= static_cast<uint64_t>(maxAllowed) ? static_cast<uint32_t>(n) : 0;
  }
  return 0;
}

bool acknowledgePending() {
  if (!journalReady || !journal.pending) return true;
  JsonDocument body, resp;
  body["command_id"] = journal.pendingId;
  body["status"] = journal.pendingAccepted ? "completed" : "rejected";
  body["message"] = journal.pendingMsg;
  String payload;
  serializeJson(body, payload);
  int status = 0;
  if (!apiRequest("/commands/ack", &payload, resp, &status)) {
    if (status != 404 && status != 409) return false;
    journal.pending = 0;
    Serial.printf("ACK #%llu retired by server (HTTP %d)\n",
                  static_cast<unsigned long long>(journal.pendingId), status);
    saveJournal();
    return false;
  }
  if (strcmp(resp["status"] | "", "acknowledged") != 0
      || parseCommandId(resp["command_id"]) != journal.pendingId) {
    return false;
  }
  Serial.printf("ACK #%llu (%s) acknowledged\n",
                static_cast<unsigned long long>(journal.pendingId),
                journal.pendingAccepted ? "completed" : "rejected");
  journal.pending = 0;
  return saveJournal();
}

void queuePendingAck(const CmdAckEvt &ev) {
  if (!journalReady || ev.id == 0) return;
  journal.pending = 1;
  journal.pendingId = ev.id;
  journal.pendingAccepted = ev.accepted ? 1 : 0;
  snprintf(journal.pendingMsg, sizeof(journal.pendingMsg), "%s", ev.message);
  saveJournal();
  acknowledgePending();
}

bool sendRunReport(const RunReportEvt &ev) {
  uint32_t epoch = ev.occurredEpoch >= MIN_VALID_EPOCH ? ev.occurredEpoch : currentUtcEpoch();
  if (epoch < MIN_VALID_EPOCH) return false;
  char ts[24];
  formatManilaTime(epoch, ts, sizeof(ts));

  JsonDocument body, resp;
  body["run_uid"] = ev.uid;
  body["motor_state"] = ev.motorState;
  body["rotations"] = ev.rotations;
  body["occurred_at"] = ts;
  String payload;
  serializeJson(body, payload);

  int status = 0;
  if (apiRequest("/runs", &payload, resp, &status)) {
    Serial.printf("RUN REPORTED: %s (%s, %u rotations at %s)\n", ev.uid, ev.motorState, ev.rotations, ts);
    return true;
  }
  // 400 / 409 are terminal rejections; drop instead of retrying forever.
  return status == 400 || status == 409;
}

void queuePendingRun(const RunReportEvt &ev) {
  for (uint8_t i = 0; i < MAX_PENDING_RUNS; i++) {
    if (!pendingRunUsed[i]) {
      pendingRuns[i] = ev;
      pendingRunUsed[i] = true;
      return;
    }
  }
  // Buffer full: overwrite oldest slot 0
  pendingRuns[0] = ev;
  pendingRunUsed[0] = true;
}

bool pollSchedule() {
  JsonDocument resp;
  if (!apiRequest("/schedule", nullptr, resp)) return false;
  if (!resp["version"].is<uint32_t>() || !resp["enabled"].is<bool>()) return false;
  const uint32_t version = resp["version"].as<uint32_t>();
  if (version > 2147483647UL) return false;

  ScheduleCfg next = {};
  next.version = version;
  next.enabled = resp["enabled"].as<bool>();
  uint32_t rots = parseBoundedU32(resp["rotations"], 100);
  next.rotations = (rots >= 1 && rots <= 100) ? static_cast<uint16_t>(rots) : DEFAULT_ROTATIONS;
  uint32_t pwm = parseBoundedU32(resp["pwm"], 255);
  next.pwm = (pwm >= 1 && pwm <= 255) ? static_cast<uint8_t>(pwm) : DEFAULT_PWM;

  if (resp["times"].is<JsonArray>()) {
    for (JsonVariant item : resp["times"].as<JsonArray>()) {
      if (next.count >= MAX_SLOTS) break;
      uint16_t mins = 0;
      if (item.is<const char *>() && parseHHMM(item.as<const char *>(), mins)) {
        next.slotMin[next.count++] = mins;
      }
    }
  }

  if (xSemaphoreTake(g_schedMx, pdMS_TO_TICKS(100)) == pdTRUE) {
    g_schedNext = next;
    g_schedNextReady = true;
    xSemaphoreGive(g_schedMx);
  }
  return true;
}

void pollHeartbeat(bool &needScheduleNow) {
  JsonDocument body, resp;
  body["firmware_version"] = FIRMWARE_VERSION;
  if (rtcFound) body["rtc_valid"] = g_rtcValid;
  uint32_t applied = g_appliedScheduleVersion;
  if (applied > 0) body["applied_schedule_version"] = applied;

  String payload;
  serializeJson(body, payload);
  if (apiRequest("/heartbeat", &payload, resp)) {
    uint32_t pub = resp["published_schedule_version"] | 0U;
    Serial.printf("HEARTBEAT OK (fw=%s, applied=v%lu, published=v%lu)\n",
                  FIRMWARE_VERSION, static_cast<unsigned long>(applied), static_cast<unsigned long>(pub));
    if (pub > applied) needScheduleNow = true;
  }
}

void pollCommands() {
  if (!journalReady || !acknowledgePending()) return;
  JsonDocument resp;
  if (!apiRequest("/commands", nullptr, resp) || !resp["commands"].is<JsonArray>()) return;
  JsonArray commands = resp["commands"].as<JsonArray>();
  if (commands.size() > MAX_CMD_BATCH) return;

  // Pre-validate the entire ordered batch before queueing or advancing the durable high-water mark.
  uint64_t previous = 0;
  for (JsonVariant entry : commands) {
    if (!entry.is<JsonObject>() || !entry["command"].is<const char *>()) return;
    const uint64_t id = parseCommandId(entry["command_id"]);
    if (id == 0 || id > static_cast<uint64_t>(INT64_MAX) || id <= previous) return;
    previous = id;
  }

  for (JsonVariant entry : commands) {
    const uint64_t id = parseCommandId(entry["command_id"]);
    if (id <= journal.lastId) continue;

    const char *name = entry["command"].as<const char *>();
    CoreCmd cmd = {};
    cmd.id = id;
    if (strcmp(name, "stop") == 0) {
      cmd.kind = CmdKind::STOP;
    } else if (strcmp(name, "run_now") == 0) {
      cmd.kind = CmdKind::RUN_NOW;
      cmd.rotations = static_cast<uint16_t>(parseBoundedU32(entry["rotations"], 100));
      uint32_t p = parseBoundedU32(entry["pwm"], 255);
      cmd.pwm = (p >= 1 && p <= 255) ? static_cast<uint8_t>(p) : 0;
    } else {
      journal.lastId = id;
      saveJournal();
      CmdAckEvt rej = {};
      rej.id = id;
      rej.accepted = false;
      snprintf(rej.message, sizeof(rej.message), "Unsupported command");
      queuePendingAck(rej);
      continue;
    }

    // Queue BEFORE advancing journal.lastId, and verify xQueueSend succeeded so a full queue
    // never drops a stop/run command by recording it as already processed.
    if (xQueueSend(g_cmdQueue, &cmd, pdMS_TO_TICKS(50)) != pdTRUE) {
      Serial.printf("COMMAND #%llu deferred: queue full\n", static_cast<unsigned long long>(id));
      break;
    }

    journal.lastId = id;
    saveJournal();
    Serial.printf("COMMAND #%llu received: %s\n", static_cast<unsigned long long>(id), name);
  }
}

void networkTask(void *) {
  bool wifiConnected = false;
  bool wifiConnecting = false;
  bool attemptedWifi = false;
  uint32_t wifiSince = 0, wifiRetrySince = 0;
  uint32_t lastHeartbeat = 0, lastSchedule = 0, lastCmdPoll = 0;
  bool didBootSync = false;
  bool needScheduleNow = false;

  for (;;) {
    if (!configured) {
      vTaskDelay(pdMS_TO_TICKS(500));
      continue;
    }

    uint32_t now = millis();

    // Wi-Fi state machine
    if (WiFi.status() == WL_CONNECTED) {
      if (!wifiConnected) {
        wifiConnected = true;
        wifiConnecting = false;
        Serial.printf("WiFi connected (%s)\n", WiFi.localIP().toString().c_str());
        configTime(0, 0, "pool.ntp.org", "time.nist.gov");
      }
    } else {
      if (wifiConnected) {
        wifiConnected = false;
        wifiRetrySince = now;
        Serial.println("WiFi disconnected");
      }
      if (wifiConnecting) {
        if (now - wifiSince >= WIFI_CONNECT_MS) {
          WiFi.disconnect(true, false);
          wifiConnecting = false;
          wifiRetrySince = now;
          Serial.println("WiFi connect timed out; retrying soon");
        }
      } else if (!attemptedWifi || now - wifiRetrySince >= WIFI_BACKOFF_MS) {
        WiFi.mode(WIFI_STA);
        WiFi.begin(WIFI_SSID, WIFI_PASS);
        attemptedWifi = true;
        wifiConnecting = true;
        wifiSince = now;
        Serial.println("WiFi connecting...");
      }
    }

    if (wifiConnected) {
      if (!g_ntpSynced && static_cast<uint32_t>(time(nullptr)) >= MIN_VALID_EPOCH) {
        g_ntpSynced = true;
      }

      // Gate HTTPS boot/polling on SNTP epoch sync so mbedTLS certificate date checks do not fail at 1970.
      if (motor_policy::isHttpsOrigin(API_BASE_URL) && static_cast<uint32_t>(time(nullptr)) < MIN_VALID_EPOCH) {
        vTaskDelay(pdMS_TO_TICKS(250));
        continue;
      }

      // Drain ACKs from Core 1 through the durable NVS journal so Wi-Fi drops never lose an ACK.
      CmdAckEvt ack;
      while (xQueueReceive(g_ackQueue, &ack, 0) == pdTRUE) {
        queuePendingAck(ack);
      }
      acknowledgePending();

      // Drain completed run reports from Core 1
      RunReportEvt rep;
      while (xQueueReceive(g_runQueue, &rep, 0) == pdTRUE) {
        if (!sendRunReport(rep)) queuePendingRun(rep);
      }

      // Retry any queued run reports
      if (now - lastRunRetryMs >= RUN_RETRY_MS) {
        lastRunRetryMs = now;
        for (uint8_t i = 0; i < MAX_PENDING_RUNS; i++) {
          if (pendingRunUsed[i] && sendRunReport(pendingRuns[i])) {
            pendingRunUsed[i] = false;
          }
        }
      }

      // Exponential failure backoff while idle; while motor is turning, keep stop polling responsive.
      const uint32_t backoffMs = motor_policy::failureBackoffMs(g_httpFailureStreak);
      if (!g_isRunning && backoffMs > 0 && !motor_policy::elapsed(now, g_lastHttpFailureMs, backoffMs)) {
        vTaskDelay(pdMS_TO_TICKS(100));
        continue;
      }

      // Initial schedule + heartbeat right after connecting
      if (!didBootSync) {
        if (pollSchedule()) {
          // Give Core 1 a brief tick to apply schedule before first heartbeat
          vTaskDelay(pdMS_TO_TICKS(100));
        }
        pollHeartbeat(needScheduleNow);
        pollCommands();
        lastSchedule = lastHeartbeat = lastCmdPoll = millis();
        didBootSync = true;
      } else {
        uint32_t cmdInterval = g_isRunning ? CMD_POLL_RUN_MS : CMD_POLL_IDLE_MS;
        if (now - lastCmdPoll >= cmdInterval) {
          lastCmdPoll = now;
          pollCommands();
        }
        if (needScheduleNow || now - lastSchedule >= SCHEDULE_POLL_MS) {
          needScheduleNow = false;
          lastSchedule = now;
          pollSchedule();
        }
        if (now - lastHeartbeat >= HEARTBEAT_MS) {
          lastHeartbeat = now;
          pollHeartbeat(needScheduleNow);
        }
      }
    }

    vTaskDelay(pdMS_TO_TICKS(50));
  }
}
} // namespace

void setup() {
  // Hold all motor pins LOW before anything else
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_ENABLE), LOW);
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_IN1), LOW);
  gpio_set_level(static_cast<gpio_num_t>(MOTOR_IN2), LOW);
  pinMode(MOTOR_IN1, OUTPUT);
  pinMode(MOTOR_IN2, OUTPUT);
  pinMode(MOTOR_ENABLE, OUTPUT);
  outputsOff();

  Serial.begin(115200);
  delay(400);
  Serial.printf("\nBOOT: %s (ESP32-S3 motor controller)\n", FIRMWARE_VERSION);
  uint8_t mac[6];
  if (esp_read_mac(mac, ESP_MAC_WIFI_STA) == ESP_OK) {
    Serial.printf("MAC: %02x:%02x:%02x:%02x:%02x:%02x\n",
                  mac[0], mac[1], mac[2], mac[3], mac[4], mac[5]);
  }

  Wire.end();
  Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN, 100000U);
  rtcFound = rtc.begin();
  Serial.println(rtcFound ? "RTC: DS3231 detected" : "RTC: not detected (using NTP/server clock)");
  rtcTick();

  WiFi.persistent(false);
  WiFi.setAutoReconnect(false);
  WiFi.mode(WIFI_STA);

  configured = configValid();
  if (!configured) {
    Serial.println("CONFIG/TLS policy rejected; networking disabled");
  }

  g_schedMx  = xSemaphoreCreateMutex();
  g_clockMx  = xSemaphoreCreateMutex();
  g_cmdQueue = xQueueCreate(8, sizeof(CoreCmd));
  g_ackQueue = xQueueCreate(8, sizeof(CmdAckEvt));
  g_runQueue = xQueueCreate(8, sizeof(RunReportEvt));

  journalReady = configured ? loadJournal() : false;
  Serial.println(journalReady ? "NVS: command journal ready" : "NVS: journal unavailable");
  Serial.printf("MOTOR: IN1=%u IN2=%u EN=%u | 5s countdown | default PWM=%u\n",
                MOTOR_IN1, MOTOR_IN2, MOTOR_ENABLE, DEFAULT_PWM);
  Serial.println("SERIAL: 'i' status, 'x' local stop");

  if (configured) {
    xTaskCreatePinnedToCore(networkTask, "bmg_net", 12288, nullptr, 1, nullptr, 0);
  }
}

void loop() {
  uint32_t now = millis();

  pollSerial();

  CoreCmd cmd;
  while (xQueueReceive(g_cmdQueue, &cmd, 0) == pdTRUE) {
    handleCoreCmd(cmd);
  }

  runMachine(now);

  if (mState == MotorState::IDLE) {
    applyScheduleIfPending();
    if (now - lastRtcTickMs >= RTC_CHECK_MS) {
      lastRtcTickMs = now;
      rtcTick();
    }
    scheduleTick(now);
  }

  delay(2);
}

