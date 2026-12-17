<?php

declare(strict_types=1);

const PROFILE_SEXES = ['Female', 'Male'];

// SQL aliases and snapshot columns are supplied only by the calling query.
// Older records may predate both the snapshot and the user's profile.
function user_name_sql(string $alias, ?string $snapshot = null): string
{
    $saved = $snapshot ? "NULLIF($snapshot,'')," : '';
    return "COALESCE($saved
        CONCAT(NULLIF(TRIM($alias.first_name),''),' ',NULLIF(TRIM($alias.middle_name),''),' ',NULLIF(TRIM($alias.last_name),'')),
        (SELECT NULLIF(TRIM(employee.full_name),'') FROM employees employee WHERE employee.id=$alias.employee_id),
        $alias.username)";
}

function profile_complete_sql(string $alias): string
{
    return "TRIM($alias.first_name)<>'' AND TRIM($alias.middle_name)<>'' AND TRIM($alias.last_name)<>''
        AND $alias.birthdate>='1000-01-01' AND $alias.birthdate<CURRENT_DATE AND $alias.sex IN ('Female','Male')";
}

function actor_name(int $id): string
{
    $user = current_user();
    if ($user && (int)$user['id'] === $id) return $user['full_name'];
    return (string)scalar('SELECT ' . user_name_sql('u') . ' FROM users u WHERE u.id=?', [$id]);
}

function save_my_profile(array $input): void
{
    $user = require_user(allowIncompleteProfile: true);
    $names = [];
    foreach (['first_name', 'middle_name', 'last_name'] as $key) {
        $name = string_value($input[$key] ?? null, 100, true, $key);
        ensure((bool)preg_match("/^\\p{L}[\\p{L}\\p{M} .’'\\-]*$/uD", $name), 'Enter a valid name.', $key);
        $names[] = preg_replace('/ +/', ' ', $name);
    }
    $birthdate = date_value($input['birthdate'] ?? null, 'birthdate');
    ensure($birthdate >= '1000-01-01' && $birthdate < date('Y-m-d'), 'Enter a birthdate before today.', 'birthdate');
    $sex = choice($input['sex'] ?? '', PROFILE_SEXES, 'sex');
    $id = (int)$user['id'];
    atomic(static function () use ($id, $names, $birthdate, $sex, $user) {
        run_sql('UPDATE users SET first_name=?,middle_name=?,last_name=?,birthdate=?,sex=? WHERE id=? AND is_active=1',
            [...$names, $birthdate, $sex, $id]);
        audit($user['profile_complete'] ? 'PROFILE_UPDATE' : 'PROFILE_COMPLETE', 'users', $id);
    });
}
