<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
function hp_scheduler_dir():string{return dirname(__DIR__,2).'/heroprint-private/scheduler';}
function hp_scheduler_key():string{
 $key=@file_get_contents(hp_scheduler_dir().'/key');
 return is_string($key)&&preg_match('/^[a-f0-9]{64}$/D',trim($key))?trim($key):'';
}
function hp_scheduler_authorized(string $key,string $header):bool{
 return (bool)preg_match('/^[a-f0-9]{64}$/D',$key)&&strlen($header)===64&&hash_equals($key,$header);
}
function hp_scheduler_write(string $path,string $content):void{
 $tmp=tempnam(dirname($path),'.scheduler-');
 if($tmp===false)throw new RuntimeException('Scheduler storage unavailable');
 try{if(!chmod($tmp,0600)||file_put_contents($tmp,$content)!==strlen($content)||!rename($tmp,$path))throw new RuntimeException('Scheduler write failed');}finally{if(is_file($tmp))unlink($tmp);}
}
// Only an authenticated, CSRF-protected admin action calls this function.
function hp_scheduler_generate_key():void{
 $dir=hp_scheduler_dir();
 if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Scheduler directory unavailable');
 if(is_link($dir)||!chmod($dir,0700))throw new RuntimeException('Scheduler directory invalid');
 $lock=fopen($dir.'/.lock','c');
 if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Scheduler busy');
 try{hp_scheduler_write($dir.'/key',bin2hex(random_bytes(32)));}finally{fclose($lock);}
}
function hp_scheduler_health(PDO $db,array $config):array{
 $state=json_decode((string)@file_get_contents(hp_scheduler_dir().'/state.json'),true);
 $state=is_array($state)?$state:[];
 $last=(int)($state['last_success']??0);
 $configured=hp_scheduler_key()!=='';
 return ['configured'=>$configured,'online'=>$configured&&$last>0&&time()-$last<180&&($state['status']??'')==='ok',
 'last_success'=>$last,'last_attempt'=>(int)($state['last_attempt']??0),'status'=>(string)($state['status']??'never'),
 'push_ready'=>hp_push_ready($config),'imap_available'=>function_exists('imap_open'),
 'imap_enabled'=>is_file(hp_scheduler_dir().'/imap-enabled'),'imap_status'=>(string)($state['imap']??'never'),
 'pending'=>(int)$db->query('SELECT COUNT(*) FROM hp_push_queue')->fetchColumn(),
 'devices'=>(int)$db->query('SELECT COUNT(*) FROM hp_push_devices')->fetchColumn(),
 'sent'=>(int)($state['sent']??0),'retry'=>(int)($state['retry']??0),'dropped'=>(int)($state['dropped']??0)];
}
function hp_scheduler_run(PDO $db,array $config,string $header):int{
 $dir=hp_scheduler_dir();
 $lock=@fopen($dir.'/.lock','c');
 if(!$lock)return 503;
 if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return 204;}
 try{
  // Recheck after obtaining lock, so rotation invalidates an old key immediately.
  if(!hp_scheduler_authorized(hp_scheduler_key(),$header))return 403;
  $previous=json_decode((string)@file_get_contents($dir.'/state.json'),true);
  $previous=is_array($previous)?$previous:[];
  // Bound valid-key requests, including calls from an existing external scheduler.
  if(time()-(int)($previous['last_attempt']??0)<45)return 204;
  $state=['last_attempt'=>time(),'last_success'=>(int)($previous['last_success']??0),'status'=>'running','imap'=>'disabled','sent'=>0,'retry'=>0,'dropped'=>0];
  hp_scheduler_write($dir.'/state.json',json_encode($state,JSON_THROW_ON_ERROR));
  try{
   if(!hp_push_ready($config))throw new RuntimeException('Push unavailable');
   // Process a small batch to stay within HTTP scheduler time limits.
   $counts=hp_push_dispatch($db,$config,3);
   foreach(['sent','retry','dropped'] as $k)$state[$k]=(int)$counts[$k];
   if(is_file($dir.'/imap-enabled')){
    if(!function_exists('imap_open'))$state['imap']='unavailable';
    else{
     try{require_once __DIR__.'/inbound_mail.php';hp_inbound_sync($db,$config);$state['imap']='ok';}
     catch(Throwable $e){$state['imap']='error';error_log('HEROPRINT scheduler IMAP failed: '.get_class($e));}
    }
   }
   if(($config['vt_private_enabled']??false)===true){try{require_once __DIR__.'/file_scan.php';$state['scan']=hp_scan_one($db,$config);}catch(Throwable $e){$state['scan']='error';}}else $state['scan']='disabled';
   $state['last_success']=time();$state['status']='ok';
   hp_scheduler_write($dir.'/state.json',json_encode($state,JSON_THROW_ON_ERROR));
   return 204;
  }catch(Throwable $e){
   $state['status']='error';
   hp_scheduler_write($dir.'/state.json',json_encode($state,JSON_THROW_ON_ERROR));
   error_log('HEROPRINT scheduler failed: '.get_class($e));
   return 503;
  }
 }finally{fclose($lock);}
}
