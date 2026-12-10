<?php
declare(strict_types=1);
function hp_push_events():array{return ['request'=>'Neue Kundenanfrage','accepted'=>'Angebot angenommen','declined'=>'Angebot abgelehnt','message'=>'Neue Kundennachricht','mail_failed'=>'E-Mail-Versand fehlgeschlagen'];}
function hp_push_endpoint_valid(string $endpoint):bool{
 if(strlen($endpoint)>2048||!filter_var($endpoint,FILTER_VALIDATE_URL))return false;
 $p=parse_url($endpoint);$host=strtolower($p['host']??'');
 if(($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||isset($p['port']))return false;
 return $host==='web.push.apple.com'||str_ends_with($host,'.push.apple.com')||in_array($host,['fcm.googleapis.com','updates.push.services.mozilla.com','push.services.mozilla.com'],true);
}
function hp_push_keys_valid(string $p,string $a):bool{
 if(!preg_match('/^[A-Za-z0-9_-]{87}$/D',$p)||!preg_match('/^[A-Za-z0-9_-]{22}$/D',$a))return false;
 $key=base64_decode(strtr($p,'-_','+/'),true);$secret=base64_decode(strtr($a,'-_','+/'),true);
 return is_string($key)&&strlen($key)===65&&ord($key[0])===4&&is_string($secret)&&strlen($secret)===16;
}
function hp_push_url(string $url):string{
 return preg_match('~^/admin/(?:index\.php|orders\.php|quotes\.php|inbox\.php|processing\.php|notifications\.php)?(?:\?[A-Za-z0-9%&=_-]+)?$~D',$url)?$url:'/admin/';
}
function hp_push_enqueue(PDO $db,string $event,string $key,string $url='/admin/',?int $device=null):void{
 try{
 $titles=hp_push_events();if($event!=='test'&&!isset($titles[$event]))return;
 $payload=json_encode(['title'=>$event==='test'?'HEROPRINT Test':$titles[$event],'body'=>$event==='test'?'Push ist eingerichtet.':'Tippen, um HEROPRINT zu öffnen.','url'=>hp_push_url($url),'tag'=>hash('sha256',$event.':'.$key)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
 $sql='INSERT IGNORE INTO hp_push_queue(device_id,event_key,payload) SELECT id,?,? FROM hp_push_devices WHERE '.($event==='test'?'id=?':'FIND_IN_SET(?,events)>0');
 $q=$db->prepare($sql);$q->execute([hash('sha256',$event.':'.$key),$payload,$event==='test'?$device:$event]);
 }catch(Throwable $e){error_log('HEROPRINT push enqueue unavailable: '.get_class($e));}
}
function hp_push_ready(array $config):bool{
 return !empty($config['push_public_key'])&&!empty($config['push_private_key'])&&is_readable(dirname(__DIR__,2).'/heroprint-private/push/vendor/autoload.php');
}
function hp_push_dispatch(PDO $db,array $config,int $limit=20):array{
 if(!hp_push_ready($config))throw new RuntimeException('Push-Konfiguration oder Composer-Bibliothek fehlt.');
 require_once dirname(__DIR__,2).'/heroprint-private/push/vendor/autoload.php';
 $lock='hp_push_'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
 $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)return ['sent'=>0,'retry'=>0,'dropped'=>0];
 $counts=['sent'=>0,'retry'=>0,'dropped'=>0];
 try{
 $db->exec('DELETE FROM hp_push_queue WHERE created_at<UTC_TIMESTAMP()-INTERVAL 1 DAY OR attempts>=5');
 $limit=max(1,min(50,$limit));
 $rows=$db->query('SELECT q.*,d.endpoint,d.p256dh,d.auth_secret FROM hp_push_queue q JOIN hp_push_devices d ON d.id=q.device_id WHERE q.next_attempt<=UTC_TIMESTAMP() ORDER BY q.id LIMIT '.$limit)->fetchAll();
 $push=new \Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>'mailto:info@heroprint.de','publicKey'=>$config['push_public_key'],'privateKey'=>$config['push_private_key']]],['TTL'=>300],5,['allow_redirects'=>false]);
 foreach($rows as $r){
  if(!hp_push_endpoint_valid($r['endpoint'])||!hp_push_keys_valid($r['p256dh'],$r['auth_secret'])){$db->prepare('DELETE FROM hp_push_devices WHERE id=?')->execute([$r['device_id']]);$counts['dropped']++;continue;}
  try{
   $sub=\Minishlink\WebPush\Subscription::create(['endpoint'=>$r['endpoint'],'publicKey'=>$r['p256dh'],'authToken'=>$r['auth_secret'],'contentEncoding'=>'aes128gcm']);
   $report=$push->sendOneNotification($sub,$r['payload']);
   if($report->isSuccess()){$db->prepare('DELETE FROM hp_push_queue WHERE id=?')->execute([$r['id']]);$counts['sent']++;continue;}
   if($report->isSubscriptionExpired()){$db->prepare('DELETE FROM hp_push_devices WHERE id=?')->execute([$r['device_id']]);$counts['dropped']++;continue;}
  }catch(Throwable $e){error_log('HEROPRINT push transport failed: '.get_class($e));}
  $delay=min(3600,60*(2**(int)$r['attempts']));$db->prepare('UPDATE hp_push_queue SET attempts=attempts+1,next_attempt=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()) WHERE id=?')->execute([$delay,$r['id']]);$counts['retry']++;
 }
 return $counts;
 }finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
