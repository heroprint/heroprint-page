<?php
declare(strict_types=1);
require_once __DIR__.'/project_files.php';
require_once __DIR__.'/file_scan.php';
function hp_attachment_parts(object $part,string $section='',int $depth=0):array{
 if($depth>10)return [];
 $type=(int)($part->type??-1);if($type===2)return []; // never follow attached messages
 if($type===1){$out=[];foreach(array_slice((array)($part->parts??[]),0,40) as $i=>$child){if(is_object($child))foreach(hp_attachment_parts($child,$section===''?(string)($i+1):$section.'.'.($i+1),$depth+1) as $entry){$out[]=$entry;if(count($out)>=20)return $out;}}return $out;}
 if(strtoupper((string)($part->disposition??''))!=='ATTACHMENT')return [];
 foreach(array_merge((array)($part->dparameters??[]),(array)($part->parameters??[])) as $p){
 if(in_array(strtolower((string)($p->attribute??'')),['filename','name'],true)&&is_string($p->value??null)){
 $name=mb_decode_mimeheader($p->value);return [['section'=>$section?:'1','name'=>$name,'part'=>$part]];
 }}
 return [];
}
function hp_attachment_decode(string $raw,int $encoding,int $max):?string{
 if(strlen($raw)>2*$max+4096)return null;
 $data=match($encoding){3=>base64_decode($raw,true),4=>quoted_printable_decode($raw),0,1,2=>$raw,default=>false};
 return is_string($data)&&strlen($data)>0&&strlen($data)<=$max?$data:null;
}
function hp_attachment_enabled(PDO $db,array $config):bool{
 if(!hp_scan_ready($config)||($config['vt_email_processing_authorized']??false)!==true)return false;
 return $db->query("SELECT setting_value FROM hp_settings WHERE setting_key='email_attachment_enabled'")->fetchColumn()==='1';
}
function hp_attachment_store(PDO $db,string $request,int $mail,string $section,string $name,string $bytes):void{
 $name=basename(str_replace('\\','/',$name));$size=strlen($bytes);$limits=hp_public_upload_limits($db);
 if($name===''||strlen($name)>255||!preg_match('//u',$name)||preg_match('/[\x00-\x1f\x7f]/',$name)||!preg_match('/^[0-9.]{1,80}$/D',$section)||$size>$limits['mb']*1048576)throw new InvalidArgumentException('Attachment not allowed');
 $dir=dirname(__DIR__,2).'/heroprint-private/uploads/quarantine';
 if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Storage unavailable');
 if(is_link($dir))throw new RuntimeException('Storage invalid');
 $lock=fopen($dir.'/.quota-lock','c');if(!$lock||!flock($lock,LOCK_EX)){if(is_resource($lock))fclose($lock);throw new RuntimeException('Storage lock unavailable');}
 $path=null;
 try{
 $db->beginTransaction();$q=$db->prepare('SELECT request_id FROM hp_inbound_mail WHERE id=? FOR UPDATE');$q->execute([$mail]);if($q->fetchColumn()!==$request)throw new InvalidArgumentException('Mail assignment changed');
 $q=$db->prepare('SELECT request_id FROM requests WHERE request_id=? AND archived=0 FOR UPDATE');$q->execute([$request]);if(!$q->fetchColumn())throw new InvalidArgumentException('Request unavailable');
 $q=$db->prepare('SELECT 1 FROM hp_project_files WHERE inbound_mail_id=? AND inbound_section=?');$q->execute([$mail,$section]);if($q->fetchColumn()){$db->commit();return;}
 $q=$db->prepare('SELECT COUNT(*),COALESCE(SUM(bytes),0) FROM hp_project_files WHERE request_id=?');$q->execute([$request]);$used=$q->fetch(PDO::FETCH_NUM);
 if((int)$used[0]>=$limits['count']||(int)$used[1]+$size>$limits['total']*1048576||(int)$db->query('SELECT COALESCE(SUM(bytes),0) FROM hp_project_files')->fetchColumn()+$size>1073741824)throw new InvalidArgumentException('Storage quota');
 $key=bin2hex(random_bytes(32));$path=$dir.'/'.$key;$handle=fopen($path,'xb');if(!$handle)throw new RuntimeException('Storage unavailable');try{if(!chmod($path,0600)||fwrite($handle,$bytes)!==$size)throw new RuntimeException('Storage write failed');}finally{fclose($handle);}
 if(!hp_project_type($name,$path))throw new InvalidArgumentException('Attachment type');
 $db->prepare('INSERT INTO hp_project_files(request_id,original_name,storage_key,sha256,bytes,inbound_mail_id,inbound_section) VALUES (?,?,?,?,?,?,?)')->execute([$request,$name,$key,hash('sha256',$bytes),$size,$mail,$section]);$db->commit();$path=null;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{if($path!==null)@unlink($path);fclose($lock);}
}
function hp_attachment_import(PDO $db,$mb,int $uid,int $mail,string $request):int{
 $structure=imap_fetchstructure($mb,$uid,FT_UID);if(!$structure)return 0;
 // Conservative IMAP memory and request-time limits; originals remain in mailbox.
 $max=min(8,hp_public_upload_limits($db)['mb'])*1048576;$count=0;
 foreach(array_slice(hp_attachment_parts($structure),0,3) as $entry){
 if((int)($entry['part']->bytes??0)<=0||(int)$entry['part']->bytes>2*$max+4096)continue;
 $q=$db->prepare('SELECT 1 FROM hp_project_files WHERE inbound_mail_id=? AND inbound_section=?');$q->execute([$mail,$entry['section']]);if($q->fetchColumn())continue;
 $raw=imap_fetchbody($mb,$uid,$entry['section'],FT_UID|FT_PEEK);if(!is_string($raw))continue;
 $data=hp_attachment_decode($raw,(int)($entry['part']->encoding??0),$max);if($data===null)continue;
 try{hp_attachment_store($db,$request,$mail,$entry['section'],$entry['name'],$data);$count++;}catch(InvalidArgumentException $e){continue;}
 }
 return $count;
}
