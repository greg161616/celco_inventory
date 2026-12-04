<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('inventory.view');
$params = ['tab' => 'balance'];
$query = string_value($_GET['q'] ?? '', 100, false);
$page = id_value($_GET['page'] ?? null, false);
if ($query !== null) $params['q'] = $query;
if ($page !== null) $params['page'] = $page;
redirect_to('modules/materials/index.php?' . http_build_query($params));
