<?php
declare(strict_types=1);
function hp_admin_conversation(PDO $db,string $request):void{
 try{
  $q=$db->prepare("SELECT subject,body,recipient AS party,created_at AS event_date,status FROM hp_messages WHERE request_id=? ORDER BY id DESC LIMIT 100");
  $q->execute([$request]);$out=$q->fetchAll();
  $q=$db->prepare("SELECT subject,body,sender AS party,imported_at AS event_date FROM hp_inbound_mail WHERE request_id=? ORDER BY id DESC LIMIT 100");
  $q->execute([$request]);$in=$q->fetchAll();
 }catch(Throwable $e){echo '<section class="conversation-panel"><h3>E-Mail-Verlauf</h3><p>Kommunikation derzeit nicht verfügbar.</p></section>';return;}
 $items=[];
 foreach($in as $m)$items[]=$m+['direction'=>'Eingehend','status'=>'Empfangen'];
 foreach($out as $m)$items[]=$m+['direction'=>'Ausgehend'];
 usort($items,static fn($a,$b)=>strcmp($b['event_date'],$a['event_date']));
 ?>
 <section class="conversation-panel" id="communication"><h3>E-Mail-Verlauf (<?=count($items)?>)</h3>
 <p><a class="button" href="quotes.php?view=messages&amp;request=<?=h($request)?>">Nachricht schreiben / antworten</a> <a href="inbox.php">Posteingang öffnen</a></p>
 <?php if(!$items):?><p>Zu diesem Vorgang sind noch keine E-Mails gespeichert.</p><?php endif;?>
 <?php foreach($items as $i=>$m):?><details class="conversation-message <?=$m['direction']==='Ausgehend'?'outgoing':'incoming'?>" <?=$i===0?'open':''?>><summary><strong><?=h($m['subject'])?></strong><small><?=h($m['direction'])?> · <?=h((new DateTimeImmutable($m['event_date'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i'))?> · <?=h($m['party'])?></small></summary><p class="project"><?=h($m['body'])?></p><small><?=h($m['status'])?></small></details><?php endforeach;?>
 <small>Neueste zuerst · eingehende E-Mails nach Importzeit · bis zu 100 je Richtung. Anhänge und Originale im Postfach.</small></section>
 <?php
}
