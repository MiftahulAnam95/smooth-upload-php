<?php
declare(strict_types=1);
require_once __DIR__.'/excel_check.php';
const ROW_LIMIT = 250001;
const COLUMN_LIMIT = 1024;
function blankCell(mixed $v): bool { return $v === null || (is_string($v) && trim($v)===''); }
function trimCells(array $v): array { while ($v && blankCell($v[count($v)-1])) array_pop($v); return $v; }
function parseRows(string $sheet, iterable $rows, bool $excel, callable $emit): void {
    $header=null;
    foreach ($rows as [$n,$values,$errors]) {
        if ($n>ROW_LIMIT) throw new RuntimeException('Batas row terlampaui.');
        if ($header===null) {
            $header=$excel?trimCells($values):$values;
            $names=array_map(static function($v) { $s=trim((string)$v); return function_exists('mb_strtolower')?mb_strtolower($s,'UTF-8'):strtolower($s); },$header);
            if (!$header || count($header)>COLUMN_LIMIT || in_array('', $names,true) || count(array_unique($names))!==count($names) || $errors) throw new RuntimeException('Header kosong, duplikat, terlalu lebar atau invalid pada sheet '.$sheet);
            $emit('HEADER_OK',$sheet,$n,count($header).' kolom',$header,[]); continue;
        }
        $actual=count($excel?trimCells($values):$values); $expected=count($header);
        $reason=match(true) {
            count($values)>COLUMN_LIMIT => 'COLUMN_LIMIT: terlalu banyak kolom',
            !array_filter($values,static fn($v)=>!blankCell($v)) => 'EMPTY_ROW: baris kosong',
            $excel?$actual>$expected:$actual!==$expected => "COLUMN_MISMATCH: expected=$expected, actual=$actual",
            (bool)$errors => 'CELL_ERROR: '.implode(',',array_slice($errors,0,20)),
            default => ''
        };
        $emit($reason?'ROW_FAILED':'ROW_SUCCESS',$sheet,$n,$reason?:'Parsed & basic validation passed',$header,$values);
    }
    if ($header===null) throw new RuntimeException('Header tidak ditemukan pada '.$sheet);
}
function csvRows(string $path): Generator {
    $f=fopen($path,'rb'); if (!$f) throw new RuntimeException('CSV tidak bisa dibaca.');
    try {
        $bom=fread($f,3); $offset=$bom==="\xEF\xBB\xBF"?3:0; $delim=','; $max=0;
        foreach ([',',';',"\t"] as $d) { fseek($f,$offset); $v=fgetcsv($f,0,$d,'"',''); $c=is_array($v)?count($v):0; if ($c>$max) { $max=$c; $delim=$d; } }
        fseek($f,$offset); $n=0;
        while (($v=fgetcsv($f,0,$delim,'"',''))!==false) {
            $errors=[]; foreach ($v as $i=>$cell) if (is_string($cell) && !preg_match('//u',$cell)) $errors[]='INVALID_UTF8@'.($i+1);
            yield [++$n,$v,$errors];
        }
        if (!feof($f)) throw new RuntimeException('CSV berhenti sebelum EOF.');
    } finally { fclose($f); }
}
function parseExcel(string $path, callable $emit, callable $setTotal): void {
    $status=excelStatus();
    if (!$status['ready']) throw new RuntimeException($status['message']);
    $zip=new ZipArchive(); if ($zip->open($path)!==true) throw new RuntimeException('XLSX tidak valid.');
    try { $bytes=0; for($i=0;$i<$zip->numFiles;$i++) { $stat=$zip->statIndex($i); if ($stat===false) throw new RuntimeException('ZIP tidak dapat dibaca.'); $bytes+=$stat['size']; if($bytes>128*1024*1024) throw new RuntimeException('Batas dekompresi XLSX 128 MiB terlampaui.'); } } finally { $zip->close(); }
    $reader=new \PhpOffice\PhpSpreadsheet\Reader\Xlsx(); $reader->setReadDataOnly(true);
    $info=$reader->listWorksheetInfo($path); $cells=0;
    foreach($info as $s) { $cells+=(int)$s['totalRows']*(int)$s['totalColumns']; if($s['totalRows']>ROW_LIMIT || $s['totalColumns']>COLUMN_LIMIT || $cells>500000) throw new RuntimeException('Batas 500.000 posisi cell workbook / row / kolom terlampaui.'); }
    $book=$reader->load($path);
    try {
        $total=0; foreach($book->getWorksheetIterator() as $ws) $total+=max(0,$ws->getHighestDataRow()-1);
        $setTotal($total);
        foreach($book->getWorksheetIterator() as $sheet) {
            $height=$sheet->getHighestDataRow(); $width=\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            if($height>ROW_LIMIT || $width>COLUMN_LIMIT || $height*$width>500000) throw new RuntimeException('Dimensi sheet melebihi batas.');
            $rows=(static function() use($sheet,$height,$width) {
                for($r=1;$r<=$height;$r++) {
                    $v=[];$errors=[];
                    for($c=1;$c<=$width;$c++) {
                        $addr=\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c).$r;
                        if (!$sheet->cellExists($addr)) { $v[]=null; continue; }
                        $cell=$sheet->getCell($addr); $v[]=$cell->getValue();
                        if($cell->getDataType()===\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_ERROR) $errors[]=$c;
                    }
                    yield [$r,$v,$errors];
                }
            })();
            parseRows($sheet->getTitle(),$rows,true,$emit);
        }
    } finally { $book->disconnectWorksheets(); }
}
