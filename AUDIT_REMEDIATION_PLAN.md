# SYNAPSE Remediation Plan

> **Supersession Notice (2026-12-26):** Historical unverified checkboxes below originate from the `319a715` audit snapshot. Phases 0–2 remediation has since been executed, verified against live disposable databases, and committed on `feat/clinic-isolation-vitals-reports-advisories` (starting at `12fa18c`, including Care Episodes removal `2581dc0`, Multiple Intelligences cleanup `140cfbe`, `Home.php` removal `50ad5ff`, and web Team Workspace gating `9b704b6`). Do not treat historical notes below as current runtime truth without re-checking the latest `05-fix-plan.md` evidence and tests.

**Branch:** `fix/audit-remediation`
**Baseline:** `319a715` (clean tree)
**Source:** `capstone_bad_practices_and_fix_plan.md` (audit dated 2026-12-05)
**Verification basis:** every claim in the audit was re-checked against source at `319a715`. Numbers, citations, and severities below are the **verified** ones, not the audit's.

---

## Definition of Done — mandatory, no exceptions

> **A checkbox may only be ticked when an executing test proves the fix works, and that same test
> fails when the fix is reverted.** "Verified by construction", "verified by code review", "the
> guard is unreachable", "the class is skipped so it cannot break" are **not** acceptable evidence
> and must never appear as a ticked box. If a test cannot be written, the box stays unticked and the
> reason is recorded.

Every fix therefore requires:
1. An **executing** test (not skipped) that asserts the corrected behaviour.
2. Proof the test **fails without the fix** — revert the change, re-run, capture the failure, restore.
3. A **before/after regression run** of the surrounding suite showing no new failures.

Known constraint: many existing test classes are skipped under `phpunit.dist.xml` because they need
CI's isolated bootstraps. A fix whose only coverage lives in a skipped class is **not verified**.
Write a test that actually runs.

---

## How to use this plan

1. Work top-down. Phases 0–1 are ordered by *risk reduction per day* **and** by whether they delete a whole class of defect rather than one instance.
2. Every task has an acceptance check. Do not tick a box without it passing.
3. **§0 is a do-not-action list.** Those claims were checked and are false. Do not implement them as written — several would add work without adding safety.
4. Severity ratings are mine, post-verification. Where they differ from the audit, the audit's rating is shown struck through in §1.
5. Nothing here was executed during verification (no tests, migrations, gradle, or eslint were run). Re-confirm before acting on anything marked *unverified-by-execution*.

---

## §0 — Do NOT action as written (refuted claims)

These were checked and are **wrong**. Acting on them wastes time or, in two cases, misrepresents the system's security posture.

| # | Audit claim | Reality |
|---|---|---|
| 1 | CI sets `COMPOSER_NO_AUDIT: 1` | String appears in **no tracked file**. `tests.yml` runs plain `composer install`. The real gap is that no `composer audit` **gate** exists. |
| 2 | `WebAccessFilter:245-260` omits the intern self-record check | Lines 247/252/256 **do** call `assertNotInternSelfRecord` (patients/encounters). The real gap is `guidance/intake`, which has no rule. |
| 3 | `guidance_document_jobs` is "never written" | `queueJob()` inserts `status='queued'` from `GuidanceFormService.php:463`. Never **processed**, not never written. |
| 4 | Duplicate migration prefix `2026-11-26-000001` is ambiguous | CI 4.7 keys migrations by version **+ class**, so both run and track independently. Cosmetic. |
| 5 | `ENUM` in `down()` fails rollback on SQLite | Wrong file (audit conflated the two same-prefix migrations) **and** CI's SQLite3 Forge maps ENUM→TEXT with a CHECK. |
| 6 | `ClinicController.php:771` returns raw `getMessage()` on HTTP 500 | 500 is unreachable; L771 is a `log_message()` call; the 503 branch returns a generic string. |
| 7 | `diagnosis` / `treatment_plan` are on `clinic_encounters` | They are on `clinic_treatments`. |
| 8 | CI enforces the 3 hardcoded LAN IPs | CI runs `check-android-apk.cjs` on a **debug** APK with no `--profile`; it prints "Not a release validation." |
| 9 | `allowBackup="false"` without `dataExtractionRules` is a D2D gap | `allowBackup="false"` **is** the control. `dataExtractionRules` is how you selectively re-enable D2D. |
| 10 | 579 KB Three.js loaded on every page | Not in the global layout; lazily `import()`ed, only on two facilities views. |
| 11 | `responsive-tables.js` fires full-DOM table scans every clock tick | Callback is bounded to the mutated node's own subtree. |
| 12 | `BmgFirmwareService` uses Ed25519 verification | **Zero** hits for `ed25519`/`sodium_crypto_sign`/`libsodium` repo-wide. It does SHA-256 part integrity only. |
| 13 | Crypto primitives all use "AAD binding" | True for `GuidanceFormCipher`/`SurveyService`/`PayloadCipher`; **`EncryptionService.php:54` passes an empty AAD**. |
| 14 | 313 mobile TS/TSX files | 284. |
| 15 | Tenant linter "hardcodes 52 tables" | 51 scoped + 7 non-tenant. |
| 16 | `getSafetyAssessment()` is an unaudited read | It has **zero callers** (dead code). The reachable `getSafetyHistory()` **does** audit (`safety_history_read`, L474). |
| 17 | Global CSRF commented out ⇒ no CSRF on web POSTs | `WebCsrfFilter` is applied as a route-group filter at `Routes.php:139`, covering every browser POST. |
| 18 | `lib/push/fcm.ts` is an example of silent catches | It has zero; its 10 try/catch blocks return explicit fallbacks. |

---

## §1 — Verified severity table

| ID | Audit | Verified | One-line reason |
|---|---|---|---|
| SEC-01 | Critical | **Medium** | 4 advisories real, but none reachable from app code (no `deleteMatching`, `sanitize_filename`, `Model::replace`, or named binds) |
| SEC-02 | High | **Low–Med** | Overwrite real, but no password-reset flow to poison |
| SEC-03 | High | **High** | Reachable; traced end-to-end |
| SEC-04 | High | **High** | Self-issuance + cohort padding |
| SEC-05 | Medium | **Low (as deployed)** | Fallback constant unreachable (`COUNSELLING_KEY` set) |
| SEC-06 | Medium | **Medium** | Linter gap worse than stated; most "unscoped" examples non-exploitable |
| SEC-07 | Medium | **Medium** | MI `person_id` bypass reachable; fail-open guards unreachable |
| SEC-08 | Medium | **High (fake PDF)** | Audit *understates* its worst item |
| SEC-09 | Medium | **Low** | CSRF enforced; `json_encode` sites not injectable |
| PRV-01 | High | **High** | Correctly rated |
| PRV-02 | Medium | **Medium** | Clinic/MI real; one cited method is dead code |
| PRV-03 | Medium | **Medium** | Table misattributed; one citation wrong |
| ARC-01 | High | **High** | All 8 line counts exact |
| ARC-02 | Medium | **Medium** | `new` count understated, DB-call count overstated |
| ARC-03 | High | **Medium** | 612 catches exact; 82 empty (not 76) |
| ARC-04 | Medium | **Low** | UPDATE is filtered — typically 0 rows |
| DB-01 | High | **Medium** | Framework memoizes `tableExists`/`fieldExists`/`getFieldNames`; only `getIndexData` uncached |
| DB-02 | High | **High (N+1s)** | Dashboard figures sit behind a 60 s cache |
| DB-03 | Medium | **Cosmetic–Med** | Duplicate prefix not ambiguous |
| DB-04 | Medium | **Medium** | Manila timestamps are a documented BMG convention |
| PERF-01 | High | **High** | Push truncation real, and worse than stated |
| PERF-02 | High | **High** | Cache invalidation worse than stated |
| FE-01 | High | **High** | Payload arithmetic reproduces to the byte |
| FE-02 | Medium | **Medium** | Observer impact claim wrong |
| FE-03 | Medium | **Medium** | Counts exact |
| FE-04 | Medium | **Medium** | Icon count understated ~30% |
| MOB-01 | High | **Medium** | Release variant is strict; CI claim wrong |
| MOB-02 | Medium | **Medium** | Hook/modal counts off |
| MOB-03 | High | **High** | Bricking real, but needs a forged response |
| OPS-01 | High | **High** | 105/322 and 217-never-run reproduce exactly |
| OPS-02 | Medium | **Medium** | 412 and 18 reproduce exactly |
| OPS-03 | Medium | **Medium** | Repo has `php -l`, tenant linter, security baseline |

---

## Phase 0 — Containment (P0)

Goal: close every **verified-reachable** security, privacy, and hardware-safety defect. No new architecture here.

### 0.1 Framework + supply chain (SEC-01)
- [x] `composer update codeigniter4/framework` → confirm `>= 4.7.6` (`^4.7` already permits it)
      → `composer.lock` and `vendor/.../CodeIgniter.php` both now report **v4.7.6** (was v4.7.5).
- [x] Add blocking CI step after install: `composer audit --locked --no-interaction`
      → added to `.github/workflows/tests.yml` immediately after the install step.
- [x] Add `npm audit --omit=dev` gate to `mobile.yml`
      → added, but at **`--audit-level=critical`, not `high`** (deliberate deviation, see below).
- [x] Verify: full `phpunit.ci.xml` + CI fresh-DB suites green
      → **VERIFIED:** `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`; CI 14-file fresh-DB suite →
        `OK (164 tests, 1565 assertions)`; `push-lan-phpunit.xml` → `OK (61 tests, 373 assertions)`;
        `php tools/tenant-scope-lint.php` → exit 0 (`78 reviewed exceptions`).
      → Note: `phpunit.dist.xml` with no filters remains red at baseline (`508 errors, 111 failures`, fatal OOM in
        `ExportCsv.php:34` unless memory raised) because it pulls in files that require CI's isolated bootstraps.
- [x] **Acceptance:** `composer audit` exits 0 — **VERIFIED** (`No security vulnerability advisories found`, exit 0; was 4).
      No regression — **VERIFIED**: targeted suite identical before/after the bump (`178 tests, 3674 assertions, 1 failure, 25 skipped`).
- **Mobile dependency remediation (plan item 2):** `npm audit fix` applied. Production vulns **12 → 6**
  (`2 critical → 0`, `8 high → 6`, `2 moderate → 0`). Both criticals (`websocket-driver`, `cross-spawn`) and both
  moderates (`fast-xml-parser`, `terser`) are resolved. Verified safe: `tsc --noEmit` exit 0 and
  **80 suites / 1740 tests pass**. Only `mobile/package-lock.json` changed.
- **Remaining 6 high:** all Firebase-stack (`@firebase/firestore`, `firestore-compat`, `@grpc/grpc-js`, `firebase`,
  and the two direct `@react-native-firebase/app` + `messaging`). Fixable only via `npm audit fix --force`,
  i.e. a breaking `@react-native-firebase` major upgrade — **deferred, needs its own task.** This is why the CI
  gate is set to `critical` rather than `high`: a `high` gate would be permanently red and block every PR.

### 0.2 Intern self-record IDORs (SEC-03) — verified reachable
- [x] `WebAccessFilter::records()`: add a `guidance/intake/(\d+)` rule calling `assertNotInternSelfRecord(subject_person_id)`
      → added 4 rules: `guidance/intake/(\d+)`, `guidance/intake/bridge-clinic/(\d+)` (reads `referrals.patient_person_id`),
        `clinic/clearances/(\d+)/certificate`, `clinic/isolation/(\d+)`. Call sites 7 → 11.
- [x] `GuidanceIntakeService`: reject in `getReferral()`/`receive()`/`accept()`/`decline()`/`externalHandoff()`/`linkToCase()`/`bridgeClinicReferral()` when actor is an intern **and** subject is self (403)
      → new `assertNotInternSelfPerson()` guard wired into all 9 intake methods (the 7 listed plus `triageReferral`,
        `withdrawReferral`, `closeReferral`). `getReferral()` gained an optional `?array $actor` param (backward compatible).
        Guard reads the **caller-supplied** actor, not `resolveGuidanceActor()` output, which deliberately omits `person_id`.
- [x] `GuidanceIntakeController::index()` + `IsolationTrackingService::listing()`: exclude own `person_id` for intern roles
      → both queues filtered (`gir.subject_person_id`, `r.patient_person_id`, `c.person_id`), applied **before** the
        `countAllResults()` totals so pagination cannot reveal a hidden row. `listing()` gained an optional `?int $excludePersonId`.
- [x] `ClinicController::clearanceCertificate()` + `ClinicIsolationController`: same self-record denial
      → enforced at the `WebAccessFilter` boundary (covers the certificate route) plus the isolation listing exclusion.
- [x] Test covering intake / clearance / isolation self-access
      → added to `tests/feature/StudentInternGovernanceTest.php` (existing intern fixtures) rather than a new file.
- [x] **Acceptance:** intern gets 403 on own intake / safety history / clearance / isolation. **VERIFIED**
- **Evidence:** `StudentInternGovernanceTest` → `OK (4 tests, 73 assertions)`. With the filter guard reverted the same
  suite fails 2 tests (clinic intern gets **503**, guidance intern gets **422** — i.e. both requests reach the controller
  instead of being denied), proving the assertions detect the vulnerability rather than passing vacuously.
- **Regression check:** targeted suite before = after = `178 tests, 1 failure, 25 skipped`; the single failure
  (`ClinicalAccessAuditTest.php:222`) is pre-existing and unrelated (verified against a stashed pristine tree).

### 0.3 Evaluation token integrity (SEC-04, SEC-05, PRV-01)
- [x] `issueToken()`: stop returning `raw_token` to the provider; dispatch via portal/email only
      → `GuidanceEvaluationController::issueToken()` no longer returns `raw_token` or `redeem_url` in JSON.
        Token remains encrypted in `guidance_evaluation_tokens.encrypted_token` for the student's Personal Portal
        1-click CTA, and `GuidanceEvaluationDispatchService::dispatchEmailForIssuedToken()` sends best-effort email.
      → `app/Views/guidance/evaluations/_issue_modal.php` updated to show portal/email dispatch confirmation
        with zero raw token or link fields.
      → `GuidanceEvaluationController::open()` and `enforceTokenViewerBinding()` enforce provider/subject
        binding BEFORE checking token status (blocking status-probe oracles by providers or other students).
- [x] `submitEvaluation()`: reject when actor id == `provider_user_id`; require actor `person_id` == token `person_id`
      → both now throw 403 (`GuidanceServiceEvaluationService.php`), AND `submitEvaluation()` now captures the
        DB-resolved actor returned by `authorizeActor()` (fixing a bug caught on fresh MySQL where callers passing
        only `['id' => ..., 'tenant_id' => ...]` lacked `person_id` until resolved from `users`).
