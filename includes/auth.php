<?php

declare(strict_types=1);
function verify_account_password(string $password, string $hash): bool
{
    // Accounts created under the old bcrypt policy accepted at most 72 bytes.
    if (str_contains($password, "\0") || (strlen($password) > 72 && password_get_info($hash)['algo'] === PASSWORD_BCRYPT)) {
        return false;
    }
    return password_verify($password, $hash);
}

function clear_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}
function attempt_login(string $identifier, string $password): bool
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'local';
    // Preserve existing usernames when one matches another account's email.
    $account = row('SELECT id,username FROM users WHERE username=? OR email=? ORDER BY (username=?) DESC LIMIT 1',
        [$identifier, $identifier, $identifier]);
    $accountName = mb_strtolower($account['username'] ?? $identifier);
    $accountHash = hash('sha256', $accountName);
    // Serialize attempts per address and account across concurrent PHP workers.
    $locks = ['ip:' . $ip,'user:' . $accountName];
    $held = [];
    try {
        foreach ($locks as $key) {
            $lock = 'ims:' . substr(hash('sha256', $key), 0, 52);
            ensure((bool)scalar('SELECT GET_LOCK(?,3)', [$lock]), 'Try again shortly.');
            $held[] = $lock;
        }
        $count = scalar("SELECT COUNT(*) FROM audit_logs f
            WHERE f.action='LOGIN_FAILED' AND f.created_at>=NOW()-INTERVAL 15 MINUTE
              AND (f.ip_address=? OR JSON_UNQUOTE(JSON_EXTRACT(f.details,'$.account'))=?)
              AND NOT EXISTS (SELECT 1 FROM audit_logs r WHERE r.entity_type='login_failure'
                  AND r.entity_id=f.id AND r.action='LOGIN_LIMIT_RESET')", [$ip,$accountHash]);
        ensure((int)$count < 8, 'Too many attempts. Try again in 15 minutes.');
        $user = $account ? row('SELECT id,password_hash,is_active FROM users WHERE id=? AND (username=? OR email=?)',
            [$account['id'], $identifier, $identifier]) : null;
        $valid = verify_account_password($password, $user['password_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$ZUpHMzlNYVJKc1Y2c3F3Lw$Cw1JMRKOfFsv/C87tiIh4lnpjVLei4agjt6SZ2gS4hM');
        if (!$user || !$valid || !$user['is_active']) {
            audit('LOGIN_FAILED', 'users', null, ['account' => $accountHash]);
            return false;
        }
        atomic(function () use ($user) {
            run_sql('UPDATE users SET last_login_at=NOW() WHERE id=?', [$user['id']]);
            audit('LOGIN', 'users', (int)$user['id'], [], (int)$user['id']);
        });
        clear_session();
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['credential_version'] = hash('sha256', $user['password_hash']);
        $_SESSION['last_seen'] = time();
        return true;
    } finally {
        foreach (array_reverse($held) as $lock) {
            scalar('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
