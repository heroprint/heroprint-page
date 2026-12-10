<?php
declare(strict_types=1);
try{
 require __DIR__.'/bootstrap.php';require dirname(__DIR__).'/lib/inbound_mail.php';
 $error='';$notice='';
 if($_SERVER['REQUEST_METHOD']==='POST'){csrf();if(p('action')==='sync'){try{$notice=hp_inbound_sync($db,$config).' Nachrichten importiert.';}catch(Throwable $e){$error=$e instanceof InvalidArgumentException?$e->getMessage():'Abruf fehlgeschlagen. Webmail und Hosting prüfen.';}}elseif(p('action')==='assign'){
 $id=(int)p('id');$request=p('request');if($request!==''){$q=$db->prepare('SELECT 1 FROM requests WHERE request_id=?');$q->execute([$request]);if(!$q->fetchColumn())throw new InvalidArgumentException('Anfrage fehlt.');}
 $db->prepare('UPDATE hp_inbound_mail SET request_id=? WHERE id=?')->execute([$request===''?null:$request,$id]);redirect('inbox.php');
 }}
 $rows=$db->query('SELECT * FROM hp_inbound_mail ORDER BY id DESC LIMIT 100')->fetchAll();
}catch(Throwable $e){http_response_code(503);exit('Posteingang nicht verfügbar. Migration prüfen.');}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT Posteingang</title><link rel="stylesheet" href="admin.css?v=2.0"></head><body><main><header><strong class="brand">HEROPRINT</strong><a href="./">Übersicht</a></header><?php require_once __DIR__.'/components/navigation.php'; hp_admin_nav('inbox'); ?><h1>Posteingang</h1><section class="panel"><p>Manueller IMAP-Abruf der jüngsten 100 Nachrichten, maximal 20 neue pro Abruf. Originale bleiben unverändert im Postfach. Nur Klartext, keine Anhänge.</p><p>PHP-IMAP: <?=function_exists('imap_open')?'Verfügbar':'Nicht verfügbar'?></p><form method="post"><?=token()?><button name="action" value="sync">E-Mails abrufen</button></form><p><?=h($notice)?></p><p class="error"><?=h($error)?></p></section><?php foreach($rows as $r):?><details class="panel"><summary><?=h($r['subject'])?> · <?=h($r['sender'])?> · <?=h($r['request_id']??'Nicht zugeordnet')?></summary><p class="project"><?=h($r['body'])?></p><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($r['id'])?>"><label>Anfrage-ID<input name="request" value="<?=h($r['request_id'])?>"></label><button name="action" value="assign">Zuordnung speichern</button></form><?php if($r['request_id']):?><a href="quotes.php?view=messages&amp;request=<?=h($r['request_id'])?>">Antwort verfassen</a><?php endif;?></details><?php endforeach;?></main></body></html>
