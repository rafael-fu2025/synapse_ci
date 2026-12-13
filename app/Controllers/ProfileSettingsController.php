<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthenticatedUser;
use App\Services\ProfilePhotoService;
use App\Services\ProfileAvatar;
use Config\Database;
use RuntimeException;
use Throwable;

final class ProfileSettingsController extends BaseController
{
    private ProfilePhotoService $photos;

    public function __construct(?ProfilePhotoService $photos = null)
    {
        $this->photos = $photos ?? new ProfilePhotoService();
    }

    private function owner(): array
    {
        $actor = (new AuthenticatedUser())->current();
        if ($actor === null) throw new RuntimeException('Please sign in to continue.', 401);
        $personId = (int) ($actor['person_id'] ?? 0);
        $tenantId = (int) ($actor['branch_id'] ?? 0);
        if ($personId <= 0 || $tenantId <= 0) throw new RuntimeException('A linked student or employee profile is required.', 403);
        $person = Database::connect()->table('university_users')->where('id', $personId)->where('branch_id', $tenantId)
            ->where('deleted_at', null)->get()->getRowArray();
        if ($person === null || !in_array($person['kind'], ['student', 'employee'], true)) {
            throw new RuntimeException('A linked student or employee profile is required.', 403);
        }
        return [$actor, $person];
    }

    public function index()
    {
        try {
            [$actor, $person] = $this->owner();
            $photos = $this->photos;
            $hasPhoto = $photos->exists($actor['branch_id'], $actor['person_id']);
            $health = (new \App\Models\HealthProfileModel())->findByPersonId($actor['person_id']) ?? [];
            return view('portal/settings', [
                'title' => 'Profile & Settings', 'person' => $person, 'actor' => $actor,
                'hasPhoto' => $hasPhoto,
                'health' => $health,
                'defaultAvatar' => ProfileAvatar::dataUri($person),
                'photoUrl' => $hasPhoto ? site_url('portal/settings/photo') : ProfileAvatar::dataUri($person),
                'breadcrumbs' => [['label' => 'My Health Portal', 'url' => site_url('portal')], ['label' => 'Profile & Settings', 'url' => '']],
            ]);
        } catch (RuntimeException $error) {
            return AuthenticatedUser::denied($this->request, $error->getCode() !== 401, $error->getMessage(), '/portal');
        }
    }

    public function upload()
    {
        try {
            [$actor, $person] = $this->owner();
            $file = $this->request->getFile('photo');
            if ($file === null) throw new RuntimeException('Choose a JPEG, PNG, or WebP image up to 10 MB. If the upload was rejected, check the server upload limit.', 422);
            $this->photos->save($file, $actor['branch_id'], $actor['person_id']);
            return $this->saved('Profile picture updated. Only the compressed image was stored.', true, $person);
        } catch (RuntimeException $error) {
            return $this->failure($error);
        } catch (Throwable $error) {
            log_message('error', 'Profile photo processing failed: {exception}', ['exception' => $error]);
            return $this->failure(new RuntimeException('The photo could not be processed. Your existing picture was kept.', 503));
        }
    }

    public function remove()
    {
        try {
            [$actor, $person] = $this->owner();
            $this->photos->remove($actor['branch_id'], $actor['person_id']);
            return $this->saved('Profile picture removed.', false, $person);
        } catch (RuntimeException $error) { return $this->failure($error); }
    }

    public function photo()
    {
        try {
            [$actor, $person] = $this->owner();
            $path = $this->photos->path($actor['branch_id'], $actor['person_id']);
            $bytes = is_file($path) ? @file_get_contents($path) : false;
            $type = 'image/webp';
            if ($bytes === false) {
                $bytes = ProfileAvatar::svg($person);
                $type = 'image/svg+xml';
            }
            return $this->response->setHeader('Content-Type', $type)
                ->setHeader('Cache-Control', 'private, no-store')->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cross-Origin-Resource-Policy', 'same-site')->setBody($bytes);
        } catch (RuntimeException $error) {
            return $this->response->setStatusCode($error->getCode() === 401 ? 401 : 403)
                ->setHeader('Cache-Control', 'private, no-store')->setBody('Photo unavailable.');
        }
    }

