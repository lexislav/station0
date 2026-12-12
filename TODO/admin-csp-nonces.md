---
title: Admin CSP — drop 'unsafe-inline' from script-src (nonces)
status: open
priority: low
area: admin
created: 2026-12-12
related: [src/Middleware/SecurityHeadersMiddleware.php, admin/templates/pages/edit.twig, admin/templates/pages/list.twig, docs/admin-access.md]
---

## Problem
Since 0.26.2 the admin sends `script-src 'self' 'unsafe-inline'`: no
third-party script hosts, but inline scripts — and therefore an injected
inline `<script>` or `on…=` handler — are still allowed. The admin
templates carry Twig values in large inline `<script>` blocks
(`pages/edit.twig`, `pages/list.twig`, `collections/form.twig`,
`_quick_search.twig`, plugin templates such as `seo/preview.twig`) and a
few inline event handlers.

## Why it matters / why deferred
Without `'unsafe-inline'` the CSP would stop most stored-XSS payloads in
the admin (where a session can publish content and manage users). It needs
every inline script touched, plus a per-request nonce threaded through
Twig and plugin templates — too large for the vendoring fix, which only
removed the third-party hosts.

## Proposed fix
1. A per-request nonce (`Support\CspNonce`, Twig global `csp_nonce`), set
   by `SecurityHeadersMiddleware` as `script-src 'self' 'nonce-…'`.
2. `<script nonce="{{ csp_nonce }}">` on every inline block in admin and
   plugin admin templates; replace inline `on…=` attributes with listeners.
3. Data for scripts as `<script type="application/json">` where practical.
4. Check ToastUI (it creates no inline scripts; `new Function` only in a
   guarded webpack fallback) and the paste / chips / autogrow scripts.
5. Later: `style-src` (ToastUI and the templates use inline styles).

## Done when
- Admin responses carry a nonce-based `script-src` without `'unsafe-inline'`.
- A browser pass over every admin screen shows no CSP violations; tests
  check that each inline `<script>` in rendered admin pages has the nonce.
