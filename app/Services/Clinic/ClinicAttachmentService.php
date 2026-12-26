<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Validates, sanitizes, and stores clinic laboratory/diagnostic file attachments outside webroot.
 */
final class ClinicAttachmentService
{
    public const MAX_BYTES = 5242880; // 5 MB

    /** @var array<string, string> */
    public const ALLOWED_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
    ];

    private string $rootDir;

    public function __construct(?string $rootDir = null)
    {
        $base = $rootDir ?? (WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'clinic_labs');
        $this->rootDir = rtrim($base, "/\\");
    }

    /**
     * Validate and persist an uploaded PDF or raster image attachment.
     *
     * @return array{
     *     attachment_disk_path: string,
     *     attachment_original_name: string,
     *     attachment_mime: string,
     *     attachment_size_bytes: int,
     *     attachment_sha256: string
     * }
     */
    public function storeUploadedFile(UploadedFile $file, int $branchId, int $personId): array
    {
        if (! $file->isValid()) {
            throw new \InvalidArgumentException('The uploaded attachment failed to transfer cleanly.', 422);
        }

        $tempPath = (string) $file->getTempName();
        if ($tempPath === '' || ! is_file($tempPath)) {
            throw new \InvalidArgumentException('Uploaded attachment file is unavailable.', 422);
        }

        $rawBytes = @file_get_contents($tempPath);
        if (! is_string($rawBytes) || $rawBytes === '') {
            throw new \InvalidArgumentException('Uploaded attachment file is empty.', 422);
        }
        if (strlen($rawBytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Attachment exceeds the 5 MB file size limit.', 422);
        }

        return $this->storeBytes(
            $rawBytes,
            (string) $file->getClientName(),
            $branchId,
            $personId
        );
    }

    /**
     * Validate raw bytes by magic MIME signature, sanitize raster images, and store outside webroot.
     *
     * @return array{
     *     attachment_disk_path: string,
     *     attachment_original_name: string,
     *     attachment_mime: string,
     *     attachment_size_bytes: int,
     *     attachment_sha256: string
     * }
     */
    public function storeBytes(string $rawBytes, string $originalName, int $branchId, int $personId): array
    {
        if ($branchId < 1 || $personId < 1) {
            throw new \InvalidArgumentException('Valid tenant and patient IDs are required for attachment storage.', 422);
        }
        if ($rawBytes === '') {
            throw new \InvalidArgumentException('Attachment file cannot be empty.', 422);
        }
        if (strlen($rawBytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Attachment exceeds the 5 MB file size limit.', 422);
        }

        $mime = $this->detectMimeFromBytes($rawBytes);
        if ($mime === null || ! isset(self::ALLOWED_MIMES[$mime])) {
            throw new \InvalidArgumentException('Unsupported file type. Upload a PDF, JPG, PNG, or WebP document.', 422);
        }

        $storedBytes = $mime === 'application/pdf'
            ? $this->validatePdfBytes($rawBytes)
            : $this->reencodeImageBytes($rawBytes, $mime);

        if (strlen($storedBytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Sanitized attachment exceeds the 5 MB file size limit.', 422);
        }

        $ext = self::ALLOWED_MIMES[$mime];
        $relativeDir = 'branch_' . $branchId . DIRECTORY_SEPARATOR . 'person_' . $personId;
        $targetDir = $this->rootDir . DIRECTORY_SEPARATOR . $relativeDir;
        if (! is_dir($targetDir) && ! @mkdir($targetDir, 0750, true) && ! is_dir($targetDir)) {
            throw new \RuntimeException('Unable to prepare clinic attachment directory.', 503);
        }

        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $relativePath = 'branch_' . $branchId . '/person_' . $personId . '/' . $storedName;
        $fullPath = $targetDir . DIRECTORY_SEPARATOR . $storedName;
        if (@file_put_contents($fullPath, $storedBytes, LOCK_EX) === false) {
            throw new \RuntimeException('Unable to save clinic attachment to disk.', 503);
        }

        return [
            'attachment_disk_path'     => $relativePath,
            'attachment_original_name' => $this->sanitizeOriginalName($originalName, $ext),
            'attachment_mime'          => $mime,
            'attachment_size_bytes'    => strlen($storedBytes),
            'attachment_sha256'        => hash('sha256', $storedBytes),
        ];
    }

    /** Resolve a stored relative path strictly inside the clinic attachment root directory. */
    public function resolvePath(?string $relativePath): ?string
    {
        if (! is_string($relativePath)) {
            return null;
        }
        $normalized = str_replace('\\', '/', trim($relativePath));
        if ($normalized === '' || str_contains($normalized, "\0") || str_starts_with($normalized, '/')) {
            return null;
        }
        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $realRoot = realpath($this->rootDir);
        if ($realRoot === false || ! is_dir($realRoot)) {
            return null;
        }

        $candidate = $realRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $realFile = realpath($candidate);
        if ($realFile === false || ! is_file($realFile)) {
            return null;
        }

        $rootPrefix = rtrim($realRoot, "/\\") . DIRECTORY_SEPARATOR;
        if (! str_starts_with($realFile, $rootPrefix)) {
            return null;
        }

        return $realFile;
    }

    public function deleteRelativePath(?string $relativePath): void
    {
        $resolved = $this->resolvePath($relativePath);
        if ($resolved !== null && is_file($resolved)) {
            @unlink($resolved);
        }
    }

    private function detectMimeFromBytes(string $bytes): ?string
    {
        if (str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_buffer($finfo, $bytes);
                @finfo_close($finfo);
                if (is_string($detected) && $detected !== '') {
                    return strtolower(trim($detected));
                }
            }
        }
        return null;
    }

    private function validatePdfBytes(string $bytes): string
    {
        if (! str_starts_with($bytes, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF file header.', 422);
        }
        if (preg_match('/\/(?:JavaScript|JS|OpenAction|AA|Launch)(?![A-Za-z])/i', $bytes) === 1) {
            throw new \InvalidArgumentException('PDF files containing active scripts or actions are not permitted.', 422);
        }
        return $bytes;
    }

    private function reencodeImageBytes(string $bytes, string $mime): string
    {
        if (! function_exists('imagecreatefromstring')) {
            return $bytes;
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new \InvalidArgumentException('Image attachment could not be decoded.', 422);
        }

        ob_start();
        try {
            $ok = match ($mime) {
                'image/jpeg' => imagejpeg($img, null, 90),
                'image/png'  => (static function ($handle): bool {
                    imagesavealpha($handle, true);
                    return imagepng($handle, null, 6);
                })($img),
                'image/webp' => function_exists('imagewebp') && imagewebp($img, null, 88),
                default      => false,
            };
            $encoded = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            imagedestroy($img);
            throw $e;
        }
        imagedestroy($img);

        if (! $ok || ! is_string($encoded) || $encoded === '') {
            throw new \InvalidArgumentException('Image attachment could not be sanitized.', 422);
        }
        return $encoded;
    }

    private function sanitizeOriginalName(string $name, string $fallbackExt): string
    {
        $base = basename(str_replace('\\', '/', trim($name)));
        $base = preg_replace('/[^\p{L}\p{N}._\-\s()]/u', '_', $base) ?? '';
        $base = trim(preg_replace('/\s+/', ' ', $base) ?? '');
        if ($base === '' || $base === '.' || $base === '..') {
            $base = 'lab_attachment.' . $fallbackExt;
        }
        if (mb_strlen($base, 'UTF-8') > 180) {
            $base = mb_substr($base, 0, 180, 'UTF-8');
        }
        return $base;
    }
}
