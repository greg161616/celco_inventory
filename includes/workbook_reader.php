<?php
declare(strict_types=1);

/** Extract saved values from the two CELCO monthly layouts. No Excel formulas are evaluated. */
function workbook_xml(string $xml): DOMDocument
{
    if (stripos($xml,'<!DOCTYPE') !== false) throw new DomainException('Unsupported XML declaration in workbook.');
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) throw new DomainException('Invalid workbook XML.');
    return $doc;
}

function workbook_part(ZipArchive $zip, string $path): string
{
    $stat = $zip->statName($path);
    if (!$stat || $stat['size'] > 16 * 1024 * 1024) throw new DomainException("Missing or oversized workbook part $path.");
    $xml = $zip->getFromName($path);
    if ($xml === false || stripos($xml,'<!DOCTYPE') !== false) throw new DomainException("Cannot read workbook part $path.");
    return $xml;
}

function workbook_rows(ZipArchive $zip, string $part, array $strings): Generator
{
    $reader = XMLReader::XML(workbook_part($zip,$part), null, LIBXML_NONET);
    try {
        $cells = [];
        $row = 0;
        $col = null;
        $type = '';
        while ($reader->read()) {
            $tag = $reader->localName;
            if ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($tag === 'row' && $cells) yield $row => $cells;
                if ($tag === 'c') $col = null;
                continue;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) continue;
            if ($tag === 'row') {
                $row = (int)$reader->getAttribute('r');
                $cells = [];
            } elseif ($tag === 'c') {
                $col = preg_replace('/\d+$/','',(string)$reader->getAttribute('r'));
                $type = $reader->getAttribute('t');
            } elseif ($col !== null && ($tag === 'v' || ($tag === 't' && $type === 'inlineStr'))) {
                $raw = $reader->readString();
                $value = $type === 's' ? ($strings[(int)$raw] ?? '') : $raw;
                if ($type === 'inlineStr') $value = ($cells[$col] ?? '') . $value;
                if (trim($value) !== '') $cells[$col] = $value;
            }
        }
    } finally {
        $reader->close();
    }
}

function workbook_column(int $index): string
{
    $name = '';
    for (; $index > 0; $index = intdiv($index - 1,26)) $name = chr(65 + ($index-1)%26) . $name;
    return $name;
}

function workbook_heading(array $row, string $prefix): ?string
{
    foreach ($row as $key=>$value) if (str_starts_with(strtoupper(trim($value)), $prefix)) return $key;
    return null;
}

function workbook_stock_columns(array $head, array $sub, bool $office): array
{
    $columns = ['A'=>'Material description'];
    if (workbook_heading($head,'REORDER') === 'B') $columns['B'] = 'Reorder level';
    $start = isset($columns['B']) ? 3 : 2;
    $groups = $office ? ['Opening','Purchased','Issued','Closing'] : ['Opening','Purchased','Returned','Issued','Closing'];
    foreach ($groups as $k=>$group) {
        $base = $start + 3*$k;
        $last = $k === count($groups)-1;
        foreach (['quantity','unit cost','amount'] as $offset=>$label) {
            $column = workbook_column($base+$offset);
            if ($last && !$office && $offset === 2) $column = workbook_heading($head,'TOTAL COST');
            if (!$column) throw new DomainException('Missing closing amount heading.');
            if (!$last && strtoupper(trim($sub[$column] ?? '')) !== ['QUANTITY','UNIT COST','TOTAL COST'][$offset]) {
                throw new DomainException("Unrecognized $group column $column.");
            }
            $columns[$column] = "$group $label";
        }
    }
    foreach (['CONDITION'=>'Condition','STATUS'=>'Status','ACTUAL COUNT'=>'Actual count'] as $prefix=>$label) {
        if ($col = workbook_heading($head,$prefix)) $columns[$col] = $label;
    }
    return $columns;
}

function workbook_meter_date(string $value, bool $date1904): string
{
    if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 100000) return $value;
    $epoch = $date1904 ? '1904-01-01' : '1899-12-30';
    return (new DateTimeImmutable($epoch))->modify("+$value days")->format('Y-m-d');
}

