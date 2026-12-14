<?php

declare(strict_types=1);

require_once __DIR__ . '/catalog_workbook.php';

function read_material_upload(array $file, array $columns, array $required = []): array
{
    return read_catalog_upload($file, $columns, $required);
}

function read_material_workbook(string $path, array $columns, array $required = []): array
{
    return read_catalog_workbook($path, $columns, $required);
}

function material_workbook_columns(): array
{
    return [
        'material_code' => 'Material code', 'name' => 'Material name', 'specification' => 'Specifications',
        'category' => 'Category', 'unit' => 'Unit code', 'reorder_level' => 'Minimum stock',
        'is_serialized' => 'Serial tracking', 'is_active' => 'Active', 'supply_type' => 'Supply type',
    ];
}

function material_export_query(): string
{
    return 'SELECT m.material_code,m.name,m.specification,c.name AS category,u.code AS unit,
        m.reorder_level,m.is_serialized,m.is_active,m.supply_type FROM materials m JOIN categories c ON c.id=m.category_id
        JOIN units u ON u.id=m.unit_id ORDER BY m.id';
}

/** Query master data in batches and compare codes using the catalog's actual unique-key collation. */
function material_import_plan(array $input, string $mode): array
{
    choice($mode, ['create','merge']);
    $preview = [];
    $seen = [];
    $fields = array_keys(catalogs()['materials']);
    foreach (array_chunk($input, 100, true) as $chunk) {
        $selects = [];
        $bindings = [];
        foreach ($chunk as $line => $record) {
            $selects[] = 'SELECT ? AS line_no, CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS code,
                CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category, CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS unit';
            array_push($bindings, $line, $record['material_code'] ?? '', $record['category'] ?? '', $record['unit'] ?? '');
        }
        $oldFields = implode(', ', array_map(static fn ($key) => "m.$key AS old_$key", $fields));
        $used = implode(' OR ', array_map(static fn ($table) =>
            "EXISTS(SELECT 1 FROM $table used_row WHERE used_row.material_id=m.id)", [
                'inventory_stocks','material_serials','stock_document_lines','stock_count_items','requisition_items',
            ]));
        $references = rows("SELECT sheet.line_no, HEX(WEIGHT_STRING(sheet.code)) AS code_key,
            c.id AS category_id, c.is_active AS active_category, u.id AS unit_id, m.id AS existing_id, $oldFields,
            ($used) AS material_used FROM (" . implode(' UNION ALL ', $selects) . ') sheet
            LEFT JOIN categories c ON c.name=sheet.category LEFT JOIN units u ON u.code=sheet.unit
            LEFT JOIN materials m ON m.material_code=sheet.code ORDER BY CAST(sheet.line_no AS UNSIGNED)', $bindings);
        foreach ($references as $ref) {
            $line = (int) $ref['line_no'];
            $record = $input[$line];
            $old = [];
            foreach ($fields as $key) {
                $old[$key] = $ref['old_' . $key];
            }
            $entry = ['id' => (int) $ref['existing_id'], 'category_id' => (int) $ref['category_id'],
                'unit_id' => (int) $ref['unit_id'], 'error' => '', 'data' => [], 'action' => ''];
            $entry['version'] = hash('sha256', serialize([$entry['id'],$old,$entry['category_id'],$ref['active_category'],$entry['unit_id']]));
            try {
                ensure(!isset($seen[$ref['code_key']]), 'Material code is repeated in this workbook.');
                $seen[$ref['code_key']] = true;
                ensure($mode === 'merge' || !$entry['id'], 'Material code already exists.');
                ensure($entry['category_id'] > 0, 'Choose an existing category by name.');
                ensure($entry['unit_id'] > 0, 'Choose an existing unit code.');
                $data = [
                    'material_code' => string_value($record['material_code'] ?? '', 50),
                    'name' => string_value($record['name'] ?? '', 150),
                    'specification' => string_value($record['specification'] ?? '', 6000, false),
                    'category_id' => $entry['category_id'], 'unit_id' => $entry['unit_id'],
                    'reorder_level' => decimal_value(($record['reorder_level'] ?? '') === '' ? '0' : $record['reorder_level']),
                    'is_serialized' => (int) choice((string) (($record['is_serialized'] ?? '') === '' ? '0' : $record['is_serialized']), ['0','1']),
                    'is_active' => (int) choice((string) (($record['is_active'] ?? '') === '' ? '1' : $record['is_active']), ['0','1']),
                ];
                if (($record['supply_type'] ?? '') !== '') {
                    ensure(in_array($record['supply_type'], MATERIAL_SUPPLY_TYPES, true), 'Choose Office Supplies / Spareparts or Field Materials for the supply type.');
                    $data['supply_type'] = $record['supply_type'];
                }
                $changed = false;
                foreach ($data as $key => $value) {
                    if ((string) $value !== (string) $old[$key]) {
                        $changed = true;
                    }
                }
                $entry['action'] = $entry['id'] ? ($changed ? 'Update' : 'Unchanged') : 'Create';
                if ($entry['action'] !== 'Unchanged') {
                    ensure((bool) $ref['active_category'], 'An active category is required to save this material.');
                    ensure(
                        !$ref['material_used'] || ($old['unit_id'] == $data['unit_id'] && $old['is_serialized'] == $data['is_serialized']),
                        'Unit and serial tracking are locked after inventory use.'
                    );
                }
                $entry['data'] = $data;
            } catch (InputError $error) {
                $entry['action'] = 'Review';
                $entry['error'] = $error->getMessage();
            }
            $preview[$line] = $entry;
        }
    }
    ksort($preview, SORT_NUMERIC);
    return $preview;
}

/** Rebuild the preview under row locks and perform the entire import in one transaction. */
function commit_material_import(array $input, string $mode, array $expected): array
{
    return atomic(function () use ($input, $mode, $expected) {
        $prior = material_import_plan($input, $mode);
        foreach (['categories' => 'category_id','units' => 'unit_id','materials' => 'id'] as $table => $key) {
            lock_rows($table, array_column($prior, $key));
        }
        $locked = material_import_plan($input, $mode);
        $counts = ['Create' => 0, 'Update' => 0, 'Unchanged' => 0];
        foreach ($locked as $line => $item) {
            ensure($item['error'] === '', "Row $line: " . $item['error']);
            ensure(($expected[$line] ?? '') === $item['version'], "Row $line changed after preview. Upload the workbook again.");
            if ($item['action'] !== 'Unchanged') {
                catalog_save('materials', $item['data'], $item['id'] ?: null);
            }
            ++$counts[$item['action']];
        }
        audit('IMPORT', 'materials', null, ['rows' => count($input),'changes' => $counts]);
        return $counts;
    });
}
