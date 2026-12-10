# HEROPRINT Website

Mobile-first Landingpage für HEROPRINT – 3D-Druck, CAD, Einzelteile und Kleinserien.

## GitHub Pages
1. Inhalt dieses Ordners in ein GitHub-Repository hochladen.
2. In GitHub: **Settings → Pages**.
3. Unter **Build and deployment**: `Deploy from a branch` wählen.
4. Branch `main`, Ordner `/ (root)` auswählen und speichern.

Die Seite benötigt keinen Build-Prozess und keine npm-Abhängigkeiten. GSAP wird über jsDelivr geladen.

## Vor Livegang anpassen
- Kontaktformular auf STRATO konfigurieren und testen (siehe unten).
- Etsy-Shop-Link ergänzen, sobald der Shop online ist.
- Impressum und Datenschutzerklärung ergänzen.
- Eigene echte Projektfotos können jederzeit in `assets/` ersetzt werden.

## STRATO: Kontaktformular (PHP 8.4)
- PHP mit cURL und OpenSSL; ausgehende HTTPS- und SMTP-Verbindungen erforderlich.
- Website-Dateien inklusive contact.php und vendor/ in das Zielverzeichnis von heroprint.de unter htdocs hochladen. GitHub Pages führt PHP nicht aus.
- Auf derselben Ebene wie /home einen Ordner heroprint-private anlegen (nicht öffentlich; ggf. SFTP-Hauptzugang erforderlich). Dort config.example.php als contact-config.php speichern, die drei Platzhalter ersetzen. Für rate_limit_key beispielsweise 64 zufällige Hex-Zeichen verwenden (Passwortgenerator). PHP muss im privaten Ordner lesen und schreiben können. Keine Zugangsdaten in GitHub.
- Turnstile: heroprint.de und www.heroprint.de als Hostnamen; Aktion contact. Site Key ist öffentlich im HTML hinterlegt.
- SMTP: anfrage@heroprint.de -> info@heroprint.de, Reply-To Besucher. Port 465 TLS.
- Test: gültige Anfrage, ungültige E-Mail, POST ohne Token (400), abgelaufener Token, Mehrfachanfragen (429), Empfang und Reply-To prüfen. HTTPS und Datenschutz/Impressum vor Livegang prüfen.
- PHPMailer 7.4.1 (LGPL-2.1), unveränderte SMTP-Klassen unter vendor/phpmailer. Bei Updates Sicherheitsversionen prüfen.

## Management 1.0
Import install/schema.sql via phpMyAdmin before replacing contact.php. Add DB settings and admin password hash to private config. Admin at /admin/. Do not upload install/ to webspace. Existing emails are not imported. Test DB, both emails and admin before live use.

## Management 1.1 development
Back up DB; import install/001_quote_management.sql before deploying admin files. Additive migration. Draft quotes, calculation, PDF snapshots, versioning and outgoing customer communication are implemented; live verification pending. Existing contact flow unchanged.

### 1.1 deployment and verification (development branch)
1. Export a full database backup and back up existing web files.
2. Import install/001_quote_management.sql, install/002_quote_delivery.sql and install/003_customers_calculation.sql in this order via phpMyAdmin. Do not upload install/ to the web root.
3. Upload admin/ and lib/ (including hidden .htaccess). Existing contact-config.php remains unchanged. PHP requires PDO MySQL, mbstring and iconv in addition to the existing SMTP requirements.
4. Log in and set full legal issuer name, business address and applicable tax wording under Einstellungen before sending a quote. Check legal terms, delivery and payment conditions separately; no binding customer checkout is implemented here.
5. Create a test quote for your own email address; verify calculations, PDF download/preview in local viewer (including umlauts, lengthy labels and multiple pages), SMTP attachment, immutable PDF download, failed delivery status, retry and version copy. Do not use real customers until verified.
6. Existing requests with linked quotes or messages cannot be physically deleted due to foreign-key protection. Archive them instead; a complete privacy deletion workflow remains to be implemented.
7. Pending mail status after interruption requires manual mailbox verification before any recovery; automatic queue/recovery and incoming IMAP are not implemented. Customer portal remains outstanding; customer profiles are available.

### 1.1 customer and calculation extension
Import install/003_customers_calculation.sql after 001 and 002. Customer records are grouped by the email address from existing requests; editable profile fields are separate from the original requests. Identical email addresses share a profile. No customer authentication is implied. Discounts are fixed amounts; the total cannot become negative. All calculations are validated on the server. Preview is advisory. Upload admin/quote-editor.js with other admin files. Customer profile deletion and full data retention workflow remain outstanding.

