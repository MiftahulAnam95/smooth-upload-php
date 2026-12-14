<?php
require __DIR__.'/public/excel_check.php';
$s=excelStatus();
echo 'PHP: '.$s['php'].PHP_EOL.$s['message'].PHP_EOL;
exit($s['ready']?0:1);