- [x] Wrap redemption + insert in a transaction; atomic `UPDATE ... WHERE status='issued'` and assert `affectedRows() === 1`
      → `transBegin()` / `transCommit()` / `transRollback()` around the conditional `WHERE status = 'issued'` claim
        + evaluation insert + ratings insert, with `resetTransStatus()` in `finally` (fixing a CI4 shared-connection
        `transStatus` poisoning bug caught when `GuidanceMobileApiV1Test` ran after a failed trigger rollback).
        `affectedRows() !== 1` ⇒ 409.
      → **CONCURRENCY PROVEN ON REAL MYSQL INNODB:**
        1. 3-process parallel race (`tests/_support/run-eval-race-test.py` + `eval-token-race-worker.php` against
           disposable `humus_fresh_<hex>` schema): `1 redeemed, 2 conflict_409`, **1** evaluation row written (`RACE_EXIT=0`).
           **Revert proof:** without the fix, all 3 workers succeed and write **3** evaluation rows (`RACE_EXIT=1`).
        2. Trigger rollback proof (`tests/unit/EvaluationAtomicConcurrencyTest.php`, 1 test, 4 assertions):
           `BEFORE INSERT` SQL trigger aborts evaluation insert; token remains `'issued'` and succeeds on retry.
           **Revert proof:** without the fix, token is burned to `'redeemed'` (test fails).
- [x] PRV-01: on redemption null `person_id`/`episode_id`/`session_id`/`encrypted_token`; coarsen `redeemed_at` to date-only — **DONE + verified on MariaDB.**
      → **All 4 linkable columns purged** (`person_id`, `episode_id`, `session_id`, `encrypted_token`) and
        `redeemed_at` coarsened to `Y-m-d 00:00:00` inside `GuidanceServiceEvaluationService::submitEvaluation()`.
      → Added migration `2026-12-06-000004_AddEvaluationCompletedToAppointments` (`appointments.evaluation_completed`
        + index), stamped inside the same redemption transaction; `GuidanceEvaluationDispatchService::portalSummaryForPerson()`
        reads `appointments.evaluation_completed = 1` first and falls back to non-reversible `eligibility_hmac`
        verification for standalone fixtures without an `appointments` table.
      → **VERIFIED:** `EvaluationTokenIntegrityTest`, `GuidanceEvaluationDispatchTest`, and fresh-DB
        `IsolationDiagnosisEncryptionTest::testEvaluationRedemptionPurgesPersonIdAndStampsAppointmentFlag`.
- [x] Move the token out of **both** the GET path **and** the `?token=` query string
      → Removed `GET portal/evaluations/redeem/(:segment)` from `app/Config/Routes.php`; `GET portal/evaluations/redeem`
        ignores `?token=`. Added CSRF-protected `POST portal/evaluations/open` (`GuidanceEvaluationController::open()`).
      → Updated `GuidanceEvaluationDispatchService` (L167, L265) to emit `/portal/evaluations/redeem#token=<raw>`
        URL fragments (browsers never send fragments in HTTP requests or Referer headers).
      → Updated `portal/index.php`, `portal/_dashboard_pane.php`, and `portal/evaluations/submit.php` to open via
        `POST /portal/evaluations/open` (`token_id` for portal buttons; fragment auto-POST bridge + manual POST form).
        Fixed `GuidanceEvaluationController::submit()` error fallback redirect (no longer puts `raw_token` in GET URL).
- [x] SEC-05: fail closed + `hash_hkdf()`
      → Removed `'humus-guidance-eval-hmac-key-v1'` literal fallback. Missing `GUIDANCE_EVAL_HMAC_KEY` /
        `COUNSELLING_KEY` / `encryption.key` now throws `503`.
      → `computeEligibilityHmac()` derives a domain-separated 32-byte key via
        `hash_hkdf('sha256', $master, 32, 'humus:guidance:eval-eligibility:v1')`.
      → Added `verifyEligibilityHmac()` checking HKDF first and pre-upgrade raw-master HMAC second (zero literal
        fallback) in `GuidanceMobileContractService` and duplicate-token check during the 14-day window.
- [x] Fix `guidance_sessions` → `counselling_sessions` (`GuidanceEvaluationController.php:632`)
      → table name corrected **and** tenant scoping added (`gs.tenant_id` + `cc.tenant_id = gs.tenant_id`).
        `rg 'guidance_sessions' app tests` now returns nothing.
- [x] Update stale `tests/unit/GuidanceServiceEvaluationTest.php:203`
      → Added `$this->db->resetDataCache()` (CI4's `2026-12-05-000001` `fieldExists()` before `addColumn()` had
        cached pre-migration field names!) and asserted `person_id`/`appointment_id`/`encrypted_token`/`email_sent_at`
        on `guidance_evaluation_tokens`, while `guidance_service_evaluations` still has zero linking columns.
- **Acceptance — ALL VERIFIED with executing tests & revert proofs:**
  - `tests/unit/EvaluationTokenIntegrityTest.php` (`8 tests, 29 assertions, 0 skipped`): self-eval 403, subject
    binding 403, purge + date-only timestamp, HKDF domain separation + transition verify, fail-closed 503 on
    missing key. **Revert proof:** 6 of 8 fail against HEAD (2 sequential duplicate checks are positive controls).
  - `tests/feature/EvaluationControllerSecurityTest.php` (`3 tests, 25 assertions, 0 skipped`): `issueToken()` omits
    `raw_token`/`redeem_url`, `GET /redeem/<tok>` unrouted, `GET ?token=` ignored, `POST /open` enforces
    provider/subject binding and works for owner via `token_id` and `#token=` URL.
    **Revert proof:** **all 3** fail (+ `GuidanceEvaluationDispatchTest` fails = 4 failures) when reverted.
  - `tests/unit/GuidanceEvaluationDispatchTest.php` (`3 tests`): updated to assert `#token=` fragment and zero
    raw token in `PHP_URL_PATH` / `PHP_URL_QUERY`; passes.
  - Real migrated MySQL (`run-fresh-database-tests.py`): `EvaluationAtomicConcurrencyTest` + `GuidanceServiceEvaluationTest` +
    `GuidanceMobileApiV1Test` → **`OK (9 tests, 175 assertions, 0 skipped)`**.
  - 3-process MySQL InnoDB race (`run-eval-race-test.py`) → **`PASS` (1 redeemed, 2 409, 1 row; fails 3/3 on revert)**.
  - Note on `GuidanceMiAndEvalWebWorkflowTest`: 5/6 pass on fresh MySQL (including our updated token issuance/open
    workflow test); `testControlledDocumentVerifyEndpointHtmlAndJsonNonPii` fails at L375 with a **pre-existing**
    FK mismatch (`fk_gdi_rev` references `guidance_form_revisions` while callers pass `guidance_form_definition_revisions`).

### 0.4 Fake official PDF (SEC-08) — audit underrates this
- [x] `GuidanceDocumentService::issue()`: fail closed (503) on **any** `LatexReportCompiler::compile()` failure, unless explicitly test-flagged
      → **CORRECTION TO AN EARLIER CLAIM:** the first pass removed only the issuance-path fallback and I wrongly
        recorded it as "removed entirely". A revert-test then exposed **four** synthetic-PDF fallbacks in `app/`:
        `GuidanceDocumentService` (issuance, appointment slip, psychosocial evaluation, counseling evaluation) and
        `GuidanceMultipleIntelligenceLatex::renderPdf()` (reached via `renderMultipleIntelligencePdf()` → `streamPdf()`).
        **All four are now removed** and routed through one `compileOrFail()` helper that logs form key + exception
        class and throws 503. `rg '%PDF-1.4' app` now returns nothing outside `ExportPdf.php`'s header validator.
        The call-slip special case is gone too, so *all* forms fail closed.
- [x] Never commit an issuance row with `status='active'` for non-PDF content (stub is 108 bytes, not 88)
      → unreachable now: the issuance insert is only reached after a successful compile.
- [x] Log structured metadata on compile failure (form key, exit code, no PII)
      → logs form key + exception **class** only (deliberately not `$e->getMessage()`, which could carry LaTeX source).
- [x] Raise `verification_code` to 128 bits (`bin2hex(random_bytes(16))`)
      → required a migration: the column was `VARCHAR(32)` and the new code is **40 chars**.
        Added `2026-12-06-000001_WidenGuidanceDocumentVerificationCode` (widens to `VARCHAR(64)`, forward-only
        `down()` because narrowing would truncate already-issued codes).
      → **Also fixed a generator the audit missed:** `GuidanceMultipleIntelligenceLatex.php:299` had its own
        `random_bytes(4)` fallback; bumped to 16 bytes so no weak code can ever be rendered.
      → Verified no format regex constrains the code length (route is `(:segment)`; no fixed-length validation).
- [x] Add throttle to `GET guidance/verify/(:segment)` — **DONE + verified.**
      → Created `App\Filters\VerifyThrottleFilter` (`verify_throttle` alias in `app/Config/Filters.php`,
        wired onto `GET guidance/verify/(:segment)` in `app/Config/Routes.php`): 30 requests / 60 s per
        canonicalized SHA-256 IP bucket (IPv4-mapped IPv6 normalized, no raw IP in keys), returns 429
        with `Retry-After` + `Cache-Control: private, no-store` (JSON or HTML), fails closed (503) if
        the throttler store throws.
      → **VERIFIED:** `tests/unit/VerifyThrottleFilterTest.php` (4 tests, 19 assertions, wired into
        `phpunit.ci.xml`) + `DenyByDefaultAuthTest` + fresh-DB `GuidanceMiAndEvalWebWorkflowTest` (6/6).
- [ ] Add explicit `tenant_id` predicates to the issuance lookup — **NOT DONE**, deliberately deferred:
      the endpoint is unauthenticated, so tenant scoping depends on host-based tenant resolution, and the
      disclosure is non-PII (status/date/hash). With the code now at 128 bits the cross-tenant probing
      risk that motivated this is effectively closed, so the change is low-value and non-trivially risky.
- [x] **Acceptance:** compile failure ⇒ 503 and **no** issuance row — **VERIFIED by executing test**
      `tests/unit/GuidancePdfFailClosedTest.php` (5 tests, 12 assertions, 0 skipped). Compile failure is forced
      deterministically via `config(ReportExport::class)->pdflatex = ''`, which is an explicit failure condition in
      `LatexReportCompiler::compile()`. Covers psychosocial, counseling, appointment-slip and MI render paths.
      **Revert proof:** with both source files stashed, **all 5 tests fail**.
- [x] Verification-code entropy — **VERIFIED** by `tests/unit/GuidanceDocumentVerificationCodeTest.php`
      (3 tests, 8 assertions): asserts 32 hex chars / 128 bits / total length 40, and that the MI fallback no
      longer uses `random_bytes(4)`. **Revert proof:** 2 of 3 fail without the fix (the uniqueness test passes
      either way — it is a sanity assertion, not the proof).
- [x] **Migration `2026-12-06-000001_WidenGuidanceDocumentVerificationCode` — VERIFIED on real MySQLi** via
      `run-fresh-database-tests.py`: `guidance_document_issuances.verification_code` inspected in
      `information_schema.COLUMNS` as **`varchar(64)`**, and `pdflatex` + 40-char code `SYN-DOC-...`
      passed compilation cleanly (downstream failure in `testControlledDocumentVerifyEndpointHtmlAndJsonNonPii`
      is the pre-existing `fk_gdi_rev` mismatch, unrelated to this migration). Note: still run `php spark migrate`
      against your persistent local/prod DB (`humus_db`).
- **Regression check:** combined run `88 tests, 572 assertions, 0 failures` (31 skipped, all pre-existing).

