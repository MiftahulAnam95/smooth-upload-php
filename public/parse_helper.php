<?php
require_once __DIR__.'/row_parser.php';
require_once __DIR__.'/db_sync.php';
function jsonLine(array $data): string { return json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n"; }
function streamEvent(array $data): void { echo jsonLine($data); flush(); }
// Metadata of one parse attempt, needed by the MySQL sync (and to resync older attempts).
function attemptMeta(string $dir, array $summary, string $log): array {
    static $cache = [];
    if (isset($cache[$dir])) return $cache[$dir];
    $info = null;
    if (is_file($dir.'/meta.json')) $info = json_decode((string)file_get_contents($dir.'/meta.json'), true);
    if (!is_array($info)) {
        // Older attempts have no meta.json: recover the file name/size from the upload log.
        $id = basename(dirname($dir)); $name = '-'; $size = 0;
        $lines = @file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            if (!str_contains($line, 'ID='.$id.' ')) continue;
            if (preg_match('/\bUPLOAD_(?:SUCCESS|CONFIRMED)\b/', $line) === 1 && preg_match('/FILE=("(?:[^"\\\\]|\\\\.)*")/', $line, $m) === 1) {
                $decoded = json_decode($m[1], true);
                if (is_string($decoded) && $decoded !== '') $name = $decoded;
            }
            if (preg_match('/\bSIZE=(\d+) bytes\b/', $line, $m) === 1) $size = (int)$m[1];
        }
        $info = [
            'upload_id' => $id,
            'attempt' => basename($dir),
            'file' => $name,
            'size' => $size,
            'ext' => $name !== '-' ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '',
            'status' => (string)($summary['status'] ?? 'UNKNOWN'),
            'total' => (int)($summary['total'] ?? 0),
            'success' => (int)($summary['success'] ?? 0),
            'failed' => (int)($summary['failed'] ?? 0),
            'complete' => (bool)($summary['complete'] ?? false),
            'reason' => (string)($summary['reason'] ?? ''),
            'sheets' => [],
        ];
    }
    return $cache[$dir] = $info;
}
function parseStored(string $dest,string $ext,string $id,string $name,int $size): array {
    global $base;
    $resultPath=$dest.'.parse.json';
    if (is_file($resultPath)) {
        $cached=json_decode((string)file_get_contents($resultPath),true);
        if (is_array($cached)&&isset($cached['attempt'],$cached['total'])) {
            // Same upload retried: keep parsing, but try the MySQL sync again if it failed before.
            $dir=$base.'/results/'.$id.'/'.$cached['attempt'];
            $meta=is_file($dir.'/meta.json')?json_decode((string)file_get_contents($dir.'/meta.json'),true):null;
            if (is_array($meta)) $cached['db']=dbSync($dir,$meta);
            return $cached;
        }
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
        $ok=0;$bad=0;$expected=null;$done=false;$reason='';$sheets=[];
        $report=function(string $stage='parsing') use(&$ok,&$bad,&$expected,$attempt) {streamEvent(['type'=>'progress','stage'=>$stage,'expected'=>$expected,'total'=>$ok+$bad,'success'=>$ok,'failed'=>$bad,'attempt'=>$attempt]);};
        $setTotal=function(int $n) use(&$expected,$report){$expected=$n;$report();};
        $report('reading');
        $emit=function(string $event,string $sheet,int $row,string $reason,array $header,array $values) use($write,&$ok,&$bad,&$sheets,$streams,$report) {
            if($event==='HEADER_OK' && !isset($sheets[$sheet])) $sheets[$sheet]=$header;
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
        $json=jsonLine(['status'=>$status,'total'=>$ok+$bad,'expected'=>$expected,'success'=>$ok,'failed'=>$bad,'complete'=>$done,'reason'=>$reason,'attempt'=>$attempt]);
        if(file_put_contents($dir.'/summary.json',$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Gagal menyimpan ringkasan hasil.');
        $metaData=['upload_id'=>$id,'attempt'=>$attempt,'file'=>$name,'size'=>$size,'ext'=>$ext,'status'=>$status,'total'=>$ok+$bad,'success'=>$ok,'failed'=>$bad,'complete'=>$done,'reason'=>$reason,'sheets'=>$sheets];
        $meta=jsonLine($metaData);
        $metaTmp=$dir.'/meta.json.tmp';
        if(file_put_contents($metaTmp,$meta,LOCK_EX)!==strlen($meta)||!rename($metaTmp,$dir.'/meta.json')) throw new RuntimeException('Gagal menyimpan metadata hasil.');
        if($done) { $tmp=$resultPath.'.tmp'; if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)||!rename($tmp,$resultPath)) throw new RuntimeException('Gagal menyimpan cache.'); }
        // Best effort: SQL errors are reported in the response and the log, never fatal.
        $result['db']=dbSync($dir,$metaData);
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
