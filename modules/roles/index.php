<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
$query = $_GET;
$query['section'] = 'roles';
redirect_to('modules/users/index.php?' . http_build_query($query));
