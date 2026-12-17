<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_once APP_ROOT . '/includes/report_definitions.php';

$actor = require_user();
$definitions = report_definitions(id_value($_GET['warehouse_id'] ?? null, false));
$defaultReport = can('reports.view') ? 'inventory-summary' : 'audit-trail';
$slug = choice($_GET['report'] ?? $defaultReport, array_keys($definitions));
$report = $definitions[$slug];
require_permission($report['permission']);
$base = 'modules/reports/index.php';
$params = ['report' => $slug];
$where = [];
$bindings = [];
$captions = [];
$selectors = [
    'material_id' => ['Material', 'materials', "CONCAT_WS(' · ',material_code,name,NULLIF(specification,''))"],
    'category_id' => ['Category', 'categories', 'name'],
    'warehouse_id' => ['Warehouse', 'warehouses', 'name'],
    'department_id' => ['Department', 'departments', 'name'],
    'employee_id' => ['Employee', 'employees', 'full_name'],
    'project_id' => ['Project', 'projects', 'name'],
    'supplier_id' => ['Supplier', 'suppliers', 'name'],
];
$statuses = match ($slug) {
    'material-requisition','requisition-fulfillment' =>
        ['DRAFT','SUBMITTED','APPROVED','REJECTED','PARTIALLY_ISSUED','ISSUED','CANCELLED','CLOSED'],
    'physical-inventory' => ['DRAFT','COUNTING','REVIEWED','POSTED','CANCELLED'],
    'serial-tracking' => ['PENDING','IN_STOCK','ISSUED','DISPOSED'],
    default => ['DRAFT','POSTED','CANCELLED'],
};
$enums = ['status' => ['Status',$statuses],'stock_condition' => ['Condition',['GOOD','DAMAGED','DEFECTIVE','SCRAP']],
    'document_type' => ['Transaction type',['OPENING','RECEIPT','ISSUE','RETURN','TRANSFER','ADJUSTMENT','DISPOSAL','REVERSAL']]];
foreach ($report['filters'] as $key => $expression) {
    if ($key === 'date') {
        $month = $_GET['month'] ?? '';
        $year = $_GET['year'] ?? '';
        ensure($month === '' || $year !== '', 'Choose both month and year.');
        ensure($year === '' || $month !== '', 'Choose both month and year.');
        if ($month !== '' && $year !== '') {
            $month = choice($month, array_map('strval', range(1, 12)));
            $year = choice($year, array_map('strval', range((int)date('Y') + 1, 2000)));
            $params['month'] = $month;
            $params['year'] = $year;
            $start = date_value($year . '-' . str_pad($month, 2, '0', STR_PAD_LEFT) . '-01');
            $end = (new DateTimeImmutable($start))->modify('first day of next month')->format('Y-m-d');
            $where[] = $expression . ' >= ?';
            $bindings[] = $start;
            $where[] = $expression . ' < ?';
            $bindings[] = $end;
            $captions[] = (new DateTimeImmutable($start))->format('F Y');
        }
    } elseif ($key === 'q') {
        $query = string_value($_GET['q'] ?? '', 100, false);
        if ($query !== null) {
            $params['q'] = $query;
            $terms = [];
            foreach ((array)$expression as $column) {
                $terms[] = "$column LIKE ?";
                $bindings[] = '%' . $query . '%';
            }
            $where[] = '(' . implode(' OR ', $terms) . ')';
            $captions[] = 'Search ' . $query;
        }
    } elseif (($_GET[$key] ?? '') !== '') {
        $params[$key] = isset($selectors[$key]) ? id_value($_GET[$key]) : choice($_GET[$key], $enums[$key][1]);
        if (isset($selectors[$key])) {
            [$label,$table,$column] = $selectors[$key];
            $text = scalar("SELECT $column FROM $table WHERE id=?", [$params[$key]]);
            ensure($text !== false, 'The selected report filter no longer exists.');
            $captions[] = $label . ' ' . $text;
        } else {
            $captions[] = $enums[$key][0] . ' ' . $params[$key];
        }
        if ($expression === null) {
            // Warehouse is bound inside the stock LEFT JOIN, before all outer filters.
            array_unshift($bindings, $params[$key]);
            continue;
        }
        $alternatives = [];
        foreach ((array) $expression as $column) {
            $alternatives[] = "$column = ?";
            $bindings[] = $params[$key];
        }
        $where[] = '(' . implode(' OR ', $alternatives) . ')';
    }
}
$sql = str_replace('/*FILTERS*/', $where ? ' AND ' . implode(' AND ', $where) : '', $report['sql']);
$ordered = $sql . ' ORDER BY ' . $report['order'];
$format = choice($_GET['format'] ?? 'html', ['html','print','csv','xlsx','pdf']);
$metadata = ['company' => setting('company_name', 'Camotes Electric Cooperative, Inc.'),
    'generated_by' => $actor['full_name'] ?: $actor['username'], 'generated_at' => date('Y-m-d H:i T'),
    'note' => $report['note'], 'footer' => setting('report_footer', ''), 'address' => setting('company_address', ''),
    'filters' => implode(' · ', $captions), 'signatories' => []];