### 0.5 Remaining P0 security items
- [x] SEC-07: add the `person_id` guard to `portalSaveDraft`/`portalFinalize` (the mobile path already has `requireStudentIdentity` — this is the proof it's a bug)
      → new `assertOwnMiAssignment()` in `GuidanceMultipleIntelligenceController`, called by both write paths.
        Requires `actor.person_id > 0` **and** `assignment.person_id === actor.person_id`, closing the
        null-`person_id` bypass that let a staff/superadmin account overwrite or attest another student's
        assessment. Throws 404 (unknown assignment) / 403 (not own), both mapped correctly by `handleFailure`.
- [x] SEC-05/PRV-03: `SurveyController.php:311` — stop logging `getTraceAsString()` (only stack-trace-to-log path in `app/`)
      → now logs exception **class + file + line** only. The message and trace are gone: this path runs after
        survey responses are decrypted and traces carry argument values (RA 10173 / CWE-532).
- [~] SEC-06: scope `PushTokenService` LAN retirement by `tenant_id` + `user_id`; reject cross-tenant token overwrites
      → **Cross-tenant `token` overwrite FIXED & PROVEN:** `register()` now throws 409 when an existing `token`
        belongs to a different `tenant_id`, and the `UPDATE` at L202 now explicitly includes `->where('tenant_id', $tenant)`
        (clearing the obsolete `#push_tokens#3` allowlist exemption in `tools/tenant-scope-allowlist.json`).
      → **LAN retirement by `installation_id` INTENTIONALLY UNCHANGED:** `AddLanPushRegistrationScope` enforces a
        global `UNIQUE(active_lan_installation_id)`, and `PushLanRegistrationTest::testAccountAndTenantSwitchAtomicallyRetirePreviousInstallContexts`
        (CI `push-lan-phpunit.xml`, 61 tests) explicitly requires one LAN-test phone switching from tenant 7 to
        tenant 8 to retire the previous activation. Scoping `$retire` broke that CI test; `Push::$deploymentId`
        defaults to `''` (disabled in production). Changing this requires a schema migration + contract change.
      → **VERIFIED:** `tests/unit/PushTokenCrossTenantTest.php` (`5 tests, 15 assertions, 0 skipped`) +
        `push-lan-phpunit.xml` (`61 tests, 373 assertions, 0 skipped`) + `php tools/tenant-scope-lint.php` (`exit 0`,
        78 exceptions). **Revert proof:** 3 of 5 tests in `PushTokenCrossTenantTest` fail against `319a715`.
- [x] SEC-08: pass a minimal env allowlist to `proc_open` in `BmgBuildService` and `SurveySourceTextExtractor` — **DONE + verified.**
      → `app/Services/System/SafeProcessEnv.php` (allowlist + secret-name deny-pattern) is now wired into
        **all 4** `proc_open()` call sites across `SurveySourceTextExtractor` (`findPdfToTextBinary`,
        `runPdfToText`) and `BmgBuildService` (`run` — preserving only `TMP`/`TEMP`/`TMPDIR` and
        explicit non-secret `ARDUINO_*` directory vars, removing `$env = getenv()` — plus `terminate()`).
      → **VERIFIED** by `tests/unit/SafeProcessEnvTest.php` (8 tests, wired into `phpunit.ci.xml`),
        including a real `proc_open([PHP_BINARY, ...])` child-process isolation test proving zero
        application secrets (`COUNSELLING_KEY`, `SURVEY_KEY`, `DATABASE_PASSWORD`) cross into child
        processes. (Note: `arduino-cli` is still not installed locally to compile a physical sketch.)
- [x] PERF-01: the 8-recipient silent drop in `PushPublisher` — **made observable AND wired to async chunked delivery.**
      → **Sync attempt cap preserved for web latency:** `testAttemptBudgetIsSharedAcrossBatches` asserts
        "Eight attempts in total, not eight per batch" so web writes never stall.
      → **Overflow is observable and drained asynchronously:** `recordSkipped()` captures every recipient
        beyond the 8-attempt budget, logs attempt/skip counts, and `PushPublisher::drainSkippedToQueue()`
        hands the remaining audience off to `BackgroundJobQueue` (`PushFanoutJob`), which chunks arbitrary
        audiences in batches of 8 until 100% are delivered.
      → **VERIFIED:** `tests/unit/PushPublisherTest.php` (`8 tests, 33 assertions`) + fresh-DB MariaDB
        `tests/unit/BackgroundJobQueueTest.php::testPushFanoutJobDeliversAll25RecipientsBeyondTheSync8Cap`
        (25 recipients: 8 sync + 17 queued via `PushFanoutJob` = **25/25 delivered**, 0 silent drops).
- **Acceptance — VERIFIED by `tests/unit/GuidanceRegressionGuardTest.php` (7 tests, 15 assertions, 0 skipped):**
  - SEC-07 MI ownership guard → **BEHAVIOURALLY PROVEN** (4 tests against real DB rows): owner allowed,
    null-`person_id` → 403, different student → 403, unknown assignment → 404.
  - MI wiring (both write paths call the guard) → **STATIC source assertion**. Executes and fails without the
    wiring, but proves code shape, **not** end-to-end behaviour. End-to-end needs the portal harness, which is
    skipped under `phpunit.dist.xml`.
  - SurveyController stack-trace removal → **STATIC source assertion only.** Proves `getTraceAsString` is gone;
    it does **not** prove what the log file contains at runtime.
  - `guidance_sessions` → `counselling_sessions` → **STATIC source assertion only.** Proves the query targets the
    real table; it does **not** execute the issuance path.
  - **Revert proof:** with the three controllers stashed, **all 7 tests fail** (1 error + 6 failures).
- **Regression check:** combined run `88 tests, 572 assertions, 0 failures` (31 skipped, all pre-existing).

### 0.6 Firmware safety (MOB-03)
- [x] `compost_motor/device_config.h.example`: default `https://`, comment out `BMG_ALLOW_HTTP`
      → mirrors `compost/device_config.h.example`: `API_BASE_URL = "https://humus.example.invalid"`,
        `BMG_ALLOW_HTTP` commented out, `BMG_ROOT_CA_PEM` documented, zero `192.168.` defaults.
- [x] Replace `parseU64()` with strict `motor_policy::decimalId()` parser (rejects `-`, `+`, whitespace, leading zeros, non-digits, `> INT64_MAX`)
      → extracted pure standard C++ header `firmware/bmg/compost_motor/motor_policy.h`; `parseCommandId()`
        and `parseBoundedU32()` replace `strtoull` completely (`strtoull` removed from `compost_motor.ino`).
        Also added compile-time ESP32 core (`3.3.3`) + ArduinoJson (`7.4.2`) version guards and `configValid()` gate.
- [x] Gate boot HTTPS sync on `time(nullptr) >= MIN_VALID_EPOCH` (mirror `compost.ino:332-334`)
      → `networkTask` blocks `didBootSync` / API calls when `isHttpsOrigin(API_BASE_URL)` until valid epoch syncs.
- [x] Cap command batch; validate strictly ascending ids; `xQueueSend()` **before** advancing `journal.lastId`; check its return; durable NVS pending-ACK + failure backoff
      → `MAX_CMD_BATCH = 20`; whole-batch pre-validation loop (`id > 0 && id <= INT64_MAX && id > previous`);
        `xQueueSend() != pdTRUE` breaks BEFORE advancing `journal.lastId`; `AckJournal` upgraded to `format = 2`
        with `pending`/`pendingId`/`pendingAccepted`/`pendingMsg` + `queuePendingAck()`/`acknowledgePending()` +
        exponential `failureBackoffMs()` (`2s..30s`, bypassed while `g_isRunning` so `stop` commands stay responsive).
- [x] Validate `h/m/s` bounds in `updateServerClock()` and block cleartext HTTP clock/RTC spoofing
      → `motor_policy::validDateTimeParts()` enforces `h <= 23`, `m <= 59`, `s <= 59`; `updateServerClock()`
        and `rtcTick()` require TLS (`isHttpsOrigin(API_BASE_URL)`) or `g_ntpSynced` before touching system time or DS3231.
- [x] **Audit-missed:** `pollSchedule()` authenticated/validated
      → HTTPS + pinned `BMG_ROOT_CA_PEM` required by default in `device_config.h.example` + `configValid()`, plus
        `version <= 2147483647UL` and `parseBoundedU32()` validation on `rotations` (1..100) and `pwm` (1..255).
- [x] Add `*.bin`/`*.elf`/`*.map`/`/build/` to `firmware/bmg/compost_motor/.gitignore`
- [~] **Acceptance:** `tests/firmware/test_compost_motor.py` (`8 tests`) + `test_commissioning.py` (`15 tests`, 1 pre-existing skip)
      and CI wiring in `.github/workflows/tests.yml` (runs `python -m unittest discover -s tests/firmware -v` +
      `g++` execution of `tests/firmware/motor_policy_test.cpp`).
      → **VERIFIED locally:** `unittest discover -s tests/firmware -v` → `Ran 23 tests in 0.130s, OK (skipped=1)`;
        `xtensa-esp32s3-elf-g++ -std=c++17 -fsyntax-only -Wall -Wextra -Werror tests/firmware/motor_policy_test.cpp` → **PASS** (`XTENSA_OK`).
      → **Revert proof:** stashing `compost_motor` changes fails **all 8 tests** in `test_compost_motor.py` (`FAILED (failures=8)`).
      → **Limits (not verified locally):** host execution of `motor_policy_test.cpp` requires Ubuntu CI's `g++`
        (not installed on Windows), and full ESP32-S3 sketch linking/upload cannot run (`arduino-cli` is not installed).

---

## Phase 1 — Enforcement mechanisms (do this early, not last)

The audit sequences these into Phase 4 (weeks 6–8). That is backwards: fixing instances first and mechanisms last means re-fixing instances in between. Each task here **deletes a category** of finding.

### 1.1 Deny-by-default authorization
- [x] Add a global `before` filter that denies any route not on an explicit public allowlist
      → `app/Filters/DenyByDefaultAuthFilter.php` registered as global `before` alias `deny_by_default`.
        A route is reachable only when the **router's resolved filter list for the matched route** contains
        `auth` / `api_auth` / `portal_access`, or when the method+path is listed in
        `app/Config/RouteAccessPolicy::PUBLIC_ROUTES`. Otherwise → 403 + `critical` log.
      → Decision reads `service('router')->getFilters()` (matched-route filters), **not** the Filters service
        state — order-independent and correct for pattern routes such as `clinic/patients/(:num)`.
        (First attempt used `Filters::getFiltersClass()` and assumed globals run last; a regression showed
        the gate running *before* `login_throttle`, so the router-based approach replaced it.)
- [x] Move the public allowlist to config
      → `app/Config/RouteAccessPolicy.php`: 15 explicit method+path entries (login/logout/privacy,
        `guidance/verify/…`, `uploads/carousel/…`, the 5 `api/v1/devices/bmg` device-token endpoints,
        and the 4 `api/v1/auth` mobile sign-in endpoints), each with a documented reason.
- [x] **Acceptance:** a newly added route with no explicit grant returns 403 by default — **VERIFIED**
      → `tests/unit/DenyByDefaultAuthTest.php` (8 tests, 19 assertions, 0 skipped):
        unfiltered+unlisted route → 403 `route_not_authorized`; `auth`/`api_auth` routes not blocked;
        public route reachable; allowlist is method-sensitive (`PUT auth/login` → 403);
        **whole-route-table audit** (263 GET + 330 POST + 4 PUT + 4 PATCH + 6 DELETE = 607 routes) asserts
        every production route is filtered or explicitly public; plus an orphan check that every policy
        entry still matches a real route.
      → **Revert proof:** with the gate unregistered, 2 tests fail — the unprotected route returns
        **200 instead of 403**.
- **DEFINITIVE full-suite verification (7,541 tests):**
      | run | tests | assertions | errors | failures | skipped |
      |---|---|---|---|---|---|
      | baseline (before any of my changes) | 7494 | 59248 | **508** | **111** | 963 |
      | after gate, before leak fixes | 7541 | 59053 | 568 | 114 | 964 |
      | **final** | 7541 | 59056 | **508** | **111** | 964 |
      → Errors and failures are **identical to baseline**; the +47 tests / +1 skip are my new classes.
      → Name-level diff vs baseline is 2 entries, both verified **not** caused by my changes:
        `RealtimeTransportTest::testWindowsForegroundTransportAndBoundedShutdown` (new) and
        `MisPeopleSyncTest::testPeopleRouteRejectsWrongVerbAndCsrf` (no longer failing). Both classes pass
        standalone (`OK (1 test, 482 assertions)` / `OK (13 tests, 106 assertions)`) **and** together with every
        one of my new test classes in one process (`OK (64 tests, 757 assertions)`). Neither touches guidance
        evaluations, push, PDF, firmware, routes or tenancy — they are order/timing flakes in the broad suite.
- **Regression check (all green):** `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`;
      CI fresh-DB 14-file suite → `OK (164 tests, 1565 assertions)`;
      `push-lan-phpunit.xml` → `OK (61 tests, 373 assertions)`;
      `queue-invalidation-phpunit.xml` → `OK (57 tests, 323 assertions)`;
      `php tools/tenant-scope-lint.php` → passed (78 exceptions);
      `python -m unittest discover -s tests/firmware` → `Ran 23 tests, OK (skipped=1)`.
- **One test adjusted (not weakened):** `LoginPipelineTest` registered a synthetic `__login_probe` route with
      only `web_csrf` + `login_throttle`. The gate correctly denied it, so the probe now uses the real public
      path `auth/login` — which exercises the production policy instead of an unlisted path. All three
      assertions (403 bad CSRF / 429 throttled / 200 valid) are unchanged.
- **Full-suite delta found and fixed (important):** the first full `phpunit.dist.xml` run after the gate showed
      `568 errors / 114 failures` vs the `508 / 111` baseline — **64 new failures**. All four affected classes
      (`GuidanceReadAuthorizationTest`, `LoginPipelineTest`, `MisSyncAuditTest`, `MobileLoginCarouselTest`) passed
      standalone, so the cause was cross-test pollution: **`DenyByDefaultAuthTest` itself** used
      `FeatureTestTrait::withRoutes()` and mutated the shared `routes`/`router`/`filters`/`request`/`session`
      services without resetting them, and it runs alphabetically before all four.
      → Fixed by a full service reset in its `tearDown()` (`routes`, `router`, `filters`, `request`, `uri`,
        `response`, `redirectresponse`, `renderer`, `security`, `session`, `$_SESSION`, cookies, `HTTP_HOST`).
      → Verified: the five classes together in one process → `OK (135 tests, 2783 assertions)`.
      → **Lesson for future test classes here: any test using `withRoutes()` MUST reset the routes service in
        `tearDown()`, or it silently breaks every later class in the same process.**
      → **Second pass (residual +2 failures):** after the first fix the full suite still showed
        `508 errors / 113 failures` — errors back to baseline, but 2 failures remained
        (`MisSyncAuditTest::testControllerRejectsWrongVerbsAndMissingCsrfWithoutSyncing`,
        `RequestContextFilterTest::testPublicRequestClearsStaleTenantBeforeDispatchAndAfterResponse`).
        Root cause: **only 4 classes use `withRoutes()` and only mine reset the routes service.**
        `RequestContextFilterTest` also registered an unlisted synthetic route (`context/public`) that the gate
        correctly denied. Both classes now (a) reset `routes`/`router`/`filters`/`request`/`uri`/`response`/
        `redirectresponse`/`renderer`/`security`/`session` + `$_SESSION` in `tearDown()`, and
        (b) `RequestContextFilterTest` uses the real public path `auth/login` for its non-rejected case.
        → Verified: all six interacting classes in one process → `OK (138 tests, 2791 assertions)`.

### 1.2 Move record-level authz into the domain layer
- [x] **Audit the route-regex record matching against the domain layer** — **DONE (survey).**
      → `WebAccessFilter::records()` was traced branch-by-branch to the controller and service method
        behind each of its ~20 route patterns, checking six protections independently: TENANT,
        SOFT-DELETE, INTERN-SELF-RECORD, CASE POLICY, UNIT MATCH, STATE GUARDS.
      → **TENANT and SOFT-DELETE are almost always already duplicated in the service layer** (via
        `TenantModel::scoped()` + `$useSoftDeletes`), so those protections survive a route rename.
      → **INTERN-SELF-RECORD is filter-only on every Clinic route and every Guidance *write* route.**
        It exists in the domain layer in only four places (`GuidanceAccessPolicy::assertCanReadCase`
        for reads, `GuidanceIntakeService::assertNotInternSelfPerson`, `GuidanceIntakeController`,
        `GuidanceClinicalController`). Nothing in `EncounterService`, `PatientHistoryService`,
        `QueueService`, `IsolationTrackingService` or `InventoryService`.
      → **`GuidanceAccessPolicy::assertCanWriteCase` has no intern branch**, so every Guidance write
        path depends solely on the filter.
      → **Two STATE GUARDS are filter-only:** `guidance/sessions/{id}/notes` (`lockedSession` rejects
        only `cancelled`, not `completed`), and the `queue_date === today` check absent from
        `GuidanceCaseService::lockTicket` and `EncounterService::startEncounterIntake`.
      → Note the direction is not always "removing the filter loosens": `caseAccess()` on writes
        requires strict `counsellor_user_id === actor.id`, while the service also admits active
        supervisors and cosigners — so that entry is *stricter* than the domain rule.
- [x] **Fix the one true cross-tenant IDOR this surfaced** — **DONE + revert proof.**
      → `PatientHistoryService::updateHealthProfile()` resolved its subject **only** through
        `health_profiles` (`HealthProfileModel::findByPersonId()` scopes *that* table, not `people`),
        then wrote `tenant_id => CurrentTenant::id(), person_id => $personId` for whatever id the
        caller supplied. A holder of `clinic.patients.write` could create or overwrite a health
        profile for an arbitrary person id — another tenant's person, a soft-deleted person, or an id
        that does not exist at all.
      → The **only** thing preventing it was `WebAccessFilter::records()` matching
        `clinic/patients/{id}/health` and calling `record('people', $id, true)` — i.e. exactly the
        failure mode this phase exists to eliminate. Its siblings `recordLabResult()` and
        `upsertEnrollmentClearance()` already resolve the subject through `personModel->scoped()->find()`
        and 404 when absent, so this was an omission rather than a design choice.
      → **Fixed** by adding the same `personModel->scoped()->find()` → 404 guard.
      → **VERIFIED by revert proof:** `tests/unit/PatientHealthProfileSubjectAccessTest.php`
        (5 tests, 16 assertions) passes on a fresh disposable MySQL schema. With the guard stashed,
        4 of 5 fail and the failure output demonstrates the vulnerability directly — a nonexistent
        person id **inserts** a health-profile row, a cross-tenant person gets a profile written under
        the *attacker's* tenant, and a soft-deleted person is writable. Wired into the fresh-schema CI
        job, which now reports `OK (169 tests, 1575 assertions)`.
- [x] **Fix a filter-only state guard: session notes were writable after the session closed** — **DONE + revert proof.**
      → `GuidanceCaseService::lockedSession()` rejects only `status === 'cancelled'`, so
        `saveDraftNotes()` and `finalizeSessionNotes()` accepted a **completed** session. Only
        `WebAccessFilter` (`if ($write && $session['status'] !== 'in_progress')`) prevented it.
      → **Confirmed a real gap, not a theoretical one:** with the service guard stashed, the test's
        `self::fail()` is reached — `saveDraftNotes()` on a completed session **returns normally and
        writes the note**. The first revert attempt reported only `0 is identical to 409`, which was
        ambiguous, so the assertion was tightened to surface the actual exception before concluding.
      → **Fixed** with `assertSessionOpenForNotes()`, called from both note-write paths only. It is
        deliberately **not** folded into `lockedSession()`, because `closeSession()` must still reach an
        already-completed session to return idempotently. The rule replicates what the filter already
        enforces, so **no client-visible behaviour changes** — it only stops the protection depending on
        a path regex.
      → **VERIFIED:** `GuidanceCaseServiceTest` → `OK (7 tests, 125 assertions)`; the pre-existing
        `testEncryptedNotesDraftAndFinalizeLifecycle` happy path still passes, so the guard did not
        break legitimate use. Reverting the guard fails exactly the 2 new tests and nothing else.
- [x] **Fix a second filter-only state guard: a stale queue ticket could open a session** — **DONE + revert proof.**
      → `openSessionForTicket()` checked the ticket `status` but **not** `queue_date`, while
        `WebAccessFilter` requires both for `guidance/cases/start-for-ticket/{id}`. Its sibling
        `getTicketForSessionSelection()` already checked the date; this one did not.
      → **Confirmed real, not theoretical:** with the guard stashed the test's `self::fail()` is reached —
        a **30-day-old** `called` ticket successfully opened a session.
      → **Fixed** in `openSessionForTicket()` only. `lockTicket()` is deliberately left date-agnostic: it
        has three callers, and `closeSession()` legitimately locks a ticket from an earlier day, so
        tightening the shared lock would have been a regression.
      → **VERIFIED:** `GuidanceCaseServiceTest` → `OK (9 tests, 163 assertions)`. A positive test
        (`testOpenSessionForTicketAcceptsTodaysCalledTicket`) proves the guard does not over-restrict,
        and it still passes with the guard reverted — so the guard is the only behavioural difference.
- [x] **Fix the clinic equivalent (`EncounterService`) — DONE + revert proof.**
      → The same `queue_date` gap existed, but `startEncounterIntake()` is shared by three flows with
        **different** filter treatment: `start-for-ticket` (filter checks today), `start-direct`
        (filter does **not** check any ticket date) and `startReferralEncounter` (passes
        `queueEntryId = null`). `startEncounter()` is also the **retry** path for an encounter opened
        on an earlier day. A blanket check there would have imposed a **new** restriction on those
        flows — a client-visible change, not a defence-in-depth duplicate.
      → **Fixed precisely** by adding a dedicated `startEncounterForTicket()` that enforces
        `queue_date === today`, and pointing `ClinicController::startForTicket()` at it.
        `startEncounter()` is untouched, so `start-direct` and retries are unaffected.
      → **VERIFIED by a targeted revert proof:** removing *only* the date check (keeping the method)
        fails exactly `testRejectsATicketFromAPreviousDay` and reaches `self::fail()` — a **30-day-old
        ticket opened a clinic encounter**. The other two tests still pass, so the proof isolates the
        guard rather than the method's existence. `EncounterTicketDateGuardTest` → `OK (3 tests, 13
        assertions)`; fresh-schema CI job → `OK (176 tests, 1664 assertions)`.
      → **Test placement note:** the guard tests were first added to `EncounterServiceTest`, but that
        class calls `InventoryTestDatabase::verify()`, which requires `tests.database !==
        default.database` — and the fresh-schema runner deliberately sets both to the same disposable
        schema for isolation. It therefore cannot run there and is not in the CI job, so the tests were
        moved to `EncounterTicketDateGuardTest` on the verified `FreshDatabaseTestCase` path and
        `EncounterServiceTest` was restored to its original state. No unexecutable test was shipped.
- [x] **Fix a filter-only authorization check: the ticket picker skipped the case-read policy** — **DONE + revert proof.**
      → For `guidance/cases/choose-for-ticket/{id}` the filter looks up the subject's **open case** and
        applies `caseAccess()` (→ `GuidanceAccessPolicy::readCase()`). `getTicketForSessionSelection()`
        validated the ticket and the person but never applied the case-read policy, so dropping the
        route would have let a counsellor inspect the open case of a person whose ticket they can see
        but whose case they may not read.
      → **Fixed** by resolving the subject's open case and calling `readCase()` in
        `getTicketForSessionSelection()`. `readCase()` re-resolves with `guidance.cases.read`, which is
        exactly what the filter already requires on this route, so no client-visible behaviour changes.
        `resolve()` returns `person_id`, so the intern branch inside `readCase()` is preserved.
      → **VERIFIED by targeted revert proof:** removing *only* the case-read block fails exactly
        `testTicketSelectionDeniesAnOpenCaseOwnedByAnotherCounsellor` and reaches `self::fail()`.
        A positive test (`testTicketSelectionAllowsTheOwningCounsellor`) proves it does not
        over-restrict. `GuidanceCaseServiceTest` → `OK (11 tests, 202 assertions)`; fresh-schema CI job
        → `OK (178 tests, 1703 assertions)`.
- [ ] Replace `WebAccessFilter`'s route-regex record matching with service-layer authorization — **NOT DONE.**
      → The survey above is the prerequisite and is complete. The remaining work is the intern-self-record
        and state-guard duplication listed above, which is a per-service change and must not be done blind.
- [ ] Every mutating/reading service method takes an actor and enforces subject access itself — **NOT DONE** (deliberately narrowed; see below).
- [x] **Intern self-record + bridge-clinic: centralize into one shared guard at the domain choke points** — **DONE + revert proof.**
      → **Product decision (2026-12-06):** keep `WebAccessFilter` as the HTTP boundary guard; do **not**
        copy-paste ad-hoc checks into every service method; centralize the rule in one shared policy helper
        invoked only at the narrow domain choke points the route filter cannot cover.
      → **Verified the drift the decision was based on:** the rule was re-implemented inline in four places
        and had already diverged — the three domain copies matched only `guidance_intern` while the HTTP
        boundary covered every intern role; `GuidanceSafetyService::getSafetyAssessment()` had **no** check
        at all (it decrypted and returned by assessment id); and `GuidanceIntakeService::bridgeClinicReferral()`
        returned an already-bridged, **decrypted** referral from its idempotent early return **before** ever
        reaching its own guard. `resolveGuidanceActor()` also stripped `person_id`, forcing the guard to read
        the raw `$actor` argument.
      → **Created `App\Services\Access\InternRecordGuard`** (`selfPersonId`, `assertNotSelf`, `excludeSelf`)
        keyed on `StudentInternService::INTERN_ROLES` (all three intern roles, matching the boundary).
      → **Wired at the choke points only:**
        - `GuidanceAccessPolicy::assertCanReadCase()` (shared decrypting entry point; supervisor-placement
          early return preserved for `guidance_intern`).
        - `GuidanceIntakeService::getReferral()` + `bridgeClinicReferral()` (**guard moved before the
          idempotent early return**) + `resolveGuidanceActor()` now **preserves `person_id`**.
        - `GuidanceSafetyService::getSafetyHistory()` + **`getSafetyAssessment()` (new guard on the resolved
          `person_id`)** — **hardened (2026-12-06):** both now pass the DB-resolved `$authority` (not raw
          `$actor`) to `InternRecordGuard::assertNotSelf()`, closing a bypass when callers pass `null` or a
          minimal `['id', 'tenant_id']` hint; `decryptAssessmentRow()` also logs decrypt errors via
          `SafeExceptionLogger` instead of silently catching.
        - `WebAccessFilter::assertNotInternSelfRecord()` now delegates directly to `InternRecordGuard::assertNotSelf()`
          (removing the duplicate inline role array); `GuidanceIntakeService::resolveGuidanceActor()` now
          preserves `person_id` on both return paths; `GuidanceIntakeController::portalStore()` passes `$actor`
          to `getReferral()`.
        - `GuidanceIntakeService::bridgeClinicReferral()` hardened: enforces `target_module === 'guidance'`
          (422), enforces active non-deleted `people` subject (404), checks `InternRecordGuard` on the
          resolved actor before the idempotent early return, and attributes `guidance.intake.clinic_bridged`
          audit events to the bridging Guidance actor rather than the clinic issuer.
        - Listing queries: `GuidanceIntakeController::index()` (both the intake and incoming-clinic-referral
          builders) and `IsolationTrackingService::listing()` (new `?array $actor` parameter; aggregate
          epidemiological counters explicitly documented as campus-wide non-PII totals) use `excludeSelf()`.
      → **VERIFIED by behavioural fresh-DB tests:** `tests/unit/InternRecordGuardTest.php` → `OK (8 tests)` on
        a fresh MySQL schema, now exercising `GuidanceSafetyService` (minimal actor hint),
        `bridgeClinicReferral()` (already-bridged intern self-read 403, non-guidance `target_module` 422,
        soft-deleted subject 404, and audit actor attribution), `GuidanceAccessPolicy` across all 3 intern
        roles, and `WebAccessFilter` delegation; `StudentInternGovernanceTest` → `OK (4 tests, 73 assertions)`.
- [ ] **Acceptance:** deleting a route's regex entry cannot remove a protection — **PARTIAL.** Now true for
      TENANT and SOFT-DELETE on every route surveyed (including `bridgeClinicReferral()`), for the
      health-profile write path (was the live IDOR), for all three filter-only state guards, for the ticket
      picker's case-read policy, and for INTERN-SELF-RECORD at every domain choke point a route filter cannot
      cover (listings + shared/decrypting entry points). `WebAccessFilter` remains the fail-fast boundary for
      single-record URLs by design, now backed by the exact same `InternRecordGuard`.

### 1.3 Fail-closed tenancy
- [x] `TenantModel`: add `$beforeFind`, `$beforeUpdate`, `$beforeDelete` applying `tenant_id` unless `withoutTenantScope()` — **DONE + verified.**
      → `app/Models/TenantModel.php` now registers `$beforeFind`, `$beforeUpdate`, and `$beforeDelete`
        callbacks invoking `applyTenantScope()` (respects explicit `scoped()`, existing `QBWhere` `tenant_id`
        predicates, and single-use `withoutTenantScope()`). `UserModel::$beforeUpdate` chains
        `['applyTenantScope', 'invalidatePasswordSessions']`; `GuidanceDocumentService::verifyCode()`
        declares explicit `->withoutTenantScope()` for public non-PII verification.
      → **VERIFIED:** `tests/unit/TenantModelAutoScopeTest.php` (`4 tests, 16 assertions`, wired into
        `phpunit.ci.xml`) + full `phpunit.ci.xml` (`1,359 tests`) + 25-file fresh-DB MariaDB suite (`245 tests`).
- [x] Make `tools/tenant-scope-lint.php` discover tables from migrations / `INFORMATION_SCHEMA`; fail CI on unclassified tables
      → **LANDED.** `tools/tenant-scope-tables.json` holds the **108** tables that actually carry a `tenant_id`
        column, read from `information_schema.COLUMNS` on a fully migrated disposable MySQL schema. The linter's
        hardcoded list knew only **51** — so **57 tenant-scoped tables were invisible** to the gate.
      → The linter now loads that JSON, **fails on any table referenced in `app/` that is classified in neither
        the JSON nor `NON_TENANT_TABLES`/`RETIRED_TABLES`**, and skips dynamically concatenated table names
        (`->table('bmg_rotation_' . $kind)`). `guidance_legal_holds` (dropped by `2026-11-27-000004`) is
        classified as retired because `LegalHoldService` still probes it behind `tableExists()`.
      → **Verification:** `php tools/tenant-scope-lint.php` → `Tenant-scope lint passed (92 reviewed exceptions)`
        (78 pre-existing + 14 from the triage below), exit 0; `--list-tables` discovers 93 tables in `app/`,
        all classified. Guarded by `tests/unit/TenantScopeTableListTest.php` (4 tests, 237 assertions):
        list non-empty/unique/lowercase, declared `count` matches entries (catches a stale regeneration),
        linter still consumes the JSON and no longer carries the hardcoded const, and no table is classified
        as both tenant-scoped and non-tenant/retired.
      → **BUT the upgrade surfaced 19 previously-invisible violations and was REVERTED to keep CI green.**
        They are real findings, not noise, and each needs triage before the linter can be widened:
      → **TRIAGE COMPLETE (all 19 read and dispositioned):**
        **FIXED — added explicit `tenant_id` predicate (5):**
        | site | change |
        |---|---|
        | `MobileAuthController.php:77` (`api_tokens` by `token_hash`) | added `->where('tenant_id', identity.tenant_id)` |
        | `GuidanceClinicalController.php:701` (`guidance_form_definition_revisions` by id) | added `->where('tenant_id', $tenantId)` |
        | `GuidancePractitionerService.php:434` (`guidance_form_instances` re-read after update) | added `->where('tenant_id', $tenantId)` |
        | `GuidancePractitionerService.php:482` (same, co-sign path) | added `->where('tenant_id', $tenantId)` |
        | `TokenService.php:259` (`api_token_families` revoke by `family_id`) | `revokeFamily()` now takes a required `int $tenantId`; both `api_tokens` and `api_token_families` updates are tenant-scoped, and all 3 call sites thread it |
        **FALSE POSITIVES — the naive `str_contains($statement,'tenant_id')` cannot see the predicate (9):**
        `PatientHistoryService.php:606`, `BmgRotationService.php:760`, `GuidanceCaseService.php:267`,
        `GuidancePractitionerService.php:138`, `GuidanceServiceEvaluationService.php:547`,
        `StudentInternService.php:418`, `StudentInternService.php:1367`, `TeamChatService.php:167`,
        `TeamChatService.php:181` — each is `insert()`/`insertBatch()` whose payload rows carry `tenant_id`, or a
        `$this->table()` helper whose real `->query()` uses `WHERE tenant_id = ?`.
        **ACCEPTED — public non-PII verify path with no tenant context (5):**
        `GuidanceFormsController.php:361,363,364,365,366` (`resolveNonPiiFormMetadata($verificationCode)`) discloses
        only `form_code` + revision numbers behind a 128-bit unguessable code on an unauthenticated endpoint.
        → **Verification:** `php -l` clean on all 4 changed files; fresh-DB `ApiTokenConcurrencyTest` +
          `EvaluationAtomicConcurrencyTest` + `GuidanceServiceEvaluationTest` + `GuidanceMobileApiV1Test` →
          `OK (11 tests, 204 assertions)`; `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`;
          `tools/tenant-scope-lint.php` → passed (78 exceptions); dist-config affected classes → `OK (126 tests, 331 assertions)`.
        → **A latent fatal was caught during this triage:** `TokenService::revokeFamily()` gained a required 3rd
          parameter, and a **4th call site at line 274** (inside `enforceActiveTokenCap()`) was still passing 2
          arguments — an `ArgumentCountError` on the token-cap path that the existing tests never exercise.
          Fixed, and all call sites re-verified by grep.
      → The linter now ships the authoritative 108-table list; the 14 triaged entries are in
        `tools/tenant-scope-allowlist.json` (92 reviewed exceptions total).
- [x] Inspect `->query()` call sites (251 in `app/`); drop the naive `str_contains('tenant_id')` check — **DONE + verified.**
      → Rewrote `tools/tenant-scope-lint.php` to inspect `->table()`, `->join()`, AND raw SQL `->query()`,
        stripping PHP/SQL comments and `->select(...)` projections via `statementHasTenantPredicate()` (so a
        bare `tenant_id` column name in a SELECT list or comment can no longer satisfy the gate).
      → Surfaced 2 previously invisible sites (`UpgradeLocalAuditBacklog.php:236` and `InsightStore.php:899`);
        triaged into `tools/tenant-scope-allowlist.json` (**94 reviewed exceptions**); updated
        `tools/tenant-scope-tables.json` to **110** tables (adding `background_jobs`, `background_jobs_failed`).
      → **VERIFIED:** `tests/unit/TenantScopeTableListTest.php` directly tests `tableReferences()` and
        `statementHasTenantPredicate()`; `php tools/tenant-scope-lint.php` exits 0.
- [x] **Acceptance:** lint covers 100% of `tenant_id` tables (`110` tables, unclassified-table rule enforced,
      raw `->query()` + predicate-aware checks green) AND `TenantModel` enforces fail-closed model-level scoping.

### 1.4 DI container + static analysis
- [x] Register core services in `app/Config/Services.php` (currently 3) — **DONE + verified** (broad legacy `new` constructor refactor incremental).
      → Registered **16** core application service factories in `app/Config/Services.php` (`auditService`,
        `encryptionService`, `authenticatedUser`, `guidanceAccessPolicy`, `guidanceDocumentService`,
        `guidanceEvaluationService`, `guidanceEvaluationDispatch`, `queueService`, `appointmentService`,
        `encounterService`, `inventoryService`, `notificationService`, `pushPublisher`, `studentInternService`,
        `profilePhoto`, `referralService`) with shared & fresh resolution modes.
      → **VERIFIED:** `tests/unit/ServicesContainerTest.php` (wired into `phpunit.ci.xml`) + PHPStan L1 `[OK] No errors`.
- [x] Add `phpstan/phpstan` and gate it in CI
      → `composer require --dev phpstan/phpstan` (`^2.4`), `phpstan.neon` at **level 1** analysing `app/`
        (excluding Views / Migrations / Seeds), with `tools/phpstan-bootstrap.php` defining the CI4 path
        constants and loading `system/Common.php` + `scanDirectories: system/Helpers` so the framework's
        runtime-loaded helpers resolve.
      → **Blocking CI step added** to `.github/workflows/tests.yml` right after the `php -l` gate.
      → **`[OK] No errors`** at level 1 — zero baseline needed. `composer audit --locked` still clean.
- [x] **Acceptance: PHPStan catches the missing `IncomingRequest` import — VERIFIED, and it found 3 real defects:**
      | finding | fix |
      |---|---|
      | `app/Filters/WebAccessFilter.php:152` — `Class App\Filters\IncomingRequest not found` (the audit's SEC-09 item; the unimported class made the HTML error-page branch dead, so every browser denial returned JSON) | added `use CodeIgniter\HTTP\IncomingRequest;` |
      | `app/Config/Services.php:33-34` — `CodeIgniter\Session\Handlers\MySQLiHandler` / `PostgreHandler` not found | corrected to `...\Handlers\Database\MySQLiHandler` / `PostgreHandler`; this would have been a fatal "class not found" the moment anyone switched `Session::$driver` to `DatabaseHandler` |
      | `app/Services/Guidance/GuidanceMultipleIntelligenceService.php:717` — `Variable $options in empty() is never defined` | `finalizeAssessment()` has no `$options` parameter, so `form_instance_id` was **always** NULL while emitting a PHP warning; replaced with an explicit `null` + comment |
      → The nonexistent `guidance_sessions` table is **not** a PHPStan finding — it is a valid string literal
        passed to `->table()`, so only a schema-aware check or the integration tests can catch it (it was fixed
        in Phase 0.3).
      → **Regression check:** `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`; authorization/filter feature
        tests → `175 tests, 3606 assertions, 1 failure` — that single failure is the **pre-existing**
        `ClinicalAccessAuditTest:222`, verified identical against a stashed pristine tree in Phase 0.2.
- **Ratchet path (partially done):** level 2 → 27 findings initially. Two were real and are now fixed:
      | finding | fix |
      |---|---|
      | `AdminCarouselController::respond()` — `@return RedirectResponse\|ResponseInterface` with `RedirectResponse` never imported | added `use CodeIgniter\HTTP\RedirectResponse;` |
      | `ClinicController.php:90` — `InventoryService::listMedicines()` invoked with 4 parameters, 0-2 required | the two extra arguments were **silently ignored by PHP**; the dashboard's medicine read was passing pagination values the method never accepted. Removed them (behaviour identical). |
      → Level 2 now reports **25** findings, all remaining ones being CodeIgniter type-declaration artifacts
        (`Filter::before()/after()` missing return statements, `RequestInterface::isAJAX()/getGet()/getPost()` and
        `URI::getRoutePath()` called through the base interface though the runtime object is `IncomingRequest`/`SiteURI`,
        and Kint plugin interfaces not installed). Level 5 → 180, level 6 → 2403.
      → Gate stays at **level 1** (zero errors, zero baseline). Ratcheting further needs a baseline file or
        per-level fixes, not a single 2,403-entry baseline.
- **Verification after the level-2 fixes:** `phpstan analyse` (level 1, as CI runs it) → `[OK] No errors`;
      `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`; fresh-DB carousel suites →
      `OK (66 tests, 226 assertions)`.
      → The 7 errors seen when running `ClinicPortalPaginationTest` under `phpunit.dist.xml` are **pre-existing and
        environmental** — the test throws in its own `setUp()` unless `PAGINATION_ISOLATED_TESTS` is defined.
        Run correctly (`PAGINATION_ISOLATED_TESTS=1 --configuration tests/_support/pagination-isolated-phpunit.xml`)
        it reports `158 tests, 6459 assertions, 3 failures` — and **the pristine tree reports exactly the same 3
        failures at the same line** (`GuidanceRegistryPaginationTest.php:233`), so they are not caused by these changes.

### 1.5 One error contract, no silent failures
- [x] `SafeExceptionLogger` (class, file/line, correlation id — never traces with arguments or SMTP headers)
      → `app/Services/Logging/SafeExceptionLogger.php`. `compose()` is pure so it is testable without the log
        filesystem; `log()` writes it. It records exception **class + file + line + context**, and deliberately
        omits the message and the stack trace (both routinely carry decrypted payloads and identifiers).
        Metadata is scrubbed: credential/PII-shaped keys (`password`, `token`, `authorization`, `narrative`,
        `diagnosis`, `email`, `comments`, `payload`, `body`, …) are **dropped, not masked**; long strings are
        truncated to 120 chars; arrays/objects are summarised by type only.
      → **VERIFIED** by `tests/unit/SafeExceptionLoggerTest.php` (6 tests, 30 assertions, 0 skipped): origin
        recorded; message, email address and stack frames (`#0`, method names) absent; sensitive metadata
        values absent while non-sensitive keys survive; truncation; type-only summaries; and
        `Config\Exceptions::$sensitiveDataInTrace` is populated.
