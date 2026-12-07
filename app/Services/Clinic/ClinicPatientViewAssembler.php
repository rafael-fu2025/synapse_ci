<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Libraries\TablePage;
use App\Models\ClinicEncounterModel;

/**
 * Assembles view models for Clinic Patient Directory and Patient Chart views
 * (extracted from ClinicController).
 */
final class ClinicPatientViewAssembler
{
    public function __construct(
        private ClinicEncounterModel $encounterModel,
        private PatientHistoryService $historyService,
        private ?PatientDirectoryService $directoryService = null
    ) {
        $this->directoryService ??= new PatientDirectoryService();
    }

    /**
     * @param array<string, mixed> $query
     * @return array{page: TablePage, data: array<string, mixed>}
     */
    public function assembleDirectory(int $actorId, array $query, string $baseUrl, string $encountersUrl, ?array $actor = null): array
    {
        $canStartVisit = $this->directoryService->assertAccess($actorId);
        $page = TablePage::fromQuery($query);
        $actor ??= (new \App\Services\AuthenticatedUser())->current();
        $directoryData = $this->directoryService->paginatePatients($page, $actor);
        $patientIds = array_column($directoryData['patients'], 'id');
        $openVisits = $patientIds === [] ? [] : $this->encounterModel->scoped()
            ->select('id, person_id')
            ->whereIn('person_id', $patientIds)
            ->where('status', 'in_progress')
            ->orderBy('id')
            ->findAll();

        $data = $directoryData + [
            'openVisits'    => array_column($openVisits, 'id', 'person_id'),
            'title'         => 'Patient Directory',
            'pageTitle'     => 'Patient Registry',
            'searchQuery'   => $page->q,
            'canStartVisit' => $canStartVisit,
            'baseUrl'       => $baseUrl,
            'breadcrumbs'   => [
                ['label' => 'Clinic', 'url' => $encountersUrl],
                ['label' => 'Patients', 'url' => ''],
            ],
        ];

        return ['page' => $page, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $sessionUser
     * @return array<string, mixed>
     */
    public function assembleChart(
        int $personId,
        int $actorId,
        array $query,
        array $sessionUser,
        string $chartBaseUrl,
        string $encountersUrl,
        string $patientsUrl
    ): array {
        $printChart = ($query['print'] ?? null) === '1';
        $chartTab = $query['tab'] ?? 'tab-visits';
        if (! is_string($chartTab) || ! in_array($chartTab, ['tab-visits', 'tab-vitals', 'tab-labs', 'tab-clearances', 'tab-edit-health'], true)) {
            $chartTab = 'tab-visits';
        }

        // Printing uses the same authorized route and the legacy complete-history read.
        $chart = $printChart
            ? $this->historyService->getPatientChart($personId, includeAppointments: false)
            : $this->historyService->getPatientChart($personId, includeAppointments: false, historyQuery: $query);

        $perms = is_array($sessionUser['permissions'] ?? null) ? $sessionUser['permissions'] : [];
        $isSuperadmin = ($sessionUser['role'] ?? '') === 'superadmin';
        $currentSy = PatientHistoryService::currentSchoolYear();
        $startYear = (int) substr($currentSy, 0, 4);
        $syOptions = [
            ($startYear - 2) . '-' . ($startYear - 1),
            ($startYear - 1) . '-' . $startYear,
            $currentSy,
            ($startYear + 1) . '-' . ($startYear + 2),
        ];

        return [
            'title'             => 'Patient Chart: ' . $chart['person']['last_name'],
            'pageTitle'         => 'Patient Medical Record',
            'chart'             => $chart,
            'chartTab'          => $chartTab,
            'printChart'        => $printChart,
            'chartBaseUrl'      => $chartBaseUrl,
            'canStartVisit'     => $this->directoryService->assertAccess($actorId),
            'canWriteHealth'    => $isSuperadmin || in_array('clinic.patients.write', $perms, true),
            'canWriteClearance' => $isSuperadmin || in_array('clinic.clearances.write', $perms, true),
            'canWriteLabs'      => $isSuperadmin || in_array('clinic.encounters.addendum', $perms, true) || in_array('clinic.patients.write', $perms, true),
            'currentSchoolYear' => $currentSy,
            'schoolYearOptions' => $syOptions,
            'breadcrumbs'       => [
                ['label' => 'Clinic', 'url' => $encountersUrl],
                ['label' => 'Patients', 'url' => $patientsUrl],
                ['label' => $chart['person']['last_name'] . ', ' . $chart['person']['first_name'], 'url' => ''],
            ],
        ];
    }
}
