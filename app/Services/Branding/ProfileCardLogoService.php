<?php

declare(strict_types=1);

namespace App\Services\Branding;

use App\Services\Audit\AuditService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Database;
use Config\ProfileCardLogo as ProfileCardLogoConfig;
use DOMDocument;
use DOMElement;
use DOMNode;
use GdImage;
use RuntimeException;

/**
 * Tenant-scoped management and safe publishing of the student/employee portal
 * profile card decorative logo.
 *
 * Only superadmins may upload or reset the yearly logo. Uploaded SVGs are
 * strictly sanitized (allowlisted geometry/gradients, no scripts, no external
 * references, no filters) and raster uploads are re-encoded to bounded PNGs
 * preserving alpha transparency.
 */
final class ProfileCardLogoService
{
    public const TABLE = 'portal_card_branding';
    public const DEFAULT_PUBLIC_ASSET = 'assets/img/brand/levin7-white-fade.svg';
    public const DEFAULT_MIME = 'image/svg+xml';
    public const DEFAULT_WIDTH = 638;
    public const DEFAULT_HEIGHT = 529;
    public const DEFAULT_VERSION = 'default';
    public const MOBILE_ENDPOINT = 'api/v1/branding/profile-card-logo';
    public const WEB_ENDPOINT = 'portal/profile-card-logo';

    public const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;
    public const MAX_SVG_BYTES = 512 * 1024;
    public const MAX_PIXELS = 20_000_000;
    public const MAX_EDGE = 1024;
    public const MAX_LABEL_LENGTH = 64;

    private const FILE_PATTERN = '#\Aprofile_card_[a-f0-9]{32}\.(?:svg|png)\z#D';

    /** @var list<string> */
    private const ALLOWED_SVG_ELEMENTS = [
        'svg',
        'g',
        'path',
        'rect',
        'circle',
        'ellipse',
        'line',
        'polyline',
        'polygon',
        'defs',
        'lineargradient',
        'radialgradient',
        'stop',
        'clippath',
        'mask',
        'title',
        'desc',
    ];

    /** @var list<string> */
    private const ALLOWED_SVG_ATTRIBUTES = [
        'id',
        'xmlns',
        'width',
        'height',
        'viewbox',
        'preserveaspectratio',
        'fill',
        'fill-opacity',
        'fill-rule',
        'clip-rule',
        'clip-path',
        'mask',
        'stroke',
        'stroke-width',
        'stroke-opacity',
        'stroke-linecap',
        'stroke-linejoin',
        'stroke-miterlimit',
        'stroke-dasharray',
        'stroke-dashoffset',
        'opacity',
        'transform',
        'd',
        'x',
        'y',
        'x1',
        'y1',
        'x2',
        'y2',
        'cx',
        'cy',
        'r',
        'rx',
        'ry',
        'fx',
        'fy',
        'fr',
        'points',
        'offset',
        'stop-color',
        'stop-opacity',
        'gradientunits',
        'gradienttransform',
        'spreadmethod',
        'maskunits',
        'maskcontentunits',
        'clippathunits',
        'shape-rendering',
        'vector-effect',
        'paint-order',
        'color',
    ];

    private BaseConnection $db;
    private string $storeRoot;
    private string $publicRoot;

    public function __construct(
        ?BaseConnection $db = null,
        ?string $storeRoot = null,
        ?string $publicRoot = null
    ) {
        $this->db = $db ?? Database::connect();
        $config = config(ProfileCardLogoConfig::class);
        $this->storeRoot = rtrim($storeRoot ?? ($config instanceof ProfileCardLogoConfig ? $config->storeRoot : WRITEPATH . 'uploads/profile-card'), '/\\');
        $this->publicRoot = rtrim($publicRoot ?? FCPATH, '/\\');
    }

    public static function canManage(?array $actor): bool
    {
        return is_array($actor) && ($actor['role'] ?? '') === 'superadmin';
    }

