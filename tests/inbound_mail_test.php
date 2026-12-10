<?php
declare(strict_types=1);
require __DIR__.'/../lib/inbound_mail.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function part(string $subtype,int $encoding=0,array $extra=[]):object{return (object)($extra+['type'=>0,'subtype'=>$subtype,'encoding'=>$encoding,'bytes'=>0]);}
function multi(array $parts):object{return (object)['type'=>1,'subtype'=>'MIXED','parts'=>$parts,'bytes'=>999999];}
check(hp_inbound_extract(part('PLAIN'),fn($s)=>"Frage\r\nMFG")==="Frage\nMFG",'plain');
check(hp_inbound_extract(part('HTML',4),fn($s)=>'<html><head><style>bad</style></head><body><p>Frage</p><p>MFG</p><script>bad()</script></body></html>')==="Frage\nMFG",'html only');
$nested=multi([multi([part('HTML'),part('PLAIN',3)]),part('PLAIN',0,['disposition'=>'ATTACHMENT'])]);
check(hp_inbound_extract($nested,fn($s)=>$s==='1.2'?base64_encode("Frage\nMFG"):'wrong')==="Frage\nMFG",'nested MIME, oversized container');
check(hp_inbound_extract(multi([part('PLAIN'),part('HTML')]),fn($s)=>$s==='1'?' ':'<p>Frage &amp; Antwort</p>')==='Frage & Antwort','empty plain fallback');
check(hp_inbound_extract(part('PLAIN',4,['parameters'=>[(object)['attribute'=>'charset','value'=>'ISO-8859-1']]]),fn($s)=>'Gr=FC=DFe')==='Grüße','charset');
check(hp_inbound_extract(multi([part('PLAIN',0,['disposition'=>'ATTACHMENT'])]),fn($s)=>'secret')===HP_INBOUND_FALLBACK,'ignore attachment');
check(hp_inbound_extract(part('PLAIN',0,['bytes'=>HP_INBOUND_MAX+1]),fn($s)=>'too big')===HP_INBOUND_FALLBACK,'size limit');
echo "Inbound mail parser tests passed\n";
