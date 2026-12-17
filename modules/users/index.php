<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('users.manage');
require_once APP_ROOT . '/includes/admin.php';
$section = choice($_GET['section'] ?? 'users', ['users','roles']);
$base = $section === 'roles' ? 'modules/users/index.php?section=roles' : 'modules/users/index.php';
$id = id_value($_GET['id'] ?? null, false);
if ($section === 'roles') {
    post_action(fn () => $base . '&id=' . save_role($_POST, $id), $base . ($id ? '&id=' . $id : '&new=1'));
} else {
    post_action(fn () => $base . '?id=' . save_account($_POST, $id), $base . ($id ? '?id=' . $id : '?new=1'));
}
layout_start('Users & Roles', 'users');
echo '<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="User administration sections">';
page_link('modules/users/index.php', 'User accounts', $section === 'users' ? 'btn btn-primary' : 'btn btn-outline-primary');
page_link('modules/users/index.php?section=roles', 'Roles and permissions', $section === 'roles' ? 'btn btn-primary' : 'btn btn-outline-primary');
echo '</nav>';
if ($section === 'roles') {
    if ($id || isset($_GET['new'])) {
        $r = $id ? row('SELECT code,name,description FROM roles WHERE id=?', [$id]) : [];
        ensure(!$id || $r, 'Role not found.');
        $grants = $id ? array_column(rows('SELECT permission_id FROM role_permissions WHERE role_id=?', [$id]), 'permission_id') : [];
        page_link($base, 'All roles');
        echo '<form method="post" class="panel">' . csrf_field() . '<div class="form-grid">';
        if (!$id) {
            field('code', 'Role code', '', 'text', [], true);
        }
        field('name', 'Role name', $r['name'] ?? '', 'text', [], true);
        field('description', 'Description', $r['description'] ?? '');
        $permGroups = [
            'Inventory'    => ['inventory.view','stock.receive','stock.issue','stock.return','stock.transfer','stock.adjust','stock.dispose','stock.reverse','stock_count.manage','stock_count.approve'],
            'Requisitions' => ['requisition.create','requisition.approve'],
            'Directories'  => ['materials.manage'],
            'Reports'      => ['reports.view','audit.view'],
            'Management'   => ['users.manage','settings.manage','dashboard.view'],
        ];
        $permByCode = array_column(rows('SELECT id,code,description FROM permissions ORDER BY code'), null, 'code');
        echo '</div><fieldset class="perm-groups"><legend>Granted permissions</legend>';
        foreach ($permGroups as $groupName => $codes) {
            echo '<details class="perm-group" open><summary><strong>' . e($groupName) . '</strong></summary><div class="form-grid">';
            foreach ($codes as $code) {
                if (!isset($permByCode[$code])) continue;
                $p = $permByCode[$code];
                echo '<label><input type="checkbox" name="grants[]" value="' . e($p['id']) . '" ' . (in_array($p['id'], $grants) ? 'checked' : '') . '> ' . e($p['description'] ?: $p['code']) . '</label>';
            }
            echo '</div></details>';
        }
        // Any permissions not in the groups
        $grouped = array_merge(...array_values($permGroups));
        $remaining = array_filter($permByCode, fn ($p) => !in_array($p['code'], $grouped));
        if ($remaining) {
            echo '<details class="perm-group" open><summary><strong>Other</strong></summary><div class="form-grid">';
            foreach ($remaining as $p) {
                echo '<label><input type="checkbox" name="grants[]" value="' . e($p['id']) . '" ' . (in_array($p['id'], $grants) ? 'checked' : '') . '> ' . e($p['description'] ?: $p['code']) . '</label>';
            }
            echo '</div></details>';
        }
        echo '</fieldset>';
        button_action('save', 'Save role', true);
        echo '</form>';
    } else {
        echo '<div class="list-actions">';
        dialog_link($base . '&new=1', 'New role', 'btn btn-primary');
        echo '</div>';
        table_html(['code' => 'Code','name' => 'Role','description' => 'Description','members' => 'Accounts'], rows('SELECT r.id,r.code,r.name,r.description,(SELECT COUNT(*) FROM users u WHERE u.role_id=r.id) members FROM roles r ORDER BY r.name,r.code' . page_limit()), fn ($r) => dialog_link($base . '&id=' . $r['id'],'Permissions'));
        pager((int)scalar('SELECT COUNT(*) FROM roles'));
    }
} elseif ($id || isset($_GET['new'])) {
    $r = $id ? row('SELECT id,username,role_id,employee_id,is_active,email,last_login_at FROM users WHERE id=?', [$id]) : [];
    ensure(!$id || $r, 'Account not found.');
    page_link($base, 'All accounts');
    echo '<form class="panel" method="post">' . csrf_field() . '<div class="form-grid">';
    field('username', 'Username', $r['username'] ?? '', 'text', [], true);
    field('email', 'Email', $r['email'] ?? '', 'email');
    field('employee_id', 'Assigned employee', $r['employee_id'] ?? '', 'select', options_for('employees'));
    field('role_id', 'Role', $r['role_id'] ?? '', 'select', options_for('roles'), true);
    field('is_active', 'Account status', $r['is_active'] ?? 1, 'select', [1 => 'Active',0 => 'Inactive'], true);
    $passwordLabel = ($id ? 'Reset password (optional, ' : 'Initial password (') . 'at least ' . MIN_PASSWORD_CHARACTERS . ' characters)';
    field('password', $passwordLabel, '', 'password', [], !$id, MIN_PASSWORD_CHARACTERS);
    echo '</div>';
    if (!$id) echo '<p>The account holder will complete their personal profile at first sign-in.</p>';
    button_action('save', 'Save account', true);
    echo '</form>';
    if ($id) {
        echo '<h2>Recent activity</h2>';
        table_html(['created_at' => 'Time','action' => 'Action','entity_type' => 'Entity'], rows('SELECT created_at,action,entity_type FROM audit_logs WHERE user_id=? ORDER BY id DESC LIMIT 20', [$id]));
    }
} else {
    echo '<div class="list-actions">';
    dialog_link($base . '?new=1', 'New account', 'btn btn-primary');
    echo '</div>';
    echo '<form class="panel" method="get" data-live-filters>';
    field('q', 'Search accounts', $_GET['q'] ?? '');
    echo '<button class="btn btn-light">Search</button></form><div data-filter-results>';
    $q = '%' . string_value($_GET['q'] ?? '', 80, false) . '%';
    $name = user_name_sql('u');
    $complete = profile_complete_sql('u');
    $filter = " FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN employees e ON e.id=u.employee_id
        WHERE u.username LIKE ? OR $name LIKE ? OR e.full_name LIKE ?";
    $userRows = rows("SELECT u.id,u.username,$name AS name,r.name role,e.full_name employee,
        IF($complete,'Complete','Pending') profile,IF(u.is_active,'Active','Inactive') active,last_login_at"
        . $filter . ' ORDER BY u.username' . page_limit(), [$q,$q,$q]);
    table_html(
        ['username' => 'Username', 'name'=>'Name', 'profile'=>'Profile', 'role' => 'Role', 'employee' => 'Employee', 'active' => 'Status', 'last_login_at' => 'Last sign-in'],
        $userRows,
        fn ($r) => dialog_link($base . '?id=' . $r['id'], 'Manage')
    );
    pager((int)scalar('SELECT COUNT(*)' . $filter,[$q,$q,$q]));
    echo '</div>';
}
layout_end();
