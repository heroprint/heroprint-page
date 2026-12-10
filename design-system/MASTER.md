# HEROPRINT Management 2.0

Mobile-first industrial premium. Existing PHP/MySQL/vanilla JS; no framework or schema migration. Dark surfaces, cyan only for actions and selection, status labels with semantic color. System UI font initially (no external font request). Touch targets 44px, visible keyboard focus, reduced motion, safe-area navigation. Mobile tabs: Home, Anfragen, Aufträge, Post, Mehr. Desktop: persistent left navigation. All financial/security logic unchanged.

## Delivery phases
- Foundation: shared navigation, CSS tokens, compact requests, responsive reporting.
- Projects: dedicated detail routes, master-detail desktop, duplicate management.
- Sales: quote editor and customer records.
- Operations: order detail, payments, invoice and shipping flows.
- Communication: inbox/outbox consolidation, PWA without sensitive offline caching.
- Quality: browser/device tests, WCAG 2.2 AA review, regression, staging and deployment.

## Acceptance
320/390/768/1024/1440 CSS pixels; no page-level horizontal overflow; keyboard access; visible status text; verify all form submissions, exports, login/logout, quote and order flows with test data. Do not deploy before review. No production data in preview.
