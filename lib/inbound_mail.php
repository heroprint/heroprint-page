<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
const HP_INBOUND_FALLBACK='[Kein unterstützter Klartextteil. Original im Postfach lesen.]';
const HP_INBOUND_MAX=262144;
// A subject reference must match the sender. Without a reference only a unique
// active request is safe to suggest automatically. Never guess between projects.
function hp_inbound_match(PDO $db,string $subject,string $sender):?string{
 if(!filter_var($sender,FILTER_VALIDATE_EMAIL))return null;
 preg_match_all('/\bHP-[0-9]{4}-[0-9]{4,}\b/i',$subject,$matches);
 $ids=array_values(array_unique(array_map('strtoupper',$matches[0])));
 if(count($ids)>1)return null;
 if($ids){
  $q=$db->prepare('SELECT request_id FROM requests WHERE request_id=? AND LOWER(email)=LOWER(?)');
  $q->execute([$ids[0],$sender]);return $q->fetchColumn()?:null;
 }
 $q=$db->prepare("SELECT request_id FROM requests WHERE LOWER(email)=LOWER(?) AND archived=0 AND status NOT IN ('Abgeschlossen','Versendet','Storniert','Abgelehnt') ORDER BY request_id LIMIT 2");
 $q->execute([$sender]);$rows=$q->fetchAll(PDO::FETCH_COLUMN);
 return count($rows)===1?$rows[0]:null;
}
function hp_inbound_parts(object $part,string $section='',int $depth=0):array{
 if($depth>12)return [];
 $disposition=strtoupper((string)($part->disposition??''));
 if($disposition==='ATTACHMENT')return [];
 foreach(array_merge((array)($part->parameters??[]),(array)($part->dparameters??[])) as $p){
  if(in_array(strtolower((string)($p->attribute??'')),['name','filename'],true))return [];
 }
 $type=(int)($part->type??-1);$subtype=strtoupper((string)($part->subtype??''));
 if($type===0&&in_array($subtype,['PLAIN','HTML'],true)){
  if((int)($part->bytes??0)>HP_INBOUND_MAX)return [];
  return [['part'=>$part,'section'=>$section,'kind'=>$subtype]];
 }
 // Do not ingest attached forwarded messages or arbitrary binary content.
 if($type!==1)return [];
 $out=[];
 foreach(array_slice((array)($part->parts??[]),0,100) as $i=>$child){
  if(is_object($child))foreach(hp_inbound_parts($child,$section===''?(string)($i+1):$section.'.'.($i+1),$depth+1) as $item){$out[]=$item;if(count($out)>=100)return $out;}
 }
 return $out;
}
function hp_inbound_decode(string $raw,object $part):?string{
 if(strlen($raw)>HP_INBOUND_MAX)return null;
 $raw=match((int)($part->encoding??0)){3=>base64_decode($raw,true),4=>quoted_printable_decode($raw),0,1,2=>$raw,default=>false};
 if(!is_string($raw))return null;
 $charset='UTF-8';
 foreach((array)($part->parameters??[]) as $p)if(strtolower((string)($p->attribute??''))==='charset')$charset=(string)$p->value;
 try{$raw=mb_convert_encoding($raw,'UTF-8',$charset);}catch(Throwable $e){$raw=mb_convert_encoding($raw,'UTF-8','UTF-8');}
 return str_replace(["\r\n","\r","\0"],["\n","\n",""],$raw);
}
function hp_inbound_html_text(string $html):string{
 // No HTML rendering, no remote images, no external resources, no active content.
 $html=preg_replace('~<(script|style|head|template|noscript)\b[^>]*>.*?</\1\s*>~is','',$html)??'';
 $html=preg_replace('~<br\b[^>]*>|</(?:p|div|li|tr|h[1-6]|blockquote)\s*>~i',"\n",$html)??'';
 $text=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
 return trim(preg_replace("/\n{3,}/","\n\n",str_replace("\xc2\xa0",' ',$text))??'');
}
function hp_inbound_extract(object $structure,callable $fetch):string{
 $parts=hp_inbound_parts($structure);
 // Prefer a usable plain-text part, then sanitized HTML. Empty plain alternatives are common.
 foreach(['PLAIN','HTML'] as $kind)foreach($parts as $entry){
  if($entry['kind']!==$kind)continue;
  $raw=$fetch($entry['section']);
  if(!is_string($raw))continue;
  $decoded=hp_inbound_decode($raw,$entry['part']);
  if($decoded===null)continue;
  $body=$kind==='HTML'?hp_inbound_html_text($decoded):trim($decoded);
  if($body!=='')return mb_strcut($body,0,HP_INBOUND_MAX,'UTF-8');
 }
 return HP_INBOUND_FALLBACK;
}
function hp_inbound_body($mb,int $uid):string{
 $structure=imap_fetchstructure($mb,$uid,FT_UID);
 if(!$structure)return HP_INBOUND_FALLBACK;
 return hp_inbound_extract($structure,static fn(string $section)=>$section===''?imap_body($mb,$uid,FT_UID|FT_PEEK):imap_fetchbody($mb,$uid,$section,FT_UID|FT_PEEK));
}
function hp_inbound_sync(PDO $db,array $config):int{
 if(!function_exists('imap_open'))throw new InvalidArgumentException('PHP-IMAP-Erweiterung fehlt. Postfach weiterhin über Webmail bearbeiten.');
 $lock='hp_inbound_'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
 $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)return 0;
 $mb=null;
 try{
  $mb=@imap_open('{imap.strato.de:993/imap/ssl}INBOX','anfrage@heroprint.de',$config['smtp_password'],OP_READONLY,1);
  if(!$mb)throw new RuntimeException('IMAP-Verbindung fehlgeschlagen.');
  $status=imap_status($mb,'{imap.strato.de:993/imap/ssl}INBOX',SA_UIDVALIDITY);
  if(!$status||!$status->uidvalidity)throw new RuntimeException('UIDVALIDITY fehlt.');
  $uids=imap_search($mb,'ALL',SE_UID)?:[];rsort($uids,SORT_NUMERIC);$n=0;$repaired=0;$attachmentBudget=1;require_once __DIR__.'/inbound_attachments.php';$attachments=hp_attachment_enabled($db,$config);
  $exists=$db->prepare('SELECT id,body,request_id FROM hp_inbound_mail WHERE uid_validity=? AND mailbox_uid=?');
  $insert=$db->prepare('INSERT IGNORE INTO hp_inbound_mail(uid_validity,mailbox_uid,sender,subject,body,request_id) VALUES (?,?,?,?,?,?)');
  $repair=$db->prepare('UPDATE hp_inbound_mail SET body=? WHERE id=? AND body=?');
  foreach(array_slice($uids,0,100) as $uid){
   if($n>=20)break;
   $uid=(int)$uid;$exists->execute([$status->uidvalidity,$uid]);$old=$exists->fetch();
   if($old){
    // Repair old placeholders without inserting duplicates or sending another push.
    // Preserve all manual request assignments, including intentional unassignment.
    if($repaired<10&&$old['body']===HP_INBOUND_FALLBACK){
     $body=hp_inbound_body($mb,$uid);if($body!==HP_INBOUND_FALLBACK){$repair->execute([$body,$old['id'],HP_INBOUND_FALLBACK]);}$repaired++;
    }
    continue;
   }
   $overview=imap_fetch_overview($mb,(string)$uid,FT_UID);if(!$overview)continue;$v=$overview[0];
   $header=imap_rfc822_parse_headers(imap_fetchheader($mb,$uid,FT_UID));$from=$header->from[0]??null;
   $sender=$from?($from->mailbox.'@'.$from->host):'';if(!filter_var($sender,FILTER_VALIDATE_EMAIL))$sender='';
   $subject=mb_substr(mb_decode_mimeheader($v->subject??'(ohne Betreff)'),0,512);
   $body=hp_inbound_body($mb,$uid);$request=hp_inbound_match($db,$subject,$sender);
   $insert->execute([$status->uidvalidity,$uid,$sender,$subject,$body,$request]);
   $added=$insert->rowCount();$n+=$added;
   if($added&&$attachments&&$attachmentBudget>0&&$request){$attachmentBudget--;try{$exists->execute([$status->uidvalidity,$uid]);$mail=$exists->fetch();if($mail)hp_attachment_import($db,$mb,$uid,(int)$mail['id'],$request);}catch(Throwable $e){error_log('HEROPRINT attachment import error');}}
   if($added)hp_push_enqueue($db,'message',$status->uidvalidity.':'.$uid,$request?'/admin/index.php?request='.rawurlencode($request):'/admin/inbox.php');
  }
  return $n;
 }finally{if($mb)imap_close($mb);$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
