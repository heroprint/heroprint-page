<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
// Optional native IMAP extension; read-only mailbox access, no deletion or seen flags.
function hp_inbound_match(PDO $db,string $subject,string $sender):?string{
 if(!filter_var($sender,FILTER_VALIDATE_EMAIL)||!preg_match('/\bHP-[0-9]{4}-[0-9]{4,}\b/i',$subject,$m))return null;
 $q=$db->prepare('SELECT request_id FROM requests WHERE request_id=? AND LOWER(email)=LOWER(?)');$q->execute([strtoupper($m[0]),$sender]);return $q->fetchColumn()?:null;
}
function hp_inbound_sync(PDO $db,array $config):int{
 if(!function_exists('imap_open'))throw new InvalidArgumentException('PHP-IMAP-Erweiterung fehlt. Postfach weiterhin über Webmail bearbeiten.');
 $mb=@imap_open('{imap.strato.de:993/imap/ssl}INBOX','anfrage@heroprint.de',$config['smtp_password'],OP_READONLY,1);
 if(!$mb)throw new RuntimeException('IMAP-Verbindung fehlgeschlagen.');
 try{
 $status=imap_status($mb,'{imap.strato.de:993/imap/ssl}INBOX',SA_UIDVALIDITY);if(!$status||!$status->uidvalidity)throw new RuntimeException('UIDVALIDITY fehlt.');
 $uids=imap_search($mb,'ALL',SE_UID)?:[];rsort($uids,SORT_NUMERIC);$n=0;
 $exists=$db->prepare('SELECT 1 FROM hp_inbound_mail WHERE uid_validity=? AND mailbox_uid=?');
 $insert=$db->prepare('INSERT IGNORE INTO hp_inbound_mail(uid_validity,mailbox_uid,sender,subject,body,request_id) VALUES (?,?,?,?,?,?)');
 foreach(array_slice($uids,0,100) as $uid){
 if($n>=20)break;$exists->execute([$status->uidvalidity,$uid]);if($exists->fetchColumn())continue;
 $overview=imap_fetch_overview($mb,(string)$uid,FT_UID);if(!$overview)continue;$v=$overview[0];
 $header=imap_rfc822_parse_headers(imap_fetchheader($mb,$uid,FT_UID));$from=$header->from[0]??null;
 $sender=$from?($from->mailbox.'@'.$from->host):'';if(!filter_var($sender,FILTER_VALIDATE_EMAIL))$sender='';
 $subject=mb_substr(mb_decode_mimeheader($v->subject??'(ohne Betreff)'),0,512);
 $body='[Kein unterstützter Klartextteil. Original im Postfach lesen.]';$structure=imap_fetchstructure($mb,$uid,FT_UID);
 if($structure&&($structure->bytes??0)<=262144){
 $part=null;$section='1';
 if((int)$structure->type===0&&strtoupper($structure->subtype??'')==='PLAIN'){$part=$structure;$section='';}
 else foreach($structure->parts??[] as $i=>$p){if((int)$p->type===0&&strtoupper($p->subtype??'')==='PLAIN'&&strtoupper($p->disposition??'')!=='ATTACHMENT'){$part=$p;$section=(string)($i+1);break;}}
 if($part&&($part->bytes??0)<=262144){
 $raw=$section===''?imap_body($mb,$uid,FT_UID|FT_PEEK):imap_fetchbody($mb,$uid,$section,FT_UID|FT_PEEK);
 if(is_string($raw)&&strlen($raw)<=262144){$raw=match((int)$part->encoding){3=>base64_decode($raw,true),4=>quoted_printable_decode($raw),default=>$raw};if(is_string($raw)){ $charset='UTF-8';foreach($part->parameters??[] as $p)if(strtolower($p->attribute)==='charset')$charset=$p->value;try{$body=mb_convert_encoding($raw,'UTF-8',$charset);}catch(Throwable $e){$body=mb_convert_encoding($raw,'UTF-8','UTF-8');}}}
 }}
 $insert->execute([$status->uidvalidity,$uid,$sender,$subject,$body,hp_inbound_match($db,$subject,$sender)]);$added=$insert->rowCount();$n+=$added;if($added)hp_push_enqueue($db,'message',$status->uidvalidity.':'.$uid,'/admin/inbox.php');
 }return $n;
 }finally{imap_close($mb);}
}
