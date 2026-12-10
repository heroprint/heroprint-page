<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==5)exit(2);
[$script,$root,$private,$stage,$cli]=$argv;
umask(0077);
function stop(string $reason):never{throw new RuntimeException($reason);}
function atomicWrite(string $path,string $data,int $mode):void{
 $tmp=tempnam(dirname($path),'.hp-push-');
 if($tmp===false)stop('TEMP_FAILED');
 try{if(file_put_contents($tmp,$data)!==strlen($data)||!chmod($tmp,$mode)||!rename($tmp,$path))stop('WRITE_FAILED');}finally{if(is_file($tmp))unlink($tmp);}
}
function command(array $args,string $log,?string $stdin=null):int{
 $p=proc_open($args,[0=>['file',$stdin??'/dev/null','r'],1=>['file',$log,'w'],2=>['file',$log.'.err','w']],$pipes);
 return is_resource($p)?proc_close($p):127;
}
try{
 $configPath=$private.'/contact-config.php';
 $config=require $configPath;
 if(!is_array($config))stop('CONFIG_INVALID');
 require $root.'/lib/database.php';
 $db=hp_db($config);
 foreach(['hp_push_devices','hp_push_queue'] as $table)$db->query('SELECT 1 FROM '.$table.' LIMIT 0');
 foreach(['curl','openssl','mbstring','pdo_mysql'] as $ext)if(!extension_loaded($ext))stop('PHP_EXTENSION_MISSING');
 $source=$stage.'/unpacked/push';
 require $source.'/vendor/autoload.php';
 if(!class_exists(\Minishlink\WebPush\WebPush::class))stop('PUSH_LIBRARY_MISSING');
 $public=$config['push_public_key']??'';$secret=$config['push_private_key']??'';
 if(($public==='')!==($secret===''))stop('INCOMPLETE_EXISTING_VAPID');
 if($public===''){
  if((int)$db->query('SELECT COUNT(*) FROM hp_push_devices')->fetchColumn()>0)stop('EXISTING_DEVICES_WITHOUT_KEYS');
  $keys=\Minishlink\WebPush\VAPID::createVapidKeys();
  $config['push_public_key']=$keys['publicKey'];$config['push_private_key']=$keys['privateKey'];
 }
 if(!preg_match('/^[A-Za-z0-9_-]{87}$/D',$config['push_public_key'])||!preg_match('/^[A-Za-z0-9_-]{43}$/D',$config['push_private_key']))stop('VAPID_FORMAT');
 new \Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>'mailto:info@heroprint.de','publicKey'=>$config['push_public_key'],'privateKey'=>$config['push_private_key']]]);
 // Preserve the original config verbatim. Append overrides using a private wrapper instead of reserializing arbitrary settings.
 $original=file_get_contents($configPath);
 if(!is_string($original)||!copy($configPath,$stage.'/contact-config.before.php'))stop('CONFIG_BACKUP_FAILED');
 chmod($stage.'/contact-config.before.php',0600);
 $target=$private.'/push';$old=$stage.'/previous-push';$had=is_dir($target);
 if(is_link($target)||is_file($target))stop('PUSH_PATH_INVALID');
 if($had&&!rename($target,$old))stop('LIBRARY_BACKUP_FAILED');
 try{
  if(!rename($source,$target))stop('LIBRARY_INSTALL_FAILED');
  if($public===''){
   // Keep the entire original PHP file as a sibling; __DIR__ semantics are preserved.
   $base=$private.'/contact-config.pre-push.php';
   if(file_exists($base))stop('CONFIG_BASE_EXISTS');
   atomicWrite($base,$original,0600);
   $wrapper="<?php\n\$config = require __DIR__.'/contact-config.pre-push.php';\n\$config['push_public_key'] = ".var_export($config['push_public_key'],true).";\n\$config['push_private_key'] = ".var_export($config['push_private_key'],true).";\nreturn \$config;\n";
   atomicWrite($configPath,$wrapper,fileperms($configPath)&0777);
  }
  $check=require $configPath;
  if(!hp_push_ready($check))stop('PUSH_NOT_READY');
 }catch(Throwable $e){
  atomicWrite($configPath,$original,fileperms($configPath)&0777);
  if(is_dir($target))rename($target,$stage.'/failed-push');
  if($had)rename($old,$target);
  throw $e;
 }
 echo "HP_PUSH_CONFIG_READY\n";
 // Preserve other jobs, never overwrite a crontab if reading it failed for unknown reasons.
 $cron=$stage.'/crontab.before';
 $rc=command(['crontab','-l'],$cron);
 if($rc!==0){
  $err=(string)@file_get_contents($cron.'.err');
  if(!preg_match('/no crontab for/i',$err)){echo "HP_CRON_MANUAL_REQUIRED\n";exit(3);}
  file_put_contents($cron,'');
 }
 $existing=(string)file_get_contents($cron);
 $lines=preg_split('/\r?\n/',$existing);
 $lines=array_values(array_filter($lines,static fn($l)=>!str_contains($l,'# HEROPRINT_PUSH_MANAGED')));
 foreach($lines as $l)if(!preg_match('/^\s*#/',$l)&&str_contains($l,'push_worker.php')){echo "HP_EXISTING_PUSH_CRON_REVIEW\n";exit(3);}
 // Absolute PHP binary and worker path are escaped. No credentials in crontab.
 if(!str_starts_with($cli,'/')){
  $rc=command(['sh','-c','command -v "$1"','sh',$cli],$stage.'/php-path');
  $cli=trim((string)file_get_contents($stage.'/php-path'));
  if($rc!==0||!str_starts_with($cli,'/'))stop('PHP_PATH_UNKNOWN');
 }
 $line='* * * * * '.escapeshellarg($cli).' '.escapeshellarg($root.'/lib/push_worker.php').' >> '.escapeshellarg($private.'/push-worker.log').' 2>&1 # HEROPRINT_PUSH_MANAGED';
 $new=$stage.'/crontab.new';file_put_contents($new,rtrim(implode("\n",$lines))."\n".$line."\n");
 if(command(['crontab',$new],$stage.'/cron-install')!==0){echo "HP_CRON_MANUAL_REQUIRED\n";exit(3);}
 if(command(['crontab','-l'],$stage.'/cron-verify')!==0||!str_contains((string)file_get_contents($stage.'/cron-verify'),$line)){echo "HP_CRON_VERIFY_FAILED\n";exit(3);}
 echo "HP_CRON_INSTALLED\n";
 // Do not dispatch queued customer notifications during setup.
 echo "HP_PUSH_SETUP_OK\n";
}catch(Throwable $e){echo 'HP_PUSH_SETUP_FAILED '.($e instanceof RuntimeException&&preg_match('/^[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'SERVER_ERROR')."\n";exit(1);}
