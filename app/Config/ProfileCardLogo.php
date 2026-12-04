<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Storage configuration for tenant-scoped portal profile card logo artwork.
 *
 * Uploaded logos live outside the public web root and are published only
 * through authenticated web and mobile API controllers.
 */
final class ProfileCardLogo extends BaseConfig
{
    public string $storeRoot = WRITEPATH . 'uploads/profile-card';
}
