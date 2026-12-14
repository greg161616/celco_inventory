<?php

declare(strict_types=1);

require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/catalog_workbook.php';

function employee_workbook_columns(): array
{
    return array_map(static fn ($field) => $field[0], employee_name_fields())
        + ['position' => 'Position', 'department' => 'Department'];
}

function import_employees(array $records): array
{
    return atomic(function () use ($records) {
        $departments = [];
        $created = 0;
        $skipped = [];
        foreach ($records as $line => $record) {
            try {
                ensure($record['first_name'] !== '' && $record['last_name'] !== '', 'Enter a first name and last name.');
                $department = $record['department'];
                ensure($department !== '', 'Enter a department name or code.');
                if (!isset($departments[$department])) {
                    // Serialize imports for each department so simultaneous uploads also see duplicates.
                    $matches = rows('SELECT id FROM departments WHERE is_active=1 AND (code=? OR name=?) ORDER BY id FOR UPDATE',
                        [$department, $department]);
                    ensure((bool) $matches, "No active department matches “$department”.");
                    ensure(count($matches) === 1, "“$department” matches multiple departments. Enter a unique department code.");
                    $departments[$department] = $matches[0]['id'];
                }
                $record['department_id'] = $departments[$department];
                $record['employee_no'] = doc_number('EMP');
                $employee = catalog_data('employees', $record);
                if (scalar('SELECT id FROM employees WHERE department_id=? AND full_name=? LIMIT 1',
                    [$employee['department_id'], $employee['full_name']])) {
                    $skipped[] = $line;
                    continue;
                }
                catalog_save('employees', $employee);
                ++$created;
            } catch (InputError $error) {
                throw new InputError("Row $line: " . $error->getMessage(), 0, $error);
            }
        }
        audit('IMPORT', 'employees', null, ['created' => $created, 'skipped' => count($skipped)]);
        return [$created, $skipped];
    });
}
