<?php
require __DIR__.'/../lib/workflow.php';
$r=['archived'=>0,'status'=>'Neu'];$w=['development'=>'prototype'];if(hp_workflow_next($r,$w,null,null,0,false)!=='Entwicklung / Kundenfreigabe')throw new RuntimeException('Prototype');
$o=['status'=>'accepted'];if(hp_workflow_next($r,['development'=>'none','payment_terms'=>'pickup'],$q=['status'=>'sent'],$o,100,false)!=='Produktion / Übergabe')throw new RuntimeException('Pickup must not require prepayment');
try{hp_workflow_phone('<script>');throw new RuntimeException('Invalid phone accepted');}catch(InvalidArgumentException $e){}
echo "Workflow tests passed\n";
