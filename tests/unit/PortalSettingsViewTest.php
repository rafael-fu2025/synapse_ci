<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

final class PortalSettingsViewTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
        Services::resetSingle('renderer');
    }

    public function testStudentSettingsShowsReadOnlyMisInfoAndInitialsWithoutPhotoUploadOrContactForm(): void
    {
        $html = view('portal/settings', [
            'title'   => 'Profile & Settings',
            'actor'   => ['name' => 'Maria Clara', 'email' => 'maria@foundationu.com', 'role' => 'student'],
            'person'  => [
                'id'         => 42,
                'kind'       => 'student',
                'mis_id'     => '2023-0001',
                'first_name' => 'Maria',
                'last_name'  => 'Clara',
                'email'      => 'maria@foundationu.com',
                'program'    => 'BSIT',
                'year_level' => 4,
                'section'    => 'A',
                'department' => 'CCS',
                'phone'      => '09171234567',
                'address'    => 'Dumaguete City',
            ],
            'student' => ['program' => 'BSIT', 'year_level' => 4, 'section' => 'A', 'department' => 'CCS'],
            'employee' => [],
            'health'  => [],
        ], ['saveData' => false]);

        self::assertStringContainsString('Student information', $html);
        self::assertStringContainsString('Managed by MIS', $html);
        self::assertStringContainsString('data:image/svg+xml;base64,', $html);
        self::assertStringContainsString('BSIT', $html);
        self::assertStringContainsString('Year 4', $html);
        self::assertStringContainsString('CCS', $html);

        // Removed sections must not appear.
        self::assertStringNotContainsString('Profile picture', $html);
        self::assertStringNotContainsString('Upload picture', $html);
        self::assertStringNotContainsString('profilePhotoUpload', $html);
        self::assertStringNotContainsString('portal/settings/photo', $html);
        self::assertStringNotContainsString('Contact number &amp; current residence', $html);
        self::assertStringNotContainsString('portal/settings/contact-info', $html);
        self::assertStringNotContainsString('Update current contact', $html);
    }

    public function testEmployeeSettingsShowsReadOnlyEmployeeInfoWithoutPhotoUploadOrContactForm(): void
    {
        $html = view('portal/settings', [
            'title'   => 'Profile & Settings',
            'actor'   => ['name' => 'Jose Rizal', 'email' => 'jose@foundationu.com', 'role' => 'employee'],
            'person'  => [
                'id'                => 43,
                'kind'              => 'employee',
                'mis_id'            => 'EMP-1001',
                'first_name'        => 'Jose',
                'last_name'         => 'Rizal',
                'email'             => 'jose@foundationu.com',
                'department'        => 'College of Computer Studies',
                'position'          => 'Instructor',
                'employment_status' => 'full_time',
            ],
            'student'  => [],
            'employee' => [
                'department'        => 'College of Computer Studies',
                'position'          => 'Instructor',
                'employment_status' => 'full_time',
            ],
            'health'   => [],
        ], ['saveData' => false]);

        self::assertStringContainsString('Employee information', $html);
        self::assertStringContainsString('College of Computer Studies', $html);
        self::assertStringContainsString('Instructor', $html);
        self::assertStringContainsString('Full Time', $html);
        self::assertStringNotContainsString('Upload picture', $html);
        self::assertStringNotContainsString('portal/settings/contact-info', $html);
    }
}
