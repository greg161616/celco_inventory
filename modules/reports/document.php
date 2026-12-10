<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/config/app.php';
require_once APP_ROOT . '/includes/document_forms.php';
require_once APP_ROOT . '/includes/paper_layout.php';

$user = require_user();
$type = choice($_GET['type'] ?? '', ['REQUISITION','RECEIPT','ISSUE','RETURN']);
$template = choice($_GET['template'] ?? '', array_keys(document_templates($type)));
$id = id_value($_GET['id'] ?? null);
$format = choice($_GET['format'] ?? 'print', ['prepare','print','pdf']);
$base = 'modules/reports/document.php?' . http_build_query(compact('type','template','id'));
$copy = string_value($_GET['copy'] ?? '', 32, false);
$_SESSION['print_copies'] = array_filter($_SESSION['print_copies'] ?? [], fn($entry) => $entry['expires'] > time());

db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
[$form,$version,$extra] = atomic(function () use ($type,$id,$template,$copy,$base) {
    $form = document_form($type, $id, $template);
    $version = hash('sha256', serialize($form));
    $extra = [];
    if ($copy !== null) {
        $saved = $_SESSION['print_copies'][$copy] ?? null;
        ensure($saved && $saved['base'] === $base && hash_equals($version,$saved['version']), 'This print copy expired or the document changed. Reopen the original document.');
        $extra = $saved['extra'];
        $form = document_form($type,$id,$template,$extra);
    }
    return [$form,$version,$extra];
});
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    ensure($format === 'prepare', 'Select the paper fields form.');
    ensure(hash_equals($version, (string)($_POST['version'] ?? '')), 'This document changed. Reopen its paper fields before printing.');
    $values = ['fields'=>[], 'lines'=>[]];
    foreach ($form['supplement'] as $label) {
        $v = string_value($_POST['fields'][$label] ?? '', 120, false);
        if ($v !== null && in_array($label,['VATable sales','VAT amount'],true)) $v = decimal_value($v,2);
        if ($v !== null) $values['fields'][$label] = $v;
    }
    foreach (array_keys($form['line_labels']) as $index => $lineId) {
        foreach ($form['line_fields'] as $key => $label) {
            $input = $_POST['lines'][$lineId][$key] ?? '';
            if ($input === '') continue;
            $v = decimal_value($input, $key === 'reference_cost' ? 4 : 3);
            if ($key === 'delivered') ensure(bccomp($v,str_replace(',','',$form['rows'][$index]['accepted']),3) >= 0,'Delivery cannot be less than the accepted quantity.');
            $values['lines'][$lineId][$key] = $v;
        }
    }
    $copy = bin2hex(random_bytes(16));
    if (count($_SESSION['print_copies']) >= 8) array_shift($_SESSION['print_copies']);
    $_SESSION['print_copies'][$copy] = ['base'=>$base, 'version'=>$version, 'extra'=>$values, 'expires'=>time()+1800];
    redirect_to($base . '&format=print&copy=' . $copy);
}
if ($format !== 'prepare') {
    if ($form['supplement'] || $form['line_fields']) $form['prepare'] = $base . '&format=prepare' . ($copy ? '&copy=' . $copy : '');
    paper_page($form, $format);
}
layout_start($form['title']);
page_link($form['back'], 'Back to document');
echo '<form method="post" class="panel">' . csrf_field() . '<input type="hidden" name="version" value="' . e($version) . '"><h2>Paper fields</h2><p>' . e($form['number']) . ' · These optional entries apply to this print copy for 30 minutes.</p><div class="form-grid">';
foreach ($form['supplement'] as $label) field('fields[' . $label . ']', $label, $extra['fields'][$label] ?? $form['meta'][$label] ?? '');
echo '</div>';
if ($form['line_fields']) {
    echo '<h2>Material lines</h2>';
    foreach ($form['line_labels'] as $lineId => $description) {
        echo '<fieldset><legend>' . e($description) . '</legend>';
        foreach ($form['line_fields'] as $key => $label) field("lines[$lineId][$key]", $label, $extra['lines'][$lineId][$key] ?? '');
        echo '</fieldset>';
    }
}
echo '<button type="submit" class="btn btn-primary mt-3">Preview with these fields</button></form>';
layout_end();
