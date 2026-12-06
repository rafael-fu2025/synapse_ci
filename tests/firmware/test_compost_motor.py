"""Security, safety, and policy contracts for firmware/bmg/compost_motor (MOB-03)."""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2]
FIRMWARE = ROOT / "firmware" / "bmg" / "compost_motor"
SKETCH = (FIRMWARE / "compost_motor.ino").read_text(encoding="utf-8")
POLICY = (FIRMWARE / "motor_policy.h").read_text(encoding="utf-8")
EXAMPLE = (FIRMWARE / "device_config.h.example").read_text(encoding="utf-8")
IGNORE = (FIRMWARE / ".gitignore").read_text(encoding="utf-8")


class CompostMotorContracts(unittest.TestCase):
    def test_default_example_config_enforces_https_and_placeholders(self):
        self.assertIn('"https://humus.example.invalid"', EXAMPLE)
        self.assertIn('"REPLACE_WITH_WIFI_NAME"', EXAMPLE)
        self.assertIn('"REPLACE_WITH_WIFI_PASSWORD"', EXAMPLE)
        self.assertIn('"REPLACE_WITH_64_LOWERCASE_HEX_DEVICE_TOKEN"', EXAMPLE)
        self.assertNotRegex(EXAMPLE, r"(?m)^[ \t]*#define[ \t]+BMG_ALLOW_HTTP\b")
        self.assertIn("// #define BMG_ALLOW_HTTP true", EXAMPLE)
        self.assertNotIn("192.168.", EXAMPLE)

    def test_gitignore_excludes_build_artifacts_and_private_header(self):
        for entry in ("/device_config.h", "/build/", "*.bin", "*.elf", "*.map"):
            self.assertIn(entry, IGNORE)

    def test_compile_time_version_guards_and_config_validation(self):
        self.assertIn("#include <esp_arduino_version.h>", SKETCH)
        self.assertIn("ESP_ARDUINO_VERSION_MAJOR != 3 || ESP_ARDUINO_VERSION_MINOR != 3 || ESP_ARDUINO_VERSION_PATCH != 3", SKETCH)
        self.assertIn("ARDUINOJSON_VERSION_MAJOR != 7 || ARDUINOJSON_VERSION_MINOR != 4 || ARDUINOJSON_VERSION_REVISION != 2", SKETCH)
        self.assertIn('#include "motor_policy.h"', SKETCH)
        self.assertIn("configured = configValid();", SKETCH)
        self.assertIn("if (configured) {", SKETCH)
        setup_part = SKETCH.split("void setup() {", 1)[1].split("void loop() {", 1)[0]
        self.assertLess(setup_part.index("outputsOff();"), setup_part.index("configValid()"))

    def test_no_unsafe_strtoull_and_strict_id_parsing(self):
        self.assertNotIn("strtoull", SKETCH)
        self.assertIn("motor_policy::decimalId", SKETCH)
        self.assertIn("motor_policy::boundedDecimal", SKETCH)
        self.assertIn("INT64_MAX", SKETCH)
        self.assertIn("INT64_MAX", POLICY)

    def test_no_cleartext_clock_or_ds3231_spoofing(self):
        update_fn = SKETCH.split("void updateServerClock(", 1)[1].split("uint32_t currentUtcEpoch()", 1)[0]
        self.assertIn("motor_policy::isHttpsOrigin(API_BASE_URL)", update_fn)
        self.assertIn("motor_policy::validDateTimeParts(Y, M, D, h, m, s)", update_fn)
        self.assertLess(update_fn.index("isHttpsOrigin(API_BASE_URL)"), update_fn.index("settimeofday"))

        rtc_fn = SKETCH.split("void rtcTick()", 1)[1].split("bool parseHHMM(", 1)[0]
        self.assertIn("g_ntpSynced || motor_policy::isHttpsOrigin(API_BASE_URL)", rtc_fn)

    def test_https_boot_sync_waits_for_sntp_epoch(self):
        net_fn = SKETCH.split("void networkTask(", 1)[1].split("void setup()", 1)[0]
        self.assertIn("motor_policy::isHttpsOrigin(API_BASE_URL) && static_cast<uint32_t>(time(nullptr)) < MIN_VALID_EPOCH", net_fn)
        self.assertLess(net_fn.index("time(nullptr)) < MIN_VALID_EPOCH"), net_fn.index("if (!didBootSync)"))

    def test_command_queue_cap_prevalidation_and_queue_before_journal_advance(self):
        fn = SKETCH.split("void pollCommands()", 1)[1].split("void networkTask(", 1)[0]
        self.assertIn("if (!journalReady || !acknowledgePending()) return;", fn)
        self.assertIn("MAX_CMD_BATCH", fn)
        self.assertIn("id <= previous", fn)
        send_idx = fn.index("xQueueSend(g_cmdQueue, &cmd")
        save_idx = fn.rindex("saveJournal();")
        self.assertLess(send_idx, save_idx, "xQueueSend must succeed before journal.lastId is advanced and saved")
        self.assertIn("!= pdTRUE", fn)

    def test_durable_pending_ack_and_http_failure_backoff(self):
        self.assertIn("uint8_t  pending;", SKETCH)
        self.assertIn("journal.format == 2", SKETCH)
        self.assertIn("bool acknowledgePending()", SKETCH)
        self.assertIn("void queuePendingAck(", SKETCH)
        self.assertIn("if (status != 404 && status != 409) return false;", SKETCH)
        self.assertIn("motor_policy::failureBackoffMs(g_httpFailureStreak)", SKETCH)


if __name__ == "__main__":
    unittest.main()
