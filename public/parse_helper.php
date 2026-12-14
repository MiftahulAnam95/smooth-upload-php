<?php
require_once __DIR__.'/row_parser.php';
function jsonLine(array $data): string { return json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n"; }
function streamEvent(array $data): void { echo jsonLine($data); flush(); }
function parseStored(string $dest,string $ext,string $id,string $name,int $size): array {
    global $base;
    $resultPath=$dest.'.parse.json';
    if (is_file($resultPath)) {
        $cached=json_decode((string)file_get_contents($resultPath),true);
        if (is_array($cached)&&isset($cached['attempt'],$cached['total'])) return $cached;
    }
    if (!in_array($ext,['xlsx','csv'],true)) {
        if (!appendLog('INFO','PARSE_SKIPPED',$id,$name,$size,'Format hanya disimpan.')) throw new RuntimeException('Gagal menulis log.');
        return ['status'=>'SKIPPED','total'=>0,'expected'=>0,'success'=>0,'failed'=>0,'complete'=>true,'reason'=>'Parser hanya untuk XLSX dan CSV.'];
    }
    $attempt=bin2hex(random_bytes(8)); $dir=$base.'/results/'.$id.'/'.$attempt;
    if (!mkdir($dir,0750,true)) throw new RuntimeException('Gagal membuat folder hasil.');
    $streams=[];
    try {
        foreach(['success','failed'] as $k) {
            $streams[$k]=fopen($dir.'/'.$k.'.jsonl','xb');
            if (!$streams[$k]) throw new RuntimeException('Gagal membuka hasil parsing.');
        }
        $write=function(string $level,string $event,string $msg) use($id,$name,$size,$attempt) {
            if(!appendLog($level,$event,$id,$name,$size,'ATTEMPT='.$attempt.' | '.$msg)) throw new RuntimeException('Gagal menulis log parsing.');
        };
        $write('INFO','PARSE_STARTED','Format='.$ext);
        $ok=0;$bad=0;$expected=null;$done=false;$reason='';
        $report=function(string $stage='parsing') use(&$ok,&$bad,&$expected,$attempt) {streamEvent(['type'=>'progress','stage'=>$stage,'expected'=>$expected,'total'=>$ok+$bad,'success'=>$ok,'failed'=>$bad,'attempt'=>$attempt]);};
        $setTotal=function(int $n) use(&$expected,$report){$expected=$n;$report();};
        $report('reading');
        $emit=function(string $event,string $sheet,int $row,string $reason,array $header,array $values) use($write,&$ok,&$bad,$streams,$report) {
            $write($event==='ROW_FAILED'?'ERROR':'INFO',$event,'SHEET='.field($sheet).' | ROW='.$row.' | '.$reason);
            if($event==='HEADER_OK') return;
            $key=$event==='ROW_FAILED'?'failed':'success';
            $line=jsonLine(['row'=>$row,'sheet'=>$sheet,'status'=>strtoupper($key),'reason'=>$reason,'headers'=>$header,'values'=>$values]);
            if(fwrite($streams[$key],$line)!==strlen($line)) throw new RuntimeException('Gagal menyimpan detail row.');
            if($key==='success') $ok++; else $bad++;
            if(($ok+$bad)%50===0) $report();
        };
        try {
            if($ext==='csv') {
                $n=0;foreach(csvRows($dest) as $_) {if(++$n>ROW_LIMIT) throw new RuntimeException('Batas row terlampaui.');}
                $setTotal(max(0,$n-1));parseRows('CSV',csvRows($dest),false,$emit);
            } else parseExcel($dest,$emit,$setTotal);
            $done=true;
        } catch(Throwable $e) { $reason=substr($e->getMessage(),0,180); }
        $status=!$done?'FAILED':($bad>0?($ok>0?'PARTIAL':'FAILED'):($ok>0?'SUCCESS':'EMPTY'));
        if(!$done) $write('ERROR','PARSE_FATAL',$reason);
        if($done&&$bad>0&&$ok===0) $reason='Semua row gagal validasi.';
        if($status==='EMPTY') $reason='Header valid, tidak ada row data.';
        $result=['status'=>$status,'total'=>$ok+$bad,'expected'=>$expected,'success'=>$ok,'failed'=>$bad,'complete'=>$done,'reason'=>$reason,'attempt'=>$attempt];
        $write($status==='SUCCESS'?'INFO':($status==='FAILED'?'ERROR':'WARN'),'PARSE_SUMMARY',sprintf('STATUS=%s | TOTAL=%d | SUCCESS=%d | FAILED=%d | COMPLETE=%s',$status,$ok+$bad,$ok,$bad,$done?'YES':'NO'));
        $json=jsonLine($result);
        if(file_put_contents($dir.'/summary.json',$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Gagal menyimpan ringkasan hasil.');
        if($done) { $tmp=$resultPath.'.tmp'; if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)||!rename($tmp,$resultPath)) throw new RuntimeException('Gagal menyimpan cache.'); }
        if($done) $report();return $result;
    } finally {foreach($streams as $f) if(is_resource($f)) fclose($f);}
}
function finishStored(int $http,string $dest,string $ext,string $id,string $name,int $size): never {
    http_response_code($http);header('Content-Type: application/x-ndjson; charset=utf-8');header('X-Accel-Buffering: no');
    @ini_set('zlib.output_compression','0');while(ob_get_level()>0) {if(!@ob_end_flush()) break;}
    // Continue processing on client disconnect where the PHP/server environment permits.
    ignore_user_abort(true);
    streamEvent(['type'=>'stored','id'=>$id,'message'=>'File tersimpan di server.']);
    try { $parse=parseStored($dest,$ext,$id,$name,$size);streamEvent(['type'=>'done','ok'=>true,'parse'=>$parse,'message'=>'File tersimpan di server.']); }
    catch(Throwable $e) {streamEvent(['type'=>'done','ok'=>false,'message'=>'File tersimpan, tetapi parsing/log gagal. Ulangi untuk konfirmasi.']);}
    exit;
}
