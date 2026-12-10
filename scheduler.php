<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit;}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');http_response_code(405);exit;}
require __DIR__.'/lib/scheduler.php';
$header=$_SERVER['HTTP_X_HEROPRINT_SCHEDULER']??'';
if(!is_string($header)||!hp_scheduler_authorized(hp_scheduler_key(),$header)){http_response_code(403);exit;}
try{
 $config=require dirname(__DIR__).'/heroprint-private/contact-config.php';
 require __DIR__.'/lib/database.php';
 $db=hp_db($config);
 http_response_code(hp_scheduler_run($db,$config,$header));
}catch(Throwable $e){error_log('HEROPRINT scheduler endpoint: '.get_class($e));http_response_code(503);}
