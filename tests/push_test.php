<?php
declare(strict_types=1);
require __DIR__.'/../lib/web_push.php';
function ck(bool $b):void{if(!$b)throw new RuntimeException('Push test failed');}
ck(count(hp_push_events())===5);
ck(hp_push_endpoint_valid('https://web.push.apple.com/a'));
ck(!hp_push_endpoint_valid('https://web.push.apple.com.evil.example/a'));
ck(!hp_push_endpoint_valid('https://localhost/a'));
ck(!hp_push_endpoint_valid('https://web.push.apple.com:444/a'));
ck(hp_push_url('/admin/orders.php?order=4')==='/admin/orders.php?order=4');
ck(hp_push_url('//evil.example/')==='/admin/');
ck(!hp_push_keys_valid('bad','bad'));
echo "Push validation passed\n";
