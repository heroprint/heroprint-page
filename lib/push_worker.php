<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/database.php';require_once __DIR__.'/web_push.php';
$config=require dirname(__DIR__,2).'/heroprint-private/contact-config.php';
$db=hp_db($config);
// Optional IMAP polling; existing mailbox import is read-only.
if(!empty($config['push_poll_imap'])){try{require_once __DIR__.'/inbound_mail.php';hp_inbound_sync($db,$config);}catch(Throwable $e){error_log('HEROPRINT scheduled IMAP unavailable: '.get_class($e));}}
echo json_encode(hp_push_dispatch($db,$config)).PHP_EOL;
