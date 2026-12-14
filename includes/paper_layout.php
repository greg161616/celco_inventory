<?php
declare(strict_types=1);

/** Document content is always escaped here, including operator-supplied print fields. */
function paper_html(array $form, bool $preview = false): string
{
    $company = $form['company'] ?? setting('company_name', 'Camotes Electric Cooperative, Inc.');
    $address = ($form['address'] ?? setting('company_address', '')) ?: 'Poro, Camotes, Cebu';
    $logo = setting('company_logo');
    $path = APP_ROOT . '/assets/image/CELCO.png';
    if (preg_match('/^[a-f0-9]{40}\.png$/D', $logo) && is_file(APP_ROOT . '/storage/uploads/' . $logo)) {
        $path = APP_ROOT . '/storage/uploads/' . $logo;
    }
    $image = 'data:image/png;base64,' . base64_encode(file_get_contents($path));
    ob_start();
    ?>
    <article class="paper-sheet paper-<?= e($form['form_key']) ?>">
        <table class="letterhead"><tr>
            <td class="logo-cell"><img src="<?= $image ?>" alt="CELCO"></td>
            <td class="cooperative"><strong><?= e($company) ?></strong><br><?= e($address) ?></td>
            <td class="number-cell"><?php if (isset($form['number_label']) || !empty($form['number'])): ?>
                <small><?= e($form['number_label'] ?? 'Document No.') ?></small><b><?= e(($form['number'] ?? '') ?: '________________') ?></b>
            <?php endif; ?></td>
        </tr></table>
        <h1><?= e($form['title']) ?></h1>
        <?php if ($form['status'] ?? ''): ?><p class="document-status"><?= e(str_replace('_', ' ', $form['status'])) ?></p><?php endif; ?>
        <?php paper_fields($form['meta'] ?? []); ?>
        <?php if ($preview): ?>
        <div class="paper-table-scroll" role="region" tabindex="0" aria-label="<?= e($form['title'] . ' line items') ?>" style="--paper-columns: <?= count($form['columns']) ?>">
        <?php endif; ?>
        <table class="ruled"><thead><tr>
        <?php foreach ($form['columns'] as $key => $heading): ?>
            <th scope="col"<?= isset($form['widths'][$key]) ? ' style="width:' . (int)$form['widths'][$key] . '%"' : '' ?>><?= e($heading) ?></th>
        <?php endforeach; ?>
        </tr></thead><tbody>
        <?php foreach ($form['rows'] as $record): ?><tr>
            <?php foreach ($form['columns'] as $key => $heading): ?><td><?= nl2br(e($record[$key] ?? '')) ?></td><?php endforeach; ?>
        </tr><?php endforeach; ?>
        <?php if (!$form['rows'] && empty($form['min_rows'])): ?><tr><td colspan="<?= count($form['columns']) ?>">No matching records.</td></tr><?php endif; ?>
        <?php for ($i = count($form['rows']); $i < ($form['min_rows'] ?? 0); $i++): ?><tr class="write-row">
            <?php foreach ($form['columns'] as $_): ?><td>&nbsp;</td><?php endforeach; ?>
        </tr><?php endfor; ?>
        <?php if (array_key_exists('total', $form)): ?><tr class="total-row"><td colspan="<?= count($form['columns']) ?>" style="text-align:right"><strong>Total</strong> <?= e($form['total']) ?></td></tr><?php endif; ?>
        <?php if (($form['manual_entries'] ?? 0) > 0): ?>
            <tr class="write-row"><td colspan="<?= count($form['columns']) ?>"><strong>Accounting:</strong></td></tr>
            <?php for ($i = 1; $i < $form['manual_entries']; $i++): ?><tr class="write-row">
                <td colspan="<?= count($form['columns']) ?>">&nbsp;</td>
            </tr><?php endfor; ?>
        <?php endif; ?>
        </tbody></table>
        <?php if ($preview): ?></div><?php endif; ?>
        <?php paper_fields($form['footer_fields'] ?? [], $form['bottom_fields'] ?? []); ?>
        <?php if (!empty($form['note'])): ?><p class="document-note"><?= nl2br(e($form['note'])) ?></p><?php endif; ?>
        <?php if (!empty($form['signatures'])): ?><table class="signatures"><tr>
            <?php foreach ($form['signatures'] as $role => $name): ?><td><b><?= e($role) ?></b><div class="signature-line"><?= e($name) ?>&nbsp;</div></td><?php endforeach; ?>
        </tr></table><?php endif; ?>
    </article>
    <?php
    return (string)ob_get_clean();
}

