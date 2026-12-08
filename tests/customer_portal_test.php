<?php
declare(strict_types=1);
require __DIR__.'/../lib/customer_portal.php';
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "OK: $label\n";}
$t=hp_portal_token();verify(strlen($t)===64,'Token length');verify(hp_portal_hash($t)===hash('sha256',$t),'Token hash');verify($t!==hp_portal_token(),'Independent tokens');
try{hp_portal_hash('invalid');throw new RuntimeException('Invalid token accepted');}catch(InvalidArgumentException $e){}
$a=['first_name'=>'Max','last_name'=>'Müller','street'=>'Musterstraße','house_number'=>'12a','postal_code'=>'58239','city'=>'Schwerte'];
verify(hp_portal_address($a)['country']==='DE','German address');
try{hp_portal_address(array_replace($a,['postal_code'=>'abc']));throw new RuntimeException('Invalid postal code accepted');}catch(InvalidArgumentException $e){}
try{hp_portal_address(array_replace($a,['first_name'=>'']));throw new RuntimeException('Missing name accepted');}catch(InvalidArgumentException $e){}
