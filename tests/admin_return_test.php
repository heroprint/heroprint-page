<?php
declare(strict_types=1);
require __DIR__.'/../admin/components/return-path.php';
foreach(['/admin/orders.php?order=4','/admin/index.php?request=HP-2026-0010','/admin/quotes.php?view=messages&request=HP-2026-0010'] as $url)if(hp_admin_return_path($url)!==$url)throw new RuntimeException('Valid deep link rejected');
foreach(['https://evil.example/','//evil.example/','/admin/../contact.php','/admin/index.php?export=csv','/admin/index.php?request=%0d%0a','/admin/index.php?request[]=x'] as $url)if(hp_admin_return_path($url)!=='/admin/')throw new RuntimeException('Unsafe redirect accepted');
echo "Deep link tests passed\n";
