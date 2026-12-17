<?php

declare(strict_types=1);
function audit(string $action, string $entity, ?int $id = null, array $details = [], ?int $actor = null): void
{
    $actor ??= $_SESSION['user_id'] ?? null;
    $name = user_name_sql('u');
    run_sql("INSERT INTO audit_logs(user_id,actor_name,action,entity_type,entity_id,details,ip_address)
        VALUES(?,(SELECT $name FROM users u WHERE u.id=?),?,?,?,?,?)", [
        $actor,$actor,$action,$entity,$id,$details ? json_encode($details, JSON_THROW_ON_ERROR) : null,$_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

// Called only after access to the individual document has been checked.
function document_activity(string $entity, int $id): void
{
    $name = user_name_sql('u', 'a.actor_name');
    $events = rows("SELECT a.created_at,a.action,$name actor FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id
        WHERE a.entity_type=? AND a.entity_id=? AND a.action<>'COUNT_RECORD' ORDER BY a.id DESC", [$entity,$id]);
    if (!$events) return;
    foreach ($events as $key => $event) {
        $action = $event['action'];
        $events[$key]['action'] = match (true) {
            $action === 'REQUEST_CREATE' => 'Created request',
            $action === 'REQUEST_SUBMIT' => 'Submitted request',
            $action === 'REQUEST_APPROVE' => 'Approved request',
            $action === 'REQUEST_REJECT' => 'Rejected request',
            $action === 'REQUEST_CANCEL' => 'Cancelled request',
            $action === 'COUNT_SNAPSHOT' => 'Started count',
            $action === 'COUNT_SUBMIT' => 'Submitted count',
            $action === 'COUNT_APPROVE' => 'Approved count',
            $action === 'COUNT_RECOUNT' => 'Requested recount',
            $action === 'COUNT_REOPEN' => 'Reopened count',
            $action === 'COUNT_CANCEL' => 'Cancelled count',
            $action === 'CANCEL' => 'Cancelled draft',
            str_starts_with($action, 'DRAFT_') => 'Created draft',
            str_starts_with($action, 'EDIT_POSTED_') => 'Edited posted document',
            str_starts_with($action, 'EDIT_') => 'Edited draft',
            str_starts_with($action, 'POST_') => 'Posted',
            default => ucfirst(strtolower(str_replace('_', ' ', $action))),
        };
    }
    echo '<details class="panel"><summary><strong>Document activity</strong></summary>';
    table_html(['created_at'=>'Time','action'=>'Action','actor'=>'Performed by'], $events);
    echo '</details>';
}
