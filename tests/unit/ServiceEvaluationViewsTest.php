<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use DOMDocument;
use DOMXPath;

final class ServiceEvaluationViewsTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
        Services::resetSingle('renderer');
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        return new DOMXPath($doc);
    }

    public function testVisitHistoryHasDedicatedEvaluationColumnForGuidanceAndDashForClinic(): void
    {
        $html = view('portal/visit_history', [
            'title'            => 'My Appointments — Completed Visits',
            'pageTitle'        => 'My Appointments',
            'baseUrl'          => site_url('/portal/visits'),
            'filters'          => ['service' => 'all'],
            'pagination'       => ['page' => 1, 'pages' => 1, 'per_page' => 25, 'total' => 3, 'from' => 1, 'to' => 3],
            'visits'           => [
                [
                    'unit'         => 'guidance',
                    'started_at'   => '2026-12-18 09:00:00',
                    'completed_at' => '2026-12-18 09:45:00',
                    'staff_name'   => 'Counselor One',
                    'attendance'   => 'appointment',
                    'summary'      => 'Completed guidance session',
                    'status'       => 'completed',
                ],
                [
                    'unit'         => 'guidance',
                    'started_at'   => '2026-12-17 10:00:00',
                    'completed_at' => '2026-12-17 10:30:00',
                    'staff_name'   => 'Counselor Two',
                    'attendance'   => 'walk_in',
                    'summary'      => 'Completed guidance session',
                    'status'       => 'completed',
                ],
                [
                    'unit'         => 'clinic',
                    'started_at'   => '2026-12-16 14:00:00',
                    'completed_at' => '2026-12-16 14:20:00',
                    'staff_name'   => 'Nurse One',
                    'attendance'   => 'walk_in',
                    'summary'      => 'Completed clinic visit',
                    'status'       => 'completed',
                ],
            ],
            'visitEvaluations' => [
                0 => ['pending' => ['token_id' => 55], 'evaluated' => false],
                1 => ['pending' => null, 'evaluated' => true],
            ],
        ], ['saveData' => false]);

        $xpath = $this->xpath($html);
        $headers = [];
        foreach ($xpath->query('//table[contains(@class,"pv-table")]//thead//th') as $th) {
            $headers[] = trim((string) $th->textContent);
        }
        self::assertSame(['Visit date', 'Service', 'Attending staff', 'Attendance', 'Summary', 'Evaluation'], $headers);

        $rows = $xpath->query('//tr[@data-visit-row]');
        self::assertSame(3, $rows->length);

        // Row 0: pending Guidance evaluation -> 1-click Evaluate Service button inside td.pv-evaluation (not td.pv-summary).
        self::assertSame(1, $xpath->query('./td[contains(@class,"pv-evaluation")]//form[contains(@action,"/portal/evaluations/open")]//input[@name="token_id" and @value="55"]', $rows->item(0))->length);
        self::assertSame(0, $xpath->query('./td[contains(@class,"pv-summary")]//form', $rows->item(0))->length);
        self::assertStringContainsString('Evaluate Service', (string) $xpath->query('./td[contains(@class,"pv-evaluation")]', $rows->item(0))->item(0)?->textContent);

        // Row 1: already-evaluated Guidance walk-in -> Evaluated badge in td.pv-evaluation.
        self::assertStringContainsString('Evaluated', (string) $xpath->query('./td[contains(@class,"pv-evaluation")]', $rows->item(1))->item(0)?->textContent);
        self::assertSame(0, $xpath->query('./td[contains(@class,"pv-evaluation")]//button', $rows->item(1))->length);

        // Row 2: Clinic visit -> muted em-dash placeholder in td.pv-evaluation.
        self::assertStringContainsString('—', (string) $xpath->query('./td[contains(@class,"pv-evaluation")]', $rows->item(2))->item(0)?->textContent);
    }

    public function testManualEvaluationTokenIssuanceUiIsRemovedFromGuidanceAndPortalViews(): void
    {
        $caseSource = (string) file_get_contents(APPPATH . 'Views/guidance/cases/view.php');
        self::assertStringNotContainsString('issueEvalTokenModal', $caseSource);
        self::assertStringNotContainsString('Issue Service Evaluation', $caseSource);
        self::assertStringNotContainsString('guidance/evaluations/_issue_modal', $caseSource);

        $episodeSource = (string) file_get_contents(APPPATH . 'Views/guidance/episodes/view.php');
        self::assertStringNotContainsString('issueEvalTokenModal', $episodeSource);
        self::assertStringNotContainsString('Issue Evaluation Token', $episodeSource);
        self::assertStringNotContainsString('guidance/evaluations/_issue_modal', $episodeSource);

        $dashboardSource = (string) file_get_contents(APPPATH . 'Views/guidance/evaluations/dashboard.php');
        self::assertStringNotContainsString('issueEvalTokenModal', $dashboardSource);
        self::assertStringNotContainsString('Issue Evaluation Token', $dashboardSource);
        self::assertStringNotContainsString('guidance/evaluations/_issue_modal', $dashboardSource);

        $submitHtml = view('portal/evaluations/submit', [
            'title'              => 'Service Evaluation',
            'tokenState'         => 'empty',
            'pendingEvaluations' => [],
        ], ['saveData' => false]);

        self::assertStringNotContainsString('Have a manual evaluation token or link?', $submitHtml);
        self::assertStringNotContainsString('Redeem Token', $submitHtml);
        $submitXpath = $this->xpath($submitHtml);
        self::assertSame(1, $submitXpath->query('//a[contains(@href, "/portal/visits")]')->length);
        self::assertSame(1, $submitXpath->query('//form[@id="eval-redeem-form" and @hidden]')->length);
    }
}
