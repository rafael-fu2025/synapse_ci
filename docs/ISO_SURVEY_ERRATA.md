# Target User Testing Results (ISO Survey) — Errata

> **Reference Document:** `docs/Target User Testing Results (ISO Survey).pdf` (binary PDF; preserved unmodified as historical survey artifact).
> **Date:** 2026-12-26

This errata records known defects and post-survey scope updates in the binary ISO survey PDF so panel reviewers and future evaluators interpret the instrument accurately against the current SYNAPSE codebase.

## 1. Clinic Functional Suitability — Duplicate Statement (`A.2` ≡ `A.3`)

- **Issue:** In the Clinic survey instrument, Functional Suitability statements **A.2** and **A.3** are printed verbatim identically.
- **Correction:** **A.3** is intended to cover **periodic Clinic/CHED summary analytics and `report_viewer` aggregate reporting** (`/clinic/reports` and bounded non-PII exports via `/reports/export`), distinct from A.2's clinical workflow coverage. Any historical tally for A.3 should be interpreted with this duplication disclosed.

## 2. Counselling / Guidance Functional Suitability — Retired Multiple Intelligences (`A.5`)

- **Issue:** Statement **A.5** references the 80-item Multiple Intelligences (McKenzie 1999) assessment workflow.
- **Correction:** The Multiple Intelligences subsystem is **retired and removed** from the application: database tables were dropped in `2026-12-07-000001_DropGuidanceMultipleIntelligenceTables.php`, dead controller/model/service/LaTeX/view files were removed in `P2-2` (`140cfbe`), and retired permissions (`guidance.assessments.take`, `guidance.assessments.view`) were removed by `2026-12-26-000002_RemoveRetiredMultipleIntelligencePermissions.php`. Guidance assessments now focus on official OGC controlled forms, surveys, and pseudonymous service evaluations (`PEF-008` / `CEF-009`).

## 3. Recoverability / Backup & Recovery (`C.5`)

- **Issue:** The survey asks whether the system supports backup and recovery of operational and confidential records.
- **Correction:** No web-UI backup button is exposed (to avoid placing raw database dumps and encryption keys behind an HTTP surface). Instead, SYNAPSE provides a CLI backup tool — **`php spark synapse:backup`** (`app/Commands/BackupDatabase.php`) — paired with SHA-256 checksum sidecars and documented offline encryption-key custody and restore procedures in **`docs/BACKUP_AND_RECOVERY.md`** (`P2-6`). Note that `COUNSELLING_KEY` / `encryption.key` must be backed up separately offline; a SQL dump alone cannot decrypt encrypted clinical or counseling columns.

## 4. Care Episodes & Web Team Workspace Scope Notes

- **Care Episodes:** Retired from routes, archive registry, and defense sheet (`P2-1`, `2581dc0`); active counselling workflows use unified `counselling_cases` and encrypted `counselling_notes` (append-only on finalized notes per `P0-8`).
- **Web Team Workspace:** `/clinic/teams*` and `/guidance/teams*` are gated off by default behind `TeamWorkspace::$enabled = false` (`P2-4`, `9b704b6`).
- **Emergency Contact Fields:** Removed from `people` / health summary in `2026-12-18-000001_DropEmergencyContactColumns.php`.
