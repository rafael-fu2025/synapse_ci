<?php

declare(strict_types=1);

namespace App\Services\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Strict server-side HTML allowlist sanitizer and plain-text converter for
 * Quill-authored campus announcements. Never relies on client-side filtering.
 */
final class AnnouncementHtmlSanitizer
{
    /** @var list<string> */
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's',
        'ul', 'ol', 'li', 'h3', 'h4', 'blockquote', 'a',
    ];

    /** @var list<string> Tags whose entire subtree must be dropped (never unwrapped). */
    private const DROP_SUBTREE_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
        'form', 'input', 'button', 'textarea', 'select', 'option', 'template', 'noscript', 'img',
    ];

    public static function hasRichTags(string $value): bool
    {
        return preg_match('/<\s*\/?\s*(?:p|br|strong|b|em|i|u|s|ul|ol|li|h[1-6]|blockquote|a)\b/i', $value) === 1;
    }

    /**
     * Render stored announcement body safely for HTML views.
     * Supports both Quill rich HTML (strictly allowlisted) and legacy plain-text notices.
     */
    public static function renderHtml(string $stored): string
    {
        $trimmed = trim($stored);
        if ($trimmed === '') {
            return '';
        }

        if (! self::hasRichTags($trimmed)) {
            return nl2br(esc($trimmed), false);
        }

        return self::sanitize($trimmed);
    }

    /**
     * Sanitize HTML strictly to the allowed announcement formatting tag set.
     */
    public static function sanitize(string $html): string
    {
        $trimmed = trim($html);
        if ($trimmed === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="synapse-root">' . $trimmed . '</div></body></html>';
            $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $dom->getElementById('synapse-root');
            if (! $root instanceof DOMElement) {
                return nl2br(esc($trimmed), false);
            }

            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= self::serializeNode($child);
            }

            return trim($out);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Convert stored announcement HTML (or plain text) into clean, readable plain text
     * for mobile screens, notifications, and compact previews.
     */
    public static function toPlainText(string $stored): string
    {
        $trimmed = trim($stored);
        if ($trimmed === '') {
            return '';
        }

        if (! self::hasRichTags($trimmed)) {
            return $trimmed;
        }

        $sanitized = self::sanitize($trimmed);
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="synapse-root">' . $sanitized . '</div></body></html>';
            $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $dom->getElementById('synapse-root');
            if (! $root instanceof DOMElement) {
                return trim(html_entity_decode(strip_tags($sanitized), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            $lines = self::extractText($root);
            $lines = preg_replace("/\n{3,}/", "\n\n", $lines) ?? $lines;

            return trim($lines);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function serializeNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->wholeText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
            return '';
        }

        // Map h1/h2 down to h3 so announcements stay hierarchically beneath the page title.
        if (in_array($tag, ['h1', 'h2'], true)) {
            $tag = 'h3';
        } elseif (in_array($tag, ['h5', 'h6'], true)) {
            $tag = 'h4';
        }

        $childrenHtml = '';
        foreach ($node->childNodes as $child) {
            $childrenHtml .= self::serializeNode($child);
        }

        if (! in_array($tag, self::ALLOWED_TAGS, true)) {
            return $childrenHtml;
        }

        if ($tag === 'br') {
            return '<br>';
        }

        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            if ($href === '' || preg_match('/^(?:https?:\/\/|mailto:)/i', $href) !== 1) {
                return $childrenHtml;
            }
            $safeHref = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return '<a href="' . $safeHref . '" target="_blank" rel="noopener noreferrer">' . $childrenHtml . '</a>';
        }

        return '<' . $tag . '>' . $childrenHtml . '</' . $tag . '>';
    }

    private static function extractText(DOMNode $node, ?string $listType = null, int &$listIndex = 0): string
    {
        if ($node instanceof DOMText) {
            return $node->wholeText;
        }
        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'ul' || $tag === 'ol') {
            $idx = 0;
            $out = '';
            foreach ($node->childNodes as $child) {
                $out .= self::extractText($child, $tag, $idx);
            }

            return $out . "\n";
        }
        if ($tag === 'li') {
            $listIndex++;
            $prefix = $listType === 'ol' ? ($listIndex . '. ') : '• ';
            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= self::extractText($child);
            }

            return $prefix . trim($inner) . "\n";
        }

        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= self::extractText($child, $listType, $listIndex);
        }

        if (in_array($tag, ['p', 'h3', 'h4', 'blockquote'], true)) {
            return trim($inner) . "\n\n";
        }

        return $inner;
    }
}
