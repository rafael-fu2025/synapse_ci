<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Accessibility contract checks for shell skip link, un-nested dropzone controls,
 * chart landmarks, and labeled inputs in PHP views.
 */
final class AccessibilityViewContractTest extends CIUnitTestCase
{
    private function view(string $relative): string
    {
        $path = ROOTPATH . 'app/Views/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testAppLayoutHasSkipLinkTargetingFocusableMain(): void
    {
        $layout = $this->view('layouts/app.php');

        self::assertMatchesRegularExpression('/<a\b[^>]*href=["\']#main["\'][^>]*class=["\'][^"\']*\bskip-link\b/', $layout);
        self::assertMatchesRegularExpression('/<main\b[^>]*id=["\']main["\'][^>]*tabindex=["\']-1["\']/', $layout);

        $css = (string) file_get_contents(ROOTPATH . 'public/assets/css/navigation.css');
        self::assertStringContainsString('.skip-link:focus', $css);
    }

    public function testProfileCardDropzoneDoesNotNestInteractiveControls(): void
    {
        $src = $this->view('admin/branding/profile_card.php');

        self::assertMatchesRegularExpression('/<div\b[^>]*id=["\']logoDropzone["\']/', $src);
        // The outer dropzone container must not carry role="button" or tabindex="0" around <input type="file"> and <button id="dzClearBtn">.
        preg_match('/<div\b[^>]*id=["\']logoDropzone["\'][^>]*>/', $src, $match);
        self::assertNotEmpty($match);
        self::assertStringNotContainsString('role="button"', $match[0]);
        self::assertStringNotContainsString('tabindex="0"', $match[0]);
        self::assertMatchesRegularExpression('/<label\b[^>]*for=["\']logo_file["\']/', $src);
        self::assertStringContainsString('<button type="button" class="bcs-dz-clear" id="dzClearBtn"', $src);
    }

    public function testDashboardChartsCarryImgRoleTabindexAndAccessibleLabels(): void
    {
        $admin = $this->view('dashboard/index.php');
        self::assertMatchesRegularExpression('/id="adminOpsViz"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $admin);
        self::assertMatchesRegularExpression('/id="adminPopulationWaffle"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $admin);

        $clinic = $this->view('clinic/dashboard.php');
        self::assertMatchesRegularExpression('/id="clinicActivityChart"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $clinic);
        self::assertMatchesRegularExpression('/id="clinicTriageChart"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $clinic);

        $guidance = $this->view('guidance/dashboard.php');
        self::assertMatchesRegularExpression('/id="guidanceActivityChart"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $guidance);
        self::assertMatchesRegularExpression('/id="guidanceCategoryChart"[^>]*role="img"[^>]*tabindex="0"[^>]*aria-label="/', $guidance);
    }

    public function testPreviouslyUnlabeledInputsHaveAccessibleLabels(): void
    {
        $checks = [
            'clinic/isolation/index.php'   => 'id="isoPatientSearch"',
            'guidance/cases/view.php'      => 'name="response_notes"',
            'guidance/episodes/index.php'  => 'id="episodeClientSearch"',
            'guidance/intake/view.php'     => 'name="acknowledged_by"',
        ];

        foreach ($checks as $view => $needle) {
            $html = $this->view($view);
            $pos = strpos($html, $needle);
            self::assertNotFalse($pos, "Missing input {$needle} in {$view}");

            $start = strrpos(substr($html, 0, $pos), '<input');
            self::assertNotFalse($start);
            // Skip past embedded PHP echo attributes when locating the closing `>` of the HTML tag.
            $matched = preg_match('~<input\b(?:[^>"\']+|"[^"]*"|\'[^\']*\')*>~s', $html, $tagMatch, 0, $start);
            self::assertSame(1, $matched, "Malformed <input> around {$needle} in {$view}");
            $tag = $tagMatch[0];

            self::assertMatchesRegularExpression('/\baria-label=/', $tag, "{$view} ({$needle}) must have an aria-label");
        }
    }

    public function testDecorativeIconsAcrossAllViewsCarryAriaHidden(): void
    {
        $missing = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOTPATH . 'app/Views'));
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (! preg_match_all('/<i\b[^>]*\bclass="[^"]*\b(?:bi|ph)\b[^"]*"[^>]*>/', $contents, $matches)) {
                continue;
            }
            foreach ($matches[0] as $tag) {
                if (! str_contains($tag, 'aria-hidden')
                    && ! str_contains($tag, 'aria-label')
                    && ! str_contains($tag, 'title=')) {
                    $missing[] = str_replace(ROOTPATH, '', $file->getPathname()) . ': ' . $tag;
                }
            }
        }

        self::assertSame([], $missing, "Decorative icons must carry aria-hidden=\"true\":\n" . implode("\n", array_slice($missing, 0, 10)));
    }

    public function testUnusedVendorBundlesRemovedFromAppLayoutAndFocusVisibleRingsPreserved(): void
    {
        $layout = $this->view('layouts/app.php');
        foreach (['boxicons', 'quill.snow.css', 'simple-datatables', 'phosphor'] as $deadAsset) {
            self::assertStringNotContainsString($deadAsset, $layout, "Unused vendor asset {$deadAsset} must not load globally.");
        }

        foreach ([
            'public/assets/css/apps.css',
            'public/assets/vendor/phosphor/style.css',
            'public/assets/js/pages/support.js',
            'public/assets/js/pages/todo.js',
        ] as $removedAsset) {
            self::assertFileDoesNotExist(ROOTPATH . $removedAsset, "Dead frontend asset {$removedAsset} must remain purged.");
        }

        $dashboardCssSize = filesize(ROOTPATH . 'public/assets/css/pages/dashboard.css');
        self::assertIsInt($dashboardCssSize);
        self::assertLessThan(200_000, $dashboardCssSize, 'dashboard.css must stay under the 200 KB bundle budget after removing dead NiceAdmin demo widgets.');

        foreach ([
            'public/assets/css/core/layout.css'          => '.mobile-search input:focus-visible',
            'public/assets/css/pages/clinic-reports.css' => '.cr-viz-bar-group:focus-visible',
            'public/assets/css/teams.css'                => '.team-chat-message:focus-visible',
            'public/assets/css/date-range-picker.css'    => '.drp-popup .drp-grid td.drp-cell:focus-visible .drp-day',
        ] as $cssPath => $selector) {
            $css = (string) file_get_contents(ROOTPATH . $cssPath);
            self::assertStringContainsString($selector, $css, "{$cssPath} must preserve a visible keyboard focus ring.");
        }

        self::assertStringNotContainsString('outline: none !important;', (string) file_get_contents(ROOTPATH . 'public/assets/css/pages/admin-workspace.css'));
        self::assertStringNotContainsString('outline: none !important;', (string) file_get_contents(ROOTPATH . 'public/assets/css/pages/bmg-workstation.css'));
    }

    public function testProductionViewsContainZeroInlineEventHandlerAttributes(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOTPATH . 'app/Views'));
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', str_replace(ROOTPATH, '', $file->getPathname()));
            if (str_starts_with($relative, 'app/Views/errors/')) {
                continue; // Built-in CodeIgniter debug exception view
            }
            $src = (string) file_get_contents($file->getPathname());
            if (preg_match('/\bon(?:click|change|submit|input|keydown|keyup|focus|blur|load|error)\s*=/i', $src, $m)) {
                $offenders[] = $relative . ' (' . $m[0] . ')';
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Production views must use CSP-safe data-* delegated listeners instead of inline on*= attributes: ' . implode(', ', $offenders)
        );
    }
}
