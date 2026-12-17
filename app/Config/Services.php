<?php

namespace Config;

use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /** CI's session factory, with the fail-closed regeneration implementation. */
    public static function session(?Session $config = null, bool $getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('session', $config);
        }
        $config ??= config(Session::class);
        $driverName = $config->driver;
        if ($driverName === \CodeIgniter\Session\Handlers\DatabaseHandler::class) {
            $platform = Database::connect($config->DBGroup ?? config(Database::class)->defaultGroup)->getPlatform();
            $driverName = match ($platform) {
                'MySQLi' => \CodeIgniter\Session\Handlers\Database\MySQLiHandler::class,
                'Postgre' => \CodeIgniter\Session\Handlers\Database\PostgreHandler::class,
                default => throw new \InvalidArgumentException('Unsupported database session platform.'),
            };
        }
        if (!is_a($driverName, \CodeIgniter\Session\Handlers\BaseHandler::class, true)) {
            throw new \InvalidArgumentException('Invalid session handler.');
        }
        $logger = service('logger');
        $driver = new $driverName($config, service('request')->getIPAddress());
        $driver->setLogger($logger);
        $session = new \App\Services\AuthenticatedSession($driver, $config);
        $session->setLogger($logger);
        if (session_status() === PHP_SESSION_NONE) {
            service('response')->removeHeader('Cache-Control');
            $session->start();
        }
        return $session;
    }

    public static function loginRateLimiter(bool $getShared = true): \App\Services\LoginRateLimiter
    {
        if ($getShared) {
            return static::getSharedInstance('loginRateLimiter');
        }
        return new \App\Services\LoginRateLimiter();
    }

    public static function strictThrottler(bool $getShared = true): \App\Services\Security\StrictThrottler
    {
        if ($getShared) {
            return static::getSharedInstance('strictThrottler');
        }
        return new \App\Services\Security\StrictThrottler();
    }

    public static function misClient(bool $getShared = true): \App\Integrations\Mis\MisClientInterface
    {
        if ($getShared) {
            return static::getSharedInstance('misClient');
        }

        $enabled = filter_var(env('FUMIS_ENABLED', false), FILTER_VALIDATE_BOOL);
        if ($enabled) {
            return new \App\Integrations\Mis\HttpMisClient();
        }

        $fakeEnabled = filter_var(env('FUMIS_FAKE_ENABLED', false), FILTER_VALIDATE_BOOL);
        if ($fakeEnabled && in_array(ENVIRONMENT, ['development', 'testing'], true)) {
            return new \App\Integrations\Mis\FakeMisClient();
        }

        return new \App\Integrations\Mis\DisabledMisClient();
    }

    public static function auditService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Audit\AuditService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('auditService');
        }

        return new \App\Services\Audit\AuditService(null, $db);
    }

    public static function encryptionService(bool $getShared = true): \App\Services\Crypto\EncryptionService
    {
        if ($getShared) {
            return static::getSharedInstance('encryptionService');
        }

        return new \App\Services\Crypto\EncryptionService();
    }

    public static function authenticatedUser(bool $getShared = true): \App\Services\AuthenticatedUser
    {
        if ($getShared) {
            return static::getSharedInstance('authenticatedUser');
        }

        return new \App\Services\AuthenticatedUser();
    }

    public static function guidanceAccessPolicy(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Guidance\GuidanceAccessPolicy
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('guidanceAccessPolicy');
        }

        return new \App\Services\Guidance\GuidanceAccessPolicy(db: $db);
    }

    public static function guidanceDocumentService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Guidance\GuidanceDocumentService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('guidanceDocumentService');
        }

        return new \App\Services\Guidance\GuidanceDocumentService(db: $db);
    }

    public static function guidanceEvaluationService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Guidance\GuidanceServiceEvaluationService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('guidanceEvaluationService');
        }

        return new \App\Services\Guidance\GuidanceServiceEvaluationService(db: $db);
    }

    public static function guidanceEvaluationDispatch(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Guidance\GuidanceEvaluationDispatchService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('guidanceEvaluationDispatch');
        }

        return new \App\Services\Guidance\GuidanceEvaluationDispatchService(db: $db);
    }

    public static function queueService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Scheduling\QueueService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('queueService');
        }

        return new \App\Services\Scheduling\QueueService(db: $db);
    }

    public static function appointmentService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Scheduling\AppointmentService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('appointmentService');
        }

        return new \App\Services\Scheduling\AppointmentService(
            $db !== null ? new \App\Models\AppointmentModel($db) : null,
            $db !== null ? new \App\Models\ProviderAvailabilityModel($db) : null,
            $db !== null ? new \App\Models\AvailabilityExceptionModel($db) : null
        );
    }

    public static function encounterService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Clinic\EncounterService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('encounterService');
        }

        return new \App\Services\Clinic\EncounterService(
            encounterModel: $db !== null ? new \App\Models\ClinicEncounterModel($db) : null,
            vitalsModel: $db !== null ? new \App\Models\ClinicVitalsModel($db) : null,
            treatmentModel: $db !== null ? new \App\Models\ClinicTreatmentModel($db) : null,
            medicineModel: $db !== null ? new \App\Models\ClinicMedicineModel($db) : null,
            batchModel: $db !== null ? new \App\Models\ClinicMedicineBatchModel($db) : null,
            dispensationModel: $db !== null ? new \App\Models\ClinicDispensationModel($db) : null,
            personModel: $db !== null ? new \App\Models\PersonModel($db) : null,
            queueService: $db !== null ? new \App\Services\Scheduling\QueueService(db: $db) : null
        );
    }

    public static function inventoryService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Clinic\InventoryService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('inventoryService');
        }

        return new \App\Services\Clinic\InventoryService(db: $db);
    }

    public static function notificationService(bool $getShared = true): \App\Services\NotificationService
    {
        if ($getShared) {
            return static::getSharedInstance('notificationService');
        }

        return new \App\Services\NotificationService();
    }

    public static function pushPublisher(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Push\PushPublisher
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('pushPublisher');
        }

        return new \App\Services\Push\PushPublisher(db: $db);
    }

    public static function studentInternService(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\StudentInternService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('studentInternService');
        }

        return new \App\Services\StudentInternService($db);
    }

    public static function profilePhoto(bool $getShared = true): \App\Services\ProfilePhotoService
    {
        if ($getShared) {
            return static::getSharedInstance('profilePhoto');
        }

        return new \App\Services\ProfilePhotoService();
    }

    public static function referralService(bool $getShared = true): \App\Services\Referrals\ReferralService
    {
        if ($getShared) {
            return static::getSharedInstance('referralService');
        }

        return new \App\Services\Referrals\ReferralService();
    }

    public static function transactionalEmail(?\CodeIgniter\Database\BaseConnection $db = null, bool $getShared = true): \App\Services\Email\TransactionalEmailService
    {
        if ($getShared && $db === null) {
            return static::getSharedInstance('transactionalEmail');
        }

        return new \App\Services\Email\TransactionalEmailService(db: $db);
    }
}
