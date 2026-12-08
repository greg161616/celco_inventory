<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('inventory.view');
require_once APP_ROOT . '/includes/stock_balance_view.php';

layout_start('Stock balance', 'stock-balance');
render_stock_balance_view('modules/stock-balance/index.php');
layout_end();
