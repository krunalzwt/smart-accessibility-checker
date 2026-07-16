# Smart Accessibility Checker — WordPress Plugin

## 1. What This Plugin Does

A WordPress plugin that lets an admin manually run accessibility audits on selected pages
(or all pages) from the WP backend. Results are stored per page. On the front end, a toggle
button (bottom-right, fixed position) reveals numbered "pins" placed on top of every element
that has an accessibility issue. Hovering/clicking a pin shows a tooltip explaining the issue
and how to fix it.

This is an internal audit/dev tool, not an auto-remediation widget. It finds and explains
issues; it does not automatically fix them or overlay accessibility features for real visitors
(no widget for screen-reader users, no auto-ARIA-injection, etc.).

---

## 2. Explicit Constraints (Confirmed)

These are hard requirements — do not deviate from them without checking with the project owner:

- **No headless browser** (no Puppeteer/Playwright server, no Chrome-as-a-service).
- **No cron / no scheduled scanning.** Every scan is triggered manually by an admin clicking
  "Run Scan Now."
- **No Node.js.** No separate backend service. Everything runs as a standard WP plugin
  (PHP + JS) plus the admin's own browser as the scanning engine.
- **No accessibility "score."** Scoring/grading (like Lighthouse) is explicitly out of scope.
  The plugin reports raw findings only: violation list, severity, selector, help text.

---

## 3. Core Architecture

### 3.1 Scanning engine: axe-core

