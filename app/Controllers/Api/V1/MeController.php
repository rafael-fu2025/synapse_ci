<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Models\EmployeeProfileModel;
use App\Models\HealthProfileModel;
use App\Models\StudentProfileModel;
use App\Services\Branding\ProfileCardLogoService;
use App\Services\TeamAccess;
use App\Services\TeamEntitlements;
use App\Services\UniversityEmail;
use App\Services\ProfileAvatar;
use App\Services\ProfilePhotoService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use RuntimeException;

/** Session identity and client entitlements; the app hides UI by these flags but the server still decides. */
final class MeController extends ApiV1Controller
{
    private const STAFF_QUEUE_PERMISSIONS = ['clinic' => 'clinic.queue.read', 'guidance' => 'guidance.queue.read'];

    public function show(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->identity();
            $permissions = is_array($identity['permissions'] ?? null) ? $identity['permissions'] : [];
            $staffUnits = [];
            foreach (self::STAFF_QUEUE_PERMISSIONS as $unit => $permission) {
                if (in_array($permission, $permissions, true)) {
                    $staffUnits[] = $unit;
                }
            }
            $teamEntitlements = (new TeamEntitlements(
                TeamAccess::bearer(Database::connect()),
                config('TeamWorkspace')->enabled,
                Database::connect()
            ))->forIdentity($identity);
            $tenantId = max(1, (int) ($identity['branch_id'] ?? 1));
            $profileCardLogo = (new ProfileCardLogoService(Database::connect()))->mobilePayload($tenantId);
            return $this->ok([
                'user' => $this->presentUser($identity),
                'entitlements' => [
                    'portal' => true,
                    'staff_queue_units' => $staffUnits,
                ] + $teamEntitlements,
                'photo_url' => 'api/v1/me/photo',
                'branding' => [
                    'profile_card_logo' => $profileCardLogo,
                ],
            ]);
        });
    }

    /**
     * Lean, privacy-minimal health summary: identity and health profile only.
     * Clinical encounter detail is workstation data and stays off the mobile API.
     */
    public function healthSummary(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $identity = $this->identity();
            $personId = (int) ($identity['person_id'] ?? 0);
            if ($personId <= 0 || !in_array('portal.records.read', $identity['permissions'] ?? [], true)) {
                throw new RuntimeException('Permission required: portal.records.read', 403);
            }
            [, $person] = $this->photoOwner();
            // Do not build a full patient chart: encounters, treatments and inventory
            // are neither needed nor appropriate for this personal-profile projection.
            $health = (new HealthProfileModel())->findByPersonId($personId);
            $student = $person['kind'] === 'student'
                ? (new StudentProfileModel())->select('program, year_level, section, department')->findByPersonId($personId)
                : null;
            $employee = $person['kind'] === 'employee'
                ? (new EmployeeProfileModel())->select('department, position, employment_status')->findByPersonId($personId)
                : null;
            $email = !empty($person['email']) ? $person['email'] : UniversityEmail::derive(
                (string) ($person['first_name'] ?? ''), (string) ($person['last_name'] ?? '')
            );

            return $this->ok(['data' => [
                'person' => [
                    'name' => implode(' ', array_filter([
                        trim((string) ($person['first_name'] ?? '')),
                        trim((string) ($person['middle_name'] ?? '')),
                        trim((string) ($person['last_name'] ?? '')),
                    ], static fn (string $part): bool => $part !== '')),
                    'kind' => $person['kind'] ?? null,
                    'identifier' => $person['mis_id'] ?? null,
                    'email' => $email ?? ($identity['email'] ?? null),
                    'program' => $student['program'] ?? null,
                    'year_level' => $student['year_level'] ?? null,
                    'section' => $student['section'] ?? null,
                    'department' => $student['department'] ?? $employee['department'] ?? null,
                    'position' => $employee['position'] ?? null,
                    'employment_status' => $employee['employment_status'] ?? null,
                ],
                'health' => [
                    'blood_type' => $health['blood_type'] ?? null,
                    'allergies' => $health['allergies'] ?? null,
                    'chronic_conditions' => $health['chronic_conditions'] ?? null,
                    'emergency_contact_name' => $health['emergency_contact_name'] ?? null,
                    'emergency_contact_phone' => $health['emergency_contact_phone'] ?? null,
                    'emergency_contact_relationship' => $health['emergency_contact_relationship'] ?? null,
                ],
            ]]);
        });
    }

    public function photo(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            [$tenantId, $person] = $this->photoOwner();
            $photos = new ProfilePhotoService();
            if ($photos->exists($tenantId, (int) $person['id'])) {
                $bytes = @file_get_contents($photos->path($tenantId, (int) $person['id']));
                if ($bytes !== false) {
                    return $this->response->setContentType('image/webp')
                        ->setHeader('Cache-Control', 'private, no-store')->setBody($bytes);
                }
            }
            return $this->response->setContentType('image/svg+xml')
                ->setHeader('Cache-Control', 'private, no-store')->setBody(ProfileAvatar::svg($person));
        });
    }

    public function uploadPhoto(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            [$tenantId, $person] = $this->photoOwner();
            $file = $this->request->getFile('photo');
            if ($file === null) {
                return $this->fail(422, 'validation_failed', 'Choose a JPEG, PNG, or WebP image up to 10 MB.',
                    ['photo' => ['Choose a JPEG, PNG, or WebP image up to 10 MB.']]);
            }
            (new ProfilePhotoService())->save($file, $tenantId, (int) $person['id']);
            return $this->ok(['data' => ['has_photo' => true, 'photo_url' => 'api/v1/me/photo']]);
        });
    }

    public function deletePhoto(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            [$tenantId, $person] = $this->photoOwner();
            (new ProfilePhotoService())->remove($tenantId, (int) $person['id']);
            return $this->noContent();
        });
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function photoOwner(): array
    {
        $identity = $this->identity();
        $personId = (int) ($identity['person_id'] ?? 0);
        $tenantId = (int) ($identity['branch_id'] ?? 0);
        $person = null;
        if ($personId > 0 && $tenantId > 0) {
            $person = Database::connect()->table('university_users')->where('id', $personId)->where('branch_id', $tenantId)
                ->where('deleted_at', null)->get()->getRowArray();
        }
        if ($person === null || !in_array($person['kind'], ['student', 'employee'], true)) {
            throw new RuntimeException('A linked student or employee profile is required.', 403);
        }
        return [$tenantId, $person];
    }
}
