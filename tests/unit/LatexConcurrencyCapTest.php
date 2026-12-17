<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Reporting\LatexReportCompiler;
use CodeIgniter\Test\CIUnitTestCase;
use Config\ReportExport;
use Config\Services;
use RuntimeException;

final class LatexConcurrencyCapTest extends CIUnitTestCase
{
    private ?ReportExport $config = null;
    private int $originalMax = 3;
    private string $originalPdflatex = 'pdflatex';
    /** @var list<resource> */
    private array $heldLocks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = config(ReportExport::class);
        $this->originalMax = $this->config->maxConcurrentCompiles;
        $this->originalPdflatex = $this->config->pdflatex;
    }

    protected function tearDown(): void
    {
        foreach ($this->heldLocks as $fp) {
            if (is_resource($fp)) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
        $this->heldLocks = [];
        if ($this->config !== null) {
            $this->config->maxConcurrentCompiles = $this->originalMax;
            $this->config->pdflatex = $this->originalPdflatex;
        }
        Services::reset(true);
        parent::tearDown();
    }

    public function testCompileFailsFastWith503WhenAllConcurrencySlotsAreBusy(): void
    {
        $this->config->maxConcurrentCompiles = 2;
        $this->config->pdflatex = PHP_BINARY;

        $slotDir = LatexReportCompiler::slotDirectory();
        if (!is_dir($slotDir)) {
            @mkdir($slotDir, 0700, true);
        }

        // Hold both slots externally to simulate 2 concurrent pdflatex processes.
        for ($i = 0; $i < 2; $i++) {
            $fp = fopen($slotDir . DIRECTORY_SEPARATOR . 'slot-' . $i . '.lock', 'c+');
            $this->assertIsResource($fp);
            $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
            $this->heldLocks[] = $fp;
        }

        $spawned = false;
        $probe = new class ($spawned) extends LatexReportCompiler {
            public static bool $wasSpawned = false;

            protected static function startProcess(array $command, string $directory, array $environment): mixed
            {
                self::$wasSpawned = true;
                return false;
            }
        };
        $probe::$wasSpawned = false;

        try {
            $probe::compile('\documentclass{article}\begin{document}Test\end{document}');
            $this->fail('Expected busy 503 RuntimeException when all slots are held.');
        } catch (RuntimeException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('PDF report compilation is busy. Please retry shortly.', $e->getMessage());
            $this->assertFalse($probe::$wasSpawned, 'pdflatex must not be spawned when all slots are busy.');
        }

        // Release slot 1 and verify a compile can now acquire the slot and release it afterward.
        $released = array_pop($this->heldLocks);
        flock($released, LOCK_UN);
        fclose($released);

        $okCompiler = new class () extends LatexReportCompiler {
            protected static function startProcess(array $command, string $directory, array $environment): mixed
            {
                $script = sprintf(
                    'file_put_contents(%s, "%%PDF-1.4\n%%EOF\n");',
                    var_export($directory . DIRECTORY_SEPARATOR . 'report.pdf', true)
                );

                return proc_open(
                    [PHP_BINARY, '-r', $script],
                    [
                        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                        1 => ['file', $directory . DIRECTORY_SEPARATOR . 'stdout.log', 'w'],
                        2 => ['file', $directory . DIRECTORY_SEPARATOR . 'stderr.log', 'w'],
                    ],
                    $pipes,
                    $directory,
                    $environment,
                    ['bypass_shell' => true]
                );
            }
        };

        $pdf = $okCompiler::compile('\documentclass{article}\begin{document}OK\end{document}');
        $this->assertStringStartsWith('%PDF-1.4', $pdf);

        // Slot 1 must be unlocked again after compile() completes.
        $recheck = fopen($slotDir . DIRECTORY_SEPARATOR . 'slot-1.lock', 'c+');
        $this->assertIsResource($recheck);
        $this->assertTrue(flock($recheck, LOCK_EX | LOCK_NB));
        flock($recheck, LOCK_UN);
        fclose($recheck);
    }
}