### Automated checks
Run `find admin lib -name '*.php' -exec php -l {} \\;`, `php tests/quote_pdf_test.php`, and `node --check admin/quote-editor.js`. GitHub Actions performs the same basic checks when enabled. These are syntax and PDF smoke checks, not MariaDB/SMTP integration tests. Do not deploy tests/ or .github/ to STRATO.

The MariaDB 11.8 CI job uses disposable test credentials and checks upgrade of a populated 1.0 schema, signed discounts, binary PDF persistence and foreign-key protection. It does not test the browser or real SMTP. PDF downloads use attachment disposition to avoid browser CSP viewer incompatibilities.

## Management 1.2 development
Migration 004 adds hashed expiring quote tokens, order numbers, immutable address/contract snapshots and quote decisions. The portal is disabled by default; no customer-facing endpoint or acceptance email is available in this foundation commit. Initial delivery scope is Germany; one order per request. Do not deploy until the complete portal and legal information are verified.

### 1.2 deployment (test only until legal review)
Back up database and admin/lib files. Import install/004_customer_portal.sql (only after 001–003). Upload admin/, lib/ (retain .htaccess) and new angebot/ to /home. No private config change. Under Aufträge configure HTTPS privacy and contractual information links and enable portal only for controlled tests or after legal review. For a new draft add all items including shipping, then use Portalbedingungen / Annahmelink and enter delivery time/cost, payment and applicable withdrawal information. Item changes invalidate these conditions; review again before sending. With portal enabled, quote send includes a link; without it the old email workflow remains. Already sent 1.1 quotes have no portal conditions: create a new version for online acceptance. One order per request; only one active link per request. Germany only. Failed notification retry is available; pending/sending requires manual verification (no automatic retry). No payment collection, invoice or shipping label generation. Quote PDF layout unchanged except acceptance instruction. Contract links and per-offer legal text require independent review before real customer use.

Portal test mode is the default even when enabled: configure your own email as the only allowed recipient. Other customers continue to receive ordinary PDF offers. Test orders are stored in the same database and should be marked cancelled after testing. Do not enable live mode until contractual and privacy information is reviewed. Test mode displays a non-binding test button. Migration 004 creates five new tables (16 total on a clean 1.1 installation).

Test mode can be configured without legal URLs; they are mandatory in live mode. Test orders are visibly tagged and excluded from actual order statistics. Changing modes invalidates links from the other mode; use a new offer revision to send a new live or test link. Link regeneration preserves the previously frozen contract data. A newly issued portal link supersedes the older portal links for that request, not any legal obligations already created outside the system.

## Management 1.3 development
Migration 005 adds payment ledger, shipments, invoice snapshots and order status links. Manual payment recording, no payment API. Back up DB and admin/lib; import 005 after 004; upload admin/, lib/ (retain .htaccess), and new auftrag/. Test on test orders. Actual invoices are disabled by default; only final invoices with actual supply date are supported. Corrections, credit notes, structured e-invoices and advance invoices remain outstanding. Do not use for live invoicing before reviewing legal requirements. IMAP sync remains outstanding. The existing email mailbox remains the source for incoming replies.

Manual tests: payment/partial payment/refund, duplicate form submission, test PDF invoice download and mail, shipment tracking and notification, order status link and link rotation. Payment notification is explicit, shipment notification optional. No carrier label purchase. A mail stuck in sending needs manual review. Customer links are bearer tokens, valid for 90 days and replaced on reissue.

Desktop navigation uses a vertical sidebar where space permits. The processing dashboard shows unpaid live orders and outstanding amounts. IMAP, invoice corrections, advance invoices and structured electronic invoices are deliberately not included in this test build; use existing mailbox and accounting process for those functions.

Optional inbound mail: import 006 after 005. Manual read-only IMAP sync requires native PHP IMAP extension (not bundled in PHP 8.4). If absent, use existing webmail. No automatic polling, HTML or attachment import. Matching by request ID and sender address is a routing hint, not authentication. Never treat a received email as an automatic order or payment decision.

### 1.3 billing additions
Import 007 after 005 and 006. Vorkasse is a payment request, not an advance tax invoice. Full cancellation creates a separately numbered immutable negative document and cancels the order. No automatic money movement, partial credit or replacement invoice. Use external accounting for those cases. Actual invoices remain disabled by default. Test all functions only with test orders. Upload admin/, lib/, auftrag/; leave private config unchanged. IMAP is optional and requires PHP extension. Do not deploy install/ or tests/.

### 1.3 hotfix: offer and order links
Upload admin/, lib/, angebot/ and optionally auftrag/ (legacy compatibility). No new SQL. Offer mail has a primary acceptance and secondary decline action; both require explicit confirmation on the portal. If portal is disabled or recipient is not permitted in test mode, PDF-only sending requires explicit acknowledgement. Do not enable live mode without legal review. Existing offers can receive a new link through Portalbedingungen / Annahmelink if conditions exist and mode allows. Order status uses /angebot/index.php?view=order&token=...; reissue status links after deployment. Old /auftrag/ links are supported by the legacy wrapper if deployed. Real STRATO route and SMTP must be tested manually.