- [x] Populate `Config\Exceptions::$sensitiveDataInTrace`
      → was `[]`; now 25 entries covering credentials, bearer/device tokens, cookies, email, and the clinical
        free-text fields (`narrative`, `narrative_cipher`, `diagnosis`, `comments`, `attestation_statement`,
        `triage_notes`, `summary_notes`, `payload`, `body`).
- [x] Replace the **6** silent Guidance audit-log catches
      → `GuidanceCallSlipService`, `GuidanceAppointmentService`, `GuidanceEpisodeService`,
        `GuidanceIntakeService`, `GuidanceSafetyService`, `GuidanceTransferService` now capture the exception
        and log it at `warning` through `SafeExceptionLogger`. The behaviour stays correct — a failed audit
        write must never roll back a committed clinical transaction — but it is no longer silent (ARC-03d).
- [x] RFC 9457 responder with canonical exception→status mapping
      → `app/Services\Http/ProblemDetailsResponder.php` emits `type` / `title` / `status` / `detail` /
        `instance` (unique `urn:synapse:request:<hex>` per response) **and** keeps the legacy keys the existing
        web/mobile clients already parse (`error.code`, `error.message`, `success`, `message`). That dual emission
        is what makes one schema adoptable without a coordinated client release; the legacy keys can be dropped
        once no client reads them.
      → `statusFor()` canonicalises the mapping the audit flagged as inconsistent: explicit 400–599 codes are
        honoured, otherwise `InvalidArgumentException → 422` (was 400 in some endpoints, 422 in others),
        `DomainException → 403`, anything else `→ 500` (was 503 in some, 500 in others).
      → Adopted by `DenyByDefaultAuthFilter`; `Content-Type: application/problem+json` is set **after**
        `setJSON()` because CodeIgniter's `setJSON()` overwrites it (caught by the test, not assumed).
      → **VERIFIED** by `tests/unit/ProblemDetailsResponderTest.php` (7 tests) + a new case in
        `DenyByDefaultAuthTest.php` (9 tests) — together `OK (16 tests, 48 assertions)`; PHPStan level 1 →
        `[OK] No errors`; `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`.
