<?php
// PHP 8.1+. Serve only public/; keep storage/ outside the document root.
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__.'/parse_helper.php';
require_once __DIR__.'/db_sync.php';
const MAX_BYTES = 100 * 1024 * 1024;
const EXTENSIONS = ['xlsx','xls','csv','txt','pdf','docx','doc','zip','png','jpg','jpeg','webp','json'];
$base = dirname(__DIR__) . '/storage'; $uploads = $base . '/uploads'; $logs = $base . '/logs'; $log = $logs . '/upload_log.txt';
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
function respond(int $status, array $data): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE); exit;
}
function clean(string $s): string { return substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', $s) ?? '', 0, 240); }
function field(string $s): string { return json_encode(clean($s), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function appendLog(string $level, string $event, string $id, string $name, int $size, string $message): bool {
    global $log;
    $line = sprintf("[%s] [%s] %s | ID=%s | FILE=%s | SIZE=%d bytes | %s\n", date('Y-m-d H:i:s P'), $level, $event, clean($id), field($name), $size, field($message));
    return @file_put_contents($log, $line, FILE_APPEND | LOCK_EX) === strlen($line);
}
function failUpload(int $code, string $id, string $name, int $size, string $message): never {
    if (!appendLog('ERROR','UPLOAD_FAILED',$id,$name,$size,$message)) respond(500,['ok'=>false,'message'=>'Gagal menulis log server.']);
    respond($code,['ok'=>false,'message'=>$message]);
}
function validId(string $id): bool { return preg_match('/^[a-f0-9]{32}$/D', $id) === 1; }
function tailLog(string $path, int $limit): string {
    $f = @fopen($path,'rb'); if (!$f) throw new RuntimeException('Log tidak dapat dibaca.');
    try {
        if (!flock($f, LOCK_SH)) throw new RuntimeException('Log tidak dapat dikunci.');
        fseek($f,0,SEEK_END); $pos=ftell($f); $buffer='';
        while ($pos>0 && substr_count($buffer,"\n") <= $limit) { $n=min(8192,$pos); $pos-=$n; fseek($f,$pos); $buffer=fread($f,$n).$buffer; }
        return implode("\n",array_slice(explode("\n",rtrim($buffer,"\n")),-$limit));
    } finally { fclose($f); }
}
foreach ([$uploads,$logs] as $dir) if (!is_dir($dir) && !@mkdir($dir,0750,true) && !is_dir($dir)) respond(500,['ok'=>false,'message'=>'Storage tidak tersedia.']);
$action = $_GET['action'] ?? ''; $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($action === 'health' && $method === 'GET') respond(200,['ok'=>true,'excel'=>excelStatus(),'db'=>dbStatus()]);
if ($action === 'db-status' && $method === 'GET') {
    if (($blocked = dbRequestGuard(false)) !== '') respond(403,['ok'=>false,'message'=>$blocked]);
    respond(200,['ok'=>true,'db'=>dbStatus()]);
}
if ($action === 'db-sync' && $method === 'POST') {
    if (($blocked = dbRequestGuard(true)) !== '') respond(403,['ok'=>false,'message'=>$blocked]);
    $raw = file_get_contents('php://input',false,null,0,512); $data = json_decode($raw ?: '',true);
    if (!is_array($data) || !is_string($data['id'] ?? null) || !validId($data['id'])) respond(400,['ok'=>false,'message'=>'Upload ID tidak valid.']);
    $attempt = $data['attempt'] ?? null;
    if (!is_string($attempt) || !preg_match('/^[a-f0-9]{16}$/D',$attempt)) respond(400,['ok'=>false,'message'=>'Attempt parsing tidak valid.']);
    $dir = $base.'/results/'.$data['id'].'/'.$attempt;
    $summary = is_file($dir.'/summary.json') ? json_decode((string)file_get_contents($dir.'/summary.json'),true) : null;
    if (!is_array($summary)) respond(404,['ok'=>false,'message'=>'Hasil parsing belum tersedia untuk disinkronkan.']);
    $info = attemptMeta($dir, $summary, $log);
    if (!is_file($dir.'/meta.json')) @file_put_contents($dir.'/meta.json', json_encode($info, JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE), LOCK_EX);
    $result = dbSync($dir, $info, true);
    respond($result['ok'] === false ? 503 : 200, ['ok'=>$result['ok'] !== false, 'sync'=>$result, 'db'=>dbStatus()]);
}
if ($action === 'results' && $method === 'GET') {
    $id=$_GET['id']??'';$attempt=$_GET['attempt']??'';$kind=$_GET['kind']??'';
    if (!is_string($id)||!validId($id)||!is_string($attempt)||!preg_match('/^[a-f0-9]{16}$/D',$attempt)||!in_array($kind,['success','failed'],true)) respond(400,['ok'=>false,'message'=>'Parameter hasil tidak valid.']);
    $dir=$base.'/results/'.$id.'/'.$attempt;
    $summary=is_file($dir.'/summary.json')?json_decode((string)file_get_contents($dir.'/summary.json'),true):null;
    if(!is_array($summary)) respond(404,['ok'=>false,'message'=>'Hasil belum tersedia.']);
    $limit=filter_var($_GET['limit']??250,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>250]]);
    if($limit===false) respond(400,['ok'=>false,'message'=>'Limit harus 1–250.']);
    $count=(int)$summary[$kind];$pages=max(1,(int)ceil($count/$limit));
    $page=max(1,min($pages,(int)($_GET['page']??1)));
    $offset=isset($_GET['offset'])?filter_var($_GET['offset'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]):($page-1)*$limit;
    if($offset===false) respond(400,['ok'=>false,'message'=>'Offset tidak valid.']);
    $offset=min($offset,$count);$page=(int)floor($offset/$limit)+1;
    $f=fopen($dir.'/'.$kind.'.jsonl','rb'); if(!$f) respond(500,['ok'=>false,'message'=>'Detail hasil tidak dapat dibaca.']);
    $rows=[];$i=0;while(($line=fgets($f))!==false) {if($i++<$offset) continue; $row=json_decode($line,true);if(!is_array($row)) {fclose($f);respond(500,['ok'=>false,'message'=>'Detail hasil rusak.']);} $rows[]=$row;if(count($rows)>=$limit) break;}
    fclose($f);respond(200,['ok'=>true,'rows'=>$rows,'page'=>$page,'pages'=>$pages,'count'=>$count,'offset'=>$offset,'limit'=>$limit]);
}
if ($action === 'logs' && $method === 'GET') {
    try { respond(200,['ok'=>true,'log'=>is_file($log)?tailLog($log,200):'']); }
    catch (Throwable $e) { respond(500,['ok'=>false,'message'=>'Gagal membaca log.']); }
}
if ($action === 'download' && $method === 'GET') {
    $f = is_file($log) ? @fopen($log,'rb') : null;
    if (is_file($log) && !$f) respond(500,['ok'=>false,'message'=>'Log tidak dapat dibaca.']);
    if ($f && !flock($f,LOCK_SH)) respond(500,['ok'=>false,'message'=>'Gagal mengunci log.']);
    header('Content-Type: text/plain; charset=utf-8'); header('Content-Disposition: attachment; filename="upload_log.txt"');
    if ($f) { fpassthru($f); fclose($f); } exit;
}
if ($action === 'reject' && $method === 'POST') {
    $raw = file_get_contents('php://input',false,null,0,4096); $data = json_decode($raw ?: '',true);
    if (!is_array($data) || !is_string($data['id'] ?? null) || !validId($data['id']) || !is_string($data['name'] ?? null) || !is_int($data['size'] ?? null) || $data['size'] < 0 || !is_string($data['reason'] ?? null)) respond(400,['ok'=>false,'message'=>'Data penolakan tidak valid.']);
    if (!appendLog('WARN','CLIENT_REJECTED',$data['id'],$data['name'],$data['size'],$data['reason'])) respond(500,['ok'=>false,'message'=>'Gagal menulis log.']);
    respond(200,['ok'=>true]);
}
if ($action !== 'upload' || $method !== 'POST') respond(404,['ok'=>false,'message'=>'Endpoint tidak ditemukan.']);
$id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '-';
$file = $_FILES['file'] ?? null;
if (!is_array($file) || !is_string($file['name'] ?? null) || !is_int($file['error'] ?? null)) failUpload(400,$id,'-',0,'File tidak diterima. Periksa batas upload server.');
$name = basename(str_replace('\\','/',$file['name'])); $size = (int)($file['size'] ?? 0);
if (!validId($id)) failUpload(400,'-',$name,$size,'Upload ID tidak valid.');
if ($file['error'] !== UPLOAD_ERR_OK) failUpload(400,$id,$name,$size,'PHP upload error: '.$file['error']);
if ($size > MAX_BYTES) failUpload(413,$id,$name,$size,'Ukuran melebihi 100 MB.');
$ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
if (!in_array($ext,EXTENSIONS,true)) failUpload(415,$id,$name,$size,'Ekstensi tidak didukung.');
if (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) failUpload(400,$id,$name,$size,'File upload tidak valid.');
// Stable ID per queue item; serialize retries of the same ID.
$lock = @fopen($uploads.'/.'.$id.'.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) failUpload(500,$id,$name,$size,'Gagal mengunci penyimpanan.');
$dest = $uploads.'/'.$id.'.'.$ext;
if (is_file($dest)) {
    if (filesize($dest) !== $size || hash_file('sha256',$dest) !== hash_file('sha256',$file['tmp_name'])) failUpload(409,$id,$name,$size,'Upload ID sudah digunakan oleh file berbeda.');
    if (!appendLog('INFO','UPLOAD_CONFIRMED',$id,$name,$size,'File sudah tersimpan: '.basename($dest))) respond(500,['ok'=>false,'message'=>'Gagal menulis log konfirmasi.']);
    finishStored(200,$dest,$ext,$id,$name,$size);
}
if (!appendLog('INFO','UPLOAD_RECEIVED',$id,$name,$size,'File diterima oleh server.')) respond(500,['ok'=>false,'message'=>'Gagal menulis log penerimaan.']);
if (!@move_uploaded_file($file['tmp_name'],$dest)) failUpload(500,$id,$name,$size,'Gagal menyimpan file.');
@chmod($dest,0640);
if (!appendLog('INFO','UPLOAD_SUCCESS',$id,$name,$size,'Tersimpan sebagai '.basename($dest))) {
    $removed = @unlink($dest);
    respond(500,['ok'=>false,'message'=>$removed?'Gagal menulis log; penyimpanan dibatalkan.':'Gagal menulis log; status penyimpanan belum pasti. Ulangi untuk konfirmasi.']);
}
finishStored(201,$dest,$ext,$id,$name,$size);