function workbook_sheet(Generator $source, string $name, bool $office, bool $date1904): array
{
    $head = [];
    $sub = [];
    $type = '';
    $headRow = 0;
    $columns = [];
    $title = '';
    $period = '';
    $rows = [];
    $batch = $receipt = $note = '';
    $footer = false;
    $ticketHeads = [];
    foreach ($source as $n=>$cells) {
        $a = trim($cells['A'] ?? '');
        $upper = strtoupper($a);
        if (!$type) {
            if ($n === 2 || ($n === 3 && str_contains($upper,'MONITORING'))) $title = $a;
            if (stripos($a,'as of ')===0) $period = $a;
            $type = match ($upper) {
                'MATERIAL DESCRIPTION'=>'stock', 'METER'=>'meters', 'SUPPLIERS'=>'recap', 'MCT NO.'=>'tickets', default=>'',
            };
            if (!$type) continue;
            $headRow = $n;
            $head = $cells;
            if ($type === 'recap') $columns = ['A'=>'Source group','B'=>trim($head['B']),'C'=>'Purchased','D'=>'MCRT','E'=>'MCT','F'=>trim($head['F']),'H'=>'Comparison (H)','J'=>'Difference (J)'];
            if ($type === 'tickets') $columns = array_intersect_key($head,array_flip(range('A','S')));
            if ($type === 'meters') $columns = ['A'=>'Meter / source group','B'=>'Purchase / RR reference','C'=>'Serial No.','D'=>'Date used','E'=>'Consumer','F'=>'Withdrawn by','G'=>'Status','note'=>'Batch note'];
            continue;
        }
        if ($type === 'stock' && $n === $headRow+1) {
            $sub = $cells;
            $columns = workbook_stock_columns($head,$sub,$office);
            $ticketHeads = array_filter(array_diff_key($sub,$columns), static fn($value) => preg_match('/^\d+$/D',trim($value)));
            continue;
        }
        if ($type === 'meters') {
            $b = trim($cells['B'] ?? '');
            if ($a !== '') { $batch=$a; $receipt=''; $note=''; }
            if ($b !== '') {
                if (preg_match('/RR|\d[\/.-]\d|september|october|november|december/i',$b)) { $receipt=$b; $note=''; }
                else $note=$b;
            }
            if (trim($cells['C'] ?? '') === '') continue;
            $data = array_intersect_key($cells,$columns);
            $data['A']=$batch;
            $data['B']=$receipt;
            $data['note']=$note;
            if (isset($data['D'])) $data['D']=workbook_meter_date($data['D'],$date1904);
            $rows[$n]=['kind'=>'Serial','cells'=>$data];
            continue;
        }
        if (str_starts_with($upper,'PREPARED BY')) break;
        $data = array_intersect_key($cells,$columns);
        if ($type === 'stock') {
            $opening = array_search('Opening quantity',$columns,true);
            $closing = array_search('Closing quantity',$columns,true);
            if ($a === '') {
                // Ignore formula-filled blank template lines, retain a real unlabelled balance.
                if (!is_numeric($data[$opening] ?? null) && !is_numeric($data[$closing] ?? null)) continue;
                if ((float)($data[$opening] ?? 0) == 0 && (float)($data[$closing] ?? 0) == 0) continue;
            }
            if (preg_match('/^(TOTAL\b|PER TB\b|VARIANCE\b)/',$upper)) {
                $kind='Control';
                $footer=true;
            } elseif ($a !== '' && (is_numeric($data[$opening] ?? null) || is_numeric($data[$closing] ?? null))) {
                $kind = $footer ? 'Supplemental' : 'Material';
                if (preg_match('/^(?:(?:S\/?N|S#|SN#)\s*[:#-]?|\d[\d-]{5,}$|[A-Z]{1,5}[-\d][\d-]{5,}$)/i',$a)) $kind='Identifier';
            } else $kind='Note';
            $tickets = [];
            foreach (array_intersect_key($cells,$ticketHeads) as $col=>$v) {
                if (!is_numeric($v) || (float)$v != 0) $tickets[] = $ticketHeads[$col] . ' (' . $col . ') ' . $v;
            }
            if ($tickets) $data['refs']=implode(', ',$tickets);
        } else {
            if (!$data) continue;
            $kind = $type === 'tickets' && ctype_digit($a) ? 'Ticket' : 'Control';
        }
        $rows[$n]=['kind'=>$kind,'cells'=>$data];
    }
    if (!$type || !$columns) throw new DomainException("Unrecognized layout in $name.");
    $openingDate = $closingDate = '';
    if ($type === 'stock') {
        $openingDate=trim($head[array_search('Opening quantity',$columns,true)] ?? '');
        $end=array_search('Closing quantity',$columns,true);
        $closingDate=trim($office ? $head[$end] : ($sub[$end] ?? ''));
        $columns['refs']='Entered ticket quantities';
    }
    return ['name'=>$name,'type'=>$type,'title'=>$title,'period'=>$period,'opening_date'=>$openingDate,'closing_date'=>$closingDate,'columns'=>$columns,'rows'=>$rows];
}

function read_monthly_book(string $path, bool $office): array
{
    $zip = new ZipArchive();
    if (!is_file($path) || filesize($path)>16*1024*1024 || $zip->open($path,ZipArchive::RDONLY)!==true) throw new DomainException('Choose a readable monthly XLSX workbook.');
    try {
        $book=workbook_xml(workbook_part($zip,'xl/workbook.xml'));
        $rels=workbook_xml(workbook_part($zip,'xl/_rels/workbook.xml.rels'));
        $targets=[];
        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            if ($rel->getAttribute('TargetMode') !== 'External') $targets[$rel->getAttribute('Id')]=$rel->getAttribute('Target');
        }
        $strings=[];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach (workbook_xml(workbook_part($zip,'xl/sharedStrings.xml'))->getElementsByTagName('si') as $item) {
                $strings[]=implode('',array_map(static fn($t)=>$t->textContent,iterator_to_array($item->getElementsByTagName('t'))));
            }
        }
        $date1904 = in_array($book->getElementsByTagName('workbookPr')->item(0)?->getAttribute('date1904'),['1','true'],true);
        $sheets=[];
        foreach ($book->getElementsByTagName('sheet') as $sheet) {
            $target=$targets[$sheet->getAttribute('r:id')] ?? '';
            $part=str_starts_with($target,'/') ? substr($target,1) : 'xl/'.$target;
            if (!preg_match('~^xl/worksheets/[\w.-]+\.xml$~D',$part)) throw new DomainException('Invalid worksheet path.');
            $sheets[]=workbook_sheet(workbook_rows($zip,$part,$strings),$sheet->getAttribute('name'),$office,$date1904);
        }
        if (!$sheets || ($office && (count($sheets)!==1 || $sheets[0]['type']!=='stock'))) throw new DomainException('Unexpected monthly workbook structure.');
        return ['file'=>basename($path),'sha256'=>hash_file('sha256',$path),'sheets'=>$sheets];
    } finally { $zip->close(); }
}