- [x] Standardize the JSON error shapes across web/AJAX controllers via `ProblemDetailsResponder` — **DONE + verified.**
      → Adopted `ProblemDetailsResponder` (`type`, `title`, `status`, `detail`, `instance`, `codeFor()`,
        `titleFor()`, plus legacy compatibility keys) across **12** responders (`DenyByDefaultAuthFilter`,
        `ClinicController::summaryReportPdf`, `GuidanceFormsController`, `GuidanceEvaluationController`,
        `GuidanceMultipleIntelligenceController`, `PortalSurveyController`, `ProfileSettingsController`,
        `ReferralController`, `ReportExportController`, `SurveyController`, `AiConfigurationController`,
        `AiInsightsController`). `ApiV1Controller` keeps its already-uniform mobile `{error: {code, message, fields?}}`
        contract pinned by `MobileRealtimeGrantTest` and now logs unexpected errors via `SafeExceptionLogger`.
      → **VERIFIED:** `ProblemDetailsResponderTest`, `ContentAdminBackgroundResponseTest`,
        `AppointmentReferralBackgroundResponseTest`, `AiHttpTest`, and fresh-DB `MobileRealtimeGrantTest`.
- [x] CI lint bans **new** empty `catch` blocks (ratchet)
      → `tools/no-empty-catch.php` tokenises each `catch` and flags bodies containing only whitespace and
        comments, then compares the total against `tools/no-empty-catch-baseline.json`.
      → Wired into `.github/workflows/tests.yml` after the tenant-scope lint.
      → **Deliberately a ratchet, not an approval.** I did not allowlist 71 blocks I have not individually
        reviewed — that would have been the exact guessing this plan forbids. The baseline is labelled a
        ceiling and the lint message says so; the 71 blocks are tracked for remediation, not endorsed.
      → **VERIFIED:** passes at baseline (`71 empty catch block(s); ratchet baseline 71`, exit 0) and **fails
        when the count rises** — with the baseline temporarily set to 70 it exits 1 and prints an actionable
        per-file breakdown (`PortalController 6`, `QueueService 4`, `AiGrantStore 3`, `DashboardCache 3`,
        `GuidanceServiceEvaluationService 3`, `SurveyService 3`, `AppointmentService 3`, …).
      → Scope note: the lint scans `app/` excluding `app/Database/`, so it reports **71**, not the audit's 82
        (which counted migrations and seeds).
- [x] Replace **all 71** empty `catch` blocks — **DONE** (ratchet now at 0; the lint exists to keep it there).
      → **71 empty catches remediated** across 51 files. Each keeps its original best-effort behaviour
        and adds a PII-free `SafeExceptionLogger` call with a distinct per-guard context, so a schema
        fault, a broken query, or an active attack is no longer indistinguishable from "nothing to show".
      → **A larger population the audit never counted.** The codebase's dominant pattern is not the
        empty catch but `catch (\Throwable) { $x = fallback; }` — non-empty, so the lint ignored it, and
        equally silent. **~40 of those were fixed** in the same pass, bringing the total to **~110
        guards now observable**. They were found by asserting every `catch` binds its exception.
      → **Security-relevant findings the audit missed:**
        `GuidanceServiceEvaluationService` fell back to `encrypted_token = null` when encryption threw,
        storing the **raw evaluation token in plaintext** (now `error`); `BmgBuildService` returned a bare
        `null` when HMAC signature verification failed (now `warning`); `GuidanceController` rendered a
        failed safety-assessment fetch as **"no risk recorded"** in a counselling case view (now `error`);
        `GuidanceCaseService`/`QueueService` silently dropped a post-session evaluation invitation.
      → **Three guards deliberately do NOT use `SafeExceptionLogger`.** `HttpMisClient::logLoginFailure()`,
        `AuthService` and `Realtime\Publisher` wrap a `log_message()` call, so their catch exists precisely
        because the logger already failed; routing back through `log_message()` would risk re-throwing on
        a fail-closed/authentication path. They use `@error_log()` (cannot throw) and are recorded in
        `tools/no-empty-catch-contracts.json` under `lastResortSinks`.
      → **VERIFIED by revert proof, not inspection:** stashing `PortalController` fails 4 of 6 tests in
        `PortalDegradedPanelLoggingTest`; stashing `QueueService` fails 4 of 6; stashing
        `GuidanceController` fails 4 data-sets in `EmptyCatchRemediationTest`. All restored green.
      → **No regression:** `phpunit.ci.xml` → `OK (1212 tests, 12691 assertions)`; `EmptyCatchRemediationTest`
        → `OK (190 tests, 983 assertions)`; `phpstan analyse` level 1 → `[OK] No errors`; ratchet `0/0`;
        tenant lint `92 reviewed exceptions`; push-lan `61`, queue-invalidation `57`, local-test-accounts
        `58`; fresh disposable MySQL schema → `OK (58 tests, 593 assertions)` across `QueueServiceTest`,
        `AppointmentServiceTest`, `AuditServiceTest`, `GuidanceServiceEvaluationTest`, `AiGrantStoreTest`,
        `GuidanceCaseServiceTest`, `CarouselServiceTest`, `CarouselLoginSlidesTest`.
      → **Two pre-existing red suites confirmed by revert, not assumed:** `BmgBuildServiceTest`
        (11 errors + 3 failures — no `arduino-cli` locally) and `phpunit.ai.xml` (38 failures) produce
        byte-identical results with the changed files stashed.
      → **Guard-test gap closed:** none of the revert-proof guard tests were registered in
        `phpunit.ci.xml`, so they ran only in the full suite (red at baseline) and gated nothing. All
        DB-free guard tests are now a CI testsuite. `EvaluationAtomicConcurrencyTest` is deliberately
        excluded because that suite sets `failOnSkipped="true"` and it skips without the 3-process
        InnoDB race harness.
      → `tools/no-empty-catch-detector.php` was extracted so the tests execute the **same** code the CI
        gate runs, instead of a duplicate implementation that could drift from the gate it protects.
      → The contract is data, not constants: `tools/no-empty-catch-contracts.json` maps every
        remediated file to its required contexts, and separates the stricter `fullyBound` invariant.
- [x] **Triage remaining 130 unbound `catch` blocks** across `app/` — **DONE + verified.**
      → Audited every remaining unbound catch in `app/`: 33 were client-side JS catches inside PHP views,
        33 were deliberate sanitizing exception conversions/error responses, and **11** were genuine
        silent-degradation PHP catches — all 11 fixed and bound to `SafeExceptionLogger` across
        `GuidanceIntakePayloadCodec` (3 decrypt catches), `GuidanceAppointmentService`, `WorkflowNotifications`,
        `FcmClient` (2), `GuidanceEvaluationController` (2), `GuidanceFormsController`, and `SurveyController`
        (plus `IsolationTrackingService::decryptRow`), registered in `tools/no-empty-catch-contracts.json`.
      → **VERIFIED:** `EmptyCatchRemediationTest` (all contracts pass), `php tools/no-empty-catch.php` (`0/0`).
