<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class PrivacyPolicyRouteTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const SECTION_HEADINGS = [
        'I. INTRODUCTION',
        'II. COVERAGE',
        'III. PURPOSE OF PROCESSING PERSONAL DATA',
        'IV. PROCESSING OF PERSONAL DATA',
        'V. STORAGE',
        'VI. SHARING OF INFORMATION',
        'VII. RIGHTS OF DATA SUBJECT',
        'VIII. AMENDMENTS AND REVISIONS',
        'IX. COMPLAINTS',
        'X. EFFECTIVITY',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
    }

    public function testPrivacyPolicyPartialAndStandaloneViewRenderAllSectionsVerbatim(): void
    {
        $partialHtml = view('partials/privacy_policy_content', [], ['saveData' => false]);
        foreach (self::SECTION_HEADINGS as $heading) {
            $this->assertStringContainsString($heading, $partialHtml);
        }
        $this->assertStringContainsString('dpo@foundationu.com', $partialHtml);
        $this->assertStringContainsString('Data Privacy Act of 2012', $partialHtml);

        $pageHtml = view('auth/privacy_policy', [
            'title'     => 'Data Privacy Policy',
            'backUrl'   => site_url('auth/login'),
            'backLabel' => 'Back to Sign In',
        ], ['saveData' => false]);

        $this->assertStringContainsString('FOUNDATION UNIVERSITY', $pageHtml);
        $this->assertStringContainsString('Data Privacy Policy', $pageHtml);
        $this->assertStringContainsString('Back to Sign In', $pageHtml);
        foreach (self::SECTION_HEADINGS as $heading) {
            $this->assertStringContainsString($heading, $pageHtml);
        }
    }

    public function testLoginViewRendersPrivacyPolicyModalButtonAndFullPageLink(): void
    {
        $loginHtml = view('auth/login', [
            'title'      => 'Sign In - Campus Portal',
            'portal'     => 'main',
            'portalMeta' => [
                'title' => 'Campus Portal',
                'badge' => 'MAIN',
                'logo'  => 'assets/img/brand/synapse-maroon.png',
            ],
            'slides'     => [],
        ], ['saveData' => false]);

        $this->assertStringContainsString('data-bs-target="#dataPrivacyPolicyModal"', $loginHtml);
        $this->assertStringContainsString('id="dataPrivacyPolicyModal"', $loginHtml);
        $this->assertStringContainsString('Data Privacy Policy', $loginHtml);
        $this->assertStringContainsString('privacy-policy', $loginHtml);
        $this->assertStringContainsString('I. INTRODUCTION', $loginHtml);
        $this->assertStringContainsString('X. EFFECTIVITY', $loginHtml);
        $this->assertStringContainsString('dpo@foundationu.com', $loginHtml);
    }

    public function testPublicPrivacyPolicyRouteRespondsWith200AndNoStoreHeader(): void
    {
        $result = $this->get('privacy-policy');
        $result->assertStatus(200);
        $this->assertStringContainsString('no-store', $result->response()->getHeaderLine('Cache-Control'));

        $body = (string) $result->response()->getBody();
        $this->assertStringContainsString('FOUNDATION UNIVERSITY', $body);
        $this->assertStringContainsString('I. INTRODUCTION', $body);
        $this->assertStringContainsString('X. EFFECTIVITY', $body);
        $this->assertStringContainsString('dpo@foundationu.com', $body);
    }
}
