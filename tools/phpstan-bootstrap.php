<?php

declare(strict_types=1);

/**
 * PHPStan bootstrap: defines the CodeIgniter 4 path constants and loads the Composer autoloader
 * so static analysis can resolve framework classes without booting the application.
 */

require_once __DIR__ . '/../vendor/autoload.php';

defined('APPPATH') || define('APPPATH', realpath(__DIR__ . '/../app') . DIRECTORY_SEPARATOR);
defined('ROOTPATH') || define('ROOTPATH', realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR);
defined('SYSTEMPATH') || define('SYSTEMPATH', ROOTPATH . 'vendor' . DIRECTORY_SEPARATOR . 'codeigniter4' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR);
defined('WRITEPATH') || define('WRITEPATH', ROOTPATH . 'writable' . DIRECTORY_SEPARATOR);
defined('HOMEPATH') || define('HOMEPATH', ROOTPATH);
defined('CONFIGPATH') || define('CONFIGPATH', APPPATH . 'Config' . DIRECTORY_SEPARATOR);
defined('PUBLICPATH') || define('PUBLICPATH', ROOTPATH . 'public' . DIRECTORY_SEPARATOR);
defined('FCPATH') || define('FCPATH', PUBLICPATH . 'index.php');
defined('ENVIRONMENT') || define('ENVIRONMENT', 'production');
