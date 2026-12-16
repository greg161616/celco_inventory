<?php

declare(strict_types=1);

require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/catalog_workbook.php';

function employee_workbook_columns(): array
{
    return array_map(static fn ($field) => $field[0], employee_name_fields())
        + ['position' => 'Position', 'department' => 'Department'];
}

function employee_heading_aliases(): array
{
    return ['firstname'=>'first_name', 'lastname'=>'last_name', 'm.i.'=>'mi', 'extenstion'=>'extension'];
}

function employee_import_plan(array $records, array $choices = [], bool $lock = false): array
{
    $directory = $names = $codes = [];
    foreach (rows('SELECT id,code,name,is_active FROM departments ORDER BY id' . ($lock ? ' FOR UPDATE' : '')) as $dept) {
        $codes[mb_strtolower($dept['code'])] = true;
        $names[mb_strtolower($dept['name'])] = true;
        if ($dept['is_active']) {
            $directory[$dept['id']] = $dept['code'] . ' · ' . $dept['name'];
        }
    }
    $groups = $keys = $seen = $entries = $new = [];
    $counts = ['Ready'=>0,'Duplicate'=>0,'Needs review'=>0];
    foreach ($records as $line => $record) {
        $label = trim((string)preg_replace('/[\p{Z}\s]+/u', ' ', $record['department']));
        // A blank department must be resolved independently on each row.
        $key = $label === '' ? "blank-$line" : 'name-' . mb_strtolower($label);
        $groupId = $keys[$key] ??= $line;
        if (!isset($groups[$groupId])) {
            $matches = $label === '' ? [] : array_column(rows('SELECT id FROM departments
                WHERE is_active=1 AND (code=? OR name=?) ORDER BY id', [$label, $label]), 'id');
            $manual = count($matches) !== 1;
            $code = null;
            if ($manual && $label !== '' && mb_strlen($label) <= 150 && !isset($names[mb_strtolower($label)])
                && !isset($codes[mb_strtolower($label)]) && !in_array(mb_strtolower($label), ['n/a','none','null','-'], true)) {
                $stem = trim((string)preg_replace('/[^A-Z0-9]+/', '-', strtoupper($label)), '-');
                if ($stem !== '') {
                    $code = substr($stem, 0, 30);
                    for ($i = 2; isset($codes[strtolower($code)]); ++$i) {
                        $code = substr($stem, 0, 25) . '-' . $i;
                    }
                    $codes[strtolower($code)] = true;
                }
            }
            $choice = $manual ? ($choices[$groupId] ?? '') : (string)$matches[0];
            ensure(is_scalar($choice), 'Invalid department choice.');
            $choice = (string)$choice;
            $target = $directory[$choice] ?? '';
            if ($choice === 'new' && $code !== null) {
                $new[$groupId] = ['code'=>$code,'name'=>$label];
                $target = 'New · ' . $code . ' · ' . $label;
            }
            $groups[$groupId] = compact('manual','label','code','choice','target') + ['lines'=>[]];
        }
        $groups[$groupId]['lines'][] = $line;
        $group = $groups[$groupId];
        $status = 'Ready';
        $messages = [];
        $parts = array_map('trim', [$record['first_name'],$record['mi'],$record['last_name'],$record['extension']]);
        $fullName = implode(' ', array_filter($parts, static fn($v) => $v !== ''));
        foreach (employee_name_fields() + ['position'=>['Position','text',150,false]] as $field => $definition) {
            $value = trim($record[$field]);
            if ($value === '' && ($definition[3] ?? true)) $messages[] = $definition[0] . ' is blank.';
            if (mb_strlen($value) > $definition[2]) $messages[] = $definition[0] . ' exceeds ' . $definition[2] . ' characters.';
        }
        if (mb_strlen($fullName) > 150) $messages[] = 'Full name exceeds 150 characters.';
        if ($group['target'] === '') {
            $messages[] = $label === '' ? 'Department is blank.' : 'Select an active department or resolve the workbook label.';
        }
        if ($messages) {
            $status = 'Needs review';
        } else {
            $department = $group['choice'];
            $identity = ($department === 'new' ? "new-$groupId" : $department) . '|' . mb_strtolower($fullName);
            $existing = $department === 'new' ? null : row('SELECT employee_no FROM employees
                WHERE department_id=? AND full_name=? ORDER BY id LIMIT 1', [$department,$fullName]);
            if ($existing || isset($seen[$identity])) {
                $status = 'Duplicate';
                $messages[] = $existing ? 'Already listed as ' . $existing['employee_no'] . '.' : 'Same name and department as row ' . $seen[$identity] . '.';
            } else {
                $seen[$identity] = $line;
            }
        }
        ++$counts[$status];
        $entries[$line] = ['line'=>$line, 'status'=>$status, 'name'=>$fullName, 'group'=>$groupId,
            'target'=>$group['target'], 'reason'=>implode(' ', $messages)];
    }
    $version = hash('sha256', serialize([$groups,$entries]));
    return compact('directory','groups','entries','new','counts','version');
}

function import_employees(array $records, array $choices = [], ?string $version = null): array
{
    return atomic(function () use ($records, $choices, $version) {
        $plan = employee_import_plan($records, $choices, true);
        ensure($version === null || hash_equals($plan['version'], $version),
            'The directory or your selections changed. Update the preview before importing.');
        ensure(!$plan['counts']['Needs review'], 'Resolve every highlighted row before importing.');
        $ids = $skipped = [];
        $created = 0;
        foreach ($plan['new'] as $key => $department) {
            $ids[$key] = catalog_save('departments', $department);
        }
        foreach ($plan['entries'] as $line => $entry) {
            if ($entry['status'] === 'Duplicate') {
                $skipped[] = $line;
                continue;
            }
            $key = $entry['group'];
            $id = $ids[$key] ?? $plan['groups'][$key]['choice'];
            ensure(!scalar('SELECT id FROM employees WHERE department_id=? AND full_name=? LIMIT 1', [$id,$entry['name']]),
                "Row $line matches another employee. Review the workbook before importing.");
            catalog_save('employees', ['employee_no'=>doc_number('EMP'),'department_id'=>$id] + $records[$line]);
            ++$created;
        }
        audit('IMPORT', 'employees', null, ['created'=>$created,'skipped'=>count($skipped),'departments'=>array_values($ids)]);
        return [$created,$skipped];
    });
}
