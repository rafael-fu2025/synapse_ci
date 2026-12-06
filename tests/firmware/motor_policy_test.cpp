#include "../../firmware/bmg/compost_motor/motor_policy.h"
#include <assert.h>
#include <stdint.h>

int main() {
  using namespace motor_policy;

  // 1. Strict command ID parsing (CWE-190 / INT30-C)
  assert(decimalId("1") == 1ULL);
  assert(decimalId("42") == 42ULL);
  assert(decimalId("9223372036854775807") == static_cast<uint64_t>(INT64_MAX));
  assert(decimalId("9223372036854775808") == 0ULL);
  assert(decimalId("18446744073709551615") == 0ULL);
  assert(decimalId("18446744073709551616") == 0ULL);
  assert(decimalId("-1") == 0ULL);
  assert(decimalId("-9223372036854775808") == 0ULL);
  assert(decimalId("+1") == 0ULL);
  assert(decimalId(" 1") == 0ULL);
  assert(decimalId("0") == 0ULL);
  assert(decimalId("01") == 0ULL);
  assert(decimalId("12abc") == 0ULL);
  assert(decimalId("") == 0ULL);
  assert(decimalId(nullptr) == 0ULL);

  // 2. Bounded numeric parsing
  assert(boundedDecimal("7", 100) == 7U);
  assert(boundedDecimal("100", 100) == 100U);
  assert(boundedDecimal("101", 100) == 0U);
  assert(boundedDecimal("-5", 100) == 0U);
  assert(boundedDecimal("255", 255) == 255U);
  assert(boundedDecimal("256", 255) == 0U);
  assert(boundedDecimal(nullptr, 100) == 0U);

  // 3. Date/time bounds (h <= 23, m <= 59, s <= 59)
  assert(validDateTimeParts(2026, 12, 6, 0, 0, 0));
  assert(validDateTimeParts(2026, 12, 6, 23, 59, 59));
  assert(!validDateTimeParts(2023, 12, 6, 12, 0, 0));
  assert(!validDateTimeParts(2026, 0, 6, 12, 0, 0));
  assert(!validDateTimeParts(2026, 13, 6, 12, 0, 0));
  assert(!validDateTimeParts(2026, 12, 0, 12, 0, 0));
  assert(!validDateTimeParts(2026, 12, 32, 12, 0, 0));
  assert(!validDateTimeParts(2026, 12, 6, -1, 0, 0));
  assert(!validDateTimeParts(2026, 12, 6, 24, 0, 0));
  assert(!validDateTimeParts(2026, 12, 6, 12, 60, 0));
  assert(!validDateTimeParts(2026, 12, 6, 12, 0, 60));

  // 4. Transport & config policy
  assert(isHttpsOrigin("https://humus.example.invalid"));
  assert(!isHttpsOrigin("http://humus.example.invalid"));
  assert(!isHttpsOrigin("https://"));
  assert(isHttpOrigin("http://192.168.1.50:8080"));
  assert(!isHttpOrigin("http://"));

  assert(validConfig("CampusWiFi", "abcdef0123456789", "https://humus.example.invalid", true, false));
  assert(!validConfig("CampusWiFi", "abcdef0123456789", "https://humus.example.invalid", false, false));
  assert(!validConfig("CampusWiFi", "abcdef0123456789", "http://192.168.1.50:8080", false, false));
  assert(validConfig("CampusWiFi", "abcdef0123456789", "http://192.168.1.50:8080", false, true));
  assert(!validConfig("", "abcdef0123456789", "https://humus.example.invalid", true, false));
  assert(!validConfig("CampusWiFi", "", "https://humus.example.invalid", true, false));
  assert(!validConfig("CampusWiFi", "bad token", "https://humus.example.invalid", true, false));
  assert(!validConfig("CampusWiFi", "abcdef0123456789", "https://humus.example.invalid/", true, false));
  assert(!validConfig("CampusWiFi", "abcdef0123456789", "https://user@humus.example.invalid", true, false));
  assert(!validConfig("CampusWiFi", "abcdef0123456789", "https://humus.example.invalid?x=1", true, false));

  // 5. Exponential HTTP failure backoff
  assert(failureBackoffMs(0) == 0UL);
  assert(failureBackoffMs(1) == 2000UL);
  assert(failureBackoffMs(2) == 4000UL);
  assert(failureBackoffMs(3) == 8000UL);
  assert(failureBackoffMs(4) == 16000UL);
  assert(failureBackoffMs(5) == 30000UL);
  assert(failureBackoffMs(16) == 30000UL);

  // 6. Rollover-safe elapsed
  assert(!elapsed(0x10U, 0xfffffff0U, 33U));
  assert(elapsed(0x10U, 0xfffffff0U, 32U));
  return 0;
}
