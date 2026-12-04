<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once APP_ROOT . '/includes/counts.php';
require_once APP_ROOT . '/includes/admin.php';

$f = inventory_fixture();
$actor = $f['actor'];
$reviewer = $f['reviewer'];
$equipment = $f['equipment'];
$warehouse = $f['a'];
$original = $f['tag'] . '-recorded';
$observed = $f['tag'] . '-observed';

$receipt = inventory_draft($f, 'RECEIPT', [
    inventory_line($equipment, '1', null, $warehouse, ['serials' => [$original]]),
]);
post_document($receipt, $actor);
$count = open_count(['warehouse_id' => $warehouse, 'count_date' => date('Y-m-d')], $actor, doc_number('COUNT'));
$items = [];
foreach (rows('SELECT id,material_id,stock_condition,system_qty FROM stock_count_items WHERE stock_count_id=?', [$count]) as $line) {
    $items[$line['id']] = ['quantity' => $line['system_qty']];
    if ($line['material_id'] == $equipment && $line['stock_condition'] === 'GOOD') {
        $items[$line['id']]['serials'] = $observed;
        $items[$line['id']]['remarks'] = 'One missing serial and one previously unrecorded serial.';
    }
}
record_count_items($count, $actor, $items);
count_transition($count, 'submit', $actor);
$_SESSION['user_id'] = $reviewer;
count_transition($count, 'approve', $reviewer);
assert_serial($equipment, $original, 'DISPOSED', null, null);
assert_serial($equipment, $observed, 'IN_STOCK', $warehouse, 'GOOD');
assert_balance($equipment, $warehouse, '1');
$adjustment = (int) scalar('SELECT adjustment_document_id FROM stock_counts WHERE id=?', [$count]);
checked((int) scalar('SELECT COUNT(*) FROM stock_document_lines WHERE document_id=?', [$adjustment]) === 2,
    'equal counted quantity with changed serial identity records both adjustment lines');
expect_inventory_rejection(fn() => reverse_document($adjustment, $reviewer, 'Physical recount required'),
    'another reviewed count', 'count correction retains its approval history');
assert_reconciled($f);

notify_stock([$f['wire']]);
run_sql("UPDATE notifications SET read_at=NOW() WHERE material_id=? AND type='OUT_OF_STOCK'", [$f['wire']]);
run_sql('UPDATE materials SET name=? WHERE id=?', ['Renamed QA wire', $f['wire']]);
notify_stock([$f['wire']]);
checked((int) scalar("SELECT COUNT(*) FROM notifications WHERE user_id=? AND material_id=? AND type='OUT_OF_STOCK'",
    [$actor, $f['wire']]) === 1, 'read unresolved alert survives a rename without another notification');

$bad = inventory_draft($f, 'ISSUE', [inventory_line($f['wire'], '1', $warehouse, null)]);
// A legacy draft can satisfy the schema's location constraints yet violate issue policy.
run_sql("UPDATE stock_document_lines SET from_condition='DAMAGED' WHERE document_id=?", [$bad]);
expect_inventory_rejection(fn() => post_document($bad, $actor), 'do not agree', 'posting revalidates pre-existing draft direction and condition');
assert_draft_untouched($bad);

$account = 'rate-' . $f['tag'];
for ($i = 0; $i < 8; ++$i) {
    attempt_login($account, 'incorrect');
}
expect_inventory_rejection(fn() => attempt_login($account, 'incorrect'), 'too many', 'failed sign-ins are rate limited across sessions');

db()->beginTransaction();
try {
    $adminRole = scalar("SELECT id FROM roles WHERE code='ADMIN'");
    run_sql('UPDATE users SET is_active=0 WHERE role_id=?', [$adminRole]);
    $password = bin2hex(random_bytes(16));
    $setup = create_initial_admin('setup-' . $f['tag'], $password, 'CLI_ADMIN_SETUP');
    checked(password_verify($password, scalar('SELECT password_hash FROM users WHERE id=?', [$setup])), 'first administrator credentials are hashed');
    expect_inventory_rejection(fn() => create_initial_admin('again-' . $f['tag'], $password), 'already exists', 'initial setup closes after first active administrator');
} finally {
    db()->rollBack();
}

