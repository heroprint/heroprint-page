<?php
declare(strict_types=1);
// Only local, read-only management detail routes; never replay a POST or accept external redirects.
function hp_admin_return_path(mixed $path):string{
 if(!is_string($path)||strlen($path)>300)return '/admin/';
 if(!preg_match('~^/admin/(?:index\.php|orders\.php|quotes\.php|inbox\.php|processing\.php|notifications\.php|dashboard\.php|settings\.php|workflow\.php|board\.php|new\.php|clients\.php)?(?:\?[A-Za-z0-9%&=_-]+)?$~D',$path))return '/admin/';
 $query=[];parse_str((string)parse_url($path,PHP_URL_QUERY),$query);
 $allowed=['request','order','quote','view','status','section','client','kind','phase','tab'];
 foreach($query as $k=>$v){if(!in_array($k,$allowed,true)||!is_string($v)||!preg_match('/^[A-Za-z0-9 _-]{1,80}$/D',$v))return '/admin/';}
 return $path;
}