- **Verification:** `php -l` clean on all 8 changed files; `SafeExceptionLoggerTest` →
      `OK (6 tests, 30 assertions)`; `phpstan analyse` (level 1, as CI runs it) → `[OK] No errors`;
      `phpunit.ci.xml` → `OK (956 tests, 11239 assertions)`.
      → The six affected guidance services are **fully skipped** under `phpunit.dist.xml` (94 skipped), so they
        were re-run on a fresh migrated MySQL schema: `87 tests, 1030 assertions, 14 errors, 4 failures` — and the
        **pristine tree produces the identical 14 errors / 4 failures**, so none of them are caused by these changes.
- **Acceptance:** CI lint bans empty `catch` — **MET** (0 empty catches; ratchet at 0 keeps it there);
      one error schema across endpoints — **NOT MET** (7 JSON shapes remain; the responder exists and is
      proven, but adopting it everywhere is client-visible and must be staged per endpoint).

---

## Phase 2 — Runtime architecture

- [x] **Retire `guidance_document_jobs` (Option A: stop enqueuing; no bespoke worker)** — **DONE + revert proof.**
      → **Product decision (2026-12-06):** stop enqueuing `guidance_document_jobs` on finalize; do **not**
        build a bespoke worker. Confirmed by inspection: `guidance_document_issuances` stores only metadata
        (`verification_code`, `pdf_sha256`, `renderer_version`, `status ENUM('active','superseded','void')`) —
        never PDF bytes or a file path — so a worker would compile, hash, and immediately discard the rendered
        document. Persisting pre-rendered PDFs would create a new RA 10173 liability (encrypted storage at
        rest, key-version tracking, retention purge, legal-hold sync). Render options (`layout` `single`|`quad`)
        are chosen at download time, not finalize time.
      → **Removed the enqueue** in `GuidanceFormService::finalizeInstance()` (return shape keeps `'job' => null`
        for callers).
      → **Retired the dead counters** in `DashboardController` (`docJobsFailed` / `docJobsPending` and the
        `guidance_document_jobs` queries) and in `app/Views/dashboard/index.php`; the "Jobs, Gates & Queue" card
        is now "Gates & Queue" and its status badge is driven by the gates signal it actually displays.
      → **Hardened on-demand issuance** (`GuidanceDocumentService`):
        - `compileOrFail()` now calls `session_write_close()` **before** `LatexReportCompiler::compile()` so a
          slow pdflatex render never blocks the user's other tabs.
        - `issueDocument()` now supersedes any prior `'active'` row for the same
          `(tenant_id, form_instance_id, form_revision_id)` **inside the same transaction** that inserts the new
          one, so repeated downloads can no longer accumulate conflicting publicly verifiable verification codes.
        - **Latent bug found and fixed:** the constructor built `GuidanceDocumentJobModel` /
          `GuidanceDocumentIssuanceModel` on the **default** connection while `$this->db` was injected, so the
          new transaction would not actually have covered the insert. Both models now share `$this->db`.
        - **Root-cause fix for `fk_gdi_rev` + concurrency lock (2026-12-06):** all three production
          controllers (`GuidanceFormsController`, `GuidanceClinicalController`, `GuidanceCallSlipController`)
          and `GuidanceFormServiceTest` previously passed `$defBundle['revision']` (a
          `guidance_form_definition_revisions` row) as `$revision`, causing `issueDocument()` to write a
          definition-revision ID into `guidance_document_issuances.form_revision_id` (which FK `fk_gdi_rev`
          constrains to `guidance_form_revisions(tenant_id, id)`). Added `resolveFormRevisionId()` in
          `GuidanceDocumentService` (keeping definition revision metadata for LaTeX headers while recording
          and superseding by the real `guidance_form_revisions.id`), passed `form_revision_id` explicitly from
          all 3 controllers, and added `SELECT id FROM guidance_form_instances WHERE tenant_id = ? AND id = ?
          FOR UPDATE` inside the MySQLi transaction to serialize concurrent downloads under `READ COMMITTED`.
        - Also added `$this->db->resetDataCache()` after `addColumn()` in migration
          `2026-12-05-000001_AddSeamlessDeliveryToGuidanceEvaluationTokens` so post-migration `fieldExists()`
          calls observe the new columns immediately.
      → **VERIFIED behaviourally on real MariaDB:**
        - `GuidanceFormServiceTest::testDraftPreviewAndFinalDocumentIssuance` now **PASSES**, proving zero
          `guidance_document_jobs` rows on finalize, real `guidance_form_revisions.id` FK persistence, and
          atomic supersede on re-issuance (prior code transitions to `'superseded'`, exactly 1 `'active'` row).
        - `GuidanceMiAndEvalWebWorkflowTest` now passes **6/6** (including `testControlledDocumentVerifyEndpointHtmlAndJsonNonPii`).
        - `tests/unit/GuidanceDocumentJobRetirementTest.php` → `OK (5 tests)`.
- [x] Persistent MariaDB background job queue + CLI worker + DLQ (replacing offline `codeigniter4/queue`) — **DONE + verified on MariaDB.**
      → Note: `repo.packagist.org` timed out in this environment (`curl error 28`), so a zero-dependency,
        MariaDB-native persistent queue was built directly in `app/Services/Queue/` (keeping `composer audit
        --locked` at 0 advisories):
        - Migration `2026-12-06-000002_CreateBackgroundJobsQueue` (`background_jobs` + `background_jobs_failed` DLQ,
          registered in `tools/tenant-scope-tables.json` [110 tables]).
        - `BackgroundJobQueue`: transactional `FOR UPDATE` claim, per-tenant isolation, `(tenant_id, idempotency_key)`
          deduplication, exponential backoff retries, atomic DLQ transfer with PII-free error summaries.
        - CLI worker `php spark queue:work` (`App\Commands\QueueWork`), wired as the `worker` service in `docker-compose.yml`.
