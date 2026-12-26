<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\LikePattern;
use App\Models\PersonModel;
use App\Services\AuthenticatedUser;

final class PatientLookupController extends BaseController
{
    /** Clinic-only patient lookup: strictly requires Clinic role and clinic.patients.read. */
    public function search()
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        $actor = (new AuthenticatedUser())->current();
        $role = $actor['role'] ?? null;
        $permissions = $actor['permissions'] ?? [];
        $allowed = in_array($role, ['clinic_admin', 'clinic_staff', 'clinic_physician', 'clinic_intern'], true)
            && in_array('clinic.patients.read', $permissions, true);
        if (!$allowed) {
            return $this->response->setStatusCode(403)->setJSON(['message' => 'Patient lookup forbidden.']);
        }

        return $this->runDirectorySearch($actor, $role);
    }

    /** Guidance-only client directory lookup: strictly requires Guidance role and case read/create grant. */
    public function searchGuidanceClients()
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        $actor = (new AuthenticatedUser())->current();
        $role = $actor['role'] ?? null;
        $permissions = $actor['permissions'] ?? [];
        $allowed = in_array($role, ['guidance_admin', 'guidance_supervisor', 'counsellor', 'guidance_intern'], true)
            && (in_array('guidance.cases.create', $permissions, true)
                || in_array('guidance.cases.read', $permissions, true));
        if (!$allowed) {
            return $this->response->setStatusCode(403)->setJSON(['message' => 'Guidance client lookup forbidden.']);
        }

        return $this->runDirectorySearch($actor, $role);
    }

    private function runDirectorySearch(array $actor, ?string $role)
    {
        $query = $this->request->getGet('q');
        if (!is_string($query) || mb_strlen($query) > 150 || mb_strlen(trim($query)) < 2) {
            return $this->response->setStatusCode(422)->setJSON(['message' => 'q must be a string of 2 to 150 characters.']);
        }

        $results = (new PersonModel())->allowCallbacks(false)->scoped((int) $actor['branch_id'])
            ->select('id, mis_id, kind, first_name, middle_name, last_name');
        if (in_array($role, ['clinic_intern', 'guidance_intern'], true) && !empty($actor['person_id'])) {
            // Interns must never look up or pull themselves into a workstation chart.
            $results->where('id !=', (int) $actor['person_id']);
        }
        $tokens = preg_split('/[\s,]+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens !== [] && $tokens !== false) {
            foreach ($tokens as $token) {
                LikePattern::applyGroup($results->builder(), ['first_name', 'last_name', 'middle_name', 'mis_id'], $token);
            }
        } else {
            LikePattern::applyGroup($results->builder(), ['first_name', 'last_name', 'mis_id'], trim($query));
        }
        $results = $results->orderBy('last_name', 'ASC')->orderBy('first_name', 'ASC')->findAll(10);
        $tenantId = (int) ($actor['branch_id'] ?? 0);
        $photos = $tenantId > 0 ? new \App\Services\ProfilePhotoService() : null;
        foreach ($results as &$row) {
            $row['photo_url'] = $photos?->personPhotoUrl($tenantId, (int) ($row['id'] ?? 0));
        }
        unset($row);

        return $this->response->setJSON(['results' => $results]);
    }
}
