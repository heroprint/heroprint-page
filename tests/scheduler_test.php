<?php
declare(strict_types=1);
require __DIR__.'/../lib/scheduler.php';
$key=str_repeat('a',64);
foreach([[$key,$key,true],[$key,str_repeat('b',64),false],['','',false],['x','x',false],[$key,$key.' ',false],[$key,substr($key,1),false],[$key,strtoupper($key),false]] as [$stored,$given,$expected]){
 if(hp_scheduler_authorized($stored,$given)!==$expected)throw new RuntimeException('Scheduler auth test failed');
}
echo "Scheduler authentication tests passed\n";
