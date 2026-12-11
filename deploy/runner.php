<?php
declare(strict_types=1);
// CLI only. Never deploy this file into the document root.
if(PHP_SAPI!=='cli'||$argc!==5)exit(2);
[$script,$mode,$root,$private,$stage]=$argv;
umask(0077);
function fail(string $s):never{throw new RuntimeException($s);}
function runDump(array $config,string $file):void{
 $bin=null;
 foreach(['/usr/bin/mariadb-dump','/usr/bin/mysqldump','/usr/local/bin/mariadb-dump','/usr/local/bin/mysqldump'] as $candidate)if(is_executable($candidate)){$bin=$candidate;break;}
 if(!$bin){
  foreach(['mariadb-dump','mysqldump'] as $name){
   $proc=proc_open(['sh','-c','command -v "$1"','sh',$name],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
   if(!is_resource($proc))continue;
   $candidate=trim(stream_get_contents($pipes[1]));fclose($pipes[1]);
   if(proc_close($proc)===0&&str_starts_with($candidate,'/')&&is_executable($candidate)){$bin=$candidate;break;}
  }
 }
 if(!$bin)fail('DB_DUMP_UNAVAILABLE');
 $opts=dirname($file).'/.db-options';
 $escape=static function(string $value):string{
  if(str_contains($value,"\0")||str_contains($value,"\n")||str_contains($value,"\r"))fail('DB_OPTION_INVALID');
  return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';
 };
 $data="[client]\n";
 foreach(['host'=>'db_host','user'=>'db_user','password'=>'db_password'] as $k=>$v)$data.=$k.'='.$escape((string)$config[$v])."\n";
 $data.='port='.(int)($config['db_port']??3306)."\n";
 if(file_put_contents($opts,$data)===false)fail('DB_OPTIONS_WRITE');
 chmod($opts,0600);
 try{
  $cmd=[$bin,'--defaults-extra-file='.$opts,'--single-transaction','--quick','--skip-lock-tables','--no-tablespaces','--hex-blob','--',$config['db_name']];
  $proc=proc_open($cmd,[0=>['file','/dev/null','r'],1=>['file',$file,'w'],2=>['file',dirname($file).'/dump-error.log','w']],$pipes);
  if(!is_resource($proc)||proc_close($proc)!==0||!is_file($file)||filesize($file)<100)fail('DB_BACKUP_FAILED');
  chmod($file,0600);
 }finally{@unlink($opts);}
}
function copyAtomic(string $src,string $dest):void{
 $parent=dirname($dest);
 if(!is_dir($parent)&&!mkdir($parent,0755,true))fail('MKDIR_FAILED');
 $tmp=tempnam($parent,'.hp-deploy-');
 if($tmp===false)fail('TEMP_FAILED');
 try{if(!copy($src,$tmp)||!chmod($tmp,0644)||!rename($tmp,$dest))fail('COPY_FAILED');}finally{if(is_file($tmp))unlink($tmp);}
}
function validPath(string $p):bool{
 return (bool)preg_match('~^(?:(?:admin|lib|angebot|auftrag|vendor|assets)/[A-Za-z0-9_./-]+|index\.html|app\.js|styles\.css|contact\.php|scheduler\.php)$~D',$p)&&!in_array('..',explode('/',$p),true)&&!in_array('.',explode('/',$p),true);
}
function safeTarget(string $root,string $p):string{
 if(!validPath($p))fail('UNSAFE_PATH');
 $path=$root;
 foreach(explode('/',$p) as $part){$path.='/'.$part;if(is_link($path))fail('SYMLINK_TARGET');}
 return $path;
}
function restoreFiles(string $root,string $stage):void{
 $manifest=json_decode(file_get_contents($stage.'/files.json'),true,512,JSON_THROW_ON_ERROR);
 foreach($manifest as $p=>$existed){
  $target=safeTarget($root,$p);
  if($existed)copyAtomic($stage.'/backup/files/'.$p,$target);
  elseif(is_file($target)&&!unlink($target))fail('ROLLBACK_REMOVE_FAILED');
 }
}
try{
 if(!is_dir($root)||!is_dir($private)||!is_dir($stage)||realpath($private)!==realpath(dirname($root).'/heroprint-private'))fail('ROOT_INVALID');
 if($mode==='rollback'){
  // Roll back only the currently deployed release; no rollback over a newer release.
  if(trim((string)@file_get_contents($private.'/deploy/current'))!==basename($stage))fail('NOT_CURRENT_RELEASE');
  if(!is_file($stage.'/files.json'))fail('BACKUP_MISSING');
  restoreFiles($root,$stage);
  $previous=trim((string)@file_get_contents($stage.'/previous-release'));
  file_put_contents($private.'/deploy/current',$previous);
  echo "HP_ROLLBACK_OK\n";exit;
 }
 if($mode!=='install'||is_file($stage.'/files.json'))fail('INVALID_INSTALL');
 $config=require $private.'/contact-config.php';
 require $root.'/lib/database.php';
 $db=hp_db($config);
 if((int)$db->query('SELECT 1')->fetchColumn()!==1)fail('DB_CHECK_FAILED');
 $src=$stage.'/unpacked/webroot';
 $manifest=[];
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS));
 foreach($it as $file){
  if(!$file->isFile()||$file->isLink())fail('INVALID_BUNDLE_FILE');
  $p=substr($file->getPathname(),strlen($src)+1);$target=safeTarget($root,$p);
  if(file_exists($target)&&!is_file($target))fail('TARGET_NOT_FILE');
  $manifest[$p]=is_file($target);
  if($manifest[$p]){
   $backup=$stage.'/backup/files/'.$p;
   if(!is_dir(dirname($backup))&&!mkdir(dirname($backup),0700,true))fail('BACKUP_DIR');
   if(!copy($target,$backup))fail('FILE_BACKUP_FAILED');
   chmod($backup,0600);
  }
 }
 if(!isset($manifest['index.html'],$manifest['admin/index.php'],$manifest['lib/database.php']))fail('BUNDLE_INCOMPLETE');
 if(!is_dir($stage.'/backup')&&!mkdir($stage.'/backup',0700,true))fail('BACKUP_DIR');
 runDump($config,$stage.'/backup/database.sql');
 // Project files are immutable, backed up privately with the database dump.
 $uploadDir=$private.'/uploads/quarantine';
 if(is_dir($uploadDir)){
 if(is_link($uploadDir))fail('UPLOAD_BACKUP_UNSAFE');
 $dest=$stage.'/backup/project-files';if(!mkdir($dest,0700,true))fail('UPLOAD_BACKUP_DIR');
 foreach(new DirectoryIterator($uploadDir) as $entry){
 if(!preg_match('/^[a-f0-9]{64}$/D',$entry->getFilename()))continue;
 if(!$entry->isFile()||$entry->isLink())fail('UPLOAD_BACKUP_UNSAFE');
 $target=$dest.'/'.$entry->getFilename();
 if(!copy($entry->getPathname(),$target)||!chmod($target,0600)||hash_file('sha256',$entry->getPathname())!==hash_file('sha256',$target))fail('UPLOAD_BACKUP_FAILED');
 }
 }
 echo "HP_BACKUP_OK\n";
 file_put_contents($stage.'/files.json',json_encode($manifest,JSON_THROW_ON_ERROR));
 file_put_contents($stage.'/previous-release',trim((string)@file_get_contents($private.'/deploy/current')));
 // Only explicitly supported, additive migration. Never automatically restore the live database.
 $db->exec('CREATE TABLE IF NOT EXISTS hp_schema_migrations (version VARCHAR(32) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
 $sql=file_get_contents($stage.'/unpacked/008_web_push.sql');$hash=hash('sha256',$sql);
 $q=$db->prepare('SELECT checksum FROM hp_schema_migrations WHERE version=?');$q->execute(['008']);$applied=$q->fetchColumn();
 if($applied!==false&&$applied!==$hash)fail('MIGRATION_CHECKSUM_MISMATCH');
 if($applied===false){
  foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
  $db->prepare('INSERT INTO hp_schema_migrations(version,checksum) VALUES (?,?)')->execute(['008',$hash]);
 }
 $sql=file_get_contents($stage.'/unpacked/009_workflow.sql');$hash=hash('sha256',$sql);
 $q=$db->prepare('SELECT checksum FROM hp_schema_migrations WHERE version=?');$q->execute(['009']);$applied=$q->fetchColumn();
 if($applied!==false&&$applied!==$hash)fail('MIGRATION_CHECKSUM_MISMATCH');
 if($applied===false){foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);$db->prepare('INSERT INTO hp_schema_migrations(version,checksum) VALUES (?,?)')->execute(['009',$hash]);}
 $sql=file_get_contents($stage.'/unpacked/010_mobile_workflow.sql');$hash=hash('sha256',$sql);
 $q=$db->prepare('SELECT checksum FROM hp_schema_migrations WHERE version=?');$q->execute(['010']);$applied=$q->fetchColumn();
 if($applied!==false&&$applied!==$hash)fail('MIGRATION_CHECKSUM_MISMATCH');
 if($applied===false){foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);$db->prepare('INSERT INTO hp_schema_migrations(version,checksum) VALUES (?,?)')->execute(['010',$hash]);}
 foreach(['hp_client_accounts','hp_workflow','hp_prototypes','hp_project_files'] as $table)$db->query('SELECT 1 FROM '.$table.' LIMIT 0'); 
 foreach(['hp_push_devices','hp_push_queue'] as $table)$db->query('SELECT 1 FROM '.$table.' LIMIT 0');
 echo "HP_MIGRATION_OK\n";
 try{
  foreach($manifest as $p=>$existed)copyAtomic($src.'/'.$p,safeTarget($root,$p));
  file_put_contents($private.'/deploy/current',basename($stage));
 }catch(Throwable $e){restoreFiles($root,$stage);throw $e;}
 echo "HP_INSTALL_OK\n";
}catch(Throwable $e){
 // Do not leak credentials, paths, database names or SQL errors into Actions logs.
 fwrite(STDERR,"HP_DEPLOY_FAILED ".($e instanceof RuntimeException&&preg_match('/^[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'SERVER_ERROR')."\n");exit(1);
}
