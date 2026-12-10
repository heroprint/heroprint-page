<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; style-src 'self'; manifest-src 'self'; img-src 'self'; script-src 'self'; worker-src 'self'; connect-src 'self'; frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit('HTTPS erforderlich.');}
session_name('HEROPRINTADMIN');ini_set('session.use_strict_mode','1');session_set_cookie_params(['lifetime'=>0,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_start();
require_once __DIR__.'/components/return-path.php';
if(empty($_SESSION['auth'])||!isset($_SESSION['last'])||time()-$_SESSION['last']>1800){$_SESSION=[];session_regenerate_id(true);$target=($_SERVER['REQUEST_METHOD']??'GET')==='GET'?hp_admin_return_path($_SERVER['REQUEST_URI']??''):'/admin/';header('Location: /admin/?next='.rawurlencode($target),true,303);exit;}
$_SESSION['last']=time();
function h(string|int|float|null $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function p(string $k):string{return is_string($_POST[$k]??null)?trim($_POST[$k]):'';}
function g(string $k):string{return is_string($_GET[$k]??null)?$_GET[$k]:'';}
function token():string{return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';}
function csrf():void{if(!hash_equals($_SESSION['csrf'],p('csrf'))){http_response_code(403);exit('Ungültige Sitzung.');}}
function euro(int $c):string{return number_format($c/100,2,',','.').' €';}
function cents(string $v):int{if(!preg_match('/^\d{1,7}(?:[.,]\d{1,2})?$/D',$v))throw new InvalidArgumentException('Ungültiger Preis.');$a=explode('.',str_replace(',','.',$v));return (int)$a[0]*100+(int)str_pad($a[1]??'',2,'0');}
function redirect(string $url):never{header('Location: '.$url,true,303);exit;}
$config=require dirname(__DIR__,2).'/heroprint-private/contact-config.php';
require dirname(__DIR__).'/lib/database.php';
$db=hp_db($config);
