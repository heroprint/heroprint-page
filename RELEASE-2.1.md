# HEROPRINT 2.1 – development draft
Additive migration 009, manual requests, workflow and prototype tracking, private quarantine and configurable limits. Existing commercial modules are linked, not yet integrated in-place. Public upload, email attachments, scan provider and downloads are intentionally not enabled. Commercial VirusTotal Private Scanning license and privacy review required before external transfer. No production deployment until acceptance.

Second increment: embedded quote editor, portal terms, order controls, billing, payment, shipment and message composer using existing POST handlers with request-derived return links. Draft, not validated. VirusTotal selected; no external file transmission enabled.

Third increment: explicit manual acceptance with quote snapshot, test/live guard, address and evidence; pickup readiness and atomic optional cash collection; completion guard; production and shipment synchronization. Not yet verified by integration tests.

Fourth increment: optional website phone field, transactional persistence, editable request contacts, derived Kanban lanes with search and direct workflow links, migration 009 integration tests. No production deployment.

Fifth increment: private VirusTotal adapter, bounded scheduler polling, integrity-checked authenticated download, fail-closed scan classification. No live API credentials or licensed environment available; provider contract and actual response schema must be verified before activation. Direct upload maximum 32 MB. Public and email uploads remain disabled. Private uploads require separate backup coverage.

Sixth increment: conditional public contact upload, independent private scanner verification gate, browser and server limits, 1 GiB application storage cap, no public download endpoint. Duplicate requests do not create more file records. Production activation remains blocked until provider verification and privacy review.

Seventh increment: email attachment parsing and quarantine for newly imported assigned messages, gated by explicit private scanner and email processing authorization; up to one newly imported message per sync, three attachments and 8 MiB each. Other attachments remain in mailbox. Public upload partial failure warning, private deployment backup copy with hash verification, workspace navigation improvements. Still requires end-to-end testing and provider validation; backup restoration not tested.

Release gate: MariaDB manual order to pickup, cash, invoice and completion integration scenario; no merge until this passes. Live VirusTotal, restore test and production acceptance outstanding.
