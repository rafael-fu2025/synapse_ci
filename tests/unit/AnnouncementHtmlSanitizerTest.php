<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Security\AnnouncementHtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class AnnouncementHtmlSanitizerTest extends TestCase
{
    public function testPreservesAllowedQuillFormattingTagsAndSafeLinks(): void
    {
        $html = '<h3>Office Hours</h3><p>Welcome <strong>Students</strong> and <em>Employees</em>!</p>'
            . '<ul><li>Academic advising</li><li>Career counseling</li></ul>'
            . '<ol><li>First step</li><li>Second step</li></ol>'
            . '<blockquote>Important notice</blockquote>'
            . '<p><a href="https://foundationu.com/portal" onclick="alert(1)">Portal</a></p>';

        $clean = AnnouncementHtmlSanitizer::renderHtml($html);

        self::assertStringContainsString('<h3>Office Hours</h3>', $clean);
        self::assertStringContainsString('<strong>Students</strong>', $clean);
        self::assertStringContainsString('<em>Employees</em>', $clean);
        self::assertStringContainsString('<ul><li>Academic advising</li><li>Career counseling</li></ul>', $clean);
        self::assertStringContainsString('<ol><li>First step</li><li>Second step</li></ol>', $clean);
        self::assertStringContainsString('<blockquote>Important notice</blockquote>', $clean);
        self::assertStringContainsString('<a href="https://foundationu.com/portal" target="_blank" rel="noopener noreferrer">Portal</a>', $clean);
        self::assertStringNotContainsString('onclick', $clean);
    }

    public function testStripsScriptsImagesEventHandlersAndJavascriptLinks(): void
    {
        $malicious = '<p>Hello<script>alert(1)</script><img src=x onerror=alert(2)><svg onload=alert(3)></svg></p>'
            . '<p><a href="javascript:alert(4)">Click</a> <span style="color:red" onmouseover="evil()">Safe text</span></p>';

        $clean = AnnouncementHtmlSanitizer::renderHtml($malicious);

        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('<img', $clean);
        self::assertStringNotContainsString('onerror', $clean);
        self::assertStringNotContainsString('<svg', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('onmouseover', $clean);
        self::assertStringNotContainsString('style=', $clean);
        self::assertStringContainsString('Hello', $clean);
        self::assertStringContainsString('Click', $clean);
        self::assertStringContainsString('Safe text', $clean);
    }

    public function testEscapesLegacyPlainTextAndRawImagePayload(): void
    {
        $legacy = "Line 1\nLine 2 & <img src=x onerror=alert(1)>";
        $rendered = AnnouncementHtmlSanitizer::renderHtml($legacy);

        self::assertStringContainsString('Line 1<br>', $rendered);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $rendered);
        self::assertStringNotContainsString('<img', $rendered);
    }

    public function testConvertsFormattedHtmlToCleanPlainTextForMobile(): void
    {
        $html = '<p>Dear Students,</p><ul><li>Academic advising</li><li>Career support</li></ul><ol><li>Book slot</li><li>Check in</li></ol>';
        $plain = AnnouncementHtmlSanitizer::toPlainText($html);

        self::assertStringNotContainsString('<p>', $plain);
        self::assertStringNotContainsString('<li>', $plain);
        self::assertStringContainsString('Dear Students,', $plain);
        self::assertStringContainsString('• Academic advising', $plain);
        self::assertStringContainsString('• Career support', $plain);
        self::assertStringContainsString('1. Book slot', $plain);
        self::assertStringContainsString('2. Check in', $plain);
    }
}
