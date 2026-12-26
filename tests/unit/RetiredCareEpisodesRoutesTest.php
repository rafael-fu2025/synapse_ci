<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Archive\ArchiveEntityRegistry;
use CodeIgniter\Test\CIUnitTestCase;

final class RetiredCareEpisodesRoutesTest extends CIUnitTestCase
{
    public function testCareEpisodesRoutesAreRemoved(): void
    {
        $routesSource = (string) file_get_contents(APPPATH . 'Config/Routes.php');

        self::assertStringNotContainsString("guidance/episodes", $routesSource);
        self::assertStringNotContainsString('GuidanceEpisodeController', $routesSource);
    }

    public function testArchiveEntityRegistryDoesNotIncludeGuidanceEpisode(): void
    {
        self::assertArrayNotHasKey('guidance_episode', ArchiveEntityRegistry::ENTITIES);
        self::assertArrayNotHasKey('guidance_episode', ArchiveEntityRegistry::allowedEntityTypes(['guidance']));
    }

    public function testDefenseSheetDoesNotReferenceRetiredCareEpisodes(): void
    {
        $sheet = (string) file_get_contents(ROOTPATH . 'papers/blackbox/defense-sheet.json');
        self::assertStringNotContainsString('"CNS-02"', $sheet);
        self::assertStringNotContainsString('"UC-GD-06"', $sheet);
    }
}