    public static function assertCanManage(?array $actor): void
    {
        if (!self::canManage($actor)) {
            throw new RuntimeException('Only a superadmin may manage the portal profile card logo.', 403);
        }
    }

    /**
     * Normalized branding metadata for the tenant, always falling back safely
     * to the built-in default artwork when unconfigured or missing on disk.
     *
     * @return array{
     *   is_default: bool,
     *   mime_type: string,
     *   version: string,
     *   width: int,
     *   height: int,
     *   school_year_label: string|null,
     *   updated_at: string|null,
     *   web_url: string,
     *   mobile_url: string
     * }
     */
    public function currentMetadata(int $tenantId): array
    {
        $row = $this->findRow($tenantId);
        if ($row !== null && !empty($row['asset_file'])) {
            $absolute = $this->resolveFile($tenantId, (string) $row['asset_file']);
            if ($absolute !== null) {
                $hash = (string) ($row['content_hash'] ?? '');
                $version = $hash !== '' ? substr($hash, 0, 16) : (string) (@filemtime($absolute) ?: '1');
                $mime = in_array($row['mime_type'] ?? '', ['image/svg+xml', 'image/png'], true)
                    ? (string) $row['mime_type']
                    : (str_ends_with((string) $row['asset_file'], '.svg') ? 'image/svg+xml' : 'image/png');
                $width = max(1, (int) ($row['width'] ?? self::DEFAULT_WIDTH));
                $height = max(1, (int) ($row['height'] ?? self::DEFAULT_HEIGHT));

                return [
                    'is_default'        => false,
                    'mime_type'         => $mime,
                    'version'           => $version,
                    'width'             => $width,
                    'height'            => $height,
                    'school_year_label' => $this->cleanLabel($row['school_year_label'] ?? null),
                    'updated_at'        => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
                    'web_url'           => site_url(self::WEB_ENDPOINT) . '?v=' . rawurlencode($version),
                    'mobile_url'        => self::MOBILE_ENDPOINT,
                ];
            }
        }

        return [
            'is_default'        => true,
            'mime_type'         => self::DEFAULT_MIME,
            'version'           => self::DEFAULT_VERSION,
            'width'             => self::DEFAULT_WIDTH,
            'height'            => self::DEFAULT_HEIGHT,
            'school_year_label' => $row !== null ? $this->cleanLabel($row['school_year_label'] ?? null) : null,
            'updated_at'        => $row !== null && isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            'web_url'           => base_url(self::DEFAULT_PUBLIC_ASSET),
            'mobile_url'        => self::MOBILE_ENDPOINT,
        ];
    }

    /**
     * Lean metadata payload exposed on /api/v1/me and /api/v1/branding/profile-card-logo/meta.
     *
     * @return array{
     *   url: string,
     *   is_default: bool,
     *   mime_type: string,
     *   version: string,
     *   width: int,
     *   height: int,
     *   school_year_label: string|null
     * }
     */
    public function mobilePayload(int $tenantId): array
    {
        $meta = $this->currentMetadata($tenantId);

        return [
            'url'               => $meta['mobile_url'],
            'is_default'        => $meta['is_default'],
            'mime_type'         => $meta['mime_type'],
            'version'           => $meta['version'],
            'width'             => $meta['width'],
            'height'            => $meta['height'],
            'school_year_label' => $meta['school_year_label'],
        ];
    }

    public function webLogoUrl(int $tenantId): string
    {
        return $this->currentMetadata($tenantId)['web_url'];
    }