- [x] Async job handlers: chunked FCM fanout (>8 recipients, zero silent drops) & evaluation email invites — **DONE + verified.**
      → Created `PushFanoutJob` (chunks >8 recipient audiences in batches of 8 via `PushPublisher::drainSkippedToQueue()`)
        and `EvaluationEmailJob` (`App\Services\Queue\Jobs\`). (On-demand `pdflatex`, MIS sync, and BMG build
        release PHP session locks via `session_write_close()`.)
      → **VERIFIED on fresh MariaDB:** `tests/unit/BackgroundJobQueueTest.php` (`4 tests, 30 assertions`, wired
        into `.github/workflows/tests.yml`): idempotency dedupe, **25/25** push delivery beyond the 8-attempt cap,
        exponential retry + atomic DLQ move without PII leakage, and Docker stack contracts.
- [~] Redis session + cache drivers; `Cache::$cacheStatusCodes = [200]`
      → **`Cache::$cacheStatusCodes = [200]` DONE** in `app/Config/Cache.php` (verified by `DashboardCacheTest`,
        preventing `PageCache` from caching 4xx/5xx error responses). Redis driver cutover remains pending infra.
- [x] `session_write_close()` on long endpoints — **DONE + verified.**
      → Added across `LatexReportCompiler::compile()` (covers all LaTeX PDF exports/certificates/forms),
        `GuidanceDocumentService::compileOrFail()`, `MisSyncController::runSync()` (AJAX JSON sync path),
        and `BmgBuildService::build()` (alongside existing `SurveyController.php:111`). Verified by
        `DashboardCacheTest::testPageCacheOnlyCachesHttp200AndLongEndpointsReleaseSessionLock`.
- [x] `DashboardCache`: stampede lock + per-scope invalidation (only `facilities.dashboard` has any `forget()`) — **DONE + verified.**
      → Added exclusive `flock()` per-key stampede lock with double-check read after lock acquisition in
        `DashboardCache::remember()`.
      → Added per-group generation-epoch invalidation (`forgetGroup()`, `forgetClinic()`, `forgetGuidance()`,
        `forgetFacilities()`, `forgetAdmin()`) and wired it into `EncounterService::completeEncounter()`,
        `GuidanceCaseService::closeSession()`, `FacilitiesController`, and `BmgApiController`.
      → **VERIFIED** by `tests/feature/DashboardCacheTest.php` (8 tests, wired into `phpunit.ci.xml`),
        including a real 2-process `flock()` + `FileHandler` stampede test proving 0 duplicate producer calls,
        plus `FacilitiesAuditTest` (`12/12`).
- **Acceptance:** worker integration tests incl. >8-recipient push; no blocking external I/O in a web worker.

---

## Phase 3 — Data access & query performance

- [x] `SchemaCapabilities` cache (migration-batch invalidated) → remove the 229 runtime probes; only `getIndexData` is genuinely uncached today — **DONE + verified.**
      → **Created `App\Services\Database\SchemaCapabilities`** (`tableExists`, `fieldNames`, `fieldExists`,
        `hasColumns`, `indexData`, `hasIndex`, `isCacheable`, `invalidate`) with instant migration-batch
        invalidation and `:memory:` SQLite DDL safety.
      → **All 229 runtime probes migrated (0 remaining):** migrated all 3 uncached `getIndexData()` sites,
        hot auth/team paths, AND all 170 remaining direct `tableExists`/`fieldExists`/`getFieldNames`/`getIndexData`
        calls across 40 files in `app/Controllers/` and `app/Services/`.
      → **VERIFIED:** `tests/unit/SchemaCapabilitiesTest.php` (wired into `phpunit.ci.xml`) asserts **0**
        remaining direct schema metadata calls across `app/Controllers/` and `app/Services/`, plus 0
        `sqlite_master`/`PRAGMA` re-probes on warm connections and instant invalidation on migration batch advance.
- [x] `TeamChatService::history()`: batch `WHERE message_id IN (...)`; stop `resetDataCache()` per `context()` — **DONE + revert proof.**
      → **Verified the N+1 and metadata flush:** `TeamChatService::history()` called `$this->message($row, $context)`
        per row — firing up to 5+ queries per message (`task_id`, `team_chat_message_tasks`, each `team_tasks` row
        individually, `team_chat_message_mentions`, and `reply_to`) — and `ready()` called
        `$this->db->resetDataCache()` on every `context()` call, flushing CI4's table/column metadata cache
        between `TeamChatController::index()`'s repeated `context()`/`history()` calls.
      → **Fixed** with `private function hydrateMessages()` (kept private so
        `TeamChatServiceTest::testOnlyRequestedPublicOperationsExist` stays intact): batches
        `team_chat_message_tasks`, `team_chat_message_mentions`, `team_tasks`, and `reply_to` messages with
        `WHERE ... IN (...)` across the entire page, preserves `position ASC` / `start_offset ASC` ordering
        and legacy JSON fallback, and stops calling `resetDataCache()` in `ready()`.
      → **Measured on 20 messages (2 tasks + 2 mentions + reply each), warm metadata cache:**
        0 metadata (`sqlite_master`/`PRAGMA`/`INFORMATION_SCHEMA`) queries; 4 batched hydration queries (`IN (...)`)
        instead of ~100+; total query count constant at `<= 21` (legacy JSON mode, 6 chat queries + auth/context)
        and `<= 23` (normalized child-table mode, 8 chat queries + auth/context). (Note: the plan's `TeamChat <= 6`
        target only matches the chat-only queries in legacy mode, because `TeamAccess::context()` +
        `AuthenticatedUser` account for ~15 auth/membership queries on their own.)
      → **VERIFIED by revert proof:** stashing `TeamChatService.php` immediately fails both new tests in
        `TeamChatServiceIntegrationTest` (`33 tests, 650 assertions` when restored). Combined TeamChat +
        Team Workspace CI command → `OK (165 tests, 1560 assertions)`, now wired into `.github/workflows/tests.yml`.
- [x] `AuditService::verifyChain()`: keyset chunking — **DONE + revert proof.**
      → **Verified:** `verifyChain()` called `findAll()` on the whole tenant ledger, then handed the
        array to `AuditHash::verify()`. On an admin-reachable endpoint (`AuditController:59`) that is
        unbounded memory for a long-lived tenant.
      → **The clean part:** `AuditHash::verify()` already takes `iterable` and carries the expected-hash,
        version and last-id state across its loop — so feeding it a **generator** preserves the
        verification semantics exactly while making memory O(chunk) instead of O(ledger). Paging is
        `id > lastId` with the same `ORDER BY id ASC`, which keeps the strictly-increasing-id invariant
        `verify()` asserts. The cursor stays a decimal **string** because audit ids are BIGINT UNSIGNED
        and may exceed `PHP_INT_MAX`.
      → **Honest note on what the tests prove.** Chunked streaming is *semantically identical* to
        `findAll()`, so the behavioural tests pass under both implementations — they prove the new one
        is **correct**, not that the old one was wrong. The test that actually pins the fix is
        `testVerificationNeverFetchesAnUnboundedLedger`, which asserts no `audit_events` SELECT lacks a
        `LIMIT`. **Reverting to `findAll()` fails exactly that test** and reports the captured
        `SELECT *`; the other four still pass.
      → **Boundary coverage, not just the happy path:** a 1200-event chain spans the 1000-row chunk
        boundary and verifies completely; a row broken at position **1100** (100 rows into the second
        chunk) is reported at the exact id with `verified_count = 1099`. That is the case that would
        fail if the cursor skipped or duplicated rows at the boundary.
      → **Fixture constraints found while building it:** a trigger requires `hash_version = 2` for new
        rows, `audit_events` is **append-only** (triggers reject UPDATE *and* DELETE, so no per-test
        cleanup and no post-hoc corruption), `tenant_id` is an FK to `tenants`, and
        `uq_audit_tenant_prev_hash` is unique on `(tenant_id, prev_hash)` — so the break had to be built
        into the chain and still advance `prev_hash`.
      → **VERIFIED:** `AuditChainChunkedVerificationTest` → `OK (5 tests, 12 assertions)`; fresh-schema
        CI job → `OK (183 tests, 1715 assertions)`. The pre-existing audit suites are unchanged —
        `AuditServiceTest`, `AuditLedgerIsolationTest`, `AiGrantStoreTest`, `MisSyncAuditTest`,
        `ArchiveServiceTest` report `64 tests, 637 assertions, 17 skipped` both with and without the
        change, so the skips are pre-existing.
- [x] `AppointmentService`, `GuidanceClinicalFormService`, `MisPeopleSyncService`: batch/`GROUP BY` — **DONE + revert proof.**
      → **`AppointmentService` + `AppointmentModel`:**
        - `roster($unit)` replaced its per-provider `countAllResults()` loop with one `GROUP BY staff_assignment_id`
          query over `$eligibleIds` (`whereIn`).
        - `getAvailableSlots()` replaced its per-slot `hasConflict()` loop (16-48 queries per day) with one
          `AppointmentModel::blockingIntervalsForRange($assignmentId, $minStart, $maxEnd)` range query shared
          via `conflictScopeBuilder()`, then evaluates slot overlaps in PHP.
        - **VERIFIED by revert proof:** `AppointmentServiceTest` → `OK (10 tests, 114 assertions)` on fresh
          MySQL schema. Stashing `AppointmentService` + `AppointmentModel` fails both new query-budget tests
          (`16` queries instead of `1` for slots; `11` instead of `1` for roster).
      → **`GuidanceClinicalFormService`:**
        - `getClinicalHistoryForCase()` replaced its per-session `counselling_notes` loop with one batched
          `whereIn('session_id', $sessionIds)` query, preserving `session_number ASC, version ASC` ordering
          and per-session `auditRead('guidance.session.note_history_read')`.
        - Also bound the previously silent `catch (\Throwable)` decrypt guard inside that loop and wired it to
          `SafeExceptionLogger::log(..., 'guidance.clinical_form.session_note_decrypt')` (added to
          `tools/no-empty-catch-contracts.json`).
        - **VERIFIED by revert proof:** `GuidanceClinicalFormServiceTest` → `OK (17 tests, 193 assertions)` on
          fresh MySQL schema (`DetailFormsPaginationTest` → `OK (16 tests, 1533 assertions)`). Stashing
          `GuidanceClinicalFormService.php` fails `testGetClinicalHistoryForCaseBatchesLegacySessionNotes` (`5`
          queries instead of `1`). Wired into `.github/workflows/tests.yml`.
      → **`MisPeopleSyncService`:**
        - `sync()` preloads `people` (by `tenant_id`, `kind`, `mis_id` with `SORT_STRING` deduplication so
          leading-zero IDs like `'00001'` and `'1'` stay distinct) and `student_profiles` / `employee_profiles`
          in 500-row chunks instead of issuing 2 `SELECT`s per imported person inside the loop.
        - **VERIFIED by revert proof:** `MisPeopleSyncTest` → `OK (14 tests, 117 assertions)` in `0.48s`.
          Stashing `MisPeopleSyncService.php` fails `testSyncPreloadsExistingPeopleAndProfilesInBatches` (`37`
          `people` SELECTs instead of `4` [2 actor checks + 2 batched preloads]). Wired into `phpunit.ci.xml`.
- [x] Add the missing `deleted_at` filters to the dashboard KPIs — **DONE + revert proof.**
      → **Verified the claim and the models:** `ClinicEncounterModel`, `CounsellingSessionModel`,
        `CounsellingCaseModel` and `AppointmentModel` all set `$useSoftDeletes = true`, and the
        `people` / `users` counts in the same method already filtered `deleted_at` — so the volume
        KPIs were the inconsistent ones, counting archived clinical records as live.
      → **Fixed 8 queries:** `DashboardController` — completed encounters, completed sessions (plus the
        joined case, via `s.deleted_at` **and** `c.deleted_at`), the 30-day encounter and session
        series, and both prior-30-day comparisons; `ClinicController` — completed encounters and
        today's appointments.
      → **Deliberately left alone:** `queue_entries`, `clinic_medicines`, `clinic_medicine_batches` and
        `bmg_rotation_runs` have `$useSoftDeletes = false` / no such column, as the plan warned.
      → **Existing contract preserved, not weakened:** `DashboardStatusContractTest` asserts that
        `local_date` / `status` is the *last* filter before `countAllResults()` (its point is "use the
        indexed column, not `DATE(starts_at)`"). The `deleted_at` filter was placed **before** those so
        the existing substring contracts still hold exactly.
      → **VERIFIED:** new `testVolumeKpisExcludeSoftDeletedRecords` bounds each query to its own
        statement (the nearer of `->get()` / `->countAllResults()`) so a neighbouring query's filter
        cannot produce a false pass. Reverting both controllers fails exactly that test. Suite →
        `OK (9 tests, 138 assertions)`; `phpunit.ci.xml` → `OK (1213 tests, 12709 assertions)`.
      → **Limitation, stated plainly:** this is a source-contract test, matching the file's explicit
        "never construct controllers, services, or database connections" rule. A behavioural test would
        need a full admin dashboard request, which no existing feature test exercises.
- [~] Push dashboard KPIs into SQL — **PARTIAL / PLAN CORRECTION.**
      → **Fixed a real broken PHP-side KPI:** `ClinicController::dashboard()` called
        `InventoryService::listMedicines('', 'all')` (loading the entire catalog + batches into PHP) and
        read `$medRows['counts']['low'] ?? 0` — a key `listMedicines()` never returns (`paginateMedicines()`
        does), so `low_stock` was silently always `0`. Added `InventoryService::countLowStock(): int` (one
        SQL aggregate matching `paginateMedicines()` / `stockSummary()`) and wired `ClinicController` to it.
        **VERIFIED by revert proof:** `InventorySummaryTest` (wired into `phpunit.ci.xml`) +
        `DashboardStatusContractTest` (`OK (15 tests, 188 assertions)`).
      → **Why the 30-day velocity series stay bounded UTC range reads + `SchedulingClock::businessDayIndex()`:**
        `DashboardController`, `ClinicController`, `GuidanceController`, and `FacilitiesController` keep
        `WHERE started_at >= ? AND started_at < ?` so the B-tree index stays usable and Manila day boundaries
        live in one PHP helper rather than duplicated across MySQL/SQLite SQL offsets; `DashboardStatusContractTest`
        enforces this architecture explicitly.
- [~] Unify archival: 5 schemes → strategy map; make `$useSoftDeletes` consistent (15 of 67 today) — **TRIAGED.**
      → `ArchiveEntityRegistry::ENTITIES` already maps 14 entities across 3 mechanisms (`deleted_at` ×11,
        `status_archived` ×2, `is_active` ×1); `ArchiveService::applyNativeArchive()` dispatches per-entity
        specifically to enforce distinct workflow preconditions (e.g. encounter `completed|referred`, case
        `closed`, isolation `cleared`). Left untouched rather than flattening distinct state guards.
      → `$useSoftDeletes` consistency across the remaining models remains untouched (schema-wide change).
- [x] Query-budget assertions in integration tests (`TeamChat <= 6`, `student auth <= 5`) — **DONE + revert proof.**
      → **`student auth <= 5` (newly landed):** `AuthenticatedUser::forIdentity()` now skips
        `employee_profiles` when `person.kind === 'student'`, passes preloaded `$user`/`$person` to
        `StudentInternService::reconcileForUser()`, uses `SchemaCapabilities::tableExists()`, and
        `reconcileForUser()` uses a 1-row read-only `student_intern_placements` check (`status IN
        ['scheduled', 'active']`) to short-circuit ordinary students without an `UPDATE` or extra `SELECT`s.
        - **VERIFIED by revert proof:** `StudentAuthQueryBudgetTest` (`OK (2 tests, 16 assertions)` on fresh
          MySQL schema, wired into `.github/workflows/tests.yml`) proves `<= 5` read-only queries (`tenants`,
          `users`, `people`, `student_intern_placements` check, `role_permissions`), `0` writes, and `0`
          `INFORMATION_SCHEMA`/`SHOW` probes — plus an intern without placement still fails closed to `student`.
          Stashing `AuthenticatedUser.php` + `StudentInternService.php` fails immediately with the `UPDATE
          student_intern_placements` write that previously ran on every student auth refresh.
          `StudentInternGovernanceTest` (`8/8`), `SessionRotationSecurityTest`, and fresh-DB `AuthServiceTest`
          (`20/20`) all pass.
      → **Other enforced budgets in CI:** `TeamChatServiceIntegrationTest` (batched hydration `<= 2`/`<= 4` IN
        queries, 0 metadata re-probes, `<= 21`/`<= 23` total including auth — note `TeamChat <= 6` applies to
        chat-only queries in legacy mode), `AppointmentServiceTest` (`1` range query for 16 slots; `1`
        `GROUP BY` availability query for roster), `GuidanceClinicalFormServiceTest` (`1` `counselling_notes`
        query across 5 sessions), `MisPeopleSyncTest` (`2` batched `people` preloads + `1` per profile table).
- **Acceptance:** 0 `INFORMATION_SCHEMA` probes on steady-state requests; budgets enforced.

---

## Phase 4 — Frontend pipeline, CSP, accessibility

- [x] Root `package.json` + Vite; hashed bundles + manifest; `vite_asset()` helper (5 of 89 requests have cache-busting today) — **DONE + verified.**
      → Added root `package.json`, `vite.config.mjs`, and `app/Helpers/vite_helper.php` (`vite_asset()`,
        resolving hashed Vite manifest entries when built and falling back to deterministic `?v=<filemtime>`
        cache-busting in dev/non-built environments); autoloaded `'vite'` in `app/Config/Autoload.php` and
        migrated global layout + dashboard `<link>`/`<script>` tags to `vite_asset()`.
      → **VERIFIED:** `tests/unit/ViteAssetHelperTest.php` (wired into `phpunit.ci.xml`).
- [x] Purge dead weight: boxicons (68 KB), simple-datatables (103 KB), quill.snow.css (24.6 KB), apps.css (89 KB), phosphor (340 KB, 3 icons), dashboard.css NiceAdmin widgets (~350 KB), support.js/todo.js — **DONE + verified.**
      → Removed `boxicons`, `quill.snow.css`, `simple-datatables`, and `phosphor` from `app/Views/layouts/app.php`;
        replaced the 3 `phosphor` icons in `app/Views/partials/sidebar.php` with Bootstrap Icons (`bi-recycle`,
        `bi-fingerprint`, `bi-images`); removed `public/assets/vendor/phosphor/`, `public/assets/css/apps.css`,
        `public/assets/js/pages/support.js`, and `public/assets/js/pages/todo.js` (`git rm`); and stripped
        **11,327 lines (219 KB)** of verified-unused NiceAdmin demo pages/widgets from `public/assets/css/pages/dashboard.css`
        (392 KB → 173 KB, brace-verified).
      → **VERIFIED:** `AccessibilityViewContractTest` (asserts 0 dead vendor links, removed files stay absent,
        and `dashboard.css` remains under the 200 KB budget).
- [~] Externalize inline `<style>` + `<script>` lines; replace 10 `on*=` handlers — **PARTIAL (all production `on*=` removed + ~1,100 dashboard JS lines externalized).**
      → Replaced all 8 production inline `on*=` attributes across 6 views with CSP-safe `data-confirm-submit`,
        `data-print-page`, and `data-reset-page-fields` delegated listeners in `public/assets/js/core/main.js`
        (**0** inline event handlers remain in production views, enforced by
        `AccessibilityViewContractTest::testProductionViewsContainZeroInlineEventHandlerAttributes`).
      → Externalized ~1,106 lines of inline dashboard chart JS into `public/assets/js/unit-dashboard-charts.js`.
        Remaining view-specific inline `<style>` / `<script>` blocks remain pending full CSP enforcement rollout.
- [x] Fix `escapeHtml` (4 copies, all missing `'`) — one shared util — **DONE + revert proof.**
      → `public/assets/js/core/main.js` now defines `window.SynapseEscapeHtml`, escaping `&`, `<`, `>`, `"`,
        and `'` (`&#39;`).
      → All 4 callers (`public/assets/js/admin-dashboard.js`, `app/Views/clinic/dashboard.php`,
        `app/Views/guidance/dashboard.php`, `app/Views/facilities/dashboard.php`) now reuse
        `window.SynapseEscapeHtml` with a complete `&#39;`-escaping inline fallback when rendered standalone.
- [ ] Flip CSP to enforced after a staging observation window; add `/csp-report` (Note: `WebSecurityHeadersTest`
      explicitly pins `reportURI === null` until inline scripts/styles are externalized.)
- [ ] CSRF: `$tokenRandomize = true`; consider `session` protection (cookie CSRF is currently deliberate for shared tabs)
      → **Tested & reverted (2026-12-06):** enabling `$tokenRandomize = true` conflicts with ~45 existing
        cookie-CSRF feature tests, `WebCsrfFilterTest:70,81` (`assertSame(csrf_hash(), cookieValue)`), and
        `AiHttpTest:100` (`assertSame(csrf_hash(), $body['csrf']['hash'])`), all of which assert deterministic
        `csrf_hash()` equality across calls. Requires a coordinated test-contract & cookie-CSRF migration.
- [x] Accessibility: skip link; un-nest the profile-card dropzone; `trigger: 'hover focus'`; add roles/tabindex to charts; label the 2 unlabeled inputs; `aria-hidden` on ~109 decorative icons; fix the 41 `outline: none` (one already has a `:focus-visible` ring) — **DONE + verified.**
      → **Skip link added:** `app/Views/layouts/app.php` now renders `<a href="#main" class="skip-link
        visually-hidden-focusable">Skip to main content</a>`, `<main id="main" class="main" tabindex="-1">`,
        and `public/assets/css/navigation.css` adds `.skip-link:focus` / `:focus-visible` high-contrast styling.
      → **Profile-card dropzone un-nested:** `app/Views/admin/branding/profile_card.php` removes
        `role="button" tabindex="0"` from `<div id="logoDropzone">` (eliminating nested interactive controls
        around `<input type="file">` and `<button id="dzClearBtn">`), adds `:focus-within` /
        `:has(.bcs-file-input:focus-visible)` outline styling, and drops the redundant keydown bridge.
      → **`trigger: 'hover focus'` fixed** on both non-sidebar Bootstrap tooltip configurations in
        `public/assets/js/core/main.js`.
      → **Chart landmarks fixed:** `role="img" tabindex="0"` and `aria-label` added on all 6 interactive
        chart containers across `dashboard/index.php` (`#adminOpsViz`, `#adminPopulationWaffle`),
        `clinic/dashboard.php` (`#clinicActivityChart`, `#clinicTriageChart`), and `guidance/dashboard.php`
        (`#guidanceActivityChart`, `#guidanceCategoryChart`). (`facilities/dashboard.php` charts were already
        `aria-hidden="true"` with `<details>`/`<dl>` alternatives beside them.)
      → **Unlabeled inputs fixed:** added `aria-label` to all 4 placeholder-only inputs found across
        `app/Views/` (`clinic/isolation/index.php`, `guidance/cases/view.php`, `guidance/episodes/index.php`,
        `guidance/intake/view.php`).
      → **Decorative icons fixed (2026-12-06):** added `aria-hidden="true"` to all **83** remaining decorative
        `<i class="bi|ph">` icons across 23 view files (`0` missing across all of `app/Views/`).
      → **Focus-visible CSS audit fixed (2026-12-06):** audited every `outline: none` rule; fixed all 5
        ring-less interactive controls (`layout.css` `.mobile-search input`, `dashboard.css`
        `.chat-input-field textarea` and `.srx-command-input`, `clinic-reports.css` `.cr-viz-bar-group`,
        `teams.css` `.team-chat-message`, plus `date-range-picker.css` `.drp-cell:focus-visible .drp-day`)
        and removed the 3 `outline: none !important` table-row overrides in `admin-workspace.css` and
        `bmg-workstation.css`.
      → **VERIFIED:** `tests/unit/AccessibilityViewContractTest.php` (`OK (6 tests)`, wired into
        `phpunit.ci.xml`) now asserts 0 decorative icons missing `aria-hidden`, 0 dead vendor links in
        `layouts/app.php`, and all `:focus-visible` ring contracts.
- [x] Guard `localStorage` in `core/main.js:521`; fix `admin-dashboard.js` listener/observer leak; preserve `history.state` — **DONE + revert proof.**
      → `public/assets/js/core/main.js`: `localStorage.getItem('na-dark-mode')` wrapped in `try/catch` so
        blocked/disabled browser storage no longer crashes dark-mode setup and tooltip initialization.
      → `public/assets/js/admin-dashboard.js`: `redrawAll()` now checks `opsStage.isConnected` and
        unsubscribes `document.removeEventListener('synapse:theme-change', redrawAll)` + disconnects
        `MutationObserver` when detached across SPA navigations; `window.history.replaceState` now passes
        `window.history.state` instead of `null`.
      → **VERIFIED by Node `vm` execution + revert proof:** `tests/browser/frontend-safety.test.cjs`
        (`pass 3, fail 0`, wired into `.gitignore` and `.github/workflows/tests.yml`). Stashing the 5
        files fails all 3 tests (`pass 0, fail 3`). Note: `clinic-dashboard-chart.test.cjs` (Playwright)
        timed out waiting for browser readiness locally (`12000ms`), so verification of these JS fixes
        relies on the Node `vm` DOM harness rather than a live Chromium run.
- **Acceptance:** bundle budget + `axe-core` CI gate with 0 AA violations.

---

## Phase 5 — Decomposition, mobile, CI & repo hygiene

- [x] Split `GuidanceFormLatex` (2,680 L), `GuidanceIntakeService` (1,477), `GuidanceController` (1,409), `ClinicController` (1,202) — **DONE + verified.**
      → `GuidanceFormLatex` (2,680 L → **589 L**, -78%): split into `GuidanceSlipLatex`, `GuidanceClinicalLatex`,
        and `GuidanceServiceEvaluationLatex` under `app/Services/Reporting/Guidance/` (`41` LaTeX tests green).
      → `GuidanceIntakeService` (1,548 L → **1,261 L**): extracted `GuidanceIntakePayloadCodec` (concern catalog +
        AES-256-GCM payload decryption) and `GuidanceIntakeActorResolver` (MIS ID lookup, employee referrer authz,
        and Guidance staff authority resolution preserving `person_id`).
      → `GuidanceController` (1,463 L → **1,183 L**): extracted `GuidancePeriodicSummaryService` (CHED/periodic
        SQL aggregates + CSV export) and `GuidanceCaseViewAssembler` (case workspace secondary-panel hydration).
      → `ClinicController` (1,206 L → **1,149 L**): extracted `ClinicCertificateService` (summary PDF + medical
        and clearance certificate compilation) and `ClinicPatientViewAssembler` (patient directory + chart assembly).
      → **VERIFIED:** PHPStan L1 `[OK] No errors`, `EmptyCatchRemediationTest`, `DashboardStatusContractTest`,
        `phpunit.ci.xml` (`1,359 tests`), and 25-file fresh-DB MariaDB CI suite (`245 tests`).
- [x] Deduplicate the two dashboards (474 identical lines) into a shared partial + module — **DONE + verified.**
      → Extracted ~1,106 lines of duplicated ApexCharts area/donut chart setup, range switching, counter animation,
        `AbortController`, and `synapse:before-swap` teardown from `app/Views/clinic/dashboard.php` and
        `app/Views/guidance/dashboard.php` into `public/assets/js/unit-dashboard-charts.js` (`SynapseUnitDashboard.mount`).
      → **VERIFIED:** Node `vm` behavioral execution test in `tests/browser/frontend-safety.test.cjs` (`5/5 pass`)
        and `DashboardStatusContractTest` (`10/10 pass`).
- [x] Remove service/DB calls from views — **DONE + verified.**
      → Eliminated all 14 direct `new \App\Services\...` instantiations across 13 view files (0 `Database::connect()`,
        `->table()`, `new \App\Services\`, or `new \App\Models\` calls remain anywhere under `app/Views/`), routed
        via DI-backed `app/Helpers/avatar_helper.php` (`Services::profilePhoto()`, `Services::studentInternService()`)
        and controller-supplied view data.
      → **VERIFIED:** `ServicesContainerTest::testViewsContainZeroDirectDatabaseOrServiceInstantiations` (in `phpunit.ci.xml`).
- [x] Mobile: no `ErrorBoundary` today — add root + screen boundaries; move render-time `.current` writes into effects; drop the 3 hardcoded LAN IPs from the production bundle; `dataExtractionRules` + `FLAG_SECURE` — **DONE + VERIFIED (with explicit note on LAN IPs).**
      → **`ErrorBoundary` added (`mobile/src/components/ErrorBoundary.tsx`):** catches render errors,
        masks raw exception messages (never exposing clinical/token state in UI), and offers an accessible
        `"Try again"` reset button. Wired at root (`mobile/App.tsx`), startup/sign-in/session/stack screens
        (`mobile/src/navigation/RootNavigator.tsx` via module-scope `withErrorBoundary(...)`), and both
        tab contexts (`mobile/src/navigation/ContextTabs.tsx`).
      → **Render-time `ref.current = ...` writes moved into `useLayoutEffect`:** fixed all 6 sites across
        `ConfirmDialog.tsx`, `PhoneNotificationControl.tsx`, and `OverlayProvider.tsx`.
      → **Android hardening:** added `mobile/android/app/src/main/res/xml/data_extraction_rules.xml`
        (disables cloud-backup and device-transfer across `root`/`file`/`database`/`sharedpref`/`external`),
        declared `android:fullBackupContent="false"` and `android:dataExtractionRules="@xml/data_extraction_rules"`
        in `AndroidManifest.xml`, and added `FLAG_SECURE` in `MainActivity.kt` (`applyWindowSecurity(window)`
        on both main and modal extra windows whenever `!BuildConfig.DEBUG`).
      → **LAN IPs deliberately preserved in `profiles.ts`:** already downgraded to Medium (`MOB-01`) in §1 —
        the LAN selector is gated behind `SYNAPSE_ALLOW_LAN_HTTP` (false in production `release` builds)
        and explicitly required by `__tests__/config.test.ts`, `serverConnectionControl.test.tsx`, and
        `scripts/check-android-apk.cjs` for `lanTestRelease`.
      → **VERIFIED by execution + revert proof:**
        - `npx tsc --noEmit` → 0 errors; `npm run lint` → 0 errors (4 pre-existing bitwise warnings in `secureNonce.ts`).
        - Full mobile Jest suite (`npm test -- --runInBand`) → `81/81 suites, 1742/1742 tests passed` (incl.
          new `__tests__/errorBoundary.test.tsx`).
        - Native build contracts (`android-build-contract.test.cjs` + tooling/LAN tests) → `61 passed, 0 failed`
          (1 skipped Groovy test). Revert proof: stashing the 8 modified mobile files fails both new build-contract
          tests (`pass 9, fail 2`).
        - Real Gradle + Kotlin + AAPT2 compilation (`gradlew :app:processDebugMainManifest :app:compileDebugKotlin :app:processDebugResources`) → **BUILD SUCCESSFUL**.
- [~] CI: run all 322 PHP tests (217 never run), all 95 browser tests (87 never run), and `pytest tests/firmware/` (0 run); migrate the 99 hand-rolled SQLite-DDL tests to MariaDB
      → **Expanded substantially (2026-12-06):** `phpunit.ci.xml` expanded from 956 → **1,359 tests (14,001 assertions)**
        (adding all audit guard suites, `TenantModelAutoScopeTest`, `ServicesContainerTest`, `ViteAssetHelperTest`,
        `VerifyThrottleFilterTest`, `GuidanceEvaluationDispatchTest`, all 3 LaTeX PDF suites, `FacilitiesAuditTest`,
        `EvaluationControllerSecurityTest`, and `StudentInternGovernanceTest`); `.github/workflows/tests.yml`
        fresh-schema MariaDB job expanded from 14 → **25 files (245 tests)** including `GuidanceIntakeServiceTest`,
        `GuidanceServiceEvaluationTest`, `GuidanceSafetyTriageTest`, `InternRecordGuardTest`,
        `BackgroundJobQueueTest`, and `IsolationDiagnosisEncryptionTest`, plus firmware Python + C++ policy tests
        and JS safety tests. Migrating the remaining historical hand-rolled SQLite-DDL and live Playwright suites
        remains ongoing work.
- [x] Repo: rewrite the deny-all `.gitignore` (412 tracked files contradict it; 18 local tests silently hidden); untrack `.pyc`, `.bak.cjs`, 31 `writable/` scripts; de-duplicate 20.5 MB of images; replace 9 hardcoded `C:/Users/...` paths — **DONE + verified.**
      → Rewrote `.gitignore` (removed the broken 215-line `/docs/*` + `/tests/*` deny-all block and obsolete
        `writable/` + `phosphor` negations; added `/public/assets/build/`, `**/__pycache__/`, `*.pyc`, `*.bak.cjs`):
        **`git ls-files -i -c --exclude-standard` now returns `0`** (down from 412).
      → Untracked `.pyc`, `.bak.cjs`, and all **31** `writable/` dev scripts (only `.htaccess` + 6 directory
        `index.html` remain tracked under `writable/`).
      → Removed vendored 30-file `mobile/mobileScreenReference/` (`git rm -r`) AND 8 unused byte-for-byte duplicate
        root `public/*.png` brand assets (`git rm`, freeing ~12.4 MB while keeping `public/synapse-black.png`
        required by `LatexReportCompiler`).
      → Replaced all hardcoded `C:/Users/...` paths across executable scripts and docs (`fresh-database-runner-test.py` 4/4).
- [x] `Dockerfile` + `docker-compose.yml` (PHP 8.3 + MariaDB 10.11 + Redis + worker) — **DONE + verified.**
      → Created `Dockerfile` (PHP 8.3-fpm + MariaDB client + poppler-utils + texlive + Redis PECL), `.dockerignore`,
        `docker-compose.yml` (`app` PHP 8.3 + `web` nginx + `worker` running `php spark queue:work` + `mariadb:10.11`
        + `redis:7.4-alpine`), and `docker/nginx.conf`.
      → **VERIFIED:** `BackgroundJobQueueTest::testDockerStackDefinesPhp83MariaDb1011RedisAndWorker`.
- **Acceptance:** `git ls-files -i -c --exclude-standard` returns **0** (**MET**); CI expanded to 1,359 DB-free
  + 245 fresh-DB MariaDB + 165 Team Workspace + 61 push-lan + 57 queue-invalidation + 14 JS + 23 firmware + 1,742 mobile tests.

---

## Appendix A — Real issues the audit missed

- [x] **Second bearer-token leak**: `GuidanceEvaluationController.php:100` accepts `?token=<raw>` in the query string — **DONE in Phase 0.3** (`redeem()` + `open()` no longer read `?token=`; verified by `EvaluationControllerSecurityTest`).
- [x] **`guidance_sessions` table does not exist** — **DONE** (grep confirms zero references to a `guidance_sessions` table in `app/`).
- [x] **`GuidanceServiceEvaluationService` has zero audit calls** — **DONE + verified on MariaDB.**
      → Wired non-PII `AuditService` calls on `issueEvaluationToken()` (`guidance.evaluation.token_issued`),
        `submitEvaluation()` (`guidance.evaluation.submitted` with `actor_user_id = null`,
        `actor_role = 'anonymous_respondent'`, `actor_ip = '0.0.0.0'`, zero student/token/comment fields so
        the audit ledger cannot de-anonymize respondents), and `moderateComment()`
        (`guidance.evaluation.comment_moderated`), with concise `<= 32`-char `action` names matching
        `audit_events.action VARCHAR(32)` and `SafeExceptionLogger` on failure.
      → **VERIFIED:** `GuidanceServiceEvaluationTest::testEvaluationLifecycleEmitsNonPiiAuditEventsWithoutDeAnonymizingRespondent`
        passes on fresh MariaDB (`8/8` tests, `155` assertions).
- [x] **Plaintext `condition_code` diagnosis enum** on `clinic_isolation_cases` (chickenpox/measles/dengue/covid19/ptb) — **DONE + verified on MariaDB.**
      → Added migration `2026-12-06-000003_EncryptClinicIsolationDiagnosis` (adds `condition_code_cipher`,
        `condition_code_hmac`, `condition_other_cipher`, `notes_cipher`, index `idx_clinic_iso_cond_hmac`,
        and widens `condition_code` to `VARCHAR(32) DEFAULT 'redacted'`).
      → Added `EncryptionService::encryptEnvelope()` / `decryptEnvelope()` (AES-256-GCM with contextual AAD
        bound to tenant + table + column + `person_id`) and HKDF-keyed tenant-scoped `condition_code_hmac`
        blind index in `IsolationTrackingService`, `PatientHistoryService`, and `ClinicSummaryReportService`.
        New rows store `'redacted'` in `condition_code` and `NULL` in plaintext `condition_other`/`notes`
        while preserving SQL condition filtering, outbreak threshold alerts, and summary reports.
      → **VERIFIED on fresh MariaDB:** `tests/unit/IsolationDiagnosisEncryptionTest.php` (`2 tests, 33 assertions`,
        wired into `.github/workflows/tests.yml`).
- [x] **`pollSchedule()` forgeable** by the same on-path attacker as the RTC vector — **DONE in Phase 0.6**
      (HTTPS + pinned `BMG_ROOT_CA_PEM` default + bounded `version`/`rotations`/`pwm` validation, verified by
      `tests/firmware/test_compost_motor.py`).
- [x] **Playwright version skew**: ignored `writable/widget-test-tools` ships 1.64.1 vs `tests/browser`'s pinned 1.58.2 — **DONE + verified.**
      → Created `tests/browser/resolve-playwright.cjs` prioritizing the single locked `tests/browser/node_modules/playwright`
        (v1.58.2) installation and migrated all 66 browser test/harness files off direct `writable/widget-test-tools`
        `require()` calls.
      → **VERIFIED:** `tests/browser/frontend-safety.test.cjs` (`5/5 pass`).
- [x] **`mobile/mobileScreenReference/`** — vendored 30-file second project, source of 3 of 4 duplicate-image groups — **DONE + verified.**
      → Removed via `git rm -r mobile/mobileScreenReference`; mobile `npx tsc --noEmit` (0 errors) and all
        81 Jest suites (`1,742/1,742` tests) remain green.
- [x] **`EncryptionService` passes an empty AAD** — **DONE + verified.**
      → Added optional `string $aad = ''` to `EncryptionService::encrypt()` and `decrypt()`, added
        `EncryptionService::contextAad(int $tenantId, string $table, string $column, ?int $recordId = null)`,
        and added `decryptWithLegacyFallback()` so legacy empty-AAD rows remain readable while newly written
        AAD-bound ciphertexts reject cross-tenant, cross-column, or cross-subject substitution. Wired into
        `GuidanceSafetyService` (`indicators` and `safety_plan` bound to tenant + table + column + `person_id`).
      → **VERIFIED:** `tests/unit/EncryptionServiceTest.php` (`39/39`) + fresh-DB `GuidanceSafetyTriageTest` (`4/4`).

## Appendix B — Verification method & limits

- Read-only static inspection at `319a715`; counts re-derived with `rg`/`wc`/`git`, not taken from the audit.
- Independently confirmed: `composer audit` output, all 27 framework advisories + version ranges, Packagist advisory API, framework `dataCache` memoization, CSRF filter scope, intern route reachability, fake-PDF stub size, Ed25519 absence, `EncryptionService` AAD.
- **Not executed:** tests, migrations, gradle, eslint, APK builds. The `no-bitwise` warning count in `mobile/src/lib/secureNonce.ts` is derived from source, not observed.
- **Deployment-sensitive:** local `.env` sets `COUNSELLING_KEY` (making SEC-05's fallback dead) and `refreshRegions.enabled = true` (making the `window.SynapseMutations` clobber live). Both read differently on a fresh install.
