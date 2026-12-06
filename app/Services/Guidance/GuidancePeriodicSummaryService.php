<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Services\Database\SchemaCapabilities;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Computes non-PII periodic Guidance aggregate counts and CSV exports for monthly,
 * semester, school-year, and CHED reporting windows (extracted from GuidanceController).
 */
final class GuidancePeriodicSummaryService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * @return array<string, int|string>
     */
    public function summarize(int $tenantId, string $from, string $to): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new InvalidArgumentException('Use valid YYYY-MM-DD start and end dates.', 422);
        }

        $startLocal = new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone('Asia/Manila'));
        $endLocal = new DateTimeImmutable($to . ' 23:59:59', new DateTimeZone('Asia/Manila'));
        if ($endLocal < $startLocal) {
            throw new InvalidArgumentException('End date cannot precede start date.', 422);
        }
        if ($startLocal->diff($endLocal)->days > 366) {
            throw new InvalidArgumentException('Periodic summary supports ranges up to 366 days per query.', 422);
        }

        $fromUtc = $startLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $toUtc = $endLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $casesOpened = (int) $this->db->table('counselling_cases')
            ->where('tenant_id', $tenantId)
            ->where('deleted_at IS NULL')
            ->where('opened_at >=', $fromUtc)
            ->where('opened_at <=', $toUtc)
            ->countAllResults();

        $casesClosed = (int) $this->db->table('counselling_cases')
            ->where('tenant_id', $tenantId)
            ->where('deleted_at IS NULL')
            ->where('status', 'closed')
            ->where('closed_at >=', $fromUtc)
            ->where('closed_at <=', $toUtc)
            ->countAllResults();

        $sessionsCompleted = (int) $this->db->table('counselling_sessions s')
            ->join('counselling_cases c', 'c.id = s.case_id AND c.tenant_id = s.tenant_id', 'inner')
            ->where('s.tenant_id', $tenantId)
            ->where('c.deleted_at IS NULL')
            ->where('s.deleted_at IS NULL')
            ->where('s.status', 'completed')
            ->where('s.started_at >=', $fromUtc)
            ->where('s.started_at <=', $toUtc)
            ->countAllResults();

        $pspSessionsCompleted = 0;
        $counselingSessionsCompleted = $sessionsCompleted;
        if (SchemaCapabilities::tableExists($this->db, 'guidance_practitioner_profiles')) {
            $pspSessionsCompleted = (int) $this->db->table('counselling_sessions s')
                ->join('counselling_cases c', 'c.id = s.case_id AND c.tenant_id = s.tenant_id', 'inner')
                ->join('guidance_practitioner_profiles gp', 'gp.user_id = s.counsellor_user_id AND gp.tenant_id = s.tenant_id AND gp.is_active = 1', 'inner')
                ->where('s.tenant_id', $tenantId)
                ->where('c.deleted_at IS NULL')
                ->where('s.deleted_at IS NULL')
                ->where('s.status', 'completed')
                ->where('gp.credential_tier', 'counselor_associate')
                ->where('s.started_at >=', $fromUtc)
                ->where('s.started_at <=', $toUtc)
                ->countAllResults();
            $counselingSessionsCompleted = max(0, $sessionsCompleted - $pspSessionsCompleted);
        }

        $intakesSubmitted = SchemaCapabilities::tableExists($this->db, 'guidance_intake_referrals')
            ? (int) $this->db->table('guidance_intake_referrals')
                ->where('tenant_id', $tenantId)
                ->where('status !=', 'draft')
                ->where('submitted_at >=', $fromUtc)
                ->where('submitted_at <=', $toUtc)
                ->countAllResults()
            : 0;

        $callSlipsIssued = SchemaCapabilities::tableExists($this->db, 'guidance_call_slips')
            ? (int) $this->db->table('guidance_call_slips')
                ->where('tenant_id', $tenantId)
                ->where('deleted_at IS NULL')
                ->where('call_date >=', $from)
                ->where('call_date <=', $to)
                ->countAllResults()
            : 0;

        $miCompleted = SchemaCapabilities::tableExists($this->db, 'guidance_mi_submissions')
            ? (int) $this->db->table('guidance_mi_submissions')
                ->where('tenant_id', $tenantId)
                ->where('deleted_at IS NULL')
                ->where('status', 'finalized')
                ->where('created_at >=', $fromUtc)
                ->where('created_at <=', $toUtc)
                ->countAllResults()
            : 0;

        $surveysSubmitted = SchemaCapabilities::tableExists($this->db, 'survey_responses')
            ? (int) $this->db->table('survey_responses')
                ->where('tenant_id', $tenantId)
                ->where('submitted_at >=', $fromUtc)
                ->where('submitted_at <=', $toUtc)
                ->countAllResults()
            : 0;

        return [
            'from'                          => $from,
            'to'                            => $to,
            'cases_opened'                  => $casesOpened,
            'cases_closed'                  => $casesClosed,
            'sessions_completed'            => $sessionsCompleted,
            'psp_sessions_completed'        => $pspSessionsCompleted,
            'counseling_sessions_completed' => $counselingSessionsCompleted,
            'intakes_submitted'             => $intakesSubmitted,
            'call_slips_issued'             => $callSlipsIssued,
            'mi_assessments_completed'      => $miCompleted,
            'surveys_submitted'             => $surveysSubmitted,
        ];
    }

    /**
     * @param array<string, int|string> $summary
     */
    public function toCsv(array $summary): string
    {
        $from = (string) ($summary['from'] ?? '');
        $to = (string) ($summary['to'] ?? '');
        $csvLines = [
            ['period_from_manila', 'period_to_manila', 'metric', 'count'],
            [$from, $to, 'cases_opened', (string) ($summary['cases_opened'] ?? 0)],
            [$from, $to, 'cases_closed', (string) ($summary['cases_closed'] ?? 0)],
            [$from, $to, 'sessions_completed_total', (string) ($summary['sessions_completed'] ?? 0)],
            [$from, $to, 'psp_sessions_completed', (string) ($summary['psp_sessions_completed'] ?? 0)],
            [$from, $to, 'counseling_sessions_completed', (string) ($summary['counseling_sessions_completed'] ?? 0)],
            [$from, $to, 'intakes_submitted', (string) ($summary['intakes_submitted'] ?? 0)],
            [$from, $to, 'call_slips_issued', (string) ($summary['call_slips_issued'] ?? 0)],
            [$from, $to, 'mi_assessments_completed', (string) ($summary['mi_assessments_completed'] ?? 0)],
            [$from, $to, 'surveys_submitted', (string) ($summary['surveys_submitted'] ?? 0)],
        ];

        $fh = fopen('php://temp', 'r+');
        foreach ($csvLines as $line) {
            fputcsv($fh, $line);
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }
}
