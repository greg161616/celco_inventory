<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/app.php';
$actor = require_permission('materials.manage');
require_once APP_ROOT . '/includes/employee_spreadsheet.php';

$base = 'modules/employees/import.php';
$columns = employee_workbook_columns();
$draft = $_SESSION['employee_import'] ?? null;
if ($draft && ($draft['actor'] !== (int)$actor['id'] || $draft['expires'] < time())) {
    $draft = null;
    unset($_SESSION['employee_import']);
}
$errorMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['template'])) {
    require_once APP_ROOT . '/includes/exports.php';
    download_table('xlsx', 'Employee import template', $columns, [], ['template'=>true]);
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['issues'])) {
    ensure((bool)$draft, 'The preview expired. Upload the workbook again.');
    require_once APP_ROOT . '/includes/exports.php';
    $issues = [];
    foreach ($draft['plan']['entries'] as $line => $entry) {
        if ($entry['status'] !== 'Ready') $issues[] = $entry + $draft['records'][$line];
    }
    download_table('xlsx', 'Employee import issues', ['line'=>'Row','status'=>'Status','reason'=>'Reason','target'=>'Matched department'] + $columns, $issues, ['template'=>true]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $action = choice($_POST['action'] ?? '', ['preview','map','confirm','discard']);
        if ($action === 'preview') {
            $records = read_catalog_upload($_FILES['workbook'] ?? [], $columns, array_keys($columns), employee_heading_aliases());
            $draft = ['actor'=>(int)$actor['id'], 'records'=>$records];
        } else {
            ensure($draft && is_string($_POST['preview_token'] ?? null) && hash_equals($draft['token'], $_POST['preview_token']),
                'The preview expired or changed. Reopen the import to check the latest preview.');
        }
        if ($action === 'discard') {
            unset($_SESSION['employee_import']);
            finish_action($base, 'Preview discarded.');
        }
        $choices = $action === 'preview' ? [] : ($_POST['mapping'] ?? []);
        ensure(is_array($choices), 'Invalid department mapping.');
        if ($action === 'confirm') {
            $plan = $draft['plan'];
            ensure($plan['counts']['Ready'] > 0, 'No new employee rows are ready.');
            [$created,$skipped] = import_employees($draft['records'], $choices, $plan['version']);
            unset($_SESSION['employee_import']);
            finish_action('modules/employees/index.php', sprintf('Imported %d employees. Skipped %d duplicates. Created %d departments.',
                $created, count($skipped), count($plan['new'])));
        }
        $draft['plan'] = employee_import_plan($draft['records'], $choices);
        $draft['token'] = bin2hex(random_bytes(24));
        $draft['expires'] = time() + 1200;
        $_SESSION['employee_import'] = $draft;
        finish_action($base);
    } catch (Throwable $error) {
        $errorMessage = $error instanceof DomainException ? $error->getMessage() : friendly_error($error);
        if (is_ajax()) json_response(false, $errorMessage, null, 422);
    }
}

layout_start('Import employees', 'employees');
if ($errorMessage !== '') echo '<div class="alert alert-danger" role="alert">' . e($errorMessage) . '</div>';
if ($draft) {
    $plan = $draft['plan'];
    $counts = $plan['counts'];
    $groups = array_filter($plan['groups'], static fn($group) => $group['manual']);
    echo '<section class="panel employee-preview"><h2>Review ' . count($draft['records']) . ' employee rows</h2>'
        . '<p><strong>' . $counts['Ready'] . ' ready</strong> · ' . $counts['Duplicate'] . ' duplicates to skip · '
        . $counts['Needs review'] . ' need review · ' . count($plan['new']) . ' new departments</p>';
    echo '<form method="post" data-employee-mapping>' . csrf_field() . '<input type="hidden" name="preview_token" value="' . e($draft['token']) . '">';
    if ($groups) {
        echo '<h3>Match departments</h3><p>Choose once for each workbook label. New departments use the code shown and are created only on final import.</p><div class="mapping-grid">';
        foreach ($groups as $key => $group) {
            $options = $plan['directory'];
            if ($group['code']) $options['new'] = 'Create · ' . $group['code'];
            $lines = $group['lines'];
            $label = ($group['label'] === '' ? 'Blank department' : $group['label']) . ' · '
                . (count($lines) === 1 ? 'Row ' . $key : count($lines) . ' rows from row ' . $key);
            field('mapping[' . $key . ']', $label, $group['choice'], 'select', $options, placeholder:'Choose department');
        }
        echo '</div>';
    }
    echo '<div class="list-actions">';
    if ($groups) button_action('map','Update preview',false);
    if ($counts['Needs review'] || $counts['Duplicate']) {
        echo '<a href="' . e(app_url($base . '?issues=1')) . '" class="btn btn-outline-primary" download>Download issues</a>';
    }
    button_action('discard','Discard preview');
    if (!$counts['Needs review'] && $counts['Ready']) {
        button_action('confirm','Import employees',true, 'Create ' . $counts['Ready'] . ' employees and ' . count($plan['new'])
            . ' departments. Skip ' . $counts['Duplicate'] . ' duplicates.');
    }
    echo '</div></form><details open><summary>Workbook rows</summary>';
    $previewRows = [];
    foreach ($plan['entries'] as $line => $entry) $previewRows[] = $entry + $draft['records'][$line];
    table_html(['line'=>'Row','status'=>'Status','name'=>'Employee','position'=>'Position','department'=>'Workbook department',
        'target'=>'Directory match','reason'=>'Notes'], $previewRows);
    echo '</details></section>';
}
?>
<form method="post" class="panel" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <h2><?= $draft ? 'Replace workbook' : 'Upload employee workbook' ?></h2>
    <p>Use one .xlsx worksheet with all six headings, up to 500 rows and 2 MB. MI, Extension and Position may be blank.</p>
    <p>Rows with the same full name and department are skipped. Previewing creates no records. Your preview expires after 20 minutes.</p>
    <a class="btn btn-outline-primary" href="<?= e(app_url($base . '?template=1')) ?>" download>Download blank template</a>
    <label class="field mt-3"><span>Excel workbook</span><input class="form-control" type="file" name="workbook" accept=".xlsx" required></label>
    <?php button_action('preview', 'Preview workbook'); ?>
</form>
<?php layout_end(); ?>
