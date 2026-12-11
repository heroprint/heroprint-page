<?php
declare(strict_types=1);
function hp_project_limits(PDO $db):array{
 $s=$db->query("SELECT setting_key,setting_value FROM hp_settings WHERE setting_key IN ('upload_max_mb','upload_max_files','upload_total_mb')")->fetchAll(PDO::FETCH_KEY_PAIR);
 return ['mb'=>max(1,min(100,(int)($s['upload_max_mb']??50))),'count'=>max(1,min(10,(int)($s['upload_max_files']??5))),'total'=>max(1,min(250,(int)($s['upload_total_mb']??100)))];
}
function hp_project_type(string $name,string $path):bool{
 $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$f=fopen($path,'rb');if(!$f)return false;try{$head=fread($f,4096);if(!is_string($head))return false;}finally{fclose($f);}
 if(str_contains($head,'<?')||str_starts_with($head,'MZ')||str_starts_with($head,"\x7fELF"))return false;
 return match($ext){
 'jpg','jpeg'=>str_starts_with($head,"\xff\xd8\xff"),'png'=>str_starts_with($head,"\x89PNG\r\n\x1a\n"),'webp'=>substr($head,0,4)==='RIFF'&&substr($head,8,4)==='WEBP',
 'pdf'=>str_starts_with($head,'%PDF-'),'step','stp'=>str_starts_with(ltrim($head),'ISO-10303-21;'),
 'stl'=>str_starts_with(ltrim($head),'solid ')||(strlen($head)>=84&&filesize($path)===84+50*unpack('V',substr($head,80,4))[1]),
 'obj'=>preg_match('/^(?:#|v |vn |vt |o |g |f )/m',$head)===1,'iges','igs'=>strlen($head)>=80&&substr($head,72,1)==='S',default=>false};
}
function hp_project_upload(PDO $db,string $id,array $input,bool $notice,bool $public=false):void{
 if(!$notice)throw new InvalidArgumentException('Sicherheitshinweis bestätigen.');
 $limits=$public?hp_public_upload_limits($db):hp_project_limits($db);$names=$input['name']??[];if(!is_array($names)||!count($names)||count($names)>$limits['count'])throw new InvalidArgumentException('Dateianzahl ungültig.');
 $dir=dirname(__DIR__,2).'/heroprint-private/uploads/quarantine';
 if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Quarantäne nicht verfügbar');
 if(is_link($dir))throw new RuntimeException('Quarantäne ungültig');
 $total=0;$batch=[];
 foreach($names as $i=>$name){
 $tmp=$input['tmp_name'][$i]??'';if(!is_string($name)||!is_string($tmp)||!is_uploaded_file($tmp)||($input['error'][$i]??-1)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('Upload fehlgeschlagen.');
 $name=basename(str_replace('\\','/',$name));$size=filesize($tmp);$total+=$size;
 if($name===''||strlen($name)>255||!preg_match('//u',$name)||preg_match('/[\x00-\x1f\x7f]/',$name)||$size<=0||$size>$limits['mb']*1048576||$total>$limits['total']*1048576||!hp_project_type($name,$tmp))throw new InvalidArgumentException('Dateityp oder Größe nicht zulässig.');
 $batch[]=[$name,$tmp,$size];
 }
 $paths=[];$lock=fopen($dir.'/.quota-lock','c');if(!$lock||!flock($lock,LOCK_EX)){if(is_resource($lock))fclose($lock);throw new RuntimeException('Upload storage busy');}
 try{
 $usedTotal=(int)$db->query('SELECT COALESCE(SUM(bytes),0) FROM hp_project_files')->fetchColumn();
 if($usedTotal+$total>1073741824)throw new InvalidArgumentException('Dateispeicher derzeit voll.');
 $db->beginTransaction();
 $q=$db->prepare('SELECT request_id FROM requests WHERE request_id=? AND archived=0 FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new InvalidArgumentException('Vorgang fehlt.');
 $q=$db->prepare('SELECT COUNT(*),COALESCE(SUM(bytes),0) FROM hp_project_files WHERE request_id=?');$q->execute([$id]);$used=$q->fetch(PDO::FETCH_NUM);
 if((int)$used[0]+count($batch)>$limits['count']||(int)$used[1]+$total>$limits['total']*1048576)throw new InvalidArgumentException('Vorgangskontingent überschritten.');
 foreach($batch as [$name,$tmp,$size]){
 $key=bin2hex(random_bytes(32));$path=$dir.'/'.$key;if(!move_uploaded_file($tmp,$path))throw new RuntimeException('Speichern fehlgeschlagen');$paths[]=$path;if(!chmod($path,0600))throw new RuntimeException('Dateirechte');
 $db->prepare('INSERT INTO hp_project_files(request_id,original_name,storage_key,sha256,bytes) VALUES (?,?,?,?,?)')->execute([$id,$name,$key,hash_file('sha256',$path),$size]);
 }
 $db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();foreach($paths as $path)@unlink($path);throw $e;}finally{fclose($lock);}
}

function hp_public_upload_enabled(PDO $db,array $config):bool{
 require_once __DIR__.'/file_scan.php';
 if(!hp_scan_ready($config)||($config['vt_private_verified']??false)!==true)return false;
 return $db->query("SELECT setting_value FROM hp_settings WHERE setting_key='public_upload_enabled'")->fetchColumn()==='1';
}
function hp_public_upload_limits(PDO $db):array{
 $l=hp_project_limits($db);$l['mb']=min(32,$l['mb']);$l['total']=min(64,$l['total']);return $l;
}
