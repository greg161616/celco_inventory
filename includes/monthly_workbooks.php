<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';

const WORKBOOK_FILE_HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";

function monthly_workbook_dir(): string
{
    return APP_ROOT . '/storage/workbooks';
}

function monthly_workbook_ids(): array
{
    $ids = [];
    foreach (glob(monthly_workbook_dir() . '/*.php') ?: [] as $file) {
        $id=basename($file,'.php');
        if (preg_match('/^\d{4}-\d{2}-[a-f0-9]{16}$/D',$id)) $ids[]=$id;
    }
    rsort($ids,SORT_STRING);
    return $ids;
}

function monthly_workbook_data(string $id): array
{
    if (!preg_match('/^\d{4}-\d{2}-[a-f0-9]{16}$/D',$id)) throw new DomainException('Unknown monthly workbook.');
    $file=monthly_workbook_dir().'/'.$id.'.php';
    if (!is_file($file)) throw new DomainException('The selected workbook is unavailable.');
    $raw=file_get_contents($file);
    if ($raw === false || !str_starts_with($raw,WORKBOOK_FILE_HEADER)) throw new RuntimeException('Unreadable workbook snapshot.');
    return json_decode(substr($raw,strlen(WORKBOOK_FILE_HEADER)),true,flags:JSON_THROW_ON_ERROR);
}

function monthly_row_search(array $entry, string $query): bool
{
    if ($query==='') return true;
    foreach ($entry['cells'] as $value) {
        if (mb_stripos($value,$query)!==false) return true;
    }
    return false;
}

function monthly_display_value(string $value, string $field): string
{
    if (!is_numeric($value)) return $value;

    if (in_array($field, ['amount','cost'], true)) return number_format((float)$value, 2);
    $places = 2;
    return rtrim(rtrim(number_format((float)$value, $places), '0'), '.');
}

function monthly_average_cost(array $entry, array $columns): string
{
    $map = array_flip($columns);
    $cells = $entry['cells'];
    $get = static function (string $label) use ($map, $cells): string {
        $column = $map[$label] ?? null;
        return $column === null ? '0' : ($cells[$column] ?? '0');
    };
    $openingQuantity = $get('Opening quantity');
    $purchasedQuantity = $get('Purchased quantity');
    if (bccomp(bcadd($openingQuantity, $purchasedQuantity, 8), '0', 8) <= 0) {
        return '';
    }
    return monthly_display_value(weighted_average_cost(
        $get('Opening amount'),
        $get('Purchased amount'),
        $openingQuantity,
        $purchasedQuantity
    ), 'cost');
}

function monthly_stats(array $books): array
{
    $serials=[];
    $officeNames=[];
    $sheets=0;
    $counts=[];
    $dates=[];
    foreach ($books as $bookKey=>$book) {
        foreach ($book['sheets'] as $sheet) {
            ++$sheets;
            if ($sheet['type']==='stock' && $bookKey==='warehouse') $dates[$sheet['opening_date'].' / '.$sheet['closing_date']]=true;
            foreach ($sheet['rows'] as $n=>$row) {
                $kind=$row['kind'];
                $counts[$kind]=1+($counts[$kind]??0);
                if ($kind==='Serial') {
                    $key=trim($row['cells']['C']);
                    $serials[$key][]= $sheet['name'].' '.$n;
                } elseif ($bookKey==='office' && $kind==='Material') {
                    $key=mb_strtolower(trim($row['cells']['A']));
                    $officeNames[$key][]=$n;
                }
            }
        }
    }
    return ['sheets'=>$sheets,'counts'=>$counts,'warehouse_dates'=>array_keys($dates),
        'duplicate_serials'=>array_filter($serials,static fn($references)=>count($references)>1),
        'duplicate_office_descriptions'=>array_filter($officeNames,static fn($references)=>count($references)>1)];
}

function monthly_source_material(array $snapshot, string $book, int $sheetIndex, int $row): array
{
    $sheet=$snapshot['books'][$book]['sheets'][$sheetIndex] ?? [];
    $entry=$sheet['rows'][$row] ?? [];
    if (($sheet['type']??'')!=='stock' || !in_array($entry['kind']??'',['Material','Supplemental'],true)) {
        throw new DomainException('Choose a material line in the workbook.');
    }
    $values=['name'=>trim($entry['cells']['A']), 'supply_type'=>$book === 'office' ? 'Office Supplies / Spareparts' : 'Field Materials'];
    $col=array_search('Reorder level',$sheet['columns'],true);
    $level=$col === false ? null : ($entry['cells'][$col] ?? null);
    if ($level!==null && preg_match('/^\d+(\.\d{1,3})?$/D',$level)) $values['reorder_level']=$level;
    return $values;
}
