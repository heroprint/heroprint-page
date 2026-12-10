<?php
// Copy to /heroprint-private/contact-config.php, sibling of /home. Never commit secrets.
return [
    'smtp_password' => 'HIER_SMTP_PASSWORT_EINTRAGEN',
    'turnstile_secret' => 'HIER_TURNSTILE_SECRET_EINTRAGEN',
    'rate_limit_key' => 'HIER_LANGEN_ZUFAELLIGEN_SCHLUESSEL_EINTRAGEN',
    'db_host' => 'DEIN_DB_SERVER',
    'db_port' => 3306,
    'db_name' => 'DEINE_DB',
    'db_user' => 'DEIN_DB_BENUTZER',
    'db_password' => 'DEIN_DB_PASSWORT',
    'push_public_key' => '',
    'push_private_key' => '',
    'push_poll_imap' => false,
    'admin_username' => 'admin',
    'admin_password_hash' => 'DEIN_PASSWORT_HASH',
];
