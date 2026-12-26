<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class WebTeamsFeatureGateTest extends CIUnitTestCase
{
    public function testWebAccessFilterGatesClinicAndGuidanceTeamsOnFeatureFlag(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Filters/WebAccessFilter.php');

        self::assertMatchesRegularExpression(
            '~preg_match\(\s*[\'"]\~\^\(clinic\|guidance\)/teams\(\?:/\|\$\)\~[\'"].*?TeamWorkspace::class\s*\)\s*->\s*enabled~s',
            $source,
            'WebAccessFilter must check config(TeamWorkspace::class)->enabled for clinic/teams* and guidance/teams*.'
        );
        self::assertStringContainsString(
            "Team workspace is disabled.",
            $source,
            'WebAccessFilter must fail closed with a 404 when web Team Workspace is disabled.'
        );
    }

    public function testSidebarGatesClinicAndGuidanceTeamsLinksOnFeatureFlag(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Views/partials/sidebar.php');

        self::assertStringContainsString(
            'TeamWorkspace::class)->enabled',
            $source,
            'Sidebar must check TeamWorkspace::$enabled before rendering clinic/teams and guidance/teams links.'
        );
        self::assertMatchesRegularExpression(
            "~'path'\\s*=>\\s*'clinic/teams'.*?TeamWorkspace::class\\)->enabled~s",
            $source,
            'clinic/teams sidebar link must be gated on TeamWorkspace::$enabled.'
        );
        self::assertMatchesRegularExpression(
            "~'path'\\s*=>\\s*'guidance/teams'.*?TeamWorkspace::class\\)->enabled~s",
            $source,
            'guidance/teams sidebar link must be gated on TeamWorkspace::$enabled.'
        );
    }
}