    /**
     * Read the active logo bytes for publishing via web or mobile endpoints.
     *
     * @return array{bytes: string, mime_type: string, is_default: bool, version: string}
     */
    public function readBytes(int $tenantId): array
    {
        $row = $this->findRow($tenantId);
        if ($row !== null && !empty($row['asset_file'])) {
            $absolute = $this->resolveFile($tenantId, (string) $row['asset_file']);
            if ($absolute !== null) {
                $bytes = @file_get_contents($absolute);
                if ($bytes !== false && $bytes !== '') {
                    $mime = str_ends_with((string) $row['asset_file'], '.svg') ? 'image/svg+xml' : 'image/png';
                    $hash = (string) ($row['content_hash'] ?? hash('sha256', $bytes));

                    return [
                        'bytes'      => $bytes,
                        'mime_type'  => $mime,
                        'is_default' => false,
                        'version'    => substr($hash, 0, 16),
                    ];
                }
            }
        }

        $defaultPath = $this->publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_PUBLIC_ASSET);
        $bytes = is_file($defaultPath) ? @file_get_contents($defaultPath) : false;
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Default profile card logo is unavailable.', 503);
        }

        return [
            'bytes'      => $bytes,
            'mime_type'  => self::DEFAULT_MIME,
            'is_default' => true,
            'version'    => self::DEFAULT_VERSION,
        ];
    }

    /**
     * Validate, sanitize/re-encode, and store a new yearly profile card logo.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $upload, ?string $schoolYearLabel, array $actor): array
    {
        self::assertCanManage($actor);

        $tenantId = max(1, (int) ($actor['branch_id'] ?? 1));
        $actorUserId = (int) ($actor['id'] ?? 0);

        if (!$this->storageReady()) {
            throw new RuntimeException('Profile card branding storage is not migrated yet.', 503);
        }

        if (!$upload->isValid() || $upload->hasMoved()) {
            throw new RuntimeException('Choose a complete SVG, PNG, WebP, or JPEG logo file up to 5 MB.', 422);
        }

        $tempPath = $upload->getTempName();
        $size = is_file($tempPath) ? filesize($tempPath) : false;
        if ($size === false || $size < 1 || $size > self::MAX_UPLOAD_BYTES) {
            throw new RuntimeException('Logo file must be 5 MB or smaller.', 422);
        }

        $label = $this->validateLabel($schoolYearLabel);
        $processed = $this->processUpload($tempPath, $size, $upload->getClientName());

        $scopeDir = $this->tenantDirectory($tenantId, true);
        if ($scopeDir === null) {
            throw new RuntimeException('Unable to prepare the profile card logo store.', 503);
        }

        $fileName = 'profile_card_' . bin2hex(random_bytes(16)) . '.' . $processed['extension'];
        $destination = $scopeDir . DIRECTORY_SEPARATOR . $fileName;
        $temporary = @tempnam($scopeDir, '.logo-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($scopeDir)) {
            if ($temporary !== false) {
                @unlink($temporary);
            }
            throw new RuntimeException('Unable to store the profile card logo.', 503);
        }

        @chmod($temporary, 0600);
        if (@file_put_contents($temporary, $processed['bytes']) === false) {
            @unlink($temporary);
            throw new RuntimeException('Unable to store the profile card logo.', 503);
        }
        if (!@rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to finalize the profile card logo.', 503);
        }
        @chmod($destination, 0600);

        $previous = $this->findRow($tenantId);
        $now = date('Y-m-d H:i:s');
        $hash = hash('sha256', $processed['bytes']);

        $record = [
            'branch_id'          => $tenantId,
            'asset_file'         => $fileName,
            'mime_type'          => $processed['mime_type'],
            'width'              => $processed['width'],
            'height'             => $processed['height'],
            'content_hash'       => $hash,
            'school_year_label'  => $label,
            'updated_by_user_id' => $actorUserId > 0 ? $actorUserId : null,
            'updated_at'         => $now,
        ];

        try {
            $this->saveBrandingRecord($tenantId, $record, $previous !== null, $now);
        } catch (\Throwable $e) {
            @unlink($destination);
            throw new RuntimeException('Unable to save profile card branding settings.', 503, $e);
        }

        if ($previous !== null && !empty($previous['asset_file']) && $previous['asset_file'] !== $fileName) {
            $oldPath = $this->resolveFile($tenantId, (string) $previous['asset_file']);
            if ($oldPath !== null) {
                @unlink($oldPath);
            }
        }

        $this->recordAudit($actor, $tenantId, 'updated', [
            'mime_type'         => $processed['mime_type'],
            'width'             => $processed['width'],
            'height'            => $processed['height'],
            'version'           => substr($hash, 0, 16),
            'school_year_label' => $label,
        ]);

        return $this->currentMetadata($tenantId);
    }

    /**
     * Update only the optional school year label without replacing the active logo.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function updateLabel(?string $schoolYearLabel, array $actor): array
    {
        self::assertCanManage($actor);

        $tenantId = max(1, (int) ($actor['branch_id'] ?? 1));
        $actorUserId = (int) ($actor['id'] ?? 0);
        if (!$this->storageReady()) {
            throw new RuntimeException('Profile card branding storage is not migrated yet.', 503);
        }

        $label = $this->validateLabel($schoolYearLabel);
        $existing = $this->findRow($tenantId);
        $now = date('Y-m-d H:i:s');

        $this->saveBrandingLabel($tenantId, $label, $actorUserId > 0 ? $actorUserId : null, $existing !== null, $now);

        $this->recordAudit($actor, $tenantId, 'label_updated', [
            'school_year_label' => $label,
        ]);

        return $this->currentMetadata($tenantId);
    }

    /**
     * Revert the tenant's portal profile card logo back to the built-in default SVG.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function resetToDefault(array $actor): array
    {
        self::assertCanManage($actor);

        $tenantId = max(1, (int) ($actor['branch_id'] ?? 1));
        $actorUserId = (int) ($actor['id'] ?? 0);

        if (!$this->storageReady()) {
            return $this->currentMetadata($tenantId);
        }

        $existing = $this->findRow($tenantId);
        if ($existing !== null) {
            $oldFile = !empty($existing['asset_file']) ? (string) $existing['asset_file'] : null;

            $this->clearBrandingRecord($tenantId, $actorUserId > 0 ? $actorUserId : null, date('Y-m-d H:i:s'));

            if ($oldFile !== null) {
                $oldPath = $this->resolveFile($tenantId, $oldFile);
                if ($oldPath !== null) {
                    @unlink($oldPath);
                }
            }
        }

        $this->recordAudit($actor, $tenantId, 'reset_default', []);

        return $this->currentMetadata($tenantId);
    }

    /**
     * Strictly sanitize an SVG string, preserving safe vector paths and local
     * gradients while stripping scripts, filters, styles, and external URIs.
     *
     * @return array{svg: string, width: int, height: int}
     */
    public function sanitizeSvg(string $raw): array
    {
        $raw = ltrim($raw, "\xEF\xBB\xBF");
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_SVG_BYTES) {
            throw new RuntimeException('SVG logo must be non-empty and 512 KB or smaller.', 422);
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $trimmed) === 1) {
            throw new RuntimeException('SVG files containing DOCTYPE or ENTITY declarations are not allowed.', 422);
        }

        $previousUseErrors = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        if (!$loaded || !$doc->documentElement instanceof DOMElement) {
            throw new RuntimeException('The uploaded SVG could not be parsed as valid XML.', 422);
        }

        $root = $doc->documentElement;
        if (strtolower($root->localName) !== 'svg') {
            throw new RuntimeException('The uploaded SVG must have an <svg> root element.', 422);
        }

        $this->sanitizeSvgNode($root);

        [$width, $height] = $this->resolveSvgDimensions($root);
        $root->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $root->setAttribute('width', (string) $width);
        $root->setAttribute('height', (string) $height);
        if (!$root->hasAttribute('viewBox')) {
            $root->setAttribute('viewBox', sprintf('0 0 %d %d', $width, $height));
        }

        $serialized = $doc->saveXML($root);
        if (!is_string($serialized) || trim($serialized) === '') {
            throw new RuntimeException('The sanitized SVG could not be serialized.', 422);
        }

        return [
            'svg'    => $serialized,
            'width'  => $width,
            'height' => $height,
        ];
    }

    /**
     * @return array{bytes: string, mime_type: string, extension: string, width: int, height: int}
     */
    private function processUpload(string $tempPath, int $size, ?string $clientName): array
    {
        $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($tempPath) ?: '');
        $ext = strtolower((string) pathinfo((string) $clientName, PATHINFO_EXTENSION));

        if ($this->looksLikeSvg($tempPath, $mime, $ext)) {
            if ($size > self::MAX_SVG_BYTES) {
                throw new RuntimeException('SVG logo files must be 512 KB or smaller.', 422);
            }
            $raw = @file_get_contents($tempPath);
            if ($raw === false) {
                throw new RuntimeException('Unable to read uploaded SVG logo.', 422);
            }
            $sanitized = $this->sanitizeSvg($raw);

            return [
                'bytes'     => $sanitized['svg'],
                'mime_type' => 'image/svg+xml',
                'extension' => 'svg',
                'width'     => $sanitized['width'],
                'height'    => $sanitized['height'],
            ];
        }

        return $this->processRasterUpload($tempPath, $mime);
    }

    private function looksLikeSvg(string $tempPath, string $mime, string $ext): bool
    {
        if (in_array($mime, ['image/svg+xml', 'image/svg'], true)) {
            return true;
        }
        if ($ext !== 'svg' && !in_array($mime, ['text/xml', 'application/xml', 'text/plain'], true)) {
            return false;
        }
        $head = @file_get_contents($tempPath, false, null, 0, 1024);
        return is_string($head) && preg_match('/<svg[\s>]/i', $head) === 1;
    }

    /**
     * @return array{bytes: string, mime_type: string, extension: string, width: int, height: int}
     */
    private function processRasterUpload(string $tempPath, string $mime): array
    {
        if (!extension_loaded('gd') || !function_exists('imagepng')) {
            throw new RuntimeException('Image processing is unavailable. Please contact the administrator.', 503);
        }

        $info = @getimagesize($tempPath);
        $allowed = [
            IMAGETYPE_PNG  => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
            IMAGETYPE_JPEG => 'image/jpeg',
        ];
        if ($info === false || !isset($allowed[$info[2]]) || $mime !== $allowed[$info[2]]) {
            throw new RuntimeException('Upload a valid SVG, PNG, WebP, or JPEG logo image.', 422);
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000 || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('The logo image must be at most 20 megapixels and 10,000 pixels per side.', 422);
        }

        $limit = self::memoryBytes(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + $width * $height * 6 + 24 * 1024 * 1024 > $limit) {
            throw new RuntimeException('This image needs too much processing memory. Resize it before uploading.', 422);
        }

        $source = null;
        $canvas = null;
        try {
            $source = match ($info[2]) {
                IMAGETYPE_PNG  => @imagecreatefrompng($tempPath),
                IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tempPath) : false,
                IMAGETYPE_JPEG => @imagecreatefromjpeg($tempPath),
            };
            if (!$source instanceof GdImage) {
                throw new RuntimeException('The image could not be decoded. Choose another SVG, PNG, WebP, or JPEG file.', 422);
            }

            $longest = max($width, $height);
            if ($longest > self::MAX_EDGE) {
                $scale = self::MAX_EDGE / $longest;
                $targetWidth = max(1, (int) round($width * $scale));
                $targetHeight = max(1, (int) round($height * $scale));
            } else {
                $targetWidth = $width;
                $targetHeight = $height;
            }

            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            if (!$canvas instanceof GdImage) {
                throw new RuntimeException('Unable to allocate image canvas.', 503);
            }
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

            ob_start();
            $encoded = imagepng($canvas, null, 6);
            $bytes = ob_get_clean();
            if (!$encoded || !is_string($bytes) || $bytes === '') {
                throw new RuntimeException('Unable to encode the uploaded logo image.', 503);
            }

            return [
                'bytes'     => $bytes,
                'mime_type' => 'image/png',
                'extension' => 'png',
                'width'     => $targetWidth,
                'height'    => $targetHeight,
            ];
        } finally {
            if ($canvas instanceof GdImage) {
                imagedestroy($canvas);
            }
            if ($source instanceof GdImage) {
                imagedestroy($source);
            }
        }
    }

    private function sanitizeSvgNode(DOMElement $element): void
    {
        // Clean attributes first (copy list because we mutate during iteration).
        $toRemove = [];
        if ($element->hasAttributes()) {
            foreach ($element->attributes as $attr) {
                $name = strtolower($attr->nodeName);
                $local = strtolower($attr->localName);
                $value = trim((string) $attr->nodeValue);

                if (str_starts_with($name, 'on') || $name === 'style' || $name === 'filter') {
                    $toRemove[] = $attr->nodeName;
                    continue;
                }
                if ($name === 'xmlns' || str_starts_with($name, 'xmlns:')) {
                    if ($name !== 'xmlns' || $value !== 'http://www.w3.org/2000/svg') {
                        $toRemove[] = $attr->nodeName;
                    }
                    continue;
                }
                if (!in_array($local, self::ALLOWED_SVG_ATTRIBUTES, true) || str_contains($name, ':')) {
                    $toRemove[] = $attr->nodeName;
                    continue;
                }
                if (!$this->isSafeSvgAttributeValue($local, $value)) {
                    $toRemove[] = $attr->nodeName;
                    continue;
                }
            }
        }
        foreach ($toRemove as $attrName) {
            $element->removeAttribute($attrName);
        }

        // Recursively sanitize children.
        $children = [];
        foreach ($element->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->localName);
                if (!in_array($tag, self::ALLOWED_SVG_ELEMENTS, true)) {
                    $element->removeChild($child);
                    continue;
                }
                $this->sanitizeSvgNode($child);
            } elseif ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $element->removeChild($child);
            } elseif ($child->nodeType === XML_TEXT_NODE) {
                $parentTag = strtolower($element->localName);
                if (!in_array($parentTag, ['title', 'desc'], true) && trim((string) $child->nodeValue) !== '') {
                    $element->removeChild($child);
                }
            } else {
                $element->removeChild($child);
            }
        }
    }

    private function isSafeSvgAttributeValue(string $attr, string $value): bool
    {
        if ($value === '') {
            return true;
        }
        if (preg_match('/(?:javascript|vbscript|data)\s*:/i', $value) === 1) {
            return false;
        }
        if (preg_match('#(?:https?:)?//#i', $value) === 1) {
            return false;
        }
        if (preg_match('/expression\s*\(/i', $value) === 1) {
            return false;
        }
        if (preg_match('/url\s*\(/i', $value) === 1) {
            // Only local fragment references like url(#paint0_linear_1_13) are allowed.
            return preg_match('/\Aurl\(\s*#[A-Za-z0-9_.:-]+\s*\)\z/', $value) === 1;
        }
        if ($attr === 'id') {
            return preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]*\z/', $value) === 1;
        }
        return true;
    }

    /** @return array{0: int, 1: int} */
    private function resolveSvgDimensions(DOMElement $root): array
    {
        $viewBox = trim($root->getAttribute('viewBox'));
        if ($viewBox !== '') {
            $parts = preg_split('/[\s,]+/', $viewBox);
            if (is_array($parts) && count($parts) === 4) {
                $w = (float) $parts[2];
                $h = (float) $parts[3];
                if ($w > 0 && $h > 0 && $w <= 10000 && $h <= 10000) {
                    return [(int) round($w), (int) round($h)];
                }
            }
        }

        $wAttr = $this->parseSvgLength($root->getAttribute('width'));
        $hAttr = $this->parseSvgLength($root->getAttribute('height'));
        if ($wAttr !== null && $hAttr !== null) {
            return [(int) round($wAttr), (int) round($hAttr)];
        }

        return [self::DEFAULT_WIDTH, self::DEFAULT_HEIGHT];
    }

    private function parseSvgLength(string $raw): ?float
    {
        $trimmed = trim($raw);
        if (preg_match('/\A([0-9]+(?:\.[0-9]+)?)(?:px)?\z/i', $trimmed, $m) !== 1) {
            return null;
        }
        $val = (float) $m[1];
        return ($val > 0 && $val <= 10000) ? $val : null;
    }

    private function validateLabel(?string $label): ?string
    {
        $clean = $this->cleanLabel($label);
        if ($clean !== null && mb_strlen($clean) > self::MAX_LABEL_LENGTH) {
            throw new RuntimeException('School year label must be 64 characters or fewer.', 422);
        }
        return $clean;
    }

    private function cleanLabel(mixed $label): ?string
    {
        if (!is_string($label)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/', ' ', $label) ?? '');
        return $trimmed === '' ? null : $trimmed;
    }

    private function usesTenantColumns(): bool
    {
        return \App\Services\Database\SchemaCapabilities::tableExists($this->db, 'branches')
            && \App\Services\Database\SchemaCapabilities::fieldExists($this->db, 'card_logo_asset_file', 'branches');
    }

    private function storageReady(): bool
    {
        return $this->usesTenantColumns()
            || \App\Services\Database\SchemaCapabilities::tableExists($this->db, self::TABLE);
    }

    /** @param array<string, mixed> $record */
    private function saveBrandingRecord(int $tenantId, array $record, bool $hasPrevious, string $now): void
    {
        if ($this->usesTenantColumns()) {
            $this->db->table('branches')
                ->where('id', $tenantId)
                ->update([
                    'card_logo_asset_file'         => $record['asset_file'],
                    'card_logo_mime_type'          => $record['mime_type'],
                    'card_logo_width'              => $record['width'],
                    'card_logo_height'             => $record['height'],
                    'card_logo_content_hash'       => $record['content_hash'],
                    'card_logo_school_year_label'  => $record['school_year_label'],
                    'card_logo_updated_by_user_id' => $record['updated_by_user_id'],
                    'card_logo_updated_at'         => $record['updated_at'],
                ]);
            return;
        }

        if ($hasPrevious) {
            $this->db->table(self::TABLE)
                ->where('branch_id', $tenantId)
                ->update($record);
        } else {
            $record['created_at'] = $now;
            $this->db->table(self::TABLE)->insert($record);
        }
    }

    private function saveBrandingLabel(int $tenantId, ?string $label, ?int $actorUserId, bool $hasExisting, string $now): void
    {
        if ($this->usesTenantColumns()) {
            $this->db->table('branches')
                ->where('id', $tenantId)
                ->update([
                    'card_logo_school_year_label'  => $label,
                    'card_logo_updated_by_user_id' => $actorUserId,
                    'card_logo_updated_at'         => $now,
                ]);
            return;
        }

        if ($hasExisting) {
            $this->db->table(self::TABLE)
                ->where('branch_id', $tenantId)
                ->update([
                    'school_year_label'  => $label,
                    'updated_by_user_id' => $actorUserId,
                    'updated_at'         => $now,
                ]);
        } else {
            $this->db->table(self::TABLE)->insert([
                'branch_id'          => $tenantId,
                'asset_file'         => null,
                'mime_type'          => null,
                'width'              => null,
                'height'             => null,
                'content_hash'       => null,
                'school_year_label'  => $label,
                'updated_by_user_id' => $actorUserId,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
        }
    }

    private function clearBrandingRecord(int $tenantId, ?int $actorUserId, string $now): void
    {
        if ($this->usesTenantColumns()) {
            $this->db->table('branches')
                ->where('id', $tenantId)
                ->update([
                    'card_logo_asset_file'         => null,
                    'card_logo_mime_type'          => null,
                    'card_logo_width'              => null,
                    'card_logo_height'             => null,
                    'card_logo_content_hash'       => null,
                    'card_logo_school_year_label'  => null,
                    'card_logo_updated_by_user_id' => $actorUserId,
                    'card_logo_updated_at'         => $now,
                ]);
            return;
        }

        $this->db->table(self::TABLE)
            ->where('branch_id', $tenantId)
            ->update([
                'asset_file'         => null,
                'mime_type'          => null,
                'width'              => null,
                'height'             => null,
                'content_hash'       => null,
                'school_year_label'  => null,
                'updated_by_user_id' => $actorUserId,
                'updated_at'         => $now,
            ]);
    }

    /** @return array<string, mixed>|null */
    private function findRow(int $tenantId): ?array
    {
        if ($tenantId <= 0) {
            return null;
        }

        if ($this->usesTenantColumns()) {
            $tenant = $this->db->table('branches')
                ->select('id, card_logo_asset_file, card_logo_mime_type, card_logo_width, card_logo_height, card_logo_content_hash, card_logo_school_year_label, card_logo_updated_by_user_id, card_logo_updated_at')
                ->where('id', $tenantId)
                ->get()
                ->getRowArray();
            if (!is_array($tenant)) {
                return null;
            }
            return [
                'branch_id'          => (int) $tenant['id'],
                'asset_file'         => $tenant['card_logo_asset_file'],
                'mime_type'          => $tenant['card_logo_mime_type'],
                'width'              => $tenant['card_logo_width'],
                'height'             => $tenant['card_logo_height'],
                'content_hash'       => $tenant['card_logo_content_hash'],
                'school_year_label'  => $tenant['card_logo_school_year_label'],
                'updated_by_user_id' => $tenant['card_logo_updated_by_user_id'],
                'updated_at'         => $tenant['card_logo_updated_at'],
            ];
        }

        if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, self::TABLE)) {
            return null;
        }

        $row = $this->db->table(self::TABLE)
            ->where('branch_id', $tenantId)
            ->get()
            ->getRowArray();

        return is_array($row) ? $row : null;
    }

    private function tenantDirectory(int $tenantId, bool $create): ?string
    {
        if ($tenantId <= 0) {
            return null;
        }
        $dir = $this->storeRoot . DIRECTORY_SEPARATOR . $tenantId;
        if (is_dir($dir)) {
            return $dir;
        }
        if (!$create) {
            return null;
        }
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        return $dir;
    }

    private function resolveFile(int $tenantId, string $fileName): ?string
    {
        if (preg_match(self::FILE_PATTERN, $fileName) !== 1) {
            return null;
        }
        $dir = $this->tenantDirectory($tenantId, false);
        if ($dir === null) {
            return null;
        }
        $candidate = $dir . DIRECTORY_SEPARATOR . $fileName;
        if (is_link($candidate)) {
            return null;
        }
        $resolved = realpath($candidate);
        $root = realpath($dir);
        if ($resolved === false || $root === false || !is_file($resolved) || dirname($resolved) !== $root) {
            return null;
        }
        return $resolved;
    }

    /** @param array<string, mixed> $actor @param array<string, mixed> $payload */
    private function recordAudit(array $actor, int $tenantId, string $action, array $payload): void
    {
        if (!\App\Services\Database\SchemaCapabilities::tableExists($this->db, 'audit_logs')) {
            return;
        }
        try {
            (new AuditService(null, $this->db))->log(
                'branding.profile_card_logo.' . $action,
                'portal_card_branding',
                (string) $tenantId,
                $action,
                $payload,
                isset($actor['id']) ? (int) $actor['id'] : null,
                isset($actor['role']) ? (string) $actor['role'] : null
            );
        } catch (\Throwable $e) {
            log_message('warning', 'ProfileCardLogo audit logging skipped: {error}', ['error' => $e->getMessage()]);
        }
    }

    private static function memoryBytes(string|false $value): int
    {
        if ($value === false || $value === '' || $value === '-1') {
            return 0;
        }
        $unit = strtolower(substr(trim($value), -1));
        $number = (int) $value;
        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
