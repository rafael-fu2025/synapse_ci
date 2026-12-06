<?php

declare(strict_types=1);

/**
 * Resolves a public frontend asset URL with deterministic cache-busting:
 *  1. If a Vite production manifest exists (`public/assets/build/.vite/manifest.json`
 *     or `manifest.json`) and contains an entry for `$assetPath`, returns the
 *     content-hashed build URL (`assets/build/<file>`).
 *  2. Otherwise falls back to `base_url($assetPath) . '?v=' . filemtime(...)` so
 *     every static CSS/JS request carries cache-busting even before `npm run build`.
 */
if (! function_exists('vite_asset')) {
    function vite_asset(string $assetPath, ?string $manifestOverride = null, ?string $publicRoot = null): string
    {
        static $manifestCache = [];

        $normalized = ltrim(str_replace('\\', '/', trim($assetPath)), '/');
        $root = rtrim($publicRoot ?? (defined('FCPATH') ? FCPATH : ROOTPATH . 'public/'), '/\\');

        $manifestPath = $manifestOverride;
        if ($manifestPath === null) {
            $candidates = [
                $root . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . '.vite' . DIRECTORY_SEPARATOR . 'manifest.json',
                $root . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'manifest.json',
            ];
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    $manifestPath = $candidate;
                    break;
                }
            }
        }

        if ($manifestPath !== null && is_file($manifestPath)) {
            $cacheKey = $manifestPath . ':' . ((int) @filemtime($manifestPath));
            if (! array_key_exists($cacheKey, $manifestCache)) {
                $decoded = json_decode((string) @file_get_contents($manifestPath), true);
                $manifestCache[$cacheKey] = is_array($decoded) ? $decoded : [];
            }

            $manifest = $manifestCache[$cacheKey];
            if (isset($manifest[$normalized]['file']) && is_string($manifest[$normalized]['file'])) {
                $built = 'assets/build/' . ltrim($manifest[$normalized]['file'], '/');

                return function_exists('base_url') ? base_url($built) : '/' . $built;
            }
        }

        $url = function_exists('base_url') ? base_url($normalized) : '/' . $normalized;
        $diskPath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
        $mtime = is_file($diskPath) ? @filemtime($diskPath) : false;

        return $mtime !== false ? ($url . '?v=' . $mtime) : $url;
    }
}
