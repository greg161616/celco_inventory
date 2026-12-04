<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/includes/workbook_reader.php';
require APP_ROOT . '/includes/monthly_workbooks.php';
if ($argc!==3) { fwrite(STDERR,"Usage: php cli/load-monthly-workbooks.php WAREHOUSE.xlsx OFFICE.xlsx\n"); exit(1); }

$temp = null;
try {
    $books=['warehouse'=>read_monthly_book($argv[1],false),'office'=>read_monthly_book($argv[2],true)];
    $periods=[];
    foreach ($books as $book) {
        $hasPeriod = false;
        foreach ($book['sheets'] as $sheet) {
            if ($sheet['period']==='') continue;
            if (!preg_match('/^as of\s+([a-z]+)\s+(\d{4})$/iD',$sheet['period'],$m)) throw new DomainException('Unrecognized reporting month.');
            $date=DateTimeImmutable::createFromFormat('!F Y', $m[1].' '.$m[2]);
            if (!$date) throw new DomainException('Invalid reporting month.');
            $periods[$date->format('Y-m')]=$date->format('F Y');
            $hasPeriod = true;
        }
        if (!$hasPeriod) throw new DomainException('Each workbook needs a reporting month.');
    }
    if (count($periods)!==1 || !in_array('recap',array_column($books['warehouse']['sheets'],'type'),true)) throw new DomainException('Choose a warehouse recap and office workbook for the same month.');
    $id=array_key_first($periods).'-'.substr(hash('sha256',implode('|',array_column($books,'sha256'))),0,16);
    $data=['period'=>reset($periods),'books'=>$books,'analysis'=>monthly_stats($books)];
    $dir=monthly_workbook_dir();
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Cannot create workbook storage.');
    $dest=$dir.'/'.$id.'.php';
    $payload=WORKBOOK_FILE_HEADER.json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if (!is_file($dest) || hash_file('sha256',$dest) !== hash('sha256',$payload)) {
        $temp=$dir.'/.build-'.bin2hex(random_bytes(12)).'.php';
        if (file_put_contents($temp,$payload,LOCK_EX)!==strlen($payload) || !rename($temp,$dest)) throw new RuntimeException('Could not publish workbook snapshot.');
        $temp=null;
    }
    echo $data['period'].' · '.$id.' · '.$data['analysis']['sheets']." sheets loaded\n";
    foreach ($data['analysis']['counts'] as $kind=>$count) echo "$kind: $count\n";
} catch (Throwable $error) {
    if ($temp && is_file($temp)) unlink($temp);
    fwrite(STDERR,$error->getMessage()."\n");
    exit(1);
}
