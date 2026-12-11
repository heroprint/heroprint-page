<?php
declare(strict_types=1);
function hp_workspace_return(PDO $db,string $fallback,string $type,int|string $id):never{
 if(p('workspace')==='1'){
  if($type==='request')$request=(string)$id;
  else{
   $table=match($type){'quote'=>'hp_quotes','order'=>'hp_orders',default=>throw new InvalidArgumentException('Ungültiger Vorgang')};
   $q=$db->prepare("SELECT request_id FROM $table WHERE id=?");$q->execute([$id]);$request=$q->fetchColumn();
  }
  if(is_string($request)&&preg_match('/^HP-[0-9]{4}-[0-9]{4,}$/D',$request))redirect('workflow.php?request='.rawurlencode($request).(p('action')==='message'?'&tab=mail':(in_array(p('action'),['payment','invoice','advance','cancel_invoice','extra_mail','access'],true)?'&phase=finance':'')));
 }
 redirect($fallback);
}
