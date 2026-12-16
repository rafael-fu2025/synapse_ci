<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Login carousel settings.
 *
 * The managed artwork store lives outside the web root so that the bytes are
 * only reachable through the authorised publishing route.
 */
final class Carousel extends BaseConfig
{
    /**
     * Private store root for managed login carousel artwork.
     *
     * Each tenant owns a scope directory beneath it; the reserved "default"
     * scope holds the permanent default image.
     */
    public string $storeRoot = WRITEPATH . 'uploads/carousel';

    /**
     * Static asset paths replaced by the HTML/CSS Health Services org chart slide.
     *
     * @var list<string>
     */
    public array $orgChartLegacyAssets = [
        'assets/img/brand/health-light.png',
        'assets/img/brand/health-dark.png',
    ];

    /**
     * Header, branding, and footer contact metadata for the Health Services org chart slide.
     *
     * @var array{
     *     institution: string,
     *     department: string,
     *     subtitle: string,
     *     logo: string,
     *     emblem: string,
     *     contacts: list<array{icon: string, label: string}>
     * }
     */
    public array $healthOrgChartMeta = [
        'institution' => 'Foundation University',
        'department'  => 'University Health Services',
        'subtitle'    => 'Organizational Chart',
        'logo'        => 'assets/img/brand/FoundationU.png',
        'emblem'      => 'assets/img/brand/health-services.png',
        'contacts'    => [
            ['icon' => 'bi-facebook', 'label' => 'facebook.com/foundationuhealthservices'],
            ['icon' => 'bi-telephone-fill', 'label' => 'local 121'],
            ['icon' => 'bi-envelope-fill', 'label' => 'health@foundationu.com'],
        ],
    ];

    /**
     * Position-only organizational chart hierarchy for University Health Services.
     * Edit titles, levels, or parent keys here whenever the org chart changes.
     *
     * @var list<array{id: string, title: string, level: int, parent: ?string}>
     */
    public array $healthOrgChart = [
        ['id' => 'dean',        'title' => 'Dean, Office of Student Life', 'level' => 1, 'parent' => null],
        ['id' => 'head_nurse',  'title' => 'University Head Nurse',        'level' => 2, 'parent' => 'dean'],
        ['id' => 'physician_1', 'title' => 'University Physician',         'level' => 3, 'parent' => 'head_nurse'],
        ['id' => 'dentist',     'title' => 'University Dentist',           'level' => 3, 'parent' => 'head_nurse'],
        ['id' => 'physician_2', 'title' => 'University Physician',         'level' => 3, 'parent' => 'head_nurse'],
        ['id' => 'nurse_1',     'title' => 'University Nurse',             'level' => 3, 'parent' => 'head_nurse'],
        ['id' => 'nurse_2',     'title' => 'University Nurse',             'level' => 3, 'parent' => 'head_nurse'],
        ['id' => 'nurse_3',     'title' => 'University Nurse',             'level' => 3, 'parent' => 'head_nurse'],
    ];
}
