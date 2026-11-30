# Security hardening: plan (not started)

Status: **in the plan, waiting** (owner, 2026-11-30: "خليها في الخطه"). Nothing has been built. Each step below becomes its own
release, following CLAUDE.md:
1. design;
2. the owner's decisions;
3. the build, off by default;
4. a read-only review.

## Where we are: the 16-item checklist (read-only audit, 2026-11-30)

The owner sent a list of 16 security items for AI-powered apps. The code was checked as it stands in 3.31.172, and nothing was
changed.

| # | Item | State | Notes |
|---|---|---|---|
| 1 | HMAC request signing | Partial | API tokens, presence QR codes and daily-worker sessions use HMAC. API requests themselves are not signed; they rely on short-lived Bearer tokens (15 min). |
| 2 | Replay protection | Partial | There is a face-capture replay check, a location clock-skew check, and single-use refresh tokens with a 30 s grace. There is no general check on every request. |
| 3 | Secret rotation | Partial | App tokens rotate on every refresh. The keys are derived from the WordPress salts, and there is no in-plugin rotation tool. |
| 4 | 2FA (TOTP) | Missing | Left to WordPress 2FA plugins. The app sign-in respects them, because the "authenticate" filter still applies. |
| 5 | Step-up authentication | Partial | Changing a password asks for the current one. Sensitive views (pay, national IDs) are guarded by permissions only. |
| 6 | Session security | Present | App sessions have a TTL, a maximum life and "revoke all" (after a password change or an archive). WordPress handles web sessions. |
| 7 | Brute-force protection | Partial | The native API allows 5 failures per user name and 20 per address in 15 minutes. The web login (wp-login) is left to WordPress or the host. |
| 8 | API rate limiting | Partial | Login attempts only. There is no general limit on other API calls. |
| 9 | AI cost abuse | Present | 20 questions a person and 200 for the site each day, counted before Google is called; one question at a time (3.31.172). |
| 10 | Prompt injection | Present | Gemini picks only from enums and the references it was sent, the server checks every pick again, and its text is cleaned and escaped. |
| 11 | Security headers & CSP | Mostly missing | Only `nosniff` on downloads, and Referrer on the presence kiosk page. **Next in this plan (below).** |
| 12 | Backup encryption | Missing | Out of scope: the host's job. In the plugin, national IDs and the Gemini key are sealed. |
| 13 | Backup before destructive actions | Missing | Employees are archived, not deleted; changes are audited; data is deleted on uninstall only when opted in. |
| 14 | Security audit log | Present | The Audit Log covers sign-in refusals, permission changes and the sensitive actions. |
| 15 | Dependency audit | Mostly not needed | There are no third-party runtime libraries. Composer packages are for development and tests only and are not shipped. There is no automatic audit in CI. |
| 16 | Emergency lockdown | Missing | Each feature has its own switch, and sessions can be revoked per person. There is no single "lock everything" button. |

## Step 1: security headers and CSP (item 11)

The owner asked what these do and how they would affect us (2026-11-30). It was explained, and the owner put it in the plan.

### What we found in the code

- **No external hosts.** The plugin loads nothing from other sites, which makes a CSP much easier.
- **Inline code that a strict CSP would block:**
  - inline `<script>` in 9 templates;
  - `onclick` / `onchange` / `onsubmit` attributes in 7 templates;
  - `style="…"` attributes in about 411 places;
  - one `wp_add_inline_script` / `wp_localize_script`.
- **Browser features in use:**
  - the camera (face check, presence scan);
  - geolocation (Sign In);
  - service worker and push (notifications).

  A `Permissions-Policy` must allow these on the plugin's own pages.
- **Other plugins.** Other WordPress plugins that add scripts to the plugin's pages (analytics, chat widgets) could be blocked by a CSP.

### Plan

The steps below are proposed, and each needs the owner's decision first.

1. **Safe headers, off by default.** They go on the plugin's own pages only (the app, the plugin's wp-admin pages and its downloads), never on the rest of the site:
   - `X-Frame-Options: SAMEORIGIN` (or CSP `frame-ancestors 'self'`);
   - `X-Content-Type-Options: nosniff`;
   - `Referrer-Policy: strict-origin-when-cross-origin`;
   - `Permissions-Policy` allowing camera and geolocation on the plugin's own pages only.

   These are not expected to break anything.
2. **CSP in Report-Only mode**, behind its own switch. Nothing is blocked; the browser only reports what would have been blocked. This shows exactly what would break, including other plugins.
3. **Move the inline code into the plugin's JS and CSS files:** the 9 inline scripts and 7 event attributes first, then the style attributes, or allow styles separately.
4. **Then an enforced CSP** for the plugin's pages, once Report-Only shows nothing would be blocked.

Open questions for the owner, to ask at design time:
- on which pages: the app only, or wp-admin too;
- whether other plugins' scripts on those pages must keep working;
- where the CSP reports go (the Audit Log, or System Health).

## Later candidates (from the audit, not decided)

- **Item 8:** a general rate limit on the API, not only on login.
- **Item 5:** asking for the password again before sensitive views or actions (pay, national IDs, roles).
- **Item 16:** an emergency switch that signs everyone out and pauses the app.
- **Item 4:** built-in 2FA, or a recommended 2FA plugin, documented.
