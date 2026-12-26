# SYNAPSE Background Scheduler & Cron Guide

While critical clinic inventory transitions (`receive`, `dispense`, `adjust`, and `setBatchStatus`) trigger best-effort post-commit alert scans automatically via `WorkflowNotifications::scanAndDispatchInventoryBestEffort()`, production deployments **must** schedule the recurring Spark commands below so time-based reminders, expiry sweeps, queued transactional emails, intern shift reconciliations, and backups execute reliably even when no staff member triggers a write.

---

## Required Commands

| Command | Frequency | Purpose |
| --- | --- | --- |
| `php spark notifications:dispatch --limit 100 --scan 1` | Every 5 minutes | Scans overdue referrals, intake SLA windows, safety escalations, appointment reminders, low-stock/near-expiry/expired inventory, and dispatches outbox bell notifications. |
| `php spark queue:work` | Every 1–2 minutes (or supervised daemon) | Processes queued background jobs (e.g., transactional emails, async PDFs/notifications). |
| `php spark interns:reconcile` | Every 15 minutes (or hourly) | Reconciles expired/ended student intern placements and shift-clock state. |
| `php spark synapse:backup` | Daily at 02:00 local time | Produces a timestamped SQL dump + `.sha256` sidecar (see `docs/BACKUP_AND_RECOVERY.md` for offline `COUNSELLING_KEY` custody). |

> **Security Note:** Run scheduled tasks under a dedicated least-privilege OS account (never root/Administrator web user). Pass credentials through `.env` or environment secrets — never inline `-p<password>` flags.

---

## Linux (`cron`)

Edit the app user's crontab (`crontab -u www-data -e`), replacing `/var/www/synapse` and `/usr/bin/php` with your deployment paths:

```cron
# Workflow alert scan & bell dispatch (every 5 minutes)
*/5 * * * * cd /var/www/synapse && /usr/bin/php spark notifications:dispatch --limit 100 --scan 1 >> /var/log/synapse-notifications.log 2>&1

# Queue worker (every 2 minutes)
*/2 * * * * cd /var/www/synapse && /usr/bin/php spark queue:work --stop-when-empty >> /var/log/synapse-queue.log 2>&1

# Student intern placement reconciliation (every 15 minutes)
*/15 * * * * cd /var/www/synapse && /usr/bin/php spark interns:reconcile >> /var/log/synapse-interns.log 2>&1

# Daily verified database backup (02:00 daily)
0 2 * * * cd /var/www/synapse && /usr/bin/php spark synapse:backup --output /var/backups/synapse >> /var/log/synapse-backup.log 2>&1
```

---

## Windows (Task Scheduler)

Register equivalent scheduled tasks from an elevated PowerShell prompt (adjust `$Repo`, `$Php`, and `$BackupDir` to match your host):

```powershell
$Repo = "C:\path\to\synapse"
$Php = "C:\xampp\php\php.exe"
$BackupDir = "D:\synapse-backups"

# 1. Notifications scan + dispatch every 5 minutes
schtasks /Create /F /TN "SYNAPSE Notifications Dispatch" /SC MINUTE /MO 5 `
  /TR "`"$Php`" `"$Repo\spark`" notifications:dispatch --limit 100 --scan 1"

# 2. Queue worker every 2 minutes
schtasks /Create /F /TN "SYNAPSE Queue Worker" /SC MINUTE /MO 2 `
  /TR "`"$Php`" `"$Repo\spark`" queue:work --stop-when-empty"

# 3. Intern reconciliation every 15 minutes
schtasks /Create /F /TN "SYNAPSE Interns Reconcile" /SC MINUTE /MO 15 `
  /TR "`"$Php`" `"$Repo\spark`" interns:reconcile"

# 4. Daily verified database backup at 02:00
schtasks /Create /F /TN "SYNAPSE Daily Backup" /SC DAILY /ST 02:00 `
  /TR "`"$Php`" `"$Repo\spark`" synapse:backup --output `"$BackupDir`""
```

---

## Verification

1. Run each command manually once and confirm exit code `0`.
2. Confirm `workflow_events` and `notifications` populate for overdue/alert conditions.
3. Confirm `synapse:backup` emits both `.sql` and `.sha256` files and verify offline `COUNSELLING_KEY` custody per `docs/BACKUP_AND_RECOVERY.md`.
