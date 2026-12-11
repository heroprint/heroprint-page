<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $status, string $message, array $extra = []): never {
    http_response_code($status);
    echo json_encode(['ok' => $status === 200, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}
function field(string $key): string {
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) reply(400, 'Ungültige Eingabe.');
    return trim($value);
}
function limitRequests(string $dir, string $key, int $max, int $window): void {
    $file = fopen($dir . '/' . $key . '.json', 'c+');
    if (!$file) throw new RuntimeException('Rate limit storage unavailable');
    try {
        if (!flock($file, LOCK_EX)) throw new RuntimeException('Rate limit lock unavailable');
        $now = time();
        $raw = stream_get_contents($file);
        $old = json_decode($raw ?: '[]', true);
        $hits = array_values(array_filter(is_array($old) ? $old : [], static fn($v) => is_int($v) && $v > $now - $window));
        if (count($hits) >= $max) {
            flock($file, LOCK_UN);
            fclose($file);
            header('Retry-After: ' . max(1, $window - ($now - min($hits))));
            reply(429, 'Zu viele Anfragen. Bitte versuche es später erneut.');
        }
        $hits[] = $now;
        rewind($file);
        if (!ftruncate($file, 0) || fwrite($file, json_encode($hits)) === false || !fflush($file)) throw new RuntimeException('Rate limit write failed');
    } finally { if (is_resource($file)) fclose($file); }
}

if (($_SERVER['REQUEST_METHOD']??'')==='GET'&&($_GET['upload_config']??'')==='1'){
 try{
 $config=require dirname(__DIR__).'/heroprint-private/contact-config.php';
 require __DIR__.'/lib/database.php';require __DIR__.'/lib/project_files.php';
 $db=hp_db($config);$enabled=hp_public_upload_enabled($db,$config);
 reply(200,'Upload configuration',['enabled'=>$enabled,'limits'=>$enabled?hp_public_upload_limits($db):null]);
 }catch(Throwable $e){reply(200,'Upload configuration',['enabled'=>false]);}
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); reply(405, 'Nur POST ist erlaubt.');
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65*1048576) reply(413, 'Anfrage zu groß.');
if (field('website') !== '') reply(400, 'Anfrage abgelehnt.');
$name = field('name'); $email = field('email'); $project = field('project'); $url = field('model_url'); $token = field('cf-turnstile-response'); $phone=field('phone');
if(strlen($phone)>80||!preg_match('~^[0-9+()./ -]*$~D',$phone))reply(400,'Bitte prüfe deine Telefonnummer.');
if ($name === '' || strlen($name) > 480 || preg_match('/[\r\n\x00]/', $name) ||
    strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    $project === '' || strlen($project) > 20000 ||
    ($url !== '' && (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true))) ||
    !preg_match('//u', $name . $project . $url)) reply(400, 'Bitte prüfe deine Eingaben.');
if ($token === '' || strlen($token) > 2048) reply(400, 'Bitte bestätige die Sicherheitsprüfung.');

