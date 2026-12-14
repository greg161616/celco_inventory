<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('materials.manage');
require_once APP_ROOT . '/includes/employee_spreadsheet.php';

$columns = employee_workbook_columns();
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['template'] ?? '') === '1') {
    require_once APP_ROOT . '/includes/exports.php';
    download_table('xlsx', 'Employee import template', $columns, [], ['template' => true]);
}

$errorMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $records = read_catalog_upload($_FILES['workbook'] ?? [], $columns, array_keys($columns),
            ['firstname' => 'first_name', 'lastname' => 'last_name', 'm.i.' => 'mi', 'extenstion' => 'extension']);
        [$created, $skipped] = import_employees($records);
        $summary = sprintf('Imported %d %s.', $created, $created === 1 ? 'employee' : 'employees');
        if ($skipped) {
            $summary .= ' Skipped ' . count($skipped) . ' matching ' . (count($skipped) === 1 ? 'row' : 'rows')
                . ' (' . implode(', ', $skipped) . ').';
        }
        finish_action('modules/employees/index.php', $summary);
    } catch (Throwable $error) {
        $errorMessage = $error instanceof DomainException ? $error->getMessage() : friendly_error($error);
        if (is_ajax()) json_response(false, $errorMessage, null, 422);
    }
}

layout_start('Import employees', 'employees');
if ($errorMessage !== '') {
    echo '<div class="alert alert-danger" role="alert">' . e($errorMessage) . '</div>';
}
?>
<form method="post" class="panel" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <h2>Upload employee workbook</h2>
    <p>Use one .xlsx worksheet with up to 500 employee rows and a file size up to 2 MB.
        Keep all six column headings. MI, Extension and Position may be blank.</p>
    <p>Enter an active department name or code. New employees receive an employee number automatically.
        Rows matching a full name already in the same department are skipped.</p>
    <a class="btn btn-outline-primary" href="<?= e(app_url('modules/employees/import.php?template=1')) ?>" download>Download blank template</a>
    <label class="field"><span>Excel workbook</span><input class="form-control" type="file" name="workbook" accept=".xlsx" required></label>
    <?php button_action('confirm', 'Import employees'); ?>
</form>
<?php layout_end(); ?>
