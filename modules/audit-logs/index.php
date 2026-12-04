<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
$query = $_GET;
$query['report'] = 'audit-trail';
redirect_to('modules/reports/index.php?' . http_build_query($query));