function paper_fields(array $fields, array $bottomRow = []): void
{
    $rows = array_chunk($fields, 2, true);
    if ($bottomRow) $rows[] = $bottomRow;
    if (!$rows) return;
    echo '<table class="paper-fields' . ($bottomRow ? ' paper-references' : '') . '">';
    foreach ($rows as $pair) {
        echo '<tr>';
        foreach ($pair as $key => $value) {
            echo '<td' . (count($pair) === 1 ? ' colspan="2"' : '') . '><b>' . e($key) . '</b> ' . nl2br(e($value)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</table>';
}

function paper_pdf(array $form): string
{
    require_once APP_ROOT . '/vendor/autoload.php';
    $options = new Dompdf\Options();
    $options->setIsRemoteEnabled(false);
    $options->setIsPhpEnabled(false);
    $options->setIsJavascriptEnabled(false);
    $options->setFontCache(sys_get_temp_dir());
    $pdf = new Dompdf\Dompdf($options);
    $pdf->setPaper('A4', !empty($form['landscape']) ? 'landscape' : 'portrait');
    $css = file_get_contents(APP_ROOT . '/assets/css/paper.css');
    $html = paper_html($form);
    // Bound the report markup separately from the embedded letterhead image.
    $letterheadEnd = strpos($html, '</table>');
    ensure(strlen($html) - $letterheadEnd <= 900000, 'Narrow the selection for a PDF, or use browser printing.');
    $pdf->loadHtml('<!doctype html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>' . $html . '</body></html>', 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('Helvetica', 'normal');
    $canvas->page_text(32, $canvas->get_height() - 20, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8);
    return $pdf->output();
}

function paper_page(array $form, string $format): never
{
    if ($format === 'pdf' || $format === 'pdf-preview') {
        ensure(count($form['rows']) * count($form['columns']) <= 4500, 'Narrow the selection for a PDF, or use browser printing.');
        $pdf = paper_pdf($form);
        $name = trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $form['title'] . '-' . ($form['number'] ?? '')), '-');
        header('Content-Type: application/pdf');
        $disposition = $format === 'pdf-preview' ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="' . substr($name, 0, 105) . '.pdf"');
        echo $pdf;
        exit;
    }
    $query = array_merge($_GET, ['format' => 'pdf']);
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= e($form['title']) ?> | CELCO IMS</title><link rel="icon" href="<?= e(app_url('assets/image/CELCO.png')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('assets/css/paper.css')) ?>">
    <style>@page{size:A4 <?= !empty($form['landscape']) ? 'landscape' : 'portrait' ?>}</style></head>
    <body class="preview <?= !empty($form['landscape']) ? 'landscape' : '' ?>"><nav class="paper-tools">
    <a href="<?= e(app_url($form['back'])) ?>">Back</a>
    <?php if (!empty($form['prepare'])): ?><a href="<?= e(app_url($form['prepare'])) ?>">Fill paper fields</a><?php endif; ?>
    <button type="button" data-paper-print>Print</button><?php if ($form['pdf_available'] ?? true): ?><a href="?<?= e(http_build_query($query)) ?>">Download PDF</a><?php endif; ?></nav>
    <main tabindex="0" aria-label="Paper preview"><?= paper_html($form, true) ?></main><script src="<?= e(app_url('assets/js/paper.js')) ?>" defer></script></body></html>
    <?php exit;
}