try {
    $stage = 'config';
    // STRATO SFTP: /home and /heroprint-private are siblings.
    $private = dirname(__DIR__) . '/heroprint-private';
    if (!is_readable($private . '/contact-config.php')) throw new RuntimeException('Configuration unavailable');
    $config = require $private . '/contact-config.php';
    if (!is_array($config) || empty($config['smtp_password']) || empty($config['turnstile_secret']) || empty($config['rate_limit_key'])) throw new RuntimeException('Configuration missing');
    $stage = 'rate-limit';
    $rateDir = $private . '/rate-limit';
    if (!is_dir($rateDir) && !mkdir($rateDir, 0700, true) && !is_dir($rateDir)) throw new RuntimeException('Rate limit unavailable');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    limitRequests($rateDir, hash_hmac('sha256', $ip, $config['rate_limit_key']), 10, 900);
    // Global attempt limit also constrains distributed traffic.
    limitRequests($rateDir, 'global-attempts', 120, 900);
    // Opportunistic cleanup of expired per-IP records; avoid deleting active files.
    if (random_int(1, 100) === 1) {
        foreach (glob($rateDir . '/*.json') ?: [] as $path) {
            if (preg_match('/\/[a-f0-9]{64}\.json$/', $path) && filemtime($path) < time() - 86400) @unlink($path);
        }
    }
    $stage = 'turnstile';
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['secret'=>$config['turnstile_secret'], 'response'=>$token]), CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>10]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if (!is_string($body) || $code !== 200) throw new RuntimeException('Turnstile unavailable');
    $verify = json_decode($body, true);
    if (($verify['success'] ?? false) !== true || ($verify['action'] ?? '') !== 'contact' ||
        !in_array($verify['hostname'] ?? '', ['heroprint.de','www.heroprint.de'], true)) reply(400, 'Sicherheitsprüfung fehlgeschlagen. Bitte versuche es erneut.');
    $stage = 'send-limit';
    limitRequests($rateDir, 'sent-' . hash_hmac('sha256', $ip, $config['rate_limit_key']), 5, 900);
    limitRequests($rateDir, 'global-sent', 50, 900);
    $stage = 'database';
    require __DIR__ . '/lib/database.php';
    $db = hp_db($config);
    require __DIR__.'/lib/project_files.php';
    $hasFiles=isset($_FILES['files'])&&is_array($_FILES['files']['error']??null)&&array_filter($_FILES['files']['error'],static fn($e)=>$e!==UPLOAD_ERR_NO_FILE);
    if($hasFiles&&(!hp_public_upload_enabled($db,$config)||field('scan_notice')!=='1'))reply(400,'Dateiupload derzeit nicht freigegeben oder Sicherheitshinweis fehlt.');
    if(!$hasFiles&&(int)($_SERVER['CONTENT_LENGTH']??0)>32768)reply(413,'Anfrage zu groß.');
    // Persist before attempting any email; failures never discard the request.
    $stored = hp_store_unique($db, $name, $email, $url, $project, (int)($config['duplicate_window_seconds'] ?? 600),$phone);
    $requestId = $stored['request_id'];
    if ($stored['duplicate']) reply(200, 'Deine identische Anfrage ist bereits angekommen. Du musst sie nicht erneut absenden.', $stored+['attachment_error'=>(bool)$hasFiles]);
    $uploadError=false;
    if($hasFiles){try{hp_project_upload($db,$requestId,$_FILES['files'],true,true);}catch(Throwable $e){$uploadError=true;}}
    $internalSent = false; $customerSent = false;
    try {
    $stage = 'mailer-library';
    require __DIR__ . '/vendor/phpmailer/src/Exception.php';
    require __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
    require __DIR__ . '/vendor/phpmailer/src/SMTP.php';
    $stage = 'smtp';
    $mail = new PHPMailer(true);
    $mail->isSMTP(); $mail->Host = 'smtp.strato.de'; $mail->Port = 465;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; $mail->SMTPAuth = true;
    $mail->Username = 'anfrage@heroprint.de'; $mail->Password = $config['smtp_password'];
    $mail->Timeout = 12; $mail->CharSet = 'UTF-8';
    $mail->setFrom('anfrage@heroprint.de', 'HEROPRINT Website');
    $mail->addAddress('info@heroprint.de'); $mail->addReplyTo($email, $name);
    $mail->Subject = '[' . $requestId . '] Neue Projektanfrage | HEROPRINT';
    $mail->AltBody = "Neue Projektanfrage $requestId\n\nName: $name\nE-Mail: $email\nTelefon: $phone\nModell-Link: " . ($url ?: 'Nicht angegeben') . "\n\nProjektbeschreibung:\n$project";
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeName = $escape($name);
    $safeEmail = $escape($email);
    $safeProject = nl2br($escape($project), false);
    $replyLink = $escape('mailto:' . rawurlencode($email) . '?subject=' . rawurlencode('Re: [' . $requestId . '] Deine Projektanfrage | HEROPRINT'));
    $model = '<p style="color:#64748b;margin:0">Kein Modell-Link angegeben.</p>';
    if ($url !== '') {
        $safeUrl = $escape($url);
        $host = $escape((string)parse_url($url, PHP_URL_HOST));
        $model = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td bgcolor="#e0f2fe" style="padding:16px;border-radius:8px;word-break:break-all"><strong style="color:#075985">' . $host . '</strong><br><a href="' . $safeUrl . '" style="color:#0369a1;font-weight:bold">Eingereichtes 3D-Modell ansehen &#8599;</a><br><span style="font-size:12px;color:#475569">' . $safeUrl . '</span></td></tr></table>';
    }
    $mail->isHTML(true);
    $mail->Body = <<<HTML
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#e8edf3;font-family:Arial,Helvetica,sans-serif;color:#101827">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#e8edf3"><tr><td align="center" style="padding:24px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;background:#ffffff;border-radius:12px;overflow:hidden">
<tr><td bgcolor="#0b1019" style="padding:28px 30px;border-bottom:4px solid #16bde9">
<div style="font-size:30px;font-weight:bold;letter-spacing:2px;color:#24c9ed">HEROPRINT</div>
<div style="font-size:11px;letter-spacing:1px;color:#a6b0bd;margin-top:8px">3D-DRUCK &middot; CAD &middot; KLEINSERIE</div></td></tr>
<tr><td style="padding:30px;background:#ffffff">
<div style="font-size:11px;color:#64748b;letter-spacing:1px;font-weight:bold">WEBSITE-KONTAKTFORMULAR</div>
<h1 style="font-size:26px;margin:10px 0;color:#101827">Neue Projektanfrage</h1><p style="font-size:18px;color:#0878d1;font-weight:bold">$requestId</p>
<p style="color:#475569;font-size:15px;line-height:1.6;margin:0 0 24px">Eine neue Anfrage wurde über deine HEROPRINT-Website eingereicht.</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f1f5f9" style="border-radius:8px">
<tr><td style="padding:18px 18px 6px;font-size:11px;letter-spacing:1px;color:#64748b;font-weight:bold">KUNDENINFORMATIONEN</td></tr>
<tr><td style="padding:10px 18px;border-bottom:1px solid #dbe3ec"><span style="font-size:12px;color:#64748b">Name</span><br><strong style="font-size:16px;color:#101827;word-break:break-word">$safeName</strong></td></tr>
<tr><td style="padding:12px 18px 18px"><span style="font-size:12px;color:#64748b">E-Mail-Adresse</span><br><a href="$replyLink" style="color:#0369a1;word-break:break-all">$safeEmail</a></td></tr></table>
<h2 style="font-size:17px;margin:24px 0 10px;color:#101827">Projektbeschreibung</h2>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f1f5f9"><tr><td style="padding:18px;line-height:1.65;font-size:15px;color:#334155;word-break:break-word;overflow-wrap:anywhere">$safeProject</td></tr></table>
<h2 style="font-size:17px;margin:24px 0 10px;color:#101827">3D-Modell</h2>
$model
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:24px"><tr><td align="center" bgcolor="#0878d1" style="border-radius:8px"><a href="$replyLink" style="display:block;padding:15px;color:#ffffff;text-decoration:none;font-weight:bold">Kundenanfrage beantworten &#8594;</a></td></tr></table>
<p style="font-size:12px;color:#16834a;margin:22px 0 0">&#10003; Cloudflare-Sicherheitsprüfung bestanden</p>
</td></tr><tr><td align="center" bgcolor="#0b1019" style="padding:20px;color:#a6b0bd;font-size:12px;line-height:1.6">Automatisch generiert über www.heroprint.de<br>HEROPRINT &middot; Interne Projektanfrage</td></tr>
</table></td></tr></table></body></html>
HTML;
    $mail->send();
    $internalSent = true;
    } catch (Throwable $e) { error_log('HEROPRINT internal mail failed: ' . get_class($e)); }
    hp_mail_status($db,$requestId,'internal',$internalSent?'sent':'failed');
    try {
        // Separate message and recipients; never echo unverified customer content to third parties.
        $confirmation = new PHPMailer(true);
        $confirmation->isSMTP(); $confirmation->Host='smtp.strato.de'; $confirmation->Port=465;
        $confirmation->SMTPSecure=PHPMailer::ENCRYPTION_SMTPS; $confirmation->SMTPAuth=true;
        $confirmation->Username='anfrage@heroprint.de'; $confirmation->Password=$config['smtp_password'];
        $confirmation->Timeout=12; $confirmation->CharSet='UTF-8';
        $confirmation->setFrom('anfrage@heroprint.de','HEROPRINT');
        $confirmation->addAddress($email); $confirmation->addReplyTo('info@heroprint.de','HEROPRINT');
        $confirmation->Subject='[' . $requestId . '] Deine Anfrage ist angekommen!';
        $confirmation->isHTML(true);
        $confirmation->AltBody="Vielen Dank für deine Anfrage bei HEROPRINT. Deine Anfrage-ID: $requestId. Wir melden uns schnellstmöglich. Bei Rückfragen: info@heroprint.de.";
        $confirmation->Body=<<<HTML
<!doctype html><html lang="de"><meta charset="utf-8"><body style="margin:0;background:#e8edf3;font-family:Arial,sans-serif"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 10px"><table role="presentation" width="100%" style="max-width:640px;background:#fff" cellpadding="0" cellspacing="0"><tr><td bgcolor="#0b1019" style="padding:28px;color:#24c9ed;border-bottom:4px solid #16bde9;font-size:30px;font-weight:bold">HEROPRINT<br><span style="font-size:11px;color:#a6b0bd">3D-DRUCK · CAD · KLEINSERIE</span></td></tr><tr><td style="padding:30px;color:#101827"><h1 style="font-size:24px">Deine Anfrage ist angekommen!</h1><p style="line-height:1.6">Vielen Dank für dein Interesse an HEROPRINT. Wir haben deine Anfrage erhalten und melden uns schnellstmöglich bei dir.</p><table role="presentation" width="100%" bgcolor="#f1f5f9"><tr><td align="center" style="padding:24px"><span style="font-size:12px;color:#64748b">DEINE ANFRAGE-ID</span><br><strong style="font-size:25px;color:#0878d1">$requestId</strong><br><span style="color:#16834a">Erfolgreich eingegangen</span></td></tr></table><p style="line-height:1.6">Bitte gib bei Rückfragen diese ID an. Dies ist eine Eingangsbestätigung, noch keine Auftragsannahme.</p><p>Viele Grüße<br>Dein HEROPRINT-Team</p><p><a href="mailto:info@heroprint.de" style="color:#0878d1">info@heroprint.de</a></p></td></tr><tr><td bgcolor="#0b1019" align="center" style="padding:20px;color:#a6b0bd;font-size:12px">www.heroprint.de</td></tr></table></td></tr></table></body></html>
HTML;
        $confirmation->send(); $customerSent=true;
    } catch(Throwable $e) { error_log('HEROPRINT customer mail failed: ' . get_class($e)); }
    hp_mail_status($db,$requestId,'customer',$customerSent?'sent':'failed');
    reply(200,'Anfrage gespeichert.',['request_id'=>$requestId,'confirmation_sent'=>$customerSent,'attachment_error'=>$uploadError]);
} catch (Throwable $e) {
    // Do not log request content, credentials, or SMTP debug output.
    error_log('HEROPRINT contact: ' . ($stage ?? 'unknown') . ' / ' . get_class($e));
    $reference = ['config'=>'C01','rate-limit'=>'C02','turnstile'=>'C03','send-limit'=>'C04','mailer-library'=>'C05','smtp'=>'C06','database'=>'C07'][$stage ?? ''] ?? 'C00';
    reply(503, 'Versand derzeit nicht möglich (' . $reference . '). Bitte versuche es später erneut oder schreibe an info@heroprint.de.');
}
