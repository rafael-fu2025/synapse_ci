# SYNAPSE Backup and Recovery Procedure

> **Important Security Boundary:** No web-UI database backup button exists by design. Exposing raw SQL dumps over HTTP increases blast radius for clinical and counseling confidentiality under **RA 10173** and **RA 9258**. Backups are performed exclusively through the host CLI using `php spark synapse:backup`.

---

## 1. Creating a Verified Database Backup

Run from the repository root:

```sh
php spark synapse:backup
```

Optional flags:

- `--output <dir>` — destination directory (defaults to `writable/backups/`).
- `--mysqldump <path>` — explicit path to `mysqldump` (auto-detected on `PATH`, with Windows XAMPP fallback).

What `synapse:backup` does:

1. Spawns `mysqldump` directly via `proc_open()` using an argument array (no shell interpolation).
2. Passes the database password strictly via the `MYSQL_PWD` environment variable — **never** on CLI arguments (`-p` / `--password`).
3. Dumps with `--single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4` so InnoDB tables, triggers (including append-only audit ledger triggers), and stored routines remain consistent.
4. Writes two timestamped files (UTC):
   - `synapse_<database>_<YYYYMMDD_HHMMSS>Z.sql`
   - `synapse_<database>_<YYYYMMDD_HHMMSS>Z.sql.sha256` (`<sha256>  <filename>`)
5. **Refuses** to bundle `.env`, `COUNSELLING_KEY`, or `encryption.key` inside the SQL dump.

---

## 2. Mandatory Offline Encryption-Key Custody

Encrypted clinical and counseling columns (`patient_charts`, `clinic_lab_results`, `referrals`, `counselling_notes`, `guidance_form_instances`, `guidance_document_issuances`, `guidance_safety_assessments`, `guidance_safety_escalations`, `university_users` health fields) store authenticated `v1:` ciphertext envelopes. **A SQL dump without the matching encryption keys cannot be decrypted.**

Maintain the following **separately** from SQL backups in an offline, access-controlled vault (e.g., university-approved password manager / HSM / encrypted offline media):

- [ ] `COUNSELLING_KEY` (hex key for the active version)
- [ ] `COUNSELLING_KEY_VERSION` (and every prior rotated key version, if key rotation has occurred)
- [ ] `encryption.key` (CodeIgniter application key, if used for session/other encryption)
- [ ] Backup timestamp, database name, and `.sha256` checksum value

Never commit `.env`, `.sql` dumps, `.sha256` files containing environment details, or encryption keys to Git.

---

## 3. Verifying Integrity Before Restore

**Linux / macOS:**

```sh
sha256sum -c synapse_<database>_<timestamp>.sql.sha256
```

**Windows PowerShell:**

```powershell
$expected = (Get-Content synapse_<database>_<timestamp>.sql.sha256).Split(' ')[0]
$actual = (Get-FileHash synapse_<database>_<timestamp>.sql -Algorithm SHA256).Hash.ToLower()
if ($expected -eq $actual) { "CHECKSUM OK" } else { throw "CHECKSUM MISMATCH" }
```

---

## 4. Restoring to a Clean / Disposable Database

1. Create an empty UTF-8 database:

   ```sql
   CREATE DATABASE synapse_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. Import the verified dump (pass credentials via `MYSQL_PWD`, never inline `-p<pw>`):

   ```sh
   MYSQL_PWD="<db_password>" mysql -h 127.0.0.1 -P 3306 -u <db_user> synapse_restore < synapse_<database>_<timestamp>.sql
   ```

3. Configure `.env` (or isolated runtime environment) with the matching **`COUNSELLING_KEY`**, **`COUNSELLING_KEY_VERSION`**, and **`encryption.key`** retrieved from offline custody.

4. Verify post-restore decryption on representative encrypted rows:
   - Read a known sealed clinical encounter via `ClinicEncounterModel` / `PatientHistoryService` and confirm plaintext decrypts cleanly (not raw `v1:...` ciphertext).
   - Read a known finalized counseling note via `GuidanceCaseService` (as the owning counsellor) and confirm plaintext decrypts cleanly.
   - Verify the append-only audit ledger trigger is active by confirming `DELETE FROM audit_logs LIMIT 1` is rejected by MariaDB/MySQL.

5. Only after verification passes, update application DNS/vhost/database configuration (or drop the temporary `synapse_restore` database if running a drill).

---

## 5. Recommended Schedule (Production Deployment)

- Daily automated `php spark synapse:backup` via OS cron or Windows Task Scheduler (running as a least-privilege OS account).
- Off-site encrypted copy with retention matching institutional records policy (minimum 30 days daily, 12 months monthly).
- Quarterly restore + decryption drill against a disposable database.
- Verify no real student/employee plaintext PHI or counseling text appears inside raw `.sql` backups.