    /** Serve a tenant-scoped uploaded person photo to authorized clinical/guidance/self callers. */
    public function personPhoto(int $personId)
    {
        $actor = (new AuthenticatedUser())->current();
        if ($actor === null) {
            return $this->response->setStatusCode(401)->setHeader('Cache-Control', 'private, no-store')->setBody('Photo unavailable.');
        }
        $tenantId = (int) ($actor['branch_id'] ?? 0);
        if ($tenantId <= 0 || $personId <= 0) {
            return $this->response->setStatusCode(403)->setHeader('Cache-Control', 'private, no-store')->setBody('Photo unavailable.');
        }
        $role = (string) ($actor['role'] ?? '');
        $allowedRoles = ['superadmin', 'clinic_admin', 'clinic_staff', 'clinic_physician', 'clinic_intern', 'guidance_admin', 'guidance_supervisor', 'counsellor', 'guidance_intern'];
        if ((int) ($actor['person_id'] ?? 0) !== $personId && !in_array($role, $allowedRoles, true)) {
            return $this->response->setStatusCode(403)->setHeader('Cache-Control', 'private, no-store')->setBody('Photo unavailable.');
        }
        $person = Database::connect()->table('university_users')
            ->where('id', $personId)->where('branch_id', $tenantId)->where('deleted_at', null)
            ->get()->getRowArray();
        if ($person === null) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'private, no-store')->setBody('Photo unavailable.');
        }
        $path = $this->photos->path($tenantId, $personId);
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        $type = 'image/webp';
        if ($bytes === false) {
            $bytes = ProfileAvatar::svg($person);
            $type = 'image/svg+xml';
        }
        return $this->response->setHeader('Content-Type', $type)
            ->setHeader('Cache-Control', 'private, no-store')->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cross-Origin-Resource-Policy', 'same-origin')->setBody($bytes);
    }

    public function updateEmergencyContact()
    {
        try {
            [$actor, $person] = $this->owner();
            $data = [
                'emergency_contact_name'         => $this->validateContactField('emergency_contact_name', 150),
                'emergency_contact_relationship' => $this->validateContactField('emergency_contact_relationship', 50),
                'emergency_contact_phone'        => $this->validateContactField('emergency_contact_phone', 50),
            ];

            (new \App\Services\Clinic\PatientHistoryService())->updateEmergencyContact((int) $actor['person_id'], $data);
            return $this->emergencyContactSaved('Emergency contact updated.', $data);
        } catch (RuntimeException $error) {
            return $this->failure($error);
        } catch (Throwable $error) {
            log_message('error', 'Emergency contact update failed: {exception}', ['exception' => $error]);
            return $this->failure(new RuntimeException('Unable to update emergency contact. Please try again.', 503));
        }
    }

    /**
     * Allows students and employees to selectively update their current phone and boarding/residence address
     * without touching MIS-synced enrollment fields.
     */
    public function updateContactInfo()
    {
        try {
            [$actor, $person] = $this->owner();
            $phone = $this->validateContactField('phone', 30);
            $address = $this->validateContactField('address', 500);

            if ($phone !== null && !preg_match('/^[0-9+\-\s().]{5,30}$/', $phone)) {
                throw new RuntimeException('Enter a valid phone number (digits, spaces, +, -, or parentheses).', 422);
            }

            $db = Database::connect();
            $db->table('university_users')
                ->where('branch_id', (int) $actor['branch_id'])
                ->where('id', (int) $actor['person_id'])
                ->where('deleted_at', null)
                ->update([
                    'phone'      => $phone,
                    'address'    => $address,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            (new \App\Services\Audit\AuditService(null, $db))->log(
                'person.contact_updated',
                'people',
                (string) $actor['person_id'],
                'updated',
                ['has_phone' => $phone !== null, 'has_address' => $address !== null],
                (int) $actor['id'],
                (string) ($actor['role'] ?? 'student')
            );

            $contactInfo = ['phone' => $phone, 'address' => $address];
            if (!$this->request->isAJAX()) {
                return redirect()->to(site_url('portal/settings'))->with('success', 'Current contact number and residence address updated.');
            }
            return $this->response->setJSON([
                'success'      => true,
                'message'      => 'Current contact number and residence address updated.',
                'contact_info' => $contactInfo,
                'csrf'         => ['name' => csrf_token(), 'hash' => csrf_hash()],
            ]);
        } catch (RuntimeException $error) {
            return $this->failure($error);
        } catch (Throwable $error) {
            log_message('error', 'Contact info update failed: {exception}', ['exception' => $error]);
            return $this->failure(new RuntimeException('Unable to update contact details. Please try again.', 503));
        }
    }

    private function validateContactField(string $field, int $maxLength): ?string
    {
        $value = $this->request->getPost($field);
        if ($value === null) return null;
        if (!is_string($value)) {
            throw new RuntimeException('Invalid ' . str_replace('_', ' ', $field) . '.', 422);
        }
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new RuntimeException('Invalid text characters in ' . str_replace('_', ' ', $field) . '.', 422);
        }
        $trimmed = trim($value);
        if ($trimmed === '') return null;
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            throw new RuntimeException(ucfirst(str_replace('_', ' ', $field)) . ' must be ' . $maxLength . ' characters or less.', 422);
        }
        return $trimmed;
    }

    private function emergencyContactSaved(string $message, array $contact)
    {
        if (!$this->request->isAJAX()) {
            return redirect()->to(site_url('portal/settings'))->with('success', $message);
        }
        return $this->response->setJSON([
            'success' => true,
            'message' => $message,
            'emergency_contact' => $contact,
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
        ]);
    }

    private function saved(string $message, bool $hasPhoto, array $person)
    {
        if (!$this->request->isAJAX()) return redirect()->to(site_url('portal/settings'))->with('success', $message);
        return $this->response->setJSON([
            'success' => true, 'message' => $message, 'has_photo' => $hasPhoto,
            'photo_url' => $hasPhoto ? site_url('account/photo') . '?v=' . bin2hex(random_bytes(8)) : ProfileAvatar::dataUri($person),
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
        ]);
    }

    private function failure(RuntimeException $error)
    {
        $status = in_array($error->getCode(), [401, 403, 413, 422, 503], true) ? $error->getCode() : 422;
        if ($status === 401 || $status === 403) {
            return AuthenticatedUser::denied($this->request, $status !== 401, $error->getMessage(), '/portal');
        }
        if ($this->request->isAJAX()) {
            return \App\Services\Http\ProblemDetailsResponder::respond(
                $this->response,
                $status,
                \App\Services\Http\ProblemDetailsResponder::codeFor($status),
                \App\Services\Http\ProblemDetailsResponder::titleFor($status),
                $error->getMessage(),
                null,
                ['csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]
            );
        }
        return redirect()->to(site_url('portal/settings'))->with('error', $error->getMessage());
    }
}