foreach (preg_split('/[·;|\r\n]+/u', setting('report_signatories', 'Prepared by · Reviewed by')) as $label) {
    if (trim($label) !== '') {
        $metadata['signatories'][] = trim($label) . ' ____________________';
    }
}

// Page data and quantity totals refer to a single stock snapshot even during posting.
db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
db()->beginTransaction();
try {
    $count = (int) scalar("SELECT COUNT(*) FROM ($sql) AS result", $bindings);
    $totals = [];
    if ($report['totals']) {
        $sums = array_map(static fn ($key) => "SUM($key) AS $key", $report['totals']);
        $totals = rows('SELECT unit, ' . implode(', ', $sums) . " FROM ($sql) AS result GROUP BY unit ORDER BY unit", $bindings);
    }
    if (in_array($format, ['csv','xlsx'], true)) {
        require_once APP_ROOT . '/includes/exports.php';
        // Stream unbuffered rows into the export writer and release the read snapshot before download.
        db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $records = (static function () use ($ordered, $bindings, $totals, $report): Generator {
            $statement = run_sql($ordered, $bindings);
            try {
                while ($record = $statement->fetch()) {
                    yield $record;
                }
            } finally {
                $statement->closeCursor();
                db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
            db()->commit();
            foreach ($totals as $total) {
                $total[array_key_first($report['columns'])] = 'Total';
                yield $total;
            }
        })();
        download_table($format, $report['title'], $report['columns'], $records, $metadata);
    }
    if ($format === 'print') {
        ensure($count <= 5000, 'Narrow the filters below 5,001 rows for browser printing, or use CSV.');
    }
    if ($format === 'pdf') {
        ensure(($count + count($totals)) * count($report['columns']) <= 4500, 'Narrow your filters for PDF generation, or select CSV.');
    }
    $data = rows($ordered . ($format === 'html' ? page_limit() : ''), $bindings);
    db()->commit();
} catch (Throwable $error) {
    if (isset($records)) {
        unset($records);
    }
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    if ($error instanceof DomainException) {
        throw new InputError($error->getMessage(), 0, $error);
    }
    throw $error;
}

if ($format === 'print' || $format === 'pdf') {
    require_once APP_ROOT . '/includes/paper_report.php';
    paper_page(paper_report($report,$data,$totals,$metadata,$base . '?' . http_build_query($params)), $format);
}
layout_start('Reports', 'reports');
if (can('reports.view')) {
    page_link('modules/reports/workbooks.php', 'Monthly workbooks');
    dialog_link('modules/reports/forms.php','Blank paper forms');
}
if (can('stock.return')) {
    page_link('modules/reports/mct-summary.php', 'Material Credit Ticket Summary');
}
echo '<div class="no-print"><form class="panel report-picker" method="get">';
$choices = [];
foreach ($definitions as $key => $definition) {
    if (can($definition['permission'])) {
        $choices[$key] = $definition['title'];
    }
}
echo '<label class="field"><span>Find a report</span><input class="form-control" type="search" data-report-search placeholder="Search reports"></label>'
    . '<label class="field"><span>Report</span><select class="form-select" name="report" data-report-choice required>';
foreach ($choices as $key => $label) {
    echo '<option value="' . e($key) . '"' . ($key === $slug ? ' selected' : '') . '>' . e($label) . '</option>';
}
echo '</select></label><button class="btn btn-primary">Open report</button></form>';
if ($report['filters']) {
    echo '<form class="panel form-grid" method="get" data-live-filters><input type="hidden" name="report" value="' . e($slug) . '">';
    foreach ($report['filters'] as $key => $expression) {
        if ($key === 'date') {
            $months = array_combine(range(1, 12), [
                'January','February','March','April','May','June',
                'July','August','September','October','November','December',
            ]);
            $years = array_combine(range((int)date('Y') + 1, 2000), range((int)date('Y') + 1, 2000));
            field('month', 'Month', $params['month'] ?? '', 'select', $months);
            field('year', 'Year', $params['year'] ?? '', 'select', $years);
        } elseif ($key === 'q') {
            field('q', 'Find action, entity or user', $params['q'] ?? '');
        } elseif (isset($selectors[$key])) {
            [$label,$table,$column] = $selectors[$key];
            // Historical reports include archived entities in the filters.
            $options = array_column(rows("SELECT id, $column AS label FROM $table ORDER BY label"), 'label', 'id');
            field($key, $label, $params[$key] ?? '', 'select', $options);
        } else {
            [$label,$values] = $enums[$key];
            field($key, $label, $params[$key] ?? '', 'select', array_combine($values, $values));
        }
    }
    echo '<div><button class="btn btn-primary">Apply filters</button> ';
    page_link($base . '?report=' . rawurlencode($slug), 'Clear filters');
    echo '</div></form>';
}
echo '</div><div data-filter-results>';
if ($slug === 'stock-card' && can('inventory.view')) {
    $selection = array_intersect_key($params, array_flip(['warehouse_id','stock_condition','month','year']));
    if (isset($params['material_id'])) $selection['id'] = $params['material_id'];
    dialog_link('modules/materials/bin-card.php?' . http_build_query($selection), 'Warehouse bin card', 'btn btn-outline-primary no-print');
}
echo '<section class="panel"><p>' . e($metadata['company']) . '</p><h2>' . e($report['title']) . '</h2><p>Generated '
    . e($metadata['generated_at']) . ' by ' . e($metadata['generated_by']) . '</p>';
if ($metadata['address'] !== '') {
    echo '<p>' . e($metadata['address']) . '</p>';
}
if ($metadata['filters'] !== '') {
    echo '<p>' . e($metadata['filters']) . '</p>';
}
if ($report['note']) {
    echo '<p>' . e($report['note']) . '</p>';
}
echo '<div class="no-print d-flex flex-wrap gap-2 mt-2">';
page_link($base . '?' . http_build_query($params + ['format' => 'xlsx']), 'Export to Excel', 'btn btn-primary');
page_link($base . '?' . http_build_query($params + ['format' => 'pdf']), 'PDF', 'btn btn-outline-primary');
page_link($base . '?' . http_build_query($params + ['format' => 'csv']), 'CSV', 'btn btn-outline-primary');
dialog_link($base . '?' . http_build_query($params + ['format' => 'print']), 'Print view', 'btn btn-outline-primary');
echo '</div></section>';
table_html($report['columns'], $data);
if ($format === 'html') {
    pager($count);
}
if ($totals) {
    echo '<h2>Totals by unit</h2>';
    $labels = ['unit' => 'Unit'] + array_intersect_key($report['columns'], array_flip($report['totals']));
    table_html($labels, $totals);
}
if ($metadata['footer'] !== '') {
    echo '<p>' . e($metadata['footer']) . '</p>';
}
echo '</div>';
layout_end();