### Hotfix 02
Order status renderer uses distinct helper names to prevent PHP function redeclaration when included by the quote portal. The automatic customer order confirmation now issues and includes a 90-day order status link. Manual reissue remains available. No database changes. Update admin/, lib/, angebot/ (retain .htaccess). Test fresh acceptance and manual reissue; CI exercises the actual dispatch without private configuration. Existing confirmations do not change.

### Hotfix 03
The initial acceptance confirmation page displays the same status link issued for the automatic confirmation email. The link is retained only in the accepting browser session, checked against the order and expiration on each render, and never regenerated by refreshing the page. A reissued or expired link disappears from the confirmation page. No migration. Upload lib/ and angebot/. Test acceptance, refresh, original email link and manual rotation.

## Management 1.4 reporting
Read-only dashboard at /admin/dashboard.php. No database migration after 007. Update admin/ and lib/ (retain .htaccess). Payments and refunds by booking date, invoices/cancellations by issue date, orders by acceptance date and current non-cancelled state. Live and test separated. Current portfolio is independent of date filters. Quotes without a classified portal snapshot are excluded. This is not accounting or tax reporting. CSV exports use semicolons and UTF-8 BOM; customer export is top 20, receivables export contains all current open amounts.

Reporting comparison uses previous-year dates (Feb 29 maps to Feb 28). Open online offers reflect the current portal mode and test address. Payments on cancelled orders are displayed separately as a review indicator; they are not automatically refunded. The report does not reconstruct historical receivable balances or infer profit or taxable income.

## Management 2.0 foundation (preview)
Shared responsive navigation, mobile bottom menu, semantic status labels and compact request summaries. No database migration. Upload admin/ only after staging and regression checks. Existing backend and security headers unchanged. Remaining modules and PWA are follow-up phases. See design-system/MASTER.md.

### Management 2.x workspace preview
Project links now open a dedicated selected-request view, with split layout on desktop. Reporting includes actionable links. Quote sections collapse, order/payment lists use responsive rows, inbox and outbox have shared tabs. A web manifest enables standalone launch where supported; no service worker, offline customer cache or push notifications. The existing email import and outgoing message stores remain separate. Test authenticated views and all POST actions before deploying. No SQL changes.

### Management UI completion pass
Adds explicit duplicate review and non-destructive archival, combined incoming/outgoing conversation view (import timestamp for incoming), separate inline PDF preview link, quote step links, and UI smoke tests. No new SQL. Push delivery, authenticated device tests and STRATO rollout remain separate; no service worker or sensitive offline storage. Preview only until verified.

### Management UI final workflow pass
Adds order status progression (not an audit history), inline authenticated PDF preview with same-origin framing only on the PDF response, focused quote calculation sections, network-only service worker and offline message, responsive component fixture tests in Chromium and WebKit. Do not deploy tests/ or install/. Push notifications require a separately configured push delivery service and are not enabled. Browser fixtures are not authenticated end-to-end tests. No SQL changes. Deploy admin/ after CI and authenticated staging review.

## Web Push (Management 2.0)
Import install/008_web_push.sql after 007. Back up first. On PHP 8.4 with curl, openssl and mbstring, create private directory heroprint-private/push and run there: composer require 'minishlink/web-push:^9.0' guzzlehttp/guzzle. Generate VAPID keys locally with php -r 'require "vendor/autoload.php"; print_r(\Minishlink\WebPush\VAPID::createVapidKeys());' and add push_public_key / push_private_key to private contact-config.php. Never commit keys. Deploy admin/ and lib/ (retain .htaccess). Schedule CLI php /absolute/path/home/lib/push_worker.php every minute via hosting cron; never expose worker via HTTP. Optional push_poll_imap=true requires PHP IMAP and polls the existing read-only mailbox. Without it new mail is detected on manual import only. Existing queues are not backfilled. Five event types; test decisions suppressed; generic lock-screen text. Test device subscription and dispatch on staging. No Apple developer account required. The queue retries transient failures and removes expired subscriptions. No offline customer cache. Duplicate protection PR #7 is integrated: repeated submissions return before mail and push creation.

## Release 2.0
See RELEASE-2.0.md and CI artifact HEROPRINT-2.0 for deployment, backup, rollback and acceptance. The archive is an update bundle, not a clean-install website. Badge is best-effort based on visible notifications. Browser fixture performance/accessibility checks are not a full WCAG certification.
