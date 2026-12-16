<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
$user = require_user();
$key = $_SERVER['HTTP_X_CELCO_SUBMISSION'] ?? '';
ensure((bool)preg_match('/^[a-f0-9]{32}$/D', $key), 'Invalid save reference.');
$receipt = $_SESSION['save_receipts'][$key] ?? null;
$confirmed = $receipt && $receipt['user'] === (int)$user['id'];
json_response(true, $confirmed ? 'Save confirmed.' : 'No confirmation found.', [
    'url' => $confirmed ? app_url($receipt['path']) : null,
]);
