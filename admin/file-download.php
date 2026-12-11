<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require dirname(__DIR__).'/lib/file_scan.php';
$id=filter_var(g('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$id){http_response_code(404);exit;}
$q=$db->prepare("SELECT * FROM hp_project_files WHERE id=? AND request_id=? AND status='approved' AND scanned_at IS NOT NULL");$q->execute([$id,g('request')]);$row=$q->fetch();
if(!$row){http_response_code(404);exit;}
try{$path=hp_scan_path($row);}catch(Throwable $e){http_response_code(409);exit('Dateiintegrität nicht bestätigt.');}
header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="download"; filename*=UTF-8\'\''.rawurlencode($row['original_name']));header('Content-Length: '.filesize($path));readfile($path);
