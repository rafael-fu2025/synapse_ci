<?php

declare(strict_types=1);

// CLI-only renderer of the actual editor/field partial. No application bootstrap,
// Composer, dotenv, controllers, services, sessions, or database connections.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) { return false; }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$input = stream_get_contents(STDIN, 262145);
if ($input === false || strlen($input) > 262144) { throw new InvalidArgumentException('Fixture input exceeds its bound'); }
$fixture = json_decode($input, true, 64, JSON_THROW_ON_ERROR);
if (!is_array($fixture)) { throw new InvalidArgumentException('Expected synthetic fixture options'); }
$allowedOptions = ['origin', 'path', 'theme', 'csrf', 'screen', 'data'];
if (array_diff(array_keys($fixture), $allowedOptions) !== []) { throw new InvalidArgumentException('Unexpected fixture option'); }
$root = dirname(__DIR__, 2);
define('FCPATH', $root . '/public/'); // Real views may use filemtime() for local asset versioning.
$origin = (string) ($fixture['origin'] ?? 'http://127.0.0.1');
if (!preg_match('~^http://127\.0\.0\.1(?::[0-9]{1,5})?$~D', $origin)) {
    throw new InvalidArgumentException('Only a loopback synthetic origin is permitted');
}
$fixturePath = (string) ($fixture['path'] ?? '/guidance/clinical/forms/97077');
$keys = 'psychosocial_support_interview|psychosocial_support_contact|counseling_contact_sheet';
if (!preg_match('~^/guidance/clinical/(?:cosign-queue|forms/(?:97077|new/(?:' . $keys . ')))(?:\?form_key=(?:' . $keys . '))?$~D', $fixturePath)) {
    throw new InvalidArgumentException('Only synthetic interview/navigation fixture paths are permitted');
}
$screen = (string) ($fixture['screen'] ?? 'editor');
if (!in_array($screen, ['editor', 'queue'], true)
    || ($screen === 'queue') !== (parse_url($fixturePath, PHP_URL_PATH) === '/guidance/clinical/cosign-queue')) {
    throw new InvalidArgumentException('Unexpected synthetic screen/path combination');
}
$theme = (string) ($fixture['theme'] ?? 'light');
if (!in_array($theme, ['light', 'dark'], true)) { throw new InvalidArgumentException('Unexpected fixture theme'); }
$csrfHash = (string) ($fixture['csrf'] ?? 'interview-token-0');
if (!preg_match('~^interview-token-[0-9]+$~D', $csrfHash)) { throw new InvalidArgumentException('Expected a synthetic CSRF token'); }
$data = $fixture['data'] ?? null;
$allowedData = ['title', 'pageTitle', 'mode', 'formKey', 'definition', 'defRevision', 'schema', 'instance',
    'draft', 'revision', 'attestations', 'formData', 'person', 'contextIds', 'actor', 'practitionerProfile',
    'activeSupervision', 'canFinalizeDirectly', 'isAssignedSupervisor', 'authorInfo', 'supervisorInfo', 'attestationStatement'];
if (!is_array($data) || array_diff(array_keys($data), $allowedData) !== []
    || !in_array($data['formKey'] ?? '', explode('|', $keys), true)) {
    throw new InvalidArgumentException('Expected allowlisted, synthetic editor view data');
}
$fieldPartialCalls = 0;

