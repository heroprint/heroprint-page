#!/usr/bin/env python3
"""Build a restricted QA copy; no credentials or production records enter this bundle."""
import pathlib, shutil, sys, re
src=pathlib.Path(__file__).resolve().parents[1]
dst=pathlib.Path(sys.argv[1]).resolve()
if dst.exists(): raise SystemExit("QA output must not exist")
dst.mkdir(parents=True)
for folder in ("admin","lib","vendor"):
    shutil.copytree(src/folder,dst/folder)
def edit(path,old,new,expected=None):
    p=dst/path
    s=p.read_text()
    n=s.count(old)
    if n==0 or (expected is not None and n!=expected):
        raise SystemExit("QA build contract changed: "+path+" "+str(n))
    p.write_text(s.replace(old,new))
# All app-local admin paths refer to the QA copy, including login redirects.
for p in (dst/"admin").rglob("*"):
    if p.is_file() and p.suffix in (".php",".js",".webmanifest"):
        p.write_text(p.read_text().replace("/admin/","/qa/admin/"))
for path in ("admin/bootstrap.php","admin/index.php"):
    edit(path,"HEROPRINTADMIN","HEROPRINTQA")
    edit(path,"dirname(__DIR__,2).'/heroprint-private/contact-config.php'","dirname(__DIR__,3).'/heroprint-private/qa/contact-config.php'",1)
    edit(path,"X-Frame-Options: DENY","X-Frame-Options: SAMEORIGIN")
    edit(path,"frame-ancestors 'none'","frame-ancestors 'self'")
    edit(path,"$db=hp_db($config);","$db=hp_qa_db($config);",1)
# A QA marker and an exact database check are mandatory on every connection.
p=dst/"lib/database.php"
p.write_text(p.read_text()+"""
function hp_qa_db(array $c):PDO{
 if(($c['qa_only']??false)!==true||empty($c['db_name']))throw new RuntimeException('QA configuration required');
 $db=hp_db($c);
 if($db->query('SELECT DATABASE()')->fetchColumn()!==$c['db_name'])throw new RuntimeException('QA database mismatch');
 if($db->query('SELECT marker FROM hp_qa_environment WHERE id=1')->fetchColumn()!=='HEROPRINT_QA_ONLY')throw new RuntimeException('QA database marker missing');
 return $db;
}
""")
# Force test-only orders; do not make real SMTP connections even if a future
# misconfiguration adds a password. Mock the two known send paths explicitly.
edit("lib/workflow_order.php"," $address=hp_portal_address($address);"," $test=true;\\n $address=hp_portal_address($address);".replace("\\n","\n"),1)
edit("admin/quotes.php","$mail->send();","/* QA: simulated SMTP; no network */",2)
edit("lib/order_mail.php"," require_once __DIR__.'/../vendor/phpmailer/src/Exception.php';"," return; // QA: simulated mail; no network\n require_once __DIR__.'/../vendor/phpmailer/src/Exception.php';",1)
edit("lib/web_push.php"," $titles=hp_push_events();"," return; // QA: no push queue\n $titles=hp_push_events();",1)
edit("lib/customer_portal.php","($settings['portal_live']??'0')!=='1'","true")
edit("lib/inbound_mail.php","function hp_inbound_sync(PDO $db,array $config):int{","function hp_inbound_sync(PDO $db,array $config):int{\n return 0; // QA: never connect to IMAP",1)
edit("lib/web_push.php","function hp_push_ready(array $config):bool{","function hp_push_ready(array $config):bool{\n return false;",1)
edit("lib/file_scan.php","function hp_scan_ready(array $c):bool{","function hp_scan_ready(array $c):bool{ return false; ",1)
# Hard block production integration routes and upload/download. No public
# contact, scheduler, portal or order endpoint is copied.
edit("admin/workflow.php","hp_project_upload($db,$id,$_FILES['files']??[],p('scan_notice')==='1');","throw new InvalidArgumentException('Dateiupload in QA deaktiviert.');",1)
edit("lib/project_files.php","dirname(__DIR__,2).'/heroprint-private/uploads/quarantine'","dirname(__DIR__,3).'/heroprint-private/qa/uploads/quarantine'",1)
edit("lib/scheduler.php","dirname(__DIR__,2).'/heroprint-private/scheduler'","dirname(__DIR__,3).'/heroprint-private/qa/scheduler'",1)
edit("admin/admin-app.js","if('serviceWorker' in navigator&&window.isSecureContext)","if(false)")
for path in ("settings.php","notifications.php","file-download.php"):
    (dst/"admin"/path).write_text("""<?php
require __DIR__.'/bootstrap.php';
http_response_code(403);
exit('In der QA-Sandbox deaktiviert.');
""")
(dst/"admin/sw.js").unlink(missing_ok=True)
# Allow only the actual supported admin pages; forbid QA links to production
# customer portal by replacing their origin with an intentionally dead QA path.
for p in (dst/"lib").glob("*.php"):
    s=p.read_text().replace("https://www.heroprint.de/angebot/","https://heroprint.de/qa/disabled-portal/")
    p.write_text(s)
for p in (dst/"admin").rglob("*.php"):
    s=p.read_text()
    s=re.sub(r"PROJECT MANAGEMENT · 2\.[012]","PROJECT MANAGEMENT · 2.3 QA",s)
    s=s.replace("HEROPRINT · 2.1","HEROPRINT · 2.3 QA").replace("HEROPRINT · 2.2","HEROPRINT · 2.3 QA")
    p.write_text(s)
# Persistent QA warning and link to a real narrow iframe viewport.
p=dst/"admin/components/navigation.php"
s=p.read_text().replace("    $items = [","    echo '<p class=\"notice\" role=\"status\">QA-SANDBOX · Nur Testdaten · Mail/Push simuliert</p><p><a href=\"preview.php\">Mobile Preview</a></p>';\n    $items = [",1)
p.write_text(s)
# Login redirects must allow the preview page too.
edit("admin/components/return-path.php", "clients\\\\.php)?", "clients\\\\.php|preview\\\\.php)?",1)
# No service worker, no external scripts, no direct access to private code.
(dst/".htaccess").write_text("Options -Indexes\n")
for path in ("lib","vendor"):
    (dst/path/".htaccess").write_text("Require all denied\n")
shutil.copy(src/"deploy/qa-preview.php",dst/"admin/preview.php")
shutil.copy(src/"deploy/qa-preview.css",dst/"admin/qa-preview.css")
shutil.copy(src/"deploy/qa-preview.js",dst/"admin/qa-preview.js")
# Refuse to publish if an outbound SMTP call survives in active code.
for p in (dst/"admin").rglob("*.php"):
    if "->send();" in p.read_text(): raise SystemExit("Unexpected QA mail path: "+str(p))
print("QA_BUILD_OK")
