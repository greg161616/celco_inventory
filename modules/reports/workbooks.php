<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/config/app.php';
$user=require_permission('reports.view');
require_once APP_ROOT.'/includes/monthly_workbooks.php';

$base='modules/reports/workbooks.php';
$ids=monthly_workbook_ids();
if (!$ids) {
    layout_start('Monthly workbooks','reports');
    echo '<p class="panel">No monthly workbooks have been loaded.</p>';
    layout_end();
    exit;
}
$id=choice($_GET['snapshot'] ?? $ids[0],$ids);
$snapshot=monthly_workbook_data($id);
$labels=['warehouse'=>'Warehouse','office'=>'Office supplies'];
$sheets=[];
$options=['overview'=>'Workbook overview','materials'=>'Material lines across both books','meters'=>'Meter serials across both registers'];
foreach ($snapshot['books'] as $bookKey=>$book) {
    foreach ($book['sheets'] as $index=>$sheet) {
        $key=$bookKey.'.'.$index;
        $sheets[$key]=$sheet;
        $options[$key]=$labels[$bookKey].' / '.$sheet['name'];
    }
}
$view=choice($_GET['view'] ?? 'overview',array_keys($options));
$query=string_value($_GET['q'] ?? '',150,false) ?? '';
$line=id_value($_GET['line'] ?? null,false);
$listView = $line === null ? $view : choice($_GET['from'] ?? $view, array_keys($options));
$format=choice($_GET['format'] ?? 'html',['html','print','pdf']);
$url=static fn(array $p) => $base.'?'.http_build_query(['snapshot'=>$id]+$p);
$period=$snapshot['period'];
$stats=$snapshot['analysis'];
$columns=[];
$data=[];
$note='';
$title=$options[$view];
$sheet=$sheets[$view] ?? null;

