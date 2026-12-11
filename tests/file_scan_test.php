<?php
declare(strict_types=1);
require __DIR__.'/../lib/file_scan.php';
function eq($a,$b):void{if($a!==$b)throw new RuntimeException('Unexpected scan decision');}
eq(hp_scan_ready([]),false);
eq(hp_scan_result(['data'=>['attributes'=>['status'=>'queued']]]),'scanning');
foreach([['malicious'=>1,'suspicious'=>0,'undetected'=>2,'expect'=>'blocked'],['malicious'=>0,'suspicious'=>1,'undetected'=>2,'expect'=>'blocked'],['malicious'=>0,'suspicious'=>0,'undetected'=>2,'expect'=>'approved'],['malicious'=>0,'suspicious'=>0,'undetected'=>0,'expect'=>'error'],['malicious'=>0,'suspicious'=>0,'undetected'=>2,'timeout'=>1,'expect'=>'error']] as $v){$expected=$v['expect'];unset($v['expect']);eq(hp_scan_result(['data'=>['attributes'=>['status'=>'completed','stats'=>$v]]]),$expected);}
echo "Scan decision tests passed\n";