- Use [axe-core](https://github.com/dequelabs/axe-core) (Deque Systems, MPL-2.0 license) as
  the accessibility rules engine. Do not build a custom WCAG rules engine.
- axe-core covers WCAG 2.0/2.1/2.2 at A/AA/AAA plus common best practices.
- axe-core catches roughly half of WCAG issues automatically — the rest need manual review.
  This should be communicated in the plugin UI (e.g. a note: "Automated scan — some issues
  require manual review").
- axe-core runs entirely in a browser context (it needs a live DOM). This is why the scan
  must happen in a real browser tab, not a server process.

### 3.2 How scanning works (no headless, no Node)

The admin's own browser (already open in wp-admin when they click "Run Scan Now") is the
scanning engine:

1. Admin selects pages/post types to scan and clicks **"Run Scan Now"** in wp-admin.
2. JS builds a queue of the selected page URLs.
3. For each URL in the queue, sequentially:
   a. Create a hidden `<iframe>` pointing at the live front-end URL, appended to the
      admin page (same-origin, so no CORS issues).
   b. On the iframe's `load` event, wait briefly for any JS-rendered content to settle
      (short timeout and/or a `MutationObserver` check — page builders like Elementor
      render after `load` fires).
   c. Inject axe-core into the iframe's `contentWindow`/`contentDocument`.
   d. Run `axe.run(iframeDocument)`.
   e. On completion, `axe.run()` resolves with a results object: violations, each with
      CSS selector(s) of offending elements, rule ID, WCAG tag(s), impact level
      (critical/serious/moderate/minor), and help text/description.
   f. POST the results immediately (per-page, not batched) to a WP REST endpoint, which
      stores them in a custom DB table.
   g. Remove the iframe, move to next URL.
4. Show a progress indicator in the admin UI ("Scanning 4 of 32 pages...").
5. Because results are saved per-page as they complete, closing the browser tab mid-run
   does not lose already-completed scans — only remaining queued pages are skipped
   (communicate this clearly in the UI, e.g. "Keep this tab open to complete the scan").

### 3.3 Data storage — `wp_postmeta` (no custom table)

No custom DB table. Store results as post meta on each scanned page — this is sufficient
for every feature in this spec (per-page pin overlay, per-page admin results listing,
re-scan/overwrite). A custom table is intentionally avoided to keep the plugin lean; revisit
only if a future feature needs cross-page SQL aggregation (explicitly out of scope for MVP —
see section 5).

Meta keys used, per scanned post:

| Meta key                  | Value                                                              |
|----------------------------|---------------------------------------------------------------------|
| `_a11y_scan_results`       | JSON-encoded array of violation objects (see shape below)          |
| `_a11y_scan_timestamp`     | `current_time( 'mysql' )` — when this page was last scanned        |
| `_a11y_scan_summary`       | JSON-encoded counts by severity, e.g. `{"critical":2,"serious":1,"moderate":0,"minor":3}` — precomputed at write time so the admin results list doesn't have to re-tally the full violations array on every page load |

Each entry in the `_a11y_scan_results` JSON array (one per violation, one per matched
element) has this shape:

```json
{
  "rule_id": "image-alt",
  "impact": "critical",
  "wcag_tags": ["wcag2a", "wcag111"],
  "help_text": "Images must have alternate text",
  "help_url": "https://dequeuniversity.com/rules/axe/...",
  "selector": "#main > img:nth-child(3)",
  "html_snippet": "<img src=\"...\">"
}
```

Read/write pattern:

```php
// Write (on scan / re-scan — overwrite, no delete+insert logic needed)
update_post_meta( $post_id, '_a11y_scan_results', wp_json_encode( $violations ) );
update_post_meta( $post_id, '_a11y_scan_timestamp', current_time( 'mysql' ) );
update_post_meta( $post_id, '_a11y_scan_summary', wp_json_encode( $severity_counts ) );

// Read (front-end pin overlay, single page)
$violations = json_decode( get_post_meta( $post_id, '_a11y_scan_results', true ), true );

// Read (admin results listing, many pages)
// Loop the selected/scanned post IDs (WP_Query or get_posts on stored IDs) and read
// each post's _a11y_scan_summary + _a11y_scan_timestamp — cheap for tens/hundreds of
// pages scanned in one manual run.
```

Cleanup: no explicit uninstall cleanup required for correctness (postmeta is deleted
automatically when a post is deleted), but optionally delete the three meta keys across all
posts on plugin uninstall to avoid leaving orphaned data if the plugin is removed.

### 3.4 REST API endpoints

- `POST /wp-json/a11y-checker/v1/results` — accepts one page's scan results (from the
  scanning JS), validates nonce + capability, writes to DB table.
- `GET /wp-json/a11y-checker/v1/results/{post_id}` — returns stored violations for a given
  page, used by the front-end pin overlay.
- `GET /wp-json/a11y-checker/v1/scannable-content` — returns list of pages/post types
  available to select in the admin scan picker.

Both endpoints must check permissions (`manage_options` or a custom capability) for anything
that writes data; the read endpoint used by the front-end pin overlay can be public (it's
just displaying already-approved audit info) or gated behind a setting if the client wants
findings hidden from anonymous visitors.

### 3.5 Admin UI

- Settings/scan page under a top-level or Tools submenu: **"Accessibility Checker"**.
- Page/post-type picker: checkboxes, with "select all," filter by post type, filter by
  category (nice-to-have, not MVP-critical).
- "Run Scan Now" button — triggers the iframe-queue JS described in 3.2.
- Progress bar / running log while scanning.
- Results table: grouped by page, showing violation counts by severity, expandable to see
  individual issues (rule, selector, help text, link to axe-core docs).
- "Re-scan this page" action per row for one-off re-scans after content edits.
- No dashboard score/grade — just organized findings, per constraint #4.

### 3.6 Front-end toggle + pin overlay

- A floating toggle button injected via `wp_footer` (front end only), fixed bottom-right.
- Only loads its JS/CSS on the front end — lightweight, does NOT load axe-core itself
  (axe-core is only needed in the admin scanning flow, not on live pages).
- On toggle click:
  1. `fetch()` the stored results for the current page from the REST endpoint (by post ID,
     available via `wp_localize_script`).
  2. For each violation, use `document.querySelectorAll(selector)` to find the live
     element(s) on the current page.
  3. Position an absolutely-placed numbered "pin" badge over each matched element using
     `getBoundingClientRect()`.
  4. On hover/click of a pin, show a tooltip/popover: rule name, plain-English description,
     severity, and (optionally) a link to axe-core's help URL for more detail.
  5. Reposition pins on scroll/resize (throttled) so they track their elements.
- If a stored selector no longer matches any element (content changed since last scan),
  skip that pin silently rather than erroring, and consider flagging it in the admin UI as
  "stale — re-scan recommended."

---

## 4. Known Technical Risks / Things to Handle Carefully

- **X-Frame-Options / CSP `frame-ancestors`**: some security plugins or hosts block framing
  even same-origin. Detect iframe load failure and show a clear admin warning
  ("This page could not be scanned — check X-Frame-Options/CSP settings").
- **Render timing**: page builders (Elementor, Divi, WPBakery, etc.) may still be rendering
  after the iframe's `load` event. Add a short settle delay and/or `MutationObserver` before
  running axe-core, or scans will report false negatives (missed content).
- **Same-origin only**: this approach only works for pages on the same domain as the WP
  install — a non-issue for the vast majority of sites.
- **Login/session state**: iframe inherits the admin's logged-in session automatically, so
  password-protected/preview content scans correctly without extra auth handling.
- **Selector fragility**: axe-core's generated selectors (often nth-child based) can break if
  DOM structure shifts slightly between scan time and live view. Mitigate by encouraging
  re-scans after content edits; consider storing an `html_snippet` fallback for admin display
  even if live-matching fails.
- **Scan duration**: sequential, one iframe at a time, in the admin's browser. Fine for
  on-demand manual use per the "no cron" constraint, but large sites (100+ pages) will take
  a while in one sitting — communicate this in the UI rather than trying to parallelize
  (parallel iframes are possible later as an optimization, not needed for MVP).

---

## 5. Explicit Non-Goals (MVP)

- No accessibility score/grade.
- No automated/scheduled scanning (cron).
- No headless browser or server-side rendering service.
- No auto-remediation (the plugin reports issues; it does not fix ARIA attributes, add alt
  text, adjust contrast, etc.).
- No front-end accessibility widget for real visitors (e.g. no font-resizer, no
  screen-reader simulation toggle) — this is strictly an audit/reporting tool.
- No historical trend tracking/diffing between scans in MVP (each re-scan replaces prior
  results for that page).

---

## 6. Suggested File/Folder Structure

```
smart-accessibility-checker/
├── smart-accessibility-checker.php      # main plugin bootstrap
├── includes/
│   ├── class-a11y-storage.php           # postmeta read/write helpers (no table needed)
│   ├── class-a11y-rest.php              # REST endpoint registrations
│   ├── class-a11y-admin.php             # admin menu, settings page render
│   └── class-a11y-frontend.php          # enqueues toggle/pin overlay assets
├── assets/
│   ├── admin/
│   │   ├── scan.js                      # iframe-queue scanning logic
│   │   └── scan.css
│   ├── frontend/
│   │   ├── overlay.js                   # toggle + pin rendering logic
│   │   └── overlay.css
│   └── vendor/
│       └── axe.min.js                   # bundled axe-core (admin-only enqueue)
├── templates/
│   └── admin-scan-page.php
└── readme.txt
```

---

## 7. MVP Build Order

1. Plugin bootstrap + postmeta storage helpers (read/write/summary calc). No activation-time
   table creation needed.
2. REST endpoints (write + read).
3. Admin scan-picker UI (checkboxes, "Run Scan Now" button — no logic yet).
4. Iframe-queue scanning JS: single URL → axe-core injection → results → POST to REST.
5. Wire picker UI to queue multiple URLs sequentially with progress indicator.
6. Admin results table (grouped by page/severity, expandable detail, no scoring).
7. Front-end toggle button + pin overlay reading stored results for current page.
8. Test against: a plain page, a page-builder-heavy page (render timing), and a page with
   dynamic/lazy-loaded content.
9. Polish: "re-scan this page" action, stale-selector handling, X-Frame-Options detection.

---

## 8. Reference

- axe-core repo: https://github.com/dequelabs/axe-core
- axe-core rule descriptions: bundled in axe-core repo under `doc/rule-descriptions.md`
- axe-core is MPL-2.0 licensed — fine for commercial plugin use; keep attribution/license
  file per MPL-2.0 terms when bundling.