#pragma once
#include <stdint.h>
#include <string.h>

namespace motor_policy {

// Strict unsigned 64-bit decimal ID parser (INT30-C / CWE-190 safe).
// Rejects NULL, empty strings, leading '-', '+', whitespace, leading zeros, non-digits,
// overflow past INT64_MAX (including uint64 wraparound), and returns 0 on any invalid input.
inline uint64_t decimalId(const char *text) {
  if (!text || !*text || *text == '0') return 0;
  uint64_t id = 0;
  for (const char *p = text; *p; ++p) {
    if (*p < '0' || *p > '9') return 0;
    const uint64_t digit = static_cast<uint64_t>(*p - '0');
    if (id > (static_cast<uint64_t>(INT64_MAX) - digit) / 10ULL) return 0;
    id = id * 10ULL + digit;
  }
  return id;
}

// Strict non-negative bounded integer parser for numeric config fields (rotations, pwm).
// Returns 0 on negative strings, non-digits, or overflow.
inline uint32_t boundedDecimal(const char *text, uint32_t maxAllowed) {
  if (!text || !*text) return 0;
  uint64_t val = 0;
  for (const char *p = text; *p; ++p) {
    if (*p < '0' || *p > '9') return 0;
    val = val * 10ULL + static_cast<uint64_t>(*p - '0');
    if (val > static_cast<uint64_t>(maxAllowed)) return 0;
  }
  return static_cast<uint32_t>(val);
}

inline bool validDateTimeParts(int Y, int M, int D, int h, int m, int s) {
  if (Y < 2024 || Y > 2100) return false;
  if (M < 1 || M > 12 || D < 1 || D > 31) return false;
  if (h < 0 || h > 23 || m < 0 || m > 59 || s < 0 || s > 59) return false;
  return true;
}

inline bool isHttpsOrigin(const char *baseUrl) {
  return baseUrl && strncmp(baseUrl, "https://", 8) == 0 && baseUrl[8] != '\0';
}

inline bool isHttpOrigin(const char *baseUrl) {
  return baseUrl && strncmp(baseUrl, "http://", 7) == 0 && baseUrl[7] != '\0';
}

// Validates deployment origin, token hygiene, and transport policy before any network call.
inline bool validConfig(
    const char *wifiSsid,
    const char *deviceToken,
    const char *baseUrl,
    bool hasRootCa,
    bool allowHttp
) {
  if (!wifiSsid || !*wifiSsid || !deviceToken || !*deviceToken || !baseUrl || !*baseUrl) return false;
  const size_t baseLen = strlen(baseUrl);
  if (baseLen == 0 || baseUrl[baseLen - 1] == '/') return false;
  for (size_t i = 0; i < baseLen; ++i) {
    const uint8_t ch = static_cast<uint8_t>(baseUrl[i]);
    if (ch <= 32 || ch == '@' || ch == '?' || ch == '#' || ch == '\\') return false;
  }
  for (const char *p = deviceToken; *p; ++p) {
    const uint8_t ch = static_cast<uint8_t>(*p);
    if (ch <= 32 || ch >= 127) return false;
  }
  if (isHttpsOrigin(baseUrl)) return hasRootCa;
  if (isHttpOrigin(baseUrl)) return allowHttp;
  return false;
}

inline bool elapsed(uint32_t now, uint32_t since, uint32_t interval) {
  return static_cast<uint32_t>(now - since) >= interval;
}

inline uint32_t failureBackoffMs(uint8_t consecutiveFailures) {
  if (consecutiveFailures == 0) return 0;
  uint32_t ms = 2000UL;
  for (uint8_t i = 1; i < consecutiveFailures && ms < 30000UL; ++i) {
    ms *= 2UL;
  }
  return ms > 30000UL ? 30000UL : ms;
}

}  // namespace motor_policy
