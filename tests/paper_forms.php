<?php
declare(strict_types=1);

require __DIR__ . '/inventory.php';
require_once APP_ROOT . '/includes/document_forms.php';
require_once APP_ROOT . '/includes/paper_layout.php';
require_once APP_ROOT . '/includes/paper_report.php';
require_once APP_ROOT . '/includes/bin_card.php';

foreach (['bin-card'=>'Bin Card'] + DOCUMENT_PAPER_TITLES as $key=>$title) {
    $blank = $key === 'bin-card' ? bin_card_template() : document_paper_template($key);
    $pdf = paper_pdf($blank);
    $pages = preg_match_all('~/Type\s*/Page\b~',$pdf);
    checked($blank['title'] === $title && !$blank['rows'] && !array_filter($blank['meta']) && $pages === 1,
        "$title prints as one blank A4 sheet ($pages pages rendered)");
}

$f = inventory_fixture();
$actor = $f['actor'];
$receipt = inventory_draft($f,'RECEIPT',[inventory_line($f['wire'],'10',null,$f['a'],['unit_cost'=>'12.3456'])]);
post_document($receipt,$actor);
$request = create_request(['department_id'=>$f['department'],'warehouse_id'=>$f['a'],'purpose'=>'Replace conductor'],
    [['material_id'=>$f['wire'],'quantity'=>'3']],$actor,doc_number('REQ'));
$issue = inventory_draft($f,'ISSUE',[inventory_line($f['wire'],'3',$f['a'],null,['unit_cost'=>'12.3456'])]);
post_document($issue,$actor);
$return = inventory_draft($f,'RETURN',[inventory_line($f['wire'],'1.25',null,$f['b'],['return_of_line_id'=>inventory_issue_line($f,$issue)])]);
post_document($return,$actor);

foreach (['REQUISITION'=>$request,'RECEIPT'=>$receipt,'ISSUE'=>$issue,'RETURN'=>$return] as $type=>$id) {
    foreach (document_templates($type) as $key=>$title) {
        $form = document_form($type,$id,$key);
        checked($form['title'] === $title && str_contains(paper_html($form), $f['tag']) && count($form['rows']) === 1, "$key paper fields are populated for $type");
    }
}
$form = document_form('RECEIPT',$receipt,'receiving');
checked($form['rows'][0]['delivered'] === '' && $form['rows'][0]['accepted'] === '10', 'receiving distinguishes delivered and accepted quantities');
checked($form['total'] === 'PHP 123.46' && $form['rows'][0]['price'] === '12.3456', 'receipt uses exact unit cost and rounded line extension');
$line = array_key_first($form['line_labels']);
$annotated = document_form('RECEIPT',$receipt,'receiving',['fields'=>['Invoice No.'=>'AB<34>'], 'lines'=>[$line=>['delivered'=>'11.000']]]);
checked($annotated['rows'][0]['delivered'] === '11' && str_contains(paper_html($annotated), 'AB&lt;34&gt;'), 'print-only values safely populate dedicated fields');
checked(document_form('RECEIPT',$receipt,'receiving')['meta']['Invoice No.'] === '', 'supplementary print values are separate from the transaction');
$credit = document_form('RETURN',$return,'credit');
checked($credit['total'] === '' && $credit['rows'][0]['amount'] === '', 'unknown unit price and credit total stay blank');
checked($credit['footer_fields']['Original issuance'] === scalar('SELECT document_no FROM stock_documents WHERE id=?',[$issue]), 'return identifies its original issuance');
$card = bin_card_form($f['wire'],$f['a'],'GOOD');
checked(count($card['rows'])===2 && $card['rows'][0]['receipts']==='10.000' && $card['rows'][1]['issues']==='3.000' && $card['rows'][1]['balance']==='7.000', 'bin card has signed-ledger receipts, issues and location balance');
checked(count(bin_card_form($f['wire'],$f['b'],'GOOD')['rows'])===1 && !bin_card_form($f['wire'],$f['a'],'DAMAGED')['rows'],'bin card keeps warehouses and conditions separate');
$empty = bin_card_form($f['equipment'],null,'GOOD');
checked(!$empty['rows'] && $empty['meta']['Maximum']==='', 'new material has a blank bin card');
reverse_document($return,$actor,'QA paper reversal');
checked(document_form('RETURN',$return,'credit')['status'] === 'REVERSED', 'reversed document prints its effective status');
$form['rows'] = array_fill(0,75,$form['rows'][0]);
$pdf = paper_pdf($form);
checked(str_starts_with($pdf,'%PDF-') && preg_match_all('~/Type\s*/Page\b~',$pdf) >= 2, 'multi-page receiving report renders with Dompdf');

