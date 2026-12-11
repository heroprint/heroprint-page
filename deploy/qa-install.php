<?php
declare(strict_types=1);
// Only via SSH, never installed in webroot.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
[$script,$root,$private,$stage]=$argv;
umask(0077);
function qa_fail(string $code):never{throw new RuntimeException($code);}
try{
 if(realpath($private)!==realpath(dirname($root).'/heroprint-private')||!is_dir($root)||!is_dir($stage))qa_fail('QA_PATH_INVALID');
 $prod=require $private.'/contact-config.php';
 $input=json_decode(file_get_contents($stage.'/qa-credentials.json'),true,512,JSON_THROW_ON_ERROR);
 foreach(['db_host','db_name','db_user','db_password'] as $k)if(!is_string($input[$k]??null)||$input[$k]===''||str_contains($input[$k],"\0"))qa_fail('QA_CREDENTIAL_MISSING');
 if(!preg_match('/^[A-Za-z0-9._-]+$/D',$input['db_host'])||!preg_match('/^[A-Za-z0-9_]+$/D',$input['db_name'])||!preg_match('/^[A-Za-z0-9_]+$/D',$input['db_user']))qa_fail('QA_CREDENTIAL_INVALID');
 if($input['db_name']===$prod['db_name']||$input['db_user']===$prod['db_user']||hash_equals((string)$prod['db_password'],$input['db_password']))qa_fail('QA_PRODUCTION_COLLISION');
 require $stage.'/unpacked/webroot/lib/database.php';
 $db=hp_db($input);
 if($db->query('SELECT DATABASE()')->fetchColumn()!==$input['db_name'])qa_fail('QA_DATABASE_MISMATCH');
 $lock='hp_qa_install_'.substr(hash('sha256',$input['db_name']),0,32);$q=$db->prepare('SELECT GET_LOCK(?,10)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)qa_fail('QA_LOCK_BUSY');
 $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
 if($tables&&!in_array('hp_qa_environment',$tables,true))qa_fail('QA_DATABASE_NOT_EMPTY');
 $db->exec('CREATE TABLE IF NOT EXISTS hp_qa_environment (id INT PRIMARY KEY, marker VARCHAR(64) NOT NULL) ENGINE=InnoDB');
 if(!$tables)$db->exec("INSERT INTO hp_qa_environment VALUES (1,'HEROPRINT_QA_ONLY')");
 if($db->query('SELECT marker FROM hp_qa_environment WHERE id=1')->fetchColumn()!=='HEROPRINT_QA_ONLY')qa_fail('QA_MARKER_INVALID');
 $db->exec('CREATE TABLE IF NOT EXISTS hp_qa_migrations(version VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
 $migrations=glob($stage.'/unpacked/install/*.sql');sort($migrations);
 // schema.sql sorts last; always apply first.
 $schema=$stage.'/unpacked/install/schema.sql';$migrations=array_merge([$schema],array_values(array_diff($migrations,[$schema])));
 foreach($migrations as $path){
  $sql=file_get_contents($path);$hash=hash('sha256',$sql);$name=basename($path);
  $q=$db->prepare('SELECT checksum FROM hp_qa_migrations WHERE version=?');$q->execute([$name]);$prior=$q->fetchColumn();
  if($prior!==false){if(!hash_equals($prior,$hash))qa_fail('QA_MIGRATION_CHANGED');continue;}
  foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
  $db->prepare('INSERT INTO hp_qa_migrations VALUES (?,?)')->execute([$name,$hash]);
 }
 foreach(['issuer_name'=>'HEROPRINT QA – NICHT VERBINDLICH','issuer_address'=>'Teststraße 1, 12345 Testort','tax_note'=>'TESTDOKUMENT – keine steuerliche Wirkung','portal_enabled'=>'0','portal_live'=>'0','invoice_live_enabled'=>'0','public_upload_enabled'=>'0','email_attachment_enabled'=>'0'] as $k=>$v)$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);
 require $stage.'/unpacked/webroot/lib/mobile_create.php';
 if(!(int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn()){
  $common=['name'=>'QA Musterkunde','email'=>'qa@example.invalid','phone'=>'0123 456789','channel'=>'visit'];
  $id=hp_mobile_create($db,$common+['kind'=>'request','title'=>'QA – Kasseneinsatz']);
  $q=$db->prepare('SELECT client_id FROM requests WHERE request_id=?');$q->execute([$id]);$cid=(int)$q->fetchColumn();
  hp_mobile_create($db,['client'=>$cid,'channel'=>'visit','kind'=>'prototype','title'=>'QA – Prototyp Halter']);
  hp_mobile_create($db,['client'=>$cid,'channel'=>'visit','kind'=>'order','title'=>'QA – Ersatzteil','price'=>'45.00','confirmed'=>'1','delivery'=>'pickup','payment'=>'pickup','mode'=>'test','address'=>['first_name'=>'QA','last_name'=>'Musterkunde','street'=>'Teststraße','house_number'=>'1','postal_code'=>'12345','city'=>'Testort']]);
 }
 if((int)$db->query('SELECT COUNT(*) FROM hp_orders WHERE is_test=0')->fetchColumn()!==0)qa_fail('QA_NONTEST_ORDER');
 $dir=$private.'/qa';if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700)))qa_fail('QA_PRIVATE_DIR');
 $old=is_file($dir.'/contact-config.php')?require $dir.'/contact-config.php':[];
 $config=$input+['qa_only'=>true,'admin_username'=>$prod['admin_username'],'admin_password_hash'=>$prod['admin_password_hash'],'rate_limit_key'=>$old['rate_limit_key']??bin2hex(random_bytes(32)),'smtp_password'=>'QA_DISABLED'];
 $tmp=tempnam($dir,'.qa-');if(!$tmp||file_put_contents($tmp,"<?php\nreturn ".var_export($config,true).";\n")===false||!chmod($tmp,0600)||!rename($tmp,$dir.'/contact-config.php'))qa_fail('QA_CONFIG_WRITE');
 $target=$root.'/qa';if(is_link($target))qa_fail('QA_TARGET_UNSAFE');
 // Publish only the QA subtree. Never copy into /admin or /lib.
 $new=$root.'/.qa-next-'.basename($stage);if(file_exists($new))qa_fail('QA_STAGE_EXISTS');
 if(!mkdir($new,0755)||!chmod($new,0755))qa_fail('QA_STAGE_CREATE');
 $src=$stage.'/unpacked/webroot';
 foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS)) as $file){
  if(!$file->isFile()||$file->isLink())qa_fail('QA_BUNDLE_UNSAFE');
  $rel=substr($file->getPathname(),strlen($src)+1);$to=$new.'/'.$rel;
  if(!is_dir(dirname($to))&&!mkdir(dirname($to),0755,true))qa_fail('QA_COPY_DIR');
  for($parent=dirname($to);$parent!==$new;$parent=dirname($parent))if(!chmod($parent,0755))qa_fail('QA_COPY_DIR_MODE');
  if(!copy($file->getPathname(),$to)||!chmod($to,0644))qa_fail('QA_COPY_FILE');
 }
 $previous=$dir.'/previous-'.basename($stage);
 if(is_dir($target)&&!rename($target,$previous))qa_fail('QA_BACKUP_FAILED');
 if(!rename($new,$target)){if(is_dir($previous))rename($previous,$target);qa_fail('QA_PUBLISH_FAILED');}
 @unlink($stage.'/qa-credentials.json');
 echo "HP_QA_INSTALL_OK\n";
}catch(Throwable $e){@unlink($stage.'/qa-credentials.json');fwrite(STDERR,"HP_QA_FAILED ".(preg_match('/^QA_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'SERVER_ERROR')."\n");exit(1);}
