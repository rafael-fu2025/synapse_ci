<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Audit\AuditService;
use App\Services\AuthenticatedUser;
use App\Services\Clinic\EncounterService;
use App\Services\Clinic\InventoryService;
use App\Services\Crypto\EncryptionService;
use App\Services\Email\TransactionalEmailService;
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
        self::assertInstanceOf(TransactionalEmailService::class, Services::transactionalEmail($sqlite, false));
        self::assertInstanceOf(\App\Services\ProfilePhotoService::class, Services::profilePhoto(false));

        // Shared resolution returns the exact same instance; getShared=false creates a fresh one.
        Services::resetSingle('authenticatedUser');
        $sharedA = Services::authenticatedUser(true);
        $sharedB = Services::authenticatedUser(true);
        $fresh = Services::authenticatedUser(false);
        self::assertSame($sharedA, $sharedB);
        self::assertNotSame($sharedA, $fresh);

        // Encryption-backed guidance/referral factories require a valid COUNSELLING_KEY when resolved.
        $saved = [];
        foreach (['COUNSELLING_KEY', 'COUNSELLING_KEY_VERSION'] as $var) {
            $saved[$var] = [
                'env'    => $_ENV[$var] ?? null,
                'server' => $_SERVER[$var] ?? null,
                'getenv' => getenv($var),
            ];
        }
        $syntheticKey = str_repeat('ab', 32);
        putenv('COUNSELLING_KEY_VERSION=1');
        $_ENV['COUNSELLING_KEY_VERSION'] = $_SERVER['COUNSELLING_KEY_VERSION'] = '1';
        putenv('COUNSELLING_KEY=' . $syntheticKey);
        $_ENV['COUNSELLING_KEY'] = $_SERVER['COUNSELLING_KEY'] = $syntheticKey;
        try {
            self::assertInstanceOf(EncryptionService::class, Services::encryptionService(false));
            self::assertInstanceOf(\App\Services\Referrals\ReferralService::class, Services::referralService(false));
            self::assertInstanceOf(GuidanceServiceEvaluationService::class, Services::guidanceEvaluationService($sqlite, false));
            self::assertInstanceOf(GuidanceEvaluationDispatchService::class, Services::guidanceEvaluationDispatch($sqlite, false));
        } finally {
            foreach ($saved as $var => $orig) {
                if ($orig['env'] === null) {
                    unset($_ENV[$var]);
                } else {
                    $_ENV[$var] = $orig['env'];
                }
                if ($orig['server'] === null) {
                    unset($_SERVER[$var]);
                } else {
                    $_SERVER[$var] = $orig['server'];
                }
                if ($orig['getenv'] === false) {
                    putenv($var);
                } else {
                    putenv($var . '=' . $orig['getenv']);
                }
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