// Deliberately explicit helper allowlist: an unknown dependency fails instead of
// loading a CI/helper/service implementation. No catch-all service() or session().
function esc($value, string $context = 'html'): string {
    if (!in_array($context, ['html', 'attr', 'js'], true)) { throw new RuntimeException('Unexpected escaping dependency: ' . $context); }
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function site_url(string $path = ''): string { return $GLOBALS['origin'] . '/' . ltrim($path, '/'); }
function base_url(string $path = ''): string { return site_url($path); }
function current_url(bool $returnObject = false): string {
    if ($returnObject) { throw new RuntimeException('Unexpected URI object dependency'); }
    return $GLOBALS['origin'] . $GLOBALS['fixturePath'];
}
function csrf_token(): string { return 'fixture_csrf'; }
function csrf_hash(): string { return $GLOBALS['csrfHash']; }
function csrf_header(): string { return 'X-Fixture-CSRF'; }
function csrf_field(): string { return '<input type="hidden" name="fixture_csrf" value="' . esc(csrf_hash(), 'attr') . '">'; }
function view(string $name, array $data = [], array $options = []): string {
    if ($name !== 'guidance/clinical/_field' || array_diff(array_keys($options), ['saveData']) !== []) {
        throw new RuntimeException('Unexpected view/helper dependency: ' . $name);
    }
    $file = $GLOBALS['root'] . '/app/Views/guidance/clinical/_field.php';
    if (!is_file($file)) { throw new RuntimeException('Required actual clinical field partial is missing'); }
    $GLOBALS['fieldPartialCalls']++;
    // A fresh lexical scope models view() without leaking caller locals into the
    // partial. Missing explicit partial variables therefore fail closed.
    return (static function (string $file, array $data): string {
        extract($data, EXTR_SKIP);
        $level = ob_get_level();
        ob_start();
        try { require $file; return (string) ob_get_clean(); }
        catch (Throwable $error) { while (ob_get_level() > $level) { ob_end_clean(); } throw $error; }
    })($file, $data);
}

final class GuidanceInterviewFixtureView {
    private array $sections = [];
    private array $stack = [];
    private bool $appLayout = false;

    public function extend(string $name): string {
        if ($name !== 'layouts/app') { throw new RuntimeException('Unexpected layout dependency: ' . $name); }
        $this->appLayout = true;
        return '';
    }
    public function section(string $name): string {
        if (!in_array($name, ['page_actions', 'styles', 'content', 'scripts'], true) || isset($this->sections[$name])) {
            throw new RuntimeException('Unexpected or repeated section dependency: ' . $name);
        }
        $this->stack[] = $name;
        ob_start();
        return '';
    }
    public function endSection(): string {
        if ($this->stack === []) { throw new RuntimeException('Unbalanced view section'); }
        $this->sections[array_pop($this->stack)] = (string) ob_get_clean();
        return '';
    }
    public function renderSection(string $name): string {
        if (!in_array($name, ['page_actions', 'styles', 'content', 'scripts'], true)) { throw new RuntimeException('Unexpected render-section dependency: ' . $name); }
        return $this->sections[$name] ?? '';
    }
    public function include(string $name): string { throw new RuntimeException('Unexpected view/helper dependency: ' . $name); }
    public function render(array $data, string $screen): string {
        if ($screen === 'editor') {
            extract($data, EXTR_SKIP);
            ob_start();
            require $GLOBALS['root'] . '/app/Views/guidance/clinical/form_editor.php';
            $looseOutput = trim((string) ob_get_clean());
            if ($this->stack !== [] || !$this->appLayout || $looseOutput !== '' || $GLOBALS['fieldPartialCalls'] === 0) {
                throw new RuntimeException('Unexpected editor layout/output or unused actual field partial');
            }
        } else {
            // Only this navigation entry and unrelated header/sidebar are fake.
            // Clinical markup, styles, scripts, and confirmation are never copied.
            $this->sections['content'] = '<section id="guidanceInterviewFixtureQueue" class="guidance-ui"><div class="card"><div class="card-body">'
                . '<h2 class="h5">Synthetic navigation entry</h2><p>No clinical records, accounts, or database are used by this fixture.</p>'
                . '<div class="d-flex flex-wrap gap-2"><a class="btn btn-primary" data-navigation href="' . esc(site_url('guidance/clinical/forms/97077'), 'attr') . '">Open synthetic interview</a>'
                . '<a class="btn btn-outline-secondary" data-navigation href="' . esc(site_url('guidance/clinical/forms/97077?form_key=psychosocial_support_contact'), 'attr') . '">Open synthetic psychosocial contact</a>'
                . '<a class="btn btn-outline-secondary" data-navigation href="' . esc(site_url('guidance/clinical/forms/97077?form_key=counseling_contact_sheet'), 'attr') . '">Open synthetic counseling contact</a></div></div></div></section>';
        }
        return $this->shell($data, $screen);
    }
    private function shell(array $data, string $screen): string {
        $layout = file_get_contents($GLOBALS['root'] . '/app/Views/layouts/app.php');
        if ($layout === false || !preg_match('~(<div class="modal fade" id="synapseConfirmModal".*?)(?=\s*<!-- Vendor JS Files -->)~s', $layout, $confirmation)) {
            throw new RuntimeException('Actual shared confirmation markup is required; no fake modal fallback');
        }
        $title = $screen === 'queue' ? 'Synthetic Interview Navigation' : (string) ($data['title'] ?? 'Synthetic Interview');
        $heading = $screen === 'queue' ? $title : (string) ($data['pageTitle'] ?? $title);
        $sidebarLinks = '';
        foreach (['guidance/clinical/cosign-queue' => 'Synthetic queue',
            'guidance/clinical/forms/new/psychosocial_support_interview' => 'Synthetic new interview',
            'guidance/clinical/forms/97077' => 'Synthetic existing interview'] as $path => $label) {
            $active = parse_url($GLOBALS['fixturePath'], PHP_URL_PATH) === '/' . $path;
            $sidebarLinks .= '<li class="nav-item"><a class="nav-link' . ($active ? ' active' : '') . '" href="' . esc(site_url($path), 'attr') . '"'
                . ($active ? ' aria-current="page"' : '') . '><span class="nav-icon"><i class="bi bi-file-text" aria-hidden="true"></i></span><span class="nav-text">' . esc($label) . '</span></a></li>';
        }
        $scripts = '';
        foreach (['custom-dropdown', 'datepicker', 'datetimepicker', 'loading', 'form-loading', 'csrf', 'toast', 'confirm',
            'form-modal', 'responsive-tables', 'core/main', 'page-lifecycle', 'navigation', 'refresh-regions', 'background-actions'] as $name) {
            $scripts .= '<script src="' . esc(base_url('assets/js/' . $name . '.js'), 'attr') . '"></script>';
        }
        return '<!doctype html><html lang="en" data-theme="' . esc($GLOBALS['theme'], 'attr') . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="data:,">'
            . '<title>' . esc($title) . '</title><meta name="csrf-name" content="fixture_csrf"><meta name="csrf-token" content="' . esc(csrf_hash(), 'attr') . '">'
            . '<meta name="csrf-header" content="X-Fixture-CSRF"><meta name="synapse-refresh-regions-enabled" content="1"><meta name="synapse-refresh-region-owners" content="">'
            . '<link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css"><link rel="stylesheet" href="/assets/vendor/bootstrap-icons/bootstrap-icons.css">'
            . '<link rel="stylesheet" href="/assets/vendor/boxicons/css/boxicons.min.css"><link rel="stylesheet" href="/assets/vendor/phosphor/style.css">'
            . '<link rel="stylesheet" href="/assets/css/style.css"><script src="/assets/vendor/htmx/htmx.min.js"></script>'
            . '<script defer src="/assets/vendor/alpine/alpine.min.js"></script></head>'
            . '<body class="app-shell" hx-boost="false" data-navigation-scope="synthetic-guidance-interview-only">'
            . '<div id="page-styles" hidden>' . $this->renderSection('styles') . '<template data-fixture-field-partials="' . (int) $GLOBALS['fieldPartialCalls'] . '"></template></div>'
            . '<header id="header" class="header"><div class="header-left"><button class="sidebar-toggle" type="button" aria-label="Open navigation" aria-controls="app-sidebar" aria-expanded="false"><i class="bi bi-list" aria-hidden="true"></i></button><span class="small">Synthetic UI fixture</span></div><div></div>'
            . '<div class="header-right"><button class="header-action theme-toggle" type="button" aria-label="Toggle dark mode"><i class="bi bi-moon-stars theme-icon-dark" aria-hidden="true"></i><i class="bi bi-sun theme-icon-light" aria-hidden="true"></i></button></div></header>'
            . '<aside id="app-sidebar" class="sidebar" aria-label="Synthetic navigation"><div class="sidebar-shell"><div class="sidebar-brand-row"><span class="sidebar-brand-copy"><strong>SYNTHETIC</strong><span>Offline UI validation only</span></span><button class="sidebar-close" type="button" aria-label="Close sidebar"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div><nav class="sidebar-nav"><ul class="nav-menu">' . $sidebarLinks . '</ul></nav></div></aside>'
            . '<button class="sidebar-overlay" type="button" aria-label="Close navigation" tabindex="-1"></button>'
            . '<main id="main" class="main"><div class="main-content"><div class="pagetitle d-flex justify-content-between align-items-center mb-3"><div class="page-title-copy"><h1 class="h3 mb-0">' . esc($heading) . '</h1></div><div class="page-actions">'
            . $this->renderSection('page_actions') . '</div></div><section class="section">' . $this->renderSection('content') . '</section></div></main>' . $confirmation[1]
            // Read-only observation of real native commits/lifecycle, never fake
            // widgets, synthetic event dispatch, or form submission interception.
            . '<script>window.fixtureInterviewEvents=[];window.fixtureInterviewEventOverflow=0;document.addEventListener("change",event=>{if(!event.target.id?.startsWith("field_"))return;if(window.fixtureInterviewEvents.length<64)window.fixtureInterviewEvents.push({id:event.target.id,value:event.target.type==="checkbox"?String(Number(event.target.checked)):event.target.value});else window.fixtureInterviewEventOverflow++;},true);</script>'
            . '<script src="/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>' . $scripts
            . '<div id="page-scripts" hidden>' . $this->renderSection('scripts') . '</div>'
            . '<div class="navigation-feedback"><div id="navigation-status" class="visually-hidden" role="status" aria-live="polite" aria-atomic="true"></div>'
            . '<button id="navigation-retry" class="btn btn-sm btn-primary" type="button" hidden>Retry navigation</button><a id="navigation-fallback" class="btn btn-sm btn-outline-secondary" data-navigation="false" hidden>Open the full page</a></div></body></html>';
    }
}

echo (new GuidanceInterviewFixtureView())->render($data, $screen);
