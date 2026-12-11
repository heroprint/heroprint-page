<?php
declare(strict_types=1);
require __DIR__.'/../lib/inbound_attachments.php';
function check(bool $x):void{if(!$x)throw new RuntimeException('Attachment regression');}
$p=(object)['type'=>3,'disposition'=>'ATTACHMENT','dparameters'=>[(object)['attribute'=>'filename','value'=>'model.stl']],'encoding'=>3,'bytes'=>40];
$root=(object)['type'=>1,'parts'=>[(object)['type'=>0],$p,(object)['type'=>2,'parts'=>[$p]]]];
$a=hp_attachment_parts($root);check(count($a)===1&&$a[0]['section']==='2'&&$a[0]['name']==='model.stl');
check(hp_attachment_decode(base64_encode('solid model'),3,100)==='solid model');
check(hp_attachment_decode('%%%INVALID',3,100)===null);
check(hp_attachment_decode(base64_encode('1234'),3,3)===null);
echo "Attachment parser tests passed\n";
