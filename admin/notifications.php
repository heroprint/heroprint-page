<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/lib/web_push.php';
require_once dirname(__DIR__).'/lib/scheduler.php';
$events=hp_push_events();$ready=hp_push_ready($config);$error='';$devices=[];
try{
 if($_SERVER['REQUEST_METHOD']==='POST'){
  csrf();$action=p('action');
  if($action==='scheduler-key'){hp_scheduler_generate_key();redirect('notifications.php');}
  if($action==='scheduler-imap'){
   if(hp_scheduler_key()==='')throw new InvalidArgumentException('Scheduler zuerst konfigurieren.');
   $path=hp_scheduler_dir().'/imap-enabled';
   if(p('enabled')==='1'){
    if(!function_exists('imap_open'))throw new InvalidArgumentException('IMAP-Erweiterung fehlt.');
    hp_scheduler_write($path,'1');
   }elseif(is_file($path)&&!unlink($path))throw new RuntimeException('IMAP-Einstellung nicht gespeichert.');
   redirect('notifications.php');
  }
  if($action==='subscribe'){
   if(!$ready)throw new InvalidArgumentException('Push ist serverseitig noch nicht konfiguriert.');
   $sub=json_decode(p('subscription'),true,512,JSON_THROW_ON_ERROR);
   $endpoint=$sub['endpoint']??'';$pk=$sub['keys']['p256dh']??'';$auth=$sub['keys']['auth']??'';
   if(!is_string($endpoint)||!is_string($pk)||!is_string($auth)||!hp_push_endpoint_valid($endpoint)||!hp_push_keys_valid($pk,$auth))throw new InvalidArgumentException('Push-Abonnement ungültig.');
   $hash=hash('sha256',$endpoint);$label=substr(p('label')?:'Mein Gerät',0,100);
   $q=$db->prepare('INSERT INTO hp_push_devices(endpoint_hash,endpoint,p256dh,auth_secret,label,events) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE p256dh=VALUES(p256dh),auth_secret=VALUES(auth_secret),label=VALUES(label)');
   $q->execute([$hash,$endpoint,$pk,$auth,$label,implode(',',array_keys($events))]);
   header('Content-Type: application/json');echo '{"ok":true}';exit;
  }
  $id=(int)p('id');
  if($action==='remove'){$db->prepare('DELETE FROM hp_push_devices WHERE id=?')->execute([$id]);}
  elseif($action==='preferences'){
   $enabled=array_values(array_intersect(array_keys($events),is_array($_POST['events']??null)?array_filter($_POST['events'],'is_string'):[]));
   $db->prepare('UPDATE hp_push_devices SET events=? WHERE id=?')->execute([implode(',',$enabled),$id]);
   // Remove queued events on preference changes to honor opt-out immediately.
   $db->prepare('DELETE FROM hp_push_queue WHERE device_id=?')->execute([$id]);
  }elseif($action==='test'){hp_push_enqueue($db,'test',bin2hex(random_bytes(16)),'/admin/notifications.php',$id);}
  else throw new InvalidArgumentException('Unbekannte Aktion.');
  redirect('notifications.php');
 }
 $devices=$db->query('SELECT id,label,events,created_at FROM hp_push_devices ORDER BY id DESC')->fetchAll();
}catch(Throwable $e){$error=$e instanceof InvalidArgumentException?$e->getMessage():'Push-Modul nicht verfügbar. Migration 008 und Konfiguration prüfen.';if(p('action')==='subscribe'){http_response_code(400);header('Content-Type: application/json');echo json_encode(['ok'=>false,'message'=>$error]);exit;}}
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>HEROPRINT Push</title><link rel="stylesheet" href="admin.css?v=2.2"><link rel="manifest" href="manifest.webmanifest"><script defer src="admin-app.js?v=2.2"></script><script defer src="push-settings.js"></script></head><body><main><header><strong class="brand">HEROPRINT</strong><a href="./">Übersicht</a></header><?php require_once __DIR__.'/components/navigation.php';hp_admin_nav('settings');?><h1>Einstellungen · Push &amp; Scheduler</h1><?php require __DIR__.'/components/settings-nav.php';hp_settings_nav('push');?><?php if($error):?><p class="error" role="alert"><?=h($error)?></p><?php endif;?><?php try{$scheduler=hp_scheduler_health($db,$config);}catch(Throwable $e){$scheduler=null;} ?>
<section class="panel"><h2>Automatischer Versand · Scheduler</h2>
<?php if($scheduler):?><p><strong><?= $scheduler['online']?'Aktiv':'Noch nicht aktiv / kein aktueller Heartbeat' ?></strong></p><p>Letzter erfolgreicher Lauf: <?= $scheduler['last_success']?h(date('d.m.Y H:i:s',$scheduler['last_success'])):'Noch keiner' ?> · Warteschlange: <?=h($scheduler['pending'])?> · Geräte: <?=h($scheduler['devices'])?></p>
<form method="post"><?=token()?><button name="action" value="scheduler-key"><?= $scheduler['configured']?'Neuen Zugriffsschlüssel erzeugen (alten widerrufen)':'Scheduler-Schlüssel erzeugen' ?></button></form>
<?php if($scheduler['configured']):?><details><summary>Einrichtung für cron-job.org anzeigen (vertraulich)</summary><label>URL<input readonly value="https://heroprint.de/scheduler.php"></label><p>POST · jede Minute · HTTP-Header</p><label>Header-Name<input readonly value="X-Heroprint-Scheduler"></label><label>Header-Wert<input readonly value="<?=h(hp_scheduler_key())?>"></label><p>Schlüssel nicht in die URL oder in öffentliche Protokolle eintragen.</p></details>
<form method="post"><?=token()?><input type="hidden" name="action" value="scheduler-imap"><label>Automatischer Posteingang<select name="enabled"><option value="0" <?=!$scheduler['imap_enabled']?'selected':''?>>Aus</option><option value="1" <?=$scheduler['imap_enabled']?'selected':''?> <?=$scheduler['imap_available']?'':'disabled'?>>Ein</option></select></label><p>IMAP: <?= $scheduler['imap_available']?'verfügbar':'PHP-Erweiterung fehlt' ?> · Status: <?=h($scheduler['imap_status'])?></p><button>Einstellung speichern</button></form><?php endif;?>
<?php else:?><p>Scheduler-Status nicht verfügbar.</p><?php endif;?></section><section class="panel"><h2>Dieses Gerät verbinden</h2><p>Auf dem iPhone HEROPRINT aus Safari zum Home-Bildschirm hinzufügen und dort öffnen.</p><?php if($ready):?><form id="push-register" data-key="<?=h($config['push_public_key'])?>"><?=token()?><label>Gerätename<input name="label" maxlength="100" value="Mein iPhone"></label><button type="button" class="primary" id="push-enable" disabled>Push aktivieren</button><p id="push-result" role="status">Geräteunterstützung wird geprüft …</p></form><?php else:?><p class="notice">Serverkonfiguration fehlt. Push noch nicht aktiv.</p><?php endif;?></section><?php foreach($devices as $d):?><section class="panel"><h2><?=h($d['label'])?></h2><small>Registriert <?=h($d['created_at'])?> UTC</small><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($d['id'])?>"><?php foreach($events as $key=>$title):?><label><input type="checkbox" name="events[]" value="<?=h($key)?>" <?=in_array($key,explode(',',$d['events']),true)?'checked':''?>><?=h($title)?></label><?php endforeach;?><button class="primary" name="action" value="preferences">Einstellungen speichern</button></form><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($d['id'])?>"><button name="action" value="test">Test-Push einreihen</button> <details><summary>Gerät entfernen</summary><button class="danger" name="action" value="remove">Entfernung bestätigen</button></details></form></section><?php endforeach;?><p><small>Test-Push und neue Ereignisse werden beim nächsten Serverlauf zugestellt. Keine Kundennamen oder Nachrichteninhalte auf dem Sperrbildschirm.</small></p></main></body></html>