if ($line!==null) {
    ensure(isset($sheet['rows'][$line]),'Workbook row not found.');
    $entry=$sheet['rows'][$line];
    $title=$sheet['name'].' · row '.$line;
    $columns=['field'=>'Workbook field','value'=>'Saved value'];
    foreach ($sheet['columns'] as $c=>$label) $data[]=['field'=>$label,'value'=>$entry['cells'][$c] ?? ''];
    $note=$options[$view].' · '.$entry['kind'];
} elseif ($view==='overview') {
    $columns=['book'=>'Workbook','sheet'=>'Worksheet','heading'=>'Source heading','rows'=>'Retained rows'];
    foreach ($sheets as $key=>$s) {
        [$bookKey]=explode('.',$key);
        $record=['book'=>$labels[$bookKey],'sheet'=>$s['name'],'heading'=>$s['title'],'rows'=>count($s['rows'])];
        if ($query!=='' && mb_stripos(implode(' ',$record),$query)===false) continue;
        $data[]=$record+['_view'=>$key];
    }
    $note='Source figures are saved workbook values. The warehouse and office schedules use different account numbers.';
} else {
    $selected=$sheet ? [$view=>$sheet] : $sheets;
    $columns = match($sheet['type'] ?? $view) {
        'recap','tickets' => ['row'=>'Row'] + $sheet['columns'],
        'meters' => ['source'=>'Sheet / row','serial'=>'Serial No.','meter'=>'Meter / source group','receipt'=>'Purchase / RR reference','used'=>'Date used','status'=>'Recorded status'],
        default => ['source'=>'Sheet / row','name'=>'Description','opening'=>'Opening qty.','purchased'=>'Purchased','returned'=>'Returned','issued'=>'Issued','closing'=>'Closing qty.','cost'=>'Current average cost','amount'=>'Closing amount'],
    };
    foreach ($selected as $key=>$s) {
        if ($view==='materials' && $s['type']!=='stock' || $view==='meters' && $s['type']!=='meters') continue;
        $map=array_flip($s['columns']);
        foreach ($s['rows'] as $n=>$entry) {
            if ($view==='materials' && !in_array($entry['kind'],['Material','Supplemental'],true)) continue;
            if (!monthly_row_search($entry,$query)) continue;
            $v=$entry['cells'];
            $locator=$s['name'].' / '.$n;
            if ($s['type']==='stock') {
                $record=['source'=>$locator,'name'=>$v['A'] ?? ''];
                foreach (['opening'=>'Opening quantity','purchased'=>'Purchased quantity','returned'=>'Returned quantity','issued'=>'Issued quantity',
                          'closing'=>'Closing quantity','amount'=>'Closing amount'] as $out=>$label) {
                    $value=$v[$map[$label] ?? ''] ?? '';
                    $record[$out]=monthly_display_value($value,$out);
                }
                $record['cost']=monthly_average_cost($entry,$s['columns']);
            } elseif ($s['type']==='meters') {
                $record=['source'=>$locator,'serial'=>$v['C'],'meter'=>$v['A'],'receipt'=>$v['B'],'used'=>$v['D'] ?? '','status'=>$v['G'] ?? ''];
            } else {
                $record=['row'=>$n];
                foreach ($s['columns'] as $c=>$label) $record[$c]=$c==='A' ? ($v[$c] ?? '') : monthly_display_value($v[$c] ?? '','amount');
            }
            $data[]=$record+['_view'=>$key,'_line'=>$n];
        }
    }
    if ($sheet) {
        $bookKey=explode('.',$view)[0];
        $note=$snapshot['books'][$bookKey]['file'].' · '.$sheet['name'];
        if ($sheet['closing_date']!=='') $note.=' · Opening and closing headings: '.$sheet['opening_date'].' / '.$sheet['closing_date'];
    }
}
$params = ['view'=>$view, 'q'=>$query, 'line'=>$line, 'page'=>page_num()];
if ($listView !== $view) $params['from'] = $listView;
$pdfAvailable = count($data) * count($columns) <= 4500;
if ($format!=='html') {
    if ($format === 'pdf') ensure($pdfAvailable, 'Narrow the selection for a PDF, or use browser printing.');
    require_once APP_ROOT.'/includes/paper_report.php';
    $form=paper_report(['title'=>$title.' · '.$period,'columns'=>$columns],$data,[],
        ['generated_by'=>$user['full_name'] ?: $user['username'],'generated_at'=>date('Y-m-d H:i'),'filters'=>$query,'note'=>$note,
         'company'=>setting('company_name'),'address'=>setting('company_address'),'signatories'=>[],'footer'=>setting('report_footer')],$url($params));
    $form['pdf_available'] = $pdfAvailable;
    paper_page($form,$format);
}
layout_start($line ? $title : 'Monthly workbooks','reports');
if ($line===null) {
    echo '<form method="get" class="panel form-grid" data-live-filters>';
    if (count($ids)>1) field('snapshot','Workbook edition',$id,'select',array_combine($ids,$ids),true);
    else echo '<input type="hidden" name="snapshot" value="'.e($id).'">';
    field('view','Worksheet or register',$view,'select',$options,true);
    field('q','Search this selection',$query);
    echo '<div><button class="btn btn-primary">Show records</button></div></form><div data-filter-results>';
    echo '<h2>'.e($title.' · '.$period).'</h2>';
    if ($view==='overview') {
        $office=$snapshot['books']['office']['sheets'][0];
        $recap=current(array_filter($sheets,static fn($s)=>$s['type']==='recap'));
        echo '<section class="panel"><h2>Workbook reconciliation</h2><dl>';
        foreach ($recap['rows'] as $n=>$entry) {
            $v=$entry['cells'];
            if (str_starts_with(strtoupper(trim($v['A']??'')),'AS OF ')) {
                echo '<dt>Warehouse recap · '.e($recap['name']).' F'.(int)$n.'</dt><dd>'.e(monthly_display_value($v['F']??'','amount')).' · source row labelled '.e($v['A']).'</dd>';
            }
        }
        foreach ($office['rows'] as $n=>$entry) if (strtoupper(trim($entry['cells']['A']??''))==='TOTAL ACTUAL INVENTORY') {
            $col=array_search('Closing amount',$office['columns'],true);
            echo '<dt>Office supplies · '.e($office['name'].' '.$col.$n).'</dt><dd>'.e(monthly_display_value($entry['cells'][$col]??'','amount')).'</dd>';
        }
        echo '<dt>Warehouse opening / closing headings</dt><dd>'.e(implode(' · ',$stats['warehouse_dates'])).'</dd>';
        echo '<dt>Meter serial entries</dt><dd>'.(int)($stats['counts']['Serial']??0).' · '.count($stats['duplicate_serials']).' distinct serial numbers appear more than once</dd>';
        echo '<dt>Repeated office descriptions</dt><dd>';
        foreach ($stats['duplicate_office_descriptions'] as $name=>$references) {
            echo e($name).' (rows '.e(implode(', ',$references)).') ';
        }
        echo '</dd></dl></section>';
    }
} else {
    page_link($url(['view'=>$listView,'q'=>$query,'page'=>page_num()]),'Back to results');
    if ($sheet['type']==='stock' && in_array($entry['kind'],['Material','Supplemental'],true) && can('materials.manage') && can('inventory.view')) {
        [$bookKey,$index]=explode('.',$view);
        $matches=rows('SELECT id,material_code FROM materials WHERE name=? ORDER BY material_code',[trim($entry['cells']['A'])]);
        foreach ($matches as $m) dialog_link('modules/materials/index.php?id='.$m['id'],'Catalog record '.$m['material_code']);
        dialog_link('modules/materials/index.php?'.http_build_query(['edit'=>1,'snapshot'=>$id,'source_book'=>$bookKey,'sheet'=>$index,'line'=>$line]),'Add material from row');
    }
    if ($sheet['type']==='meters') {
        $serial=trim($entry['cells']['C']);
        if (isset($stats['duplicate_serials'][$serial])) echo '<p class="alert alert-warning">Repeated serial in '.e(implode(', ',$stats['duplicate_serials'][$serial])).'.</p>';
    }
}
if ($note!=='') echo '<p>'.e($note).'</p>';
dialog_link($url($params+['format'=>'print']),'Print preview');
if ($pdfAvailable) page_link($url($params+['format'=>'pdf']),'PDF');
table_html($columns,array_slice($data,$line ? 0 : (page_num()-1)*25,$line ? null : 25),$line ? null : function ($record) use ($url,$query,$view) {
    if (!isset($record['_line'])) {
        page_link($url(['view'=>$record['_view']]), 'Open');
        return;
    }
    dialog_link($url(['view'=>$record['_view'], 'line'=>$record['_line'], 'from'=>$view, 'q'=>$query, 'page'=>page_num()]), 'Open');
});
if (!$line) {
    pager(count($data));
    echo '</div>';
}
layout_end();
