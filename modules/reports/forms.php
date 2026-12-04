<?php
declare(strict_types=1);

require_once dirname(__DIR__,2) . '/config/app.php';
require_permission('reports.view');
require_once APP_ROOT . '/includes/document_forms.php';
require_once APP_ROOT . '/includes/bin_card.php';
require_once APP_ROOT . '/includes/paper_layout.php';

$templates = ['bin-card'=>'Bin Card'] + DOCUMENT_PAPER_TITLES;
$template = choice($_GET['template'] ?? 'bin-card',array_keys($templates));
$format = choice($_GET['format'] ?? 'select',['select','print','pdf']);
if ($format !== 'select') {
    $form = $template === 'bin-card' ? bin_card_template() : document_paper_template($template);
    $form['back'] = 'modules/reports/forms.php?template=' . rawurlencode($template);
    paper_page($form,$format);
}

layout_start('Blank paper forms','reports');
page_link('modules/reports/index.php','Back to reports');
echo '<form method="get" class="panel form-grid">';
field('template','CELCO paper form',$template,'select',$templates,true);
echo '<div><button class="btn btn-primary" name="format" value="print">Print preview</button> ';
echo '<button class="btn btn-outline-primary" name="format" value="pdf">Download PDF</button></div></form>';
layout_end();
