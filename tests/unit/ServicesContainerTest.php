<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Audit\AuditService;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\EncounterService;
use App\Services\Clinic\InventoryService;
use App\Services\Crypto\EncryptionService;
use App\Services\Guidance\GuidanceAccessPolicy;
use App\Services\Guidance\GuidanceDocumentService;
use App\Services\Guidance\GuidanceEvaluationDispatchService;
use App\Services\Guidance\GuidanceServiceEvaluationService;
use App\Services\NotificationService;
use App\Services\Push\PushPublisher;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\QueueService;
use App\Services\StudentInternService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;

/**
 * Contract for core application service registrations in Config\Services (Phase 1.4 DI container).
 */
final class ServicesContainerTest extends CIUnitTestCase
{
    public function testCoreApplicationServicesResolveViaContainerWithSharedAndFreshModes(): void
    {
        $sqlite = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug'  => true,
        ], false);

        self::assertInstanceOf(AuditService::class, Services::auditService($sqlite, false));
        self::assertInstanceOf(AuthenticatedUser::class, Services::authenticatedUser(false));
        self::assertInstanceOf(GuidanceAccessPolicy::class, Services::guidanceAccessPolicy($sqlite, false));
        self::assertInstanceOf(GuidanceDocumentService::class, Services::guidanceDocumentService($sqlite, false));
        self::assertInstanceOf(NotificationService::class, Services::notificationService(false));
        self::assertInstanceOf(PushPublisher::class, Services::pushPublisher($sqlite, false));
        self::assertInstanceOf(StudentInternService::class, Services::studentInternService($sqlite, false));
        self::assertInstanceOf(QueueService::class, Services::queueService($sqlite, false));
        self::assertInstanceOf(AppointmentService::class, Services::appointmentService($sqlite, false));
        self::assertInstanceOf(EncounterService::class, Services::encounterService($sqlite, false));
        self::assertInstanceOf(InventoryService::class, Services::inventoryService($sqlite, false));
        self::assertInstanceOf(\App\Services\ProfilePhotoService::class, Services::profilePhoto(false));
        self::assertInstanceOf(\App\Services\Referrals\ReferralService::class, Services::referralService(false));

        // Shared resolution returns the exact same instance; getShared=false creates a fresh one.
        Services::resetSingle('authenticatedUser');
        $sharedA = Services::authenticatedUser(true);
        $sharedB = Services::authenticatedUser(true);
        $fresh = Services::authenticatedUser(false);
        self::assertSame($sharedA, $sharedB);
        self::assertNotSame($sharedA, $fresh);

        // Encryption-backed guidance factories require a valid COUNSELLING_KEY when resolved.
        $hadKey = getenv('COUNSELLING_KEY');
        if ($hadKey === false || ! preg_match('/^[a-fA-F0-9]{64}$/', $hadKey)) {
            putenv('COUNSELLING_KEY=' . str_repeat('ab', 32));
        }
        try {
            self::assertInstanceOf(EncryptionService::class, Services::encryptionService(false));
            self::assertInstanceOf(GuidanceServiceEvaluationService::class, Services::guidanceEvaluationService($sqlite, false));
            self::assertInstanceOf(GuidanceEvaluationDispatchService::class, Services::guidanceEvaluationDispatch($sqlite, false));
        } finally {
            if ($hadKey === false) {
                putenv('COUNSELLING_KEY');
            } elseif (! preg_match('/^[a-fA-F0-9]{64}$/', $hadKey)) {
                putenv('COUNSELLING_KEY=' . $hadKey);
            }
        }
    }

    public function testViewsContainZeroDirectDatabaseOrServiceInstantiations(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOTPATH . 'app/Views'));
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', str_replace(ROOTPATH, '', $file->getPathname()));
            $contents = (string) file_get_contents($file->getPathname());
            if (preg_match('/Database::connect\s*\(|->table\s*\(|new\s+\\\\?App\\\\(?:Services|Models)\\\\/', $contents, $m)) {
                $offenders[] = $relative . ' (' . trim($m[0]) . ')';
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Views must never open DB connections or instantiate services/models directly: ' . implode(', ', $offenders)
        );
    }
}
