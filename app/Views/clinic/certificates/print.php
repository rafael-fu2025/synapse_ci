<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= esc($title ?? 'University Clinic Certificate') ?></title>
  <style>
    :root { --maroon: #800000; --ink: #1f2937; --muted: #5b6472; --border: #d4d8df; }
    * { box-sizing: border-box; }
    body { margin: 0; padding: 24px; font-family: Georgia, "Times New Roman", serif; color: var(--ink); background: #f3f4f6; }
    .sheet { max-width: 780px; margin: 0 auto; background: #fff; padding: 36px 42px; border: 1px solid var(--border); box-shadow: 0 2px 10px rgba(0,0,0,.06); }
    .toolbar { max-width: 780px; margin: 0 auto 14px; display: flex; justify-content: space-between; align-items: center; gap: 12px; font-family: system-ui, -apple-system, sans-serif; font-size: 14px; }
    .toolbar .notice { color: #7c2d12; background: #fff7ed; border: 1px solid #fed7aa; padding: 8px 12px; border-radius: 6px; }
    .toolbar .actions { display: flex; gap: 8px; }
    .btn { display: inline-block; padding: 8px 14px; border-radius: 6px; border: 1px solid var(--border); background: #fff; color: var(--ink); text-decoration: none; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-primary { background: var(--maroon); border-color: var(--maroon); color: #fff; }
    .hdr { border-bottom: 2px solid var(--maroon); padding-bottom: 14px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; }
    .hdr-unit { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--maroon); font-weight: 700; font-family: system-ui, sans-serif; }
    .hdr-title { margin: 4px 0 0; font-size: 22px; color: var(--ink); }
    .hdr-ref { text-align: right; font-size: 12px; color: var(--muted); font-family: system-ui, sans-serif; }
    .lead { font-size: 15px; line-height: 1.6; margin: 0 0 18px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 28px; font-size: 14px; }
    th, td { border: 1px solid var(--border); padding: 9px 12px; text-align: left; vertical-align: top; }
    th { width: 32%; background: #fafafa; font-weight: 700; }
    .sig-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; margin-top: 38px; }
    .sig-block { width: 52%; }
    .sig-line { border-top: 1px solid var(--ink); padding-top: 6px; font-weight: 700; font-size: 15px; }
    .sig-sub { font-size: 12px; color: var(--muted); font-family: system-ui, sans-serif; margin-top: 2px; }
    .sig-note { width: 42%; font-size: 12px; color: var(--muted); line-height: 1.5; font-family: system-ui, sans-serif; }
    .foot { margin-top: 42px; padding-top: 12px; border-top: 1px solid var(--border); font-size: 11px; color: var(--muted); text-align: center; font-style: italic; }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none !important; }
      .sheet { box-shadow: none; border: none; padding: 12mm; max-width: none; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div class="notice">
      <?php if (!empty($fallbackFromPdf)): ?>
        PDF compilation is temporarily unavailable. Use your browser's Print dialog below to print or save as PDF.
      <?php else: ?>
        Print-friendly Clinic certificate slip.
      <?php endif; ?>
    </div>
    <div class="actions">
      <button type="button" class="btn btn-primary" data-print-cert>Print / Save PDF</button>
      <?php if (!empty($backUrl)): ?>
        <a href="<?= esc($backUrl, 'attr') ?>" class="btn">Back</a>
      <?php endif; ?>
    </div>
  </div>

  <main class="sheet">
    <header class="hdr">
      <div>
        <div class="hdr-unit">Foundation University &middot; University Health Clinic</div>
        <h1 class="hdr-title"><?= esc($heading ?? 'Medical Consultation Certificate') ?></h1>
      </div>
      <div class="hdr-ref">
        <div><strong>Reference:</strong> <?= esc($referenceCode ?? '--') ?></div>
        <div>Issued via SYNAPSE</div>
      </div>
    </header>

    <p class="lead">
      To Whom It May Concern:<br><br>
      <?= $introHtml ?? '' ?>
    </p>

    <table>
      <tbody>
        <?php foreach (($rows ?? []) as $label => $value): ?>
          <tr>
            <th scope="row"><?= esc((string) $label) ?></th>
            <td><?= nl2br(esc((string) $value)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="sig-row">
      <div class="sig-block">
        <div class="sig-line"><?= esc($signerName ?? 'University Clinic') ?></div>
        <div class="sig-sub"><?= esc($signerTitle ?? 'University Clinic Personnel / Attending Clinician') ?></div>
      </div>
      <div class="sig-note"><?= esc($verificationNote ?? '') ?></div>
    </div>

    <footer class="foot">
      CONFIDENTIALITY NOTICE: This medical record is protected under RA 10173 (Data Privacy Act of 2012). Unauthorized disclosure or reproduction is strictly prohibited.
    </footer>
  </main>
  <script <?= function_exists('csp_script_nonce') ? csp_script_nonce() : '' ?>>
    document.querySelector('[data-print-cert]')?.addEventListener('click', function () { window.print(); });
  </script>
</body>
</html>
