<?php

declare(strict_types=1);

final class InputError extends RuntimeException
{
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null, public readonly ?string $field = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function run_sql(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute(array_values($params));
    return $statement;
}
function rows(string $sql, array $params = []): array
{
    return run_sql($sql, $params)->fetchAll();
}
function row(string $sql, array $params = []): ?array
{
    return run_sql($sql, $params)->fetch() ?: null;
}
function scalar(string $sql, array $params = []): mixed
{
    return run_sql($sql, $params)->fetchColumn();
}
function inserted_id(): int
{
    return (int)db()->lastInsertId();
}
function atomic(callable $work): mixed
{
    if (db()->inTransaction()) {
        return $work();
    }
    db()->beginTransaction();
    try {
        $result = $work();
        db()->commit();
        return $result;
    } catch (Throwable $error) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $error;
    }
}
function setting(string $key, string $fallback = ''): string
{
    static $settings = null;
    $settings ??= array_column(rows('SELECT setting_key,setting_value FROM settings'), 'setting_value', 'setting_key');
    return $settings[$key] ?? $fallback;
}
function app_url(string $path = ''): string
{
    $base = getenv('CELCO_BASE_PATH');
    if ($base === false) {
        $root = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
        $app = str_replace('\\', '/', APP_ROOT);
        $base = $root && str_starts_with(strtolower($app . '/'), strtolower(rtrim($root, '/') . '/')) ? substr($app, strlen(rtrim($root, '/'))) : '';
    }
    return rtrim('/' . trim($base, '/'), '/') . '/' . ltrim($path, '/');
}
function currency_choices(): array
{
    return ['PHP' => 'Philippine peso (₱)','USD' => 'US dollar ($)','EUR' => 'Euro (€)','GBP' => 'British pound (£)','JPY' => 'Japanese yen (¥)'];
}
function currency_symbol(string $currency): string
{
    return match ($currency) {
        'PHP' => '₱','USD' => '$','EUR' => '€','GBP' => '£','JPY' => '¥',default => $currency
    };
}
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function redirect_to(string $path): never
{
    header('Location: ' . app_url($path), true, 303);
    exit;
}
function is_api(): bool
{
    return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}
function is_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
}
function finish_action(string $path, string $message = ''): never
{
    if (is_ajax()) {
        // Record only completed writes. A lost response can be checked without replaying the POST.
        $key = $_SERVER['HTTP_X_CELCO_SUBMISSION'] ?? '';
        if (isset($_SESSION['user_id']) && preg_match('/^[a-f0-9]{32}$/D', $key)) {
            $_SESSION['save_receipts'][$key] = ['user' => (int)$_SESSION['user_id'], 'path' => $path];
            $_SESSION['save_receipts'] = array_slice($_SESSION['save_receipts'], -25, null, true);
        }
        json_response(true, $message, ['url' => app_url($path)]);
    }
    if ($message !== '') {
        $_SESSION['flash'] = ['success', $message];
    }
    redirect_to($path);
}
function json_response(bool $success, string $message, mixed $data = null, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(compact('success', 'message', 'data'), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function friendly_error(Throwable $error): string
{
    if ($error instanceof InputError) {
        return $error->getMessage();
    }
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? 0) === 1062) {
        return 'That code, number or assignment already exists.';
    }
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? 0) === 1451) {
        return 'This record is in use and must be retained.';
    }
    error_log(get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ' code ' . $error->getCode());
    return 'The operation could not be completed. Refresh and try again.';
}
function submitted_form_values(array $input, string $prefix = ''): array
{
    $values = [];
    foreach ($input as $key => $value) {
        $key = (string)$key;
        if (preg_match('/password|csrf|token|signature|version|action|^number$/i', $key)) {
            continue;
        }
        $name = $prefix === '' ? $key : $prefix . '[' . $key . ']';
        if (is_array($value)) {
            $values += submitted_form_values($value, $name);
        } elseif (is_scalar($value) || $value === null) {
            $values[$name] = $value;
        }
    }
    return $values;
}
function form_state_value(string $name, mixed $fallback = ''): mixed
{
    $value = $GLOBALS['form_state']['values'][$name] ?? $fallback;
    return is_scalar($value) || $value === null ? $value : $fallback;
}
function form_state_group(string $prefix): array
{
    $result = [];
    foreach (($GLOBALS['form_state']['values'] ?? []) as $name => $value) {
        if (!is_string($name) || !preg_match('/^' . preg_quote($prefix, '/') . '\[([^\]]+)\](.*)$/', $name, $match)) {
            continue;
        }
        $keys = [$match[1]];
        preg_match_all('/\[([^\]]+)\]/', $match[2], $nested);
        $keys = [...$keys,...$nested[1]];
        $target =& $result;
        foreach (array_slice($keys, 0, -1) as $key) {
            if (!isset($target[$key]) || !is_array($target[$key])) {
                $target[$key] = [];
            }
            $target =& $target[$key];
        }
        if ($keys) {
            $target[end($keys)] = $value;
        }
        unset($target);
    }
    return $result;
}
function form_state_error(string $name): ?string
{
    $error = $GLOBALS['form_state']['errors'][$name] ?? null;
    return is_string($error) ? $error : null;
}
function form_state_errors(): array
{
    return is_array($GLOBALS['form_state']['errors'] ?? null) ? $GLOBALS['form_state']['errors'] : [];
}
function app_exception(Throwable $error): void
{
    $message = friendly_error($error);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    $status = $error instanceof InputError ? 422 : 500;
    if (is_api() || is_ajax()) {
        json_response(false, $message, null, $status);
    }
    http_response_code($status);
    echo '<main lang="en"><h1>Unable to complete request</h1><p>' . e($message) . '</p><a href="' . e(app_url()) . '">Return to workspace</a></main>';
}
function post_action(callable $work, string $path, string|callable|null $errorPath = null): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    verify_csrf();
    try {
        $target = $work();
        finish_action(is_string($target) ? $target : $path, 'Changes saved.');
    } catch (Throwable $error) {
        $message = friendly_error($error);
        $redirectPath = is_callable($errorPath) ? $errorPath($error) : $errorPath;
        if (is_ajax()) {
            json_response(false, $message, [
                'field' => $error instanceof InputError ? $error->field : null,
                'url' => app_url($redirectPath ?? $path),
            ], $error instanceof InputError || $error instanceof PDOException && $error->getCode() === '23000' ? 422 : 500);
        }
        $errors = $error instanceof InputError && $error->field !== null
            ? [$error->field => $message]
            : [];
        $values = submitted_form_values($_POST);
        if ($values || $errors) {
            $_SESSION['form_state'] = ['values' => $values,'errors' => $errors];
        } else {
            unset($_SESSION['form_state']);
        }
        $_SESSION['flash'] = ['danger', $message];
        redirect_to($redirectPath ?? $path);
    }
}
function doc_number(string $kind): string
{
    $prefix = setting('prefix_' . strtolower($kind), substr($kind, 0, 4));
    return $prefix . '-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
}
function lock_rows(string $table, array $ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    sort($ids, SORT_NUMERIC);
    foreach ($ids as $id) {
        if (!scalar("SELECT id FROM $table WHERE id=? FOR UPDATE",[$id])) {
            throw new InputError('A referenced record no longer exists.');
        }
    }
}
