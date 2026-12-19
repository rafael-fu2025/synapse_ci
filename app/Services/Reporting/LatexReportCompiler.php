<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Config\ReportExport;
use FilesystemIterator;
use RuntimeException;
use Throwable;

/** Compiles trusted, server-authored templates only; TeX is not a security sandbox. */
class LatexReportCompiler
{
    private const MAX_SOURCE = 262_144;
    private const MAX_LOG = 2_097_152;
    private const MAX_PDF = 2_097_152;
    private const MAX_TOTAL = 67_108_864;
    private const FAILURE = 'PDF report compilation is unavailable.';
    private const BUSY = 'PDF report compilation is busy. Please retry shortly.';

    /**
     * Canonical LaTeX escaping conventions for all plain text inputs.
     */
    public static function escapeLatex(string $value): string
    {
        $value = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value) ?? $value;
        if (function_exists('iconv')) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($ascii !== false) {
                $value = $ascii;
            }
        }
        $value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
        return strtr($value, [
            '\\' => '\\textbackslash{}',
            '&'  => '\\&',
            '%'  => '\\%',
            '$'  => '\\$',
            '#'  => '\\#',
            '_'  => '\\_',
            '{'  => '\\{',
            '}'  => '\\}',
            '~'  => '\\textasciitilde{}',
            '^'  => '\\textasciicircum{}',
        ]);
    }

    private static function resolvePdflatexBinary(string $configured): string
    {
        if (is_file($configured)) {
            return $configured;
        }
        // Only auto-discover Windows MiKTeX when a bare command name (not an explicit path) is configured.
        if (PHP_OS_FAMILY === 'Windows' && !str_contains($configured, '\\') && !str_contains($configured, '/')) {
            $localAppData = getenv('LOCALAPPDATA') ?: '';
            $candidates = array_filter([
                $localAppData !== '' ? $localAppData . '\\Programs\\MiKTeX\\miktex\\bin\\x64\\pdflatex.exe' : '',
                'C:\\Program Files\\MiKTeX\\miktex\\bin\\x64\\pdflatex.exe',
            ]);
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return $configured;
    }

    public static function compile(string $source): string
    {
        $directory = null;
        $process = null;
        $slotLock = null;
        $hardDeadline = hrtime(true) + 45_000_000_000;
        $deadline = $hardDeadline - 500_000_000;
        $failed = false;
        $busy = false;
        $pdf = null;

        try {
            if ($source === '' || strlen($source) > self::MAX_SOURCE || str_contains($source, "\0")) {
                throw new RuntimeException();
            }
            /** @var ReportExport $config */
            $config = config(ReportExport::class);
            $deadline = min($deadline, hrtime(true) + max(1, min(45, $config->timeoutSeconds)) * 1_000_000_000);
            if ($config->pdflatex === '' || str_contains($config->pdflatex, "\0")) {
                throw new RuntimeException();
            }
            $pdflatexBin = self::resolvePdflatexBinary($config->pdflatex);

            $maxConcurrent = max(1, min(32, (int) ($config->maxConcurrentCompiles ?? 3)));
            $slotLock = self::acquireCompileSlot($maxConcurrent);
            if (!is_resource($slotLock)) {
                $busy = true;
                throw new RuntimeException();
            }

            $directory = self::createWorkspace();
            if (@file_put_contents($directory . DIRECTORY_SEPARATOR . 'report.tex', $source) !== strlen($source)) {
                throw new RuntimeException();
            }
            foreach ([
                'public/assets/img/brand/FoundationU.png' => 'university-seal.png',
                'public/assets/img/brand/guidance-center.png' => 'guidance-logo.png',
                'public/assets/img/brand/health-services.png' => 'clinic-logo.png',
                'public/synapse-black.png' => 'synapse-black.png',
            ] as $path => $filename) {
                $asset = defined('ROOTPATH') ? ROOTPATH . $path : '';
                if ($asset !== '' && is_file($asset)) {
                    if (filesize($asset) > self::MAX_LOG || !@copy($asset, $directory . DIRECTORY_SEPARATOR . $filename)) {
                        throw new RuntimeException();
                    }
                }
            }

            $command = [$pdflatexBin, '-no-shell-escape', '-interaction=nonstopmode',
                '-halt-on-error', '-file-line-error'];
            if ($config->miktex) {
                $command[] = '-disable-installer';
                $command[] = '-dont-parse-first-line';
            }
            $command[] = 'report.tex';

            // Explicit runtime/discovery allowlist: never inherit application secrets.
            $environment = [];
            foreach ([
                'PATH', 'SystemRoot', 'WINDIR', 'SystemDrive', 'PATHEXT',
                'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA',
                'ProgramFiles', 'ProgramFiles(x86)', 'CommonProgramFiles', 'CommonProgramFiles(x86)',
                'HOME', 'LANG', 'LC_ALL', 'LC_CTYPE', 'TZ',
                'MIKTEX_USERCONFIG', 'MIKTEX_USERDATA', 'MIKTEX_USERINSTALL',
                'MIKTEX_COMMONCONFIG', 'MIKTEX_COMMONDATA', 'MIKTEX_COMMONINSTALL',
                'TEXMF', 'TEXMFCNF', 'TEXMFROOT', 'TEXMFDIST', 'TEXMFHOME', 'TEXMFLOCAL',
                'TEXMFCONFIG', 'TEXMFVAR', 'TEXMFSYSCONFIG', 'TEXMFSYSVAR',
                'TEXINPUTS', 'TFMFONTS', 'VFFONTS', 'T1FONTS', 'TTFONTS', 'OPENTYPEFONTS',
                'OSFONTDIR', 'FONTCONFIG_FILE', 'FONTCONFIG_PATH',
            ] as $name) {
                $value = getenv($name);
                if ($value !== false) {
                    $environment[$name] = $value;
                }
            }
            $environment['openin_any'] = 'p';
            $environment['openout_any'] = 'p';
            $environment['TEXMFOUTPUT'] = $directory;
            $environment['TMP'] = $directory;
            $environment['TEMP'] = $directory;
            $environment['TMPDIR'] = $directory;
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException();
            }
            // Release the PHP session file lock before spawning pdflatex so slow report renders
            // never block concurrent navigation or polling requests in the same browser session.
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            $process = static::startProcess($command, $directory, $environment);
            if (!is_resource($process)) {
                throw new RuntimeException();
            }

            do {
                $status = proc_get_status($process);
                self::checkWorkspace($directory);
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException();
                }
                if (!$status['running']) {
                    break;
                }
                usleep(20_000);
            } while (true);

            // PHP versions before 8.3 may lose the exit code on proc_close().
            $exitCode = $status['exitcode'];
            $closedCode = proc_close($process);
            $process = null;
            $finalCode = $exitCode === -1 ? $closedCode : $exitCode;
            if ($finalCode !== 0) {
                throw new RuntimeException('pdflatex_exit_' . $finalCode);
            }
            $pdfPath = $directory . DIRECTORY_SEPARATOR . 'report.pdf';
            if (!is_file($pdfPath) || is_link($pdfPath)) {
                throw new RuntimeException();
            }
            $pdf = @file_get_contents($pdfPath, false, null, 0, self::MAX_PDF + 1);
            if (!is_string($pdf) || strlen($pdf) > self::MAX_PDF || !str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException();
            }
        } catch (Throwable $compileError) {
            $failed = true;
            log_message('error', 'latex.compile.failed: ' . get_class($compileError) . ' msg=' . $compileError->getMessage() . ' line=' . (string) $compileError->getLine());
        } finally {
            if (is_resource($process)) {
                @proc_terminate($process, 9);
                @proc_close($process);
            }
            if ($directory !== null) {
                // Windows may briefly retain file/directory handles after child exit.
                $cleanupDeadline = min($hardDeadline, hrtime(true) + 250_000_000);
                do {
                    try {
                        self::removeWorkspace($directory);
                        break;
                    } catch (Throwable) {
                        if (hrtime(true) >= $cleanupDeadline) {
                            $failed = true;
                            break;
                        }
                        usleep(10_000);
                    }
                } while (true);
            }
            if (is_resource($slotLock)) {
                @flock($slotLock, LOCK_UN);
                @fclose($slotLock);
            }
        }
        // Throw only after cleanup: throwing in finally can implicitly chain the
        // original exception, potentially revealing source or private paths.
        if ($busy) {
            throw new RuntimeException(self::BUSY, 503);
        }
        if ($failed || !is_string($pdf)) {
            throw new RuntimeException(self::FAILURE, 503);
        }
        return $pdf;
    }

    /** Directory holding process-level pdflatex concurrency semaphore locks. */
    public static function slotDirectory(): string
    {
        return rtrim(defined('WRITEPATH') ? WRITEPATH : sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR . 'report-temp'
            . DIRECTORY_SEPARATOR . 'slots';
    }

    /**
     * Acquire one non-blocking compile slot so concurrent requests cannot spawn unbounded pdflatex processes.
     *
     * @return resource|null
     */
    private static function acquireCompileSlot(int $maxSlots): mixed
    {
        $dir = self::slotDirectory();
        if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || is_link($dir)) {
            throw new RuntimeException();
        }
        for ($i = 0; $i < $maxSlots; $i++) {
            $path = $dir . DIRECTORY_SEPARATOR . 'slot-' . $i . '.lock';
            if (is_link($path)) {
                continue;
            }
            $fp = @fopen($path, 'c+');
            if (!is_resource($fp)) {
                continue;
            }
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                return $fp;
            }
            @fclose($fp);
        }

        return null;
    }

    /** Protected seam lets DB-free tests run a deterministic fake child, not TeX. */
    protected static function startProcess(array $command, string $directory, array $environment): mixed
    {
        // File-backed output avoids Windows' blocking anonymous-pipe behaviour.
        return @proc_open($command, [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $directory . DIRECTORY_SEPARATOR . 'stdout.log', 'w'],
            2 => ['file', $directory . DIRECTORY_SEPARATOR . 'stderr.log', 'w'],
        ], $pipes, $directory, $environment, ['bypass_shell' => true, 'suppress_errors' => true]);
    }

    private static function createWorkspace(): string
    {
        $base = rtrim(defined('WRITEPATH') ? WRITEPATH : sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'report-temp';
        if ((!is_dir($base) && !@mkdir($base, 0700, true)) || is_link($base)) {
            throw new RuntimeException();
        }
        $base = realpath($base);
        $public = defined('ROOTPATH') ? realpath(ROOTPATH . 'public') : false;
        if ($base === false || !is_writable($base)) {
            throw new RuntimeException();
        }
        if ($public !== false) {
            $normalizedBase = strtolower(str_replace('\\', '/', $base)) . '/';
            $normalizedPublic = strtolower(str_replace('\\', '/', $public)) . '/';
            if (str_starts_with($normalizedBase, $normalizedPublic)) {
                throw new RuntimeException();
            }
        }
        $directory = $base . DIRECTORY_SEPARATOR . 'job-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new RuntimeException();
        }
        return $directory;
    }

    private static function checkWorkspace(string $directory, int $depth = 0, int &$total = 0): void
    {
        if ($depth === 0) {
            clearstatcache();
            $total = 0;
        }
        if ($depth > 4) {
            throw new RuntimeException('workspace_depth_exceeded');
        }
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('workspace_symlink');
            }
            if ($file->isDir()) {
                // MiKTeX on Windows may create temporary scratch subdirectories inside TMP/TEMP.
                self::checkWorkspace($file->getPathname(), $depth + 1, $total);
                continue;
            }
            if (!$file->isFile()) {
                throw new RuntimeException('workspace_nonfile');
            }
            $size = $file->getSize();
            $limit = $depth > 0
                ? self::MAX_TOTAL
                : ($file->getFilename() === 'report.pdf' ? self::MAX_PDF : self::MAX_LOG);
            $total += $size;
            if ($size > $limit || $total > self::MAX_TOTAL) {
                throw new RuntimeException('workspace_size_limit:' . $file->getFilename() . ':size=' . $size . ':total=' . $total . ':depth=' . $depth);
            }
        }
    }

    private static function removeWorkspace(string $directory): void
    {
        // Never follow links, including on error paths.
        if (is_link($directory) || !is_dir($directory)) {
            @unlink($directory);
            clearstatcache(true, $directory);
            if (file_exists($directory) || is_link($directory)) {
                throw new RuntimeException(self::FAILURE, 503);
            }
            return;
        }
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isDir() && !$file->isLink()) {
                try {
                    self::removeWorkspace($file->getPathname());
                } catch (Throwable $error) {
                    // Still attempt all other removals; the final check detects leftovers.
                    \App\Services\Logging\SafeExceptionLogger::log($error, 'latex.workspace.remove_subdirectory', [], 'warning');
                }
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($directory);
        clearstatcache(true, $directory);
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException(self::FAILURE, 503);
        }
    }
}
