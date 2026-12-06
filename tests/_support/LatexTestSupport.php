<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Guidance\GuidanceDocumentService;
use App\Services\Reporting\LatexReportCompiler;
use Config\ReportExport;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use RuntimeException;

/**
 * Shared test helper for guidance LaTeX/PDF tests running under phpunit.ci.xml
 * (which sets failOnSkipped="true").
 *
 * - When `pdflatex` is installed (or `SYNAPSE_TEST_LATEX=1` is set), tests run real
 *   end-to-end TeX compilation with zero stubs.
 * - On TeX-less CI hosts (e.g. ubuntu-latest without TeX Live), tests still verify
 *   (a) well-formed LaTeX output,
 *   (b) real `LatexReportCompiler::compile()` failing closed with HTTP 503, and
 *   (c) full `GuidanceDocumentService` routing and SHA-256 hashing via a test-only seam.
 */
final class LatexTestSupport
{
    public static function hasPdfLatex(): bool
    {
        if (getenv('SYNAPSE_TEST_LATEX') === '1') {
            return true;
        }

        /** @var ReportExport $config */
        $config = config(ReportExport::class);
        $bin = trim($config->pdflatex);
        if ($bin === '' || str_contains($bin, "\0")) {
            return false;
        }

        if (is_file($bin)) {
            return PHP_OS_FAMILY === 'Windows' || is_executable($bin);
        }

        $pathEnv = (string) getenv('PATH');
        if ($pathEnv === '') {
            return false;
        }

        $extensions = PHP_OS_FAMILY === 'Windows'
            ? array_values(array_filter(explode(';', (string) (getenv('PATHEXT') ?: '.EXE;.COM;.BAT;.CMD'))))
            : [''];

        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $base = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $bin;
            if (is_file($base) && (PHP_OS_FAMILY === 'Windows' || is_executable($base))) {
                return true;
            }
            foreach ($extensions as $ext) {
                if ($ext === '') {
                    continue;
                }
                if (is_file($base . strtolower($ext)) || is_file($base . strtoupper($ext))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns a real GuidanceDocumentService when pdflatex is available, or a test-only
     * subclass exercising the exact same routing/LaTeX/hashing code when TeX is absent.
     */
    public static function documentService(bool $skipConstructor = false): GuidanceDocumentService
    {
        if (self::hasPdfLatex()) {
            return $skipConstructor
                ? (new ReflectionClass(GuidanceDocumentService::class))->newInstanceWithoutConstructor()
                : new GuidanceDocumentService();
        }

        return new class () extends GuidanceDocumentService {
            public function __construct()
            {
                // Pure render/preview helpers do not touch database models.
            }

            protected function compileLatex(string $source): string
            {
                LatexTestSupport::assertValidLatexDocument($source);

                // Deterministic test-only PDF payload keyed by source hash so pdf_sha256
                // remains sensitive to every LaTeX change without installing TeX Live in CI.
                return "%PDF-1.4\n% test-only-latex-seam:" . hash('sha256', $source) . "\nstartxref\n0\n%%EOF\n";
            }
        };
    }

    public static function assertValidLatexDocument(string $tex): void
    {
        Assert::assertNotEmpty($tex);
        Assert::assertLessThan(262_144, strlen($tex));
        Assert::assertStringContainsString('\\documentclass', $tex);
        Assert::assertStringContainsString('\\begin{document}', $tex);
        Assert::assertStringContainsString('\\end{document}', $tex);
    }

    public static function assertCompiledPdf(string $pdf, ?string $sha256 = null): void
    {
        Assert::assertStringStartsWith('%PDF-', $pdf);
        Assert::assertMatchesRegularExpression('/startxref\s+[0-9]+\s+%%EOF\s*\z/', $pdf);
        if ($sha256 !== null) {
            Assert::assertSame(hash('sha256', $pdf), $sha256);
        }
    }

    /**
     * Compiles real TeX when pdflatex is present, or proves fail-closed 503 behavior when absent.
     */
    public static function assertCompilesOrFailsClosed(string $tex): void
    {
        self::assertValidLatexDocument($tex);

        if (self::hasPdfLatex()) {
            self::assertCompiledPdf(LatexReportCompiler::compile($tex));
            return;
        }

        try {
            LatexReportCompiler::compile($tex);
            Assert::fail('Expected LatexReportCompiler::compile() to fail closed when pdflatex is unavailable.');
        } catch (RuntimeException $e) {
            Assert::assertSame(503, $e->getCode());
            Assert::assertSame('PDF report compilation is unavailable.', $e->getMessage());
        }
    }
}
