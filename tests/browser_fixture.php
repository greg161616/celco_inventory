<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once APP_ROOT . '/includes/requisitions.php';
require_once APP_ROOT . '/includes/counts.php';

$name = getenv('CELCO_QA_USER');
$password = getenv('CELCO_QA_PASSWORD');
ensure(is_string($name) && str_starts_with($name,'browser-') && is_string($password) && strlen($password) >= 24,
    'Run this setup through tests/browser.mjs.');
$outputDir = realpath($argv[1] ?? '');
ensure($outputDir && strcasecmp(dirname($outputDir), realpath(sys_get_temp_dir())) === 0
    && str_starts_with(basename($outputDir), 'celco-browser-'), 'Choose the browser fixture directory.');
$hash = password_hash($password,PASSWORD_DEFAULT);
run_sql("INSERT INTO users(username,password_hash,role_id) SELECT ?,?,id FROM roles WHERE code='ADMIN'", [$name,$hash]);
$actor = inserted_id();
$_SESSION = ['user_id'=>$actor,'credential_version'=>hash('sha256',$hash)];
$tag = substr($name,8);
$category = catalog_save('categories',['name'=>"Browser category $tag"]);
$unit = catalog_save('units',['name'=>'Metres','code'=>$tag]);
$filterCategory = catalog_save('categories', ['name'=>"Filter category $tag"]);
for ($i = 1; $i <= 26; $i++) {
    catalog_save('materials', ['material_code'=>"FILTER-$tag-$i", 'name'=>"Z filter material $i",
        'category_id'=>$filterCategory, 'unit_id'=>$unit, 'is_active'=>0]);
}
$material = catalog_save('materials',['material_code'=>"WIRE-$tag",'name'=>'Insulated wire','category_id'=>$category,'unit_id'=>$unit]);
$warehouse = catalog_save('warehouses',['code'=>$tag,'name'=>"Browser warehouse $tag"]);
$annex = catalog_save('warehouses',['code'=>"A-$tag",'name'=>"Annex $tag"]);
$meter = catalog_save('materials',['material_code'=>"METER-$tag",'name'=>'Test meter','category_id'=>$category,
    'unit_id'=>(int)scalar("SELECT id FROM units WHERE code='PC'"),'is_serialized'=>1]);
$department = catalog_save('departments',['code'=>$tag,'name'=>"Browser department $tag"]);
$receipt = save_document('RECEIPT',['document_date'=>date('Y-m-d')],[
    ['material_id'=>$material,'quantity'=>'100','to_warehouse_id'=>$warehouse],
    ['material_id'=>$meter,'quantity'=>'1','to_warehouse_id'=>$warehouse,'to_condition'=>'DAMAGED','serials'=>["SN-$tag"]],
    ['material_id'=>$material,'quantity'=>'3.125','to_warehouse_id'=>$annex,'to_condition'=>'DAMAGED']
],$actor,doc_number('RECEIPT'));
post_document($receipt,$actor,'RECEIPT');
$serial = (int)scalar('SELECT id FROM material_serials WHERE material_id=? AND serial_number=?', [$meter,"SN-$tag"]);
$request = create_request(['purpose'=>'Field maintenance','warehouse_id'=>$warehouse,'department_id'=>$department],
    [['material_id'=>$material,'quantity'=>'5']], $actor, doc_number('REQ'));
$count = open_count(['warehouse_id'=>$warehouse,'count_date'=>date('Y-m-d')],$actor,doc_number('COUNT'));
$role = (int) scalar("SELECT id FROM roles WHERE code='ADMIN'");
run_sql("INSERT INTO users(username,password_hash,role_id) SELECT ?,?,id FROM roles WHERE code='REQUESTER'", [$name.'-requester',$hash]);

// Exercise the monthly loader with small workbooks in the browser fixture's private directory.
require_once APP_ROOT . '/vendor/autoload.php';
$catalogBook = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$catalogBook->getActiveSheet()->fromArray([
    ['Material code', 'Material name', 'Category', 'Unit code'],
    ['IMPORT-' . $tag, 'Imported test material', 'Browser category ' . $tag, $tag],
]);
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($catalogBook))->save($outputDir . '/materials.xlsx');
$warehouseBook = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$recap = $warehouseBook->getActiveSheet()->setTitle('Recap');
$recap->setCellValue('A2', 'Warehouse recap')->setCellValue('A3', 'As of December 2026');
$recap->fromArray(['Suppliers', 'Opening', 'Purchased', 'MCRT', 'MCT', 'Closing'], null, 'A4');
$recap->setCellValue('A5', 'AS OF DECEMBER 2026')->setCellValue('F5', 1234.56);
$meters = $warehouseBook->createSheet()->setTitle('Meters');
$meters->fromArray(['Meter', 'Purchase reference', 'Serial No.'], null, 'A4');
$meters->fromArray(['QA meter', 'RR-15', 'QA-001'], null, 'A5');
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($warehouseBook))->save($outputDir . '/warehouse.xlsx');

$officeBook = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$office = $officeBook->getActiveSheet()->setTitle('Office');
$office->setCellValue('A2', 'Office supplies')->setCellValue('A3', 'As of December 2026');
$office->setCellValue('A4', 'Material description')->setCellValue('B4', 'Reorder level');
$office->setCellValue('C4', 'Opening')->setCellValue('L4', 'Closing');
foreach (['C5','F5','I5','L5'] as $cell) $office->fromArray(['Quantity','Unit cost','Total cost'], null, $cell);
$office->setCellValue('A6', 'Workbook test item')->setCellValue('B6', 5)->setCellValue('L6', 2.5);
$office->setCellValue('M6', 12.3456)->setCellValue('N6', 30.864);
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($officeBook))->save($outputDir . '/office.xlsx');
echo json_encode(compact('actor','category','filterCategory','unit','material','serial','warehouse','department','receipt','request','count','role'),JSON_THROW_ON_ERROR);
