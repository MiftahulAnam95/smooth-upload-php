<?php
declare(strict_types=1);
function excelStatus(): array {
    $required=['ctype','dom','fileinfo','filter','gd','iconv','libxml','mbstring','simplexml','xml','xmlreader','xmlwriter','zip','zlib'];
    $missing=array_values(array_filter($required,static fn($ext)=>!extension_loaded($ext)));
    $autoload=dirname(__DIR__).'/vendor/autoload.php';
    $installed=is_file($autoload);
    $problems=[];
    if(PHP_VERSION_ID<80200) $problems[]='PHP 8.2+ diperlukan';
    if($missing) $problems[]='Aktifkan ekstensi: '.implode(', ',$missing);
    if(!$installed) $problems[]='Jalankan composer install --no-dev di root proyek';
    if(!$problems) {
        try {require_once $autoload; if(!class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class)) $problems[]='Library belum lengkap; jalankan composer install --no-dev';}
        catch(Throwable $e) {$problems[]='Autoload gagal; periksa composer check-platform-reqs --no-dev';}
    }
    return ['ready'=>!$problems,'php'=>PHP_VERSION,'installed'=>$installed,'missing'=>$missing,'message'=>$problems?implode('. ',$problems).'.':'PhpSpreadsheet siap membaca XLSX.'];
}
