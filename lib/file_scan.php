<?php
declare(strict_types=1);
// Only commercial private scanning; never fall back to the public API.
function hp_scan_ready(array $c):bool{return ($c['vt_private_enabled']??false)===true&&($c['vt_private_verified']??false)===true&&is_string($c['vt_api_key']??null)&&strlen($c['vt_api_key'])>=32&&function_exists('curl_init');}
function hp_scan_result(array $response):string{
 $a=$response['data']['attributes']??[];
 if(($a['status']??'')!=='completed')return 'scanning';
 $s=$a['stats']??null;
 if(!is_array($s)||!isset($s['malicious'],$s['suspicious'],$s['undetected'])||!is_int($s['malicious'])||!is_int($s['suspicious'])||!is_int($s['undetected']))return 'error';
 if($s['malicious']>0||$s['suspicious']>0)return 'blocked';
 // A report without any successful engine results cannot establish a clean result.
 if($s['malicious']!==0||$s['suspicious']!==0||$s['undetected']<=0)return 'error';
 foreach(['failure','timeout','confirmed-timeout','type-unsupported'] as $k)if(($s[$k]??0)!==0)return 'error';
 return 'approved';
}
function hp_scan_http(array $c,string $endpoint,?array $fields=null):array{
 if(!hp_scan_ready($c))throw new RuntimeException('Private scanner disabled');
 if(!preg_match('~^/(?:private/files|private/analyses/[A-Za-z0-9_-]{1,250})$~D',$endpoint))throw new RuntimeException('Invalid scan endpoint');
 $ch=curl_init('https://www.virustotal.com/api/v3'.$endpoint);
 $body='';curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['x-apikey: '.$c['vt_api_key'],'accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>1048576)return 0;$body.=$chunk;return strlen($chunk);}]);
 if($fields!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$fields);
 try{$ok=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($ok===false||$code<200||$code>=300)throw new RuntimeException('Scan request failed');return json_decode($body,true,512,JSON_THROW_ON_ERROR);}finally{curl_close($ch);}
}
function hp_scan_path(array $row):string{
 $key=$row['storage_key']??'';if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('Invalid storage key');
 $path=dirname(__DIR__,2).'/heroprint-private/uploads/quarantine/'.$key;
 if(is_link($path)||!is_file($path)||!hash_equals($row['sha256'],hash_file('sha256',$path)))throw new RuntimeException('File integrity failure');
 return $path;
}
function hp_scan_one(PDO $db,array $c):string{
 if(!hp_scan_ready($c))return 'disabled';
 // The scheduler already holds a nonblocking, exclusive process lock.
 $q=$db->query("SELECT * FROM hp_project_files WHERE status IN ('quarantine','scanning') AND scan_attempts<20 AND (scan_after IS NULL OR scan_after<=UTC_TIMESTAMP()) ORDER BY COALESCE(scan_after,created_at),id LIMIT 1");$row=$q->fetch();if(!$row)return 'idle';
 $id=(int)$row['id'];$attempt=(int)$row['scan_attempts']+1;$next=$attempt>=20?'error':$row['status'];
 try{
 $path=hp_scan_path($row);
 if($row['status']==='quarantine'){
 // Direct private API uploads limited to 32 MB; larger files remain blocked.
 if((int)$row['bytes']>32*1024*1024)throw new RuntimeException('Private direct upload size exceeded');
 $res=hp_scan_http($c,'/private/files',['file'=>new CURLFile($path,'application/octet-stream','project-file.'.strtolower(pathinfo($row['original_name'],PATHINFO_EXTENSION)))]);
 $analysis=$res['data']['id']??'';if(!is_string($analysis)||!preg_match('/^[A-Za-z0-9_-]{1,250}$/D',$analysis))throw new RuntimeException('Invalid analysis identifier');
 $db->prepare("UPDATE hp_project_files SET status='scanning',scan_id=?,scan_attempts=0,scan_after=TIMESTAMPADD(SECOND,60,UTC_TIMESTAMP()) WHERE id=? AND status='quarantine'")->execute([$analysis,$id]);return 'submitted';
 }
 $res=hp_scan_http($c,'/private/analyses/'.$row['scan_id']);$result=hp_scan_result($res);
 if($result==='scanning'&&$attempt>=20)$result='error';
 $db->prepare("UPDATE hp_project_files SET status=?,scan_attempts=?,scan_after=TIMESTAMPADD(SECOND,60,UTC_TIMESTAMP()),scanned_at=IF(?='scanning',NULL,UTC_TIMESTAMP()) WHERE id=? AND status='scanning'")->execute([$result,$attempt,$result,$id]);return $result;
 }catch(Throwable $e){
 $db->prepare('UPDATE hp_project_files SET status=?,scan_attempts=?,scan_after=TIMESTAMPADD(SECOND,300,UTC_TIMESTAMP()) WHERE id=?')->execute([$next,$attempt,$id]);return 'error';
 }
}
