<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
$user = require_permission('dashboard.view');
require_once APP_ROOT . '/includes/dashboard.php';
require_once APP_ROOT . '/includes/work_queue.php';
$view = choice($_GET['view'] ?? (isset($_GET['from']) || isset($_GET['to']) ? 'analytics' : 'work'), ['work','analytics']);
layout_start($view === 'work' ? 'My work' : 'Inventory analytics', 'dashboard');
echo '<nav class="work-nav" aria-label="Dashboard views">';
foreach (['work'=>'My work','analytics'=>'Analytics'] as $key => $label) {
    echo '<a href="' . e(app_url('modules/dashboard/index.php?view=' . $key)) . '"'
        . ($key === $view ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
}
echo '</nav>';
if ($view === 'work') {
    render_my_work($user);
    layout_end();
    return;
}
$data = dashboard_data($_GET);
echo '<form method="get" class="panel form-grid" data-live-filters data-filter-endpoint="' . e(app_url('api/dashboard.php')) . '">';
echo '<input type="hidden" name="view" value="analytics">';
field('warehouse_id', 'Warehouse', $_GET['warehouse_id'] ?? '', 'select', options_for('warehouses'), placeholder: 'All warehouses');
field('category_id', 'Category', $_GET['category_id'] ?? '', 'select', options_for('categories'), placeholder: 'All categories');
field('from', 'From', $_GET['from'] ?? date('Y-m-01', strtotime('-5 months')), 'date', [], true);
field('to', 'Through', $_GET['to'] ?? date('Y-m-d'), 'date', [], true);
echo '<button class="btn btn-primary">Apply filters</button></form><div id="dashboard-results" data-filter-results>';
dashboard_panels($data);
echo '</div>';
layout_end();
