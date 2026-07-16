# Smart Accessibility Checker — End-to-End Development Plan

> **Source of truth**: [docs/info.md](file:///c:/Users/Admin/Local Sites/faceid/app/public/wp-content/plugins/smart-accessibility-checker/docs/info.md)
> **Plugin root**: `c:\Users\Admin\Local Sites\faceid\app\public\wp-content\plugins\smart-accessibility-checker\`

---

## 1. Project Overview

A WordPress plugin that lets admins run **manual, on-demand accessibility audits** on selected pages using **axe-core** (running inside the admin's own browser via hidden iframes). Results are stored as `wp_postmeta` and displayed:

- **Admin side** — a results table grouped by page/severity, expandable per-issue detail.
- **Front-end** — a floating toggle button (bottom-right) that reveals numbered "pins" on every element with a stored violation, with hover/click tooltips explaining the issue.

This is an **audit/reporting tool only** — it does **not** auto-fix issues, score pages, or provide visitor-facing accessibility widgets.

---

## 2. Hard Constraints (Never Deviate)

| # | Constraint | Detail |
|---|-----------|--------|
| 1 | **No headless browser** | No Puppeteer, Playwright, Chrome-as-a-service. The admin's browser IS the scanner. |
| 2 | **No cron / scheduled scanning** | Every scan is triggered manually via "Run Scan Now". |
| 3 | **No Node.js** | No separate backend service. Pure WP plugin: PHP + browser JS. |
| 4 | **No accessibility score** | No Lighthouse-style score/grade. Report raw findings only: violations, severity, selector, help text. |
| 5 | **No custom DB table** | Store everything in `wp_postmeta`. No `$wpdb->query('CREATE TABLE …')`. |
| 6 | **No auto-remediation** | Plugin reports issues; does NOT fix ARIA, alt text, contrast, etc. |
| 7 | **No front-end widget** | No font-resizer, screen-reader toggle, or similar visitor-facing tool. |
| 8 | **No historical diffing** | Re-scan overwrites prior results. No trend tracking in MVP. |

> [!CAUTION]
> Violating any of these constraints will require the entire feature to be re-implemented. Always check this table before making architectural decisions.

---

## 3. Architecture & Data Flow

### 3.1 Scanning Flow (Admin Browser → iframe → axe-core → REST → postmeta)

```mermaid
sequenceDiagram
    participant Admin as Admin Browser
    participant AdminJS as scan.js
    participant IFrame as Hidden iframe
    participant Axe as axe-core
    participant REST as WP REST API
    participant DB as wp_postmeta

    Admin->>AdminJS: Click "Run Scan Now"
    AdminJS->>AdminJS: Build URL queue from selected pages
    loop For each URL (sequential)
        AdminJS->>IFrame: Create hidden iframe (src = page URL)
        IFrame->>IFrame: load event fires
        AdminJS->>IFrame: Wait for render settle (timeout + MutationObserver)
        AdminJS->>Axe: Inject axe.min.js into iframe contentDocument
        Axe->>Axe: axe.run(iframeDocument)
        Axe-->>AdminJS: Results (violations array)
        AdminJS->>REST: POST /a11y-checker/v1/results {post_id, violations}
        REST->>DB: update_post_meta() × 3 keys
        AdminJS->>IFrame: Remove iframe
        AdminJS->>Admin: Update progress ("Scanning 4 of 32...")
    end
    AdminJS->>Admin: "Scan Complete" summary
```

### 3.2 Front-End Overlay Flow

```mermaid
sequenceDiagram
    participant Visitor as Page Visitor / Admin
    participant Toggle as Toggle Button (bottom-right)
    participant OverlayJS as overlay.js
    participant REST as WP REST API
    participant DOM as Page DOM

    Visitor->>Toggle: Click toggle
    Toggle->>OverlayJS: Activate overlay
    OverlayJS->>REST: GET /a11y-checker/v1/results/{post_id}
    REST-->>OverlayJS: Violations JSON
    loop For each violation
        OverlayJS->>DOM: querySelectorAll(selector)
        OverlayJS->>DOM: Position numbered pin via getBoundingClientRect()
    end
    Visitor->>OverlayJS: Hover/click pin
    OverlayJS->>DOM: Show tooltip (rule, description, severity, help URL)
```

### 3.3 Data Storage Schema (`wp_postmeta`)

| Meta Key | Value Type | Description |
|----------|-----------|-------------|
| `_a11y_scan_results` | JSON string (array) | Full violations array — one object per violation per element |
| `_a11y_scan_timestamp` | MySQL datetime string | `current_time('mysql')` — when last scanned |
| `_a11y_scan_summary` | JSON string (object) | Pre-computed severity counts: `{"critical":2,"serious":1,"moderate":0,"minor":3}` |

**Single violation object shape:**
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

> [!IMPORTANT]
> **Flattening rule**: axe-core returns violations grouped by rule → nodes. We must **flatten** this into one entry per (rule × element) so each pin maps to exactly one violation object. The flattening happens in `scan.js` before POSTing.

---

## 4. REST API Endpoints

### 4.1 `POST /wp-json/a11y-checker/v1/results`

| Field | Detail |
|-------|--------|
| **Purpose** | Save one page's scan results |
| **Auth** | Nonce + `manage_options` capability check |
| **Request body** | `{ "post_id": int, "violations": [ {…}, … ] }` |
| **Server logic** | 1) Validate post exists. 2) Compute severity summary. 3) `update_post_meta()` for all 3 keys. 4) Return `{ "success": true, "summary": {…} }` |
| **Error cases** | Invalid post_id → 404. Missing capability → 403. Malformed JSON → 400. |

### 4.2 `GET /wp-json/a11y-checker/v1/results/{post_id}`

| Field | Detail |
|-------|--------|
| **Purpose** | Retrieve stored violations for front-end overlay |
| **Auth** | Public by default (audit info is non-sensitive). Optionally gated by a plugin setting. |
| **Response** | `{ "violations": [...], "timestamp": "2026-…", "summary": {…} }` |
| **Edge case** | No results stored → return `{ "violations": [], "timestamp": null, "summary": null }` |

### 4.3 `GET /wp-json/a11y-checker/v1/scannable-content`

| Field | Detail |
|-------|--------|
| **Purpose** | Return list of pages/posts available for scanning in the admin picker |
| **Auth** | `manage_options` capability |
| **Response** | `{ "items": [ { "id": 42, "title": "About Us", "type": "page", "url": "https://…", "last_scan": "2026-…" | null }, … ] }` |
| **Filtering** | Accept `?post_type=page,post` query param. Default: `page,post` (all public post types). |

---

## 5. File-by-File Build Guide

### Target Directory Structure

```
smart-accessibility-checker/
├── smart-accessibility-checker.php          # Main plugin bootstrap
├── includes/
│   ├── class-a11y-storage.php               # Postmeta read/write helpers
│   ├── class-a11y-rest.php                  # REST endpoint registrations
│   ├── class-a11y-admin.php                 # Admin menu page + asset enqueue
│   └── class-a11y-frontend.php              # Front-end toggle/overlay asset enqueue
├── assets/
│   ├── admin/
│   │   ├── scan.js                          # Iframe-queue scanning logic
│   │   └── scan.css                         # Admin scan page styles
│   ├── frontend/
│   │   ├── overlay.js                       # Toggle + pin rendering logic
│   │   └── overlay.css                      # Overlay / pin / tooltip styles
│   └── vendor/
│       └── axe.min.js                       # Bundled axe-core (admin-only)
├── templates/
│   └── admin-scan-page.php                  # Admin page HTML template
├── docs/
│   └── info.md                              # Original spec (already exists)
└── readme.txt                               # WP plugin readme
```

---

### Phase 1 — Plugin Bootstrap & Storage Layer

#### [NEW] `smart-accessibility-checker.php`
- Plugin header comment (Name, Description, Version 1.0.0, Author, Text Domain: `smart-a11y-checker`, Requires PHP 7.4+, Requires WP 5.8+).
- Define constants: `SAC_VERSION`, `SAC_PLUGIN_DIR`, `SAC_PLUGIN_URL`.
- `require_once` all class files from `includes/`.
- Instantiate & hook classes on `plugins_loaded`.
- Register `register_uninstall_hook` — calls `A11y_Storage::cleanup_all_meta()`.

#### [NEW] `includes/class-a11y-storage.php`
- Class `A11y_Storage` (no DB table creation anywhere).
- **Methods:**
  - `save_results( int $post_id, array $violations ): bool` — compute severity summary from violations array, `update_post_meta()` for all 3 keys. Sanitize & validate before saving.
  - `get_results( int $post_id ): array` — return `[ 'violations' => [...], 'timestamp' => '…', 'summary' => {…} ]`. Return empty defaults if no meta exists.
  - `get_summary( int $post_id ): ?array` — return just the summary counts (for admin listing).
  - `get_timestamp( int $post_id ): ?string` — return just the timestamp.
  - `delete_results( int $post_id ): void` — `delete_post_meta()` for all 3 keys.
  - `static cleanup_all_meta(): void` — for uninstall hook; delete all 3 meta keys across all posts.
- **Severity summary computation**: count occurrences of each `impact` value (`critical`, `serious`, `moderate`, `minor`) from the violations array.

> [!NOTE]
> All meta keys are prefixed with `_` (underscore) to hide them from the custom fields UI in the post editor. This is standard WP practice for plugin-managed meta.

---

### Phase 2 — REST API

#### [NEW] `includes/class-a11y-rest.php`
- Class `A11y_REST`.
- Hook `rest_api_init` to register all 3 routes under namespace `a11y-checker/v1`.
- **Route: `POST /results`**
  - Permission callback: `current_user_can('manage_options')`.
  - Validate: `post_id` exists, `violations` is array with expected shape.
  - Sanitize each violation field (use `sanitize_text_field` for strings, `esc_url_raw` for URLs, `wp_kses_post` for `html_snippet`).
  - Call `A11y_Storage::save_results()`.
  - Return success + computed summary.
- **Route: `GET /results/(?P<post_id>\d+)`**
  - Permission callback: public (return `true`) — or check a plugin option for gating.
  - Call `A11y_Storage::get_results()`.
  - Return JSON response.
- **Route: `GET /scannable-content`**
  - Permission callback: `current_user_can('manage_options')`.
  - Accept `post_type` param (default `page,post`).
  - `get_posts()` query with `'post_status' => 'publish'`, `'posts_per_page' => -1`, filtered by requested post types.
  - For each post: return `id`, `title`, `type`, `url` (`get_permalink()`), `last_scan` (from `_a11y_scan_timestamp` or null).

> [!IMPORTANT]
> **Nonce handling**: The admin JS (`scan.js`) must send the WP REST nonce via `X-WP-Nonce` header. Use `wp_create_nonce('wp_rest')` localized to the script. The REST API automatically validates this.

---

### Phase 3 — Admin UI (Scan Picker + Scan Page)

#### [NEW] `includes/class-a11y-admin.php`
- Class `A11y_Admin`.
- **Hooks:**
  - `admin_menu` → Register top-level menu page "Accessibility Checker" with dashicon `dashicons-universal-access-alt`.
  - `admin_enqueue_scripts` → Conditionally enqueue `scan.js`, `scan.css`, and `axe.min.js` ONLY on the plugin's admin page (check `$hook_suffix`).
- **`wp_localize_script`** to `scan.js` with:
  - `rest_url` (base REST URL)
  - `nonce` (`wp_create_nonce('wp_rest')`)
  - `scannable_endpoint` (full URL to `/scannable-content`)
  - `results_endpoint` (full URL to `/results`)
- **Admin page render**: include `templates/admin-scan-page.php`.

#### [NEW] `templates/admin-scan-page.php`
- Wrapped in `<div class="wrap">` (WP admin standard).
- **Sections:**
  1. **Header**: Plugin title + note: "Automated scan — some issues require manual review."
  2. **Content Picker**: 
     - Post type filter tabs/buttons (Pages, Posts, etc.).
     - "Select All" / "Deselect All" controls.
     - Scrollable list of pages with checkboxes, showing title, post type, and last scan date (if any).
     - The list is populated dynamically via JS fetching `/scannable-content`.
  3. **Scan Controls**:
     - "Run Scan Now" button (disabled until ≥1 page selected).
     - Warning notice: "Keep this tab open to complete the scan."
  4. **Progress Area** (hidden until scan starts):
     - Progress bar with text: "Scanning 4 of 32 pages…"
     - Current page URL being scanned.
     - Running count of issues found.
  5. **Results Table** (populated after scan or on page load from stored results):
     - Columns: Page Title, Post Type, Critical, Serious, Moderate, Minor, Total, Last Scanned, Actions.
     - Each row expandable to show individual violations (rule_id, impact badge, help_text, selector, html_snippet, help_url link).
     - "Re-scan" button per row.
     - Sort by any column (JS sort, no server round-trip).

#### [NEW] `assets/admin/scan.css`
- Style the content picker (checkbox list, filter tabs).
- Style the progress bar and scanning status area.
- Style the results table (severity color badges: critical=red, serious=orange, moderate=yellow, minor=blue).
- Style expandable violation detail rows.
- Use WP admin color variables where possible for consistency.
- Keep it clean and professional — this is a developer tool.

#### [NEW] `assets/admin/scan.js`
- **On DOM ready**: Fetch `/scannable-content` → render checkbox list grouped by post type.
- **Content picker logic**:
  - "Select All" / "Deselect All" toggles.
  - Post type filter: show/hide checkboxes by type.
  - Enable/disable "Run Scan Now" button based on selection count.
- **Scan engine** (the core of the plugin):
  1. Build queue from checked pages (array of `{ id, url, title }`).
  2. Set up progress UI.
  3. `async function scanQueue(queue)` — iterates sequentially:
     - `scanSinglePage(pageObj)`:
       a. Create `<iframe>` with `src = pageObj.url`, appended to a hidden container.
       b. Await `load` event (with timeout — if iframe fails to load, log error and skip).
       c. **Render settle**: wait 2000ms + set up `MutationObserver` on iframe body. If no mutations for 500ms after the 2000ms delay, consider settled. Cap total wait at 5000ms.
       d. **Inject axe-core**: copy `axe.min.js` content into iframe via `<script>` element injection into `contentDocument`.
       e. **Run scan**: `iframe.contentWindow.axe.run(iframe.contentDocument)` — returns promise.
       f. **Flatten results**: axe-core returns `{ violations: [ { id, impact, tags, help, helpUrl, nodes: [ { target, html } ] } ] }`. Flatten to our per-element shape.
       g. **POST results**: `fetch(resultsEndpoint, { method:'POST', headers:{'X-WP-Nonce': nonce}, body: JSON.stringify({ post_id, violations }) })`.
       h. **Update progress**: increment counter, update progress bar, show issues found.
       i. **Cleanup**: remove iframe from DOM.
  4. On queue complete: show summary, refresh results table.
- **X-Frame-Options detection**: if iframe `load` fires but `contentDocument` is null/inaccessible, detect and report: "This page could not be scanned — check X-Frame-Options/CSP settings."
- **Results table rendering**: fetch all results for scanned pages, render the sortable/expandable table.
- **Re-scan**: per-row button that calls `scanSinglePage()` for just that page, then refreshes its row.

> [!WARNING]
> **axe-core injection**: Do NOT use `import` or `<script src=…>` pointing to the admin domain inside the iframe — that loads axe from the wrong context. Instead, get the axe.min.js source text (via a pre-loaded variable or a fetch), then inject it as an inline `<script>` into the iframe's `contentDocument.head`. This ensures `axe` is available on `iframe.contentWindow`.

---

### Phase 4 — Front-End Toggle & Pin Overlay

#### [NEW] `includes/class-a11y-frontend.php`
- Class `A11y_Frontend`.
- **Hooks:**
  - `wp_enqueue_scripts` → Enqueue `overlay.js` + `overlay.css` on the front end only.
  - **Conditionally load**: only enqueue if the current post has `_a11y_scan_results` meta (check with `get_post_meta()` — if empty, don't load any overlay assets).
- **`wp_localize_script`** to `overlay.js` with:
  - `post_id` (current post ID)
  - `rest_url` (to `/a11y-checker/v1/results/`)
  - `nonce` (if gating the read endpoint behind auth — otherwise omit)

#### [NEW] `assets/frontend/overlay.js`
- **Toggle button**: Create a fixed-position button (bottom-right, `z-index: 999999`) via JS. Icon: universal accessibility icon or a simple "A11y" label.
- **On toggle click**:
  1. If overlay is inactive → activate:
     - `fetch(restUrl + postId)` → get violations.
     - For each violation, `document.querySelectorAll(violation.selector)`:
       - If no elements found → skip (selector stale — content changed since scan).
       - For each matched element: create a numbered pin `<div>` with absolute positioning based on `getBoundingClientRect()` relative to the document (not viewport).
     - Add pins to a dedicated overlay container `<div>`.
  2. If overlay is active → deactivate: remove all pins.
- **Pin positioning**:
  - Calculate position: `element.getBoundingClientRect()` + `window.scrollX/scrollY`.
  - Place pin at the top-right corner of the target element.
  - On `scroll` and `resize` (throttled to ~100ms): recalculate all pin positions.
- **Tooltip on hover/click**:
  - Show a popover near the pin with:
    - **Rule**: e.g. "image-alt"
    - **Severity**: with color-coded badge (critical/serious/moderate/minor)
    - **Description**: `help_text` from violation
    - **Selector**: the CSS selector (for developer reference)
    - **HTML snippet**: the offending element's HTML (truncated if long)
    - **Learn more**: link to `help_url`
  - Only one tooltip visible at a time (close others on open).
- **Accessibility of the overlay itself**: ensure pins and tooltips are keyboard-navigable (tab-focusable, Escape to close tooltip).

#### [NEW] `assets/frontend/overlay.css`
- **Toggle button**: circular, fixed bottom-right (20px margin), solid background, subtle box-shadow, hover scale effect. Color scheme that doesn't clash with most themes (use a neutral dark with accent).
- **Pin badge**: small circle (24×24px), numbered, color-coded by severity:
  - Critical: `#dc2626` (red)
  - Serious: `#ea580c` (orange)
  - Moderate: `#ca8a04` (amber)
  - Minor: `#2563eb` (blue)
- **Tooltip**: max-width 360px, card-style with shadow, semi-transparent dark background, light text. Positioned to avoid viewport overflow.
- **Animations**: fade-in for pins appearing, slide-in for tooltip.
- **Z-index**: overlay container at `999998`, pins at `999999`, tooltip at `1000000`.

---

### Phase 5 — Vendor Asset

#### [NEW] `assets/vendor/axe.min.js`
- Download the latest stable release of axe-core from the [official GitHub releases](https://github.com/dequelabs/axe-core/releases).
- Use the minified UMD build (`axe.min.js`).
- **Only enqueue on the admin scan page** — never on the front end.
- Include the MPL-2.0 license attribution (either inline comment at top or separate `axe-LICENSE` file in vendor folder).

> [!IMPORTANT]
> axe-core must be loaded as a **pre-fetched text blob** in the admin page, NOT as a regular `<script>` tag on the admin page. The scan.js code needs to inject it into each iframe's document. Strategy: fetch the axe.min.js URL as text, store in a JS variable, then inject as inline script into each iframe.

---

### Phase 6 — Plugin Readme & Cleanup

#### [NEW] `readme.txt`
- Standard WP plugin readme format.
- Sections: Description, Installation, Usage, FAQ, Changelog.
- Tag: `accessibility`, `audit`, `wcag`, `axe-core`.

---

## 6. Key Technical Decisions & Context for Agents

### 6.1 axe-core Injection Strategy

```javascript
// In scan.js — pre-load axe-core source text on admin page load
let axeSource = null;
fetch(sacData.axeScriptUrl)
  .then(res => res.text())
  .then(text => { axeSource = text; });

// Later, inside scanSinglePage(), after iframe loads and settles:
const script = iframe.contentDocument.createElement('script');
script.textContent = axeSource;
iframe.contentDocument.head.appendChild(script);
// Now iframe.contentWindow.axe is available
```

### 6.2 Render Settle Strategy

```javascript
function waitForSettle(iframeDoc, minDelay = 2000, idleThreshold = 500, maxWait = 5000) {
  return new Promise(resolve => {
    const start = Date.now();
    let lastMutation = Date.now();
    
    const observer = new MutationObserver(() => {
      lastMutation = Date.now();
    });
    observer.observe(iframeDoc.body, { childList: true, subtree: true });
    
    const check = () => {
      const elapsed = Date.now() - start;
      const idle = Date.now() - lastMutation;
      if ((elapsed >= minDelay && idle >= idleThreshold) || elapsed >= maxWait) {
        observer.disconnect();
        resolve();
      } else {
        setTimeout(check, 200);
      }
    };
    setTimeout(check, minDelay);
  });
}
```

### 6.3 axe-core Result Flattening

```javascript
function flattenAxeResults(axeResults) {
  const violations = [];
  for (const rule of axeResults.violations) {
    for (const node of rule.nodes) {
      violations.push({
        rule_id: rule.id,
        impact: node.impact || rule.impact,
        wcag_tags: rule.tags.filter(t => t.startsWith('wcag') || t.startsWith('best-practice')),
        help_text: rule.help,
        help_url: rule.helpUrl,
        selector: node.target.join(' '),
        html_snippet: node.html
      });
    }
  }
  return violations;
}
```

### 6.4 Error Handling Matrix

| Error | Detection | User-Facing Message | Recovery |
|-------|-----------|---------------------|----------|
| iframe load failure / X-Frame-Options block | `contentDocument` is null after load | "⚠ [Page Title] could not be scanned — X-Frame-Options or CSP may be blocking. Check your security plugin settings." | Skip page, continue queue |
| iframe load timeout (>15s) | setTimeout watchdog | "⚠ [Page Title] took too long to load. Skipped." | Skip page, continue queue |
| axe.run() rejection | Promise catch | "⚠ axe-core encountered an error on [Page Title]." | Skip page, continue queue |
| REST POST failure (network/auth) | fetch response not ok | "⚠ Failed to save results for [Page Title]. Check your connection." | Retry once, then skip |
| Stale selector on front-end | `querySelectorAll` returns empty | (Silent skip — no pin placed) | N/A — handled gracefully |

### 6.5 What NOT to Build (Common Mistakes to Avoid)

- ❌ Do NOT create any `dbDelta()` / `CREATE TABLE` calls — no custom tables.
- ❌ Do NOT add `wp_cron` hooks or `wp_schedule_event()` — no scheduled scanning.
- ❌ Do NOT compute or display any "accessibility score" or "grade" (A/B/C/F, percentage, etc.).
- ❌ Do NOT enqueue `axe.min.js` on the front end — it's admin-only.
- ❌ Do NOT use `wp_remote_get()` to fetch page content for scanning — scanning must happen in the browser DOM via iframe.
- ❌ Do NOT add any auto-remediation logic (e.g., auto-adding alt text, fixing ARIA roles).
- ❌ Do NOT use `eval()` for axe-core injection — use DOM script element injection.

---

## 7. Coding Standards & Conventions

| Area | Standard |
|------|----------|
| **PHP** | WordPress Coding Standards (WPCS). Use `wp_` prefixed functions for DB, escaping, sanitization. |
| **JS** | ES6+ (modern browsers — admin context guarantees recent browser). No build step / no bundler — vanilla JS modules or IIFEs. |
| **CSS** | BEM-ish naming scoped with `.sac-` prefix to avoid theme conflicts. No Tailwind. |
| **Text Domain** | `smart-a11y-checker` — wrap all user-facing strings in `__()` / `esc_html__()`. |
| **Prefix** | PHP classes: `A11y_`. PHP functions (if any global): `sac_`. JS global namespace: `SAC`. CSS class prefix: `sac-`. Meta keys: `_a11y_`. |
| **Security** | Nonce verification on all write endpoints. Capability checks (`manage_options`). `sanitize_text_field()` / `wp_kses_post()` on all inputs. Escape all outputs with `esc_html()` / `esc_attr()` / `esc_url()`. |
| **No direct DB queries** | Use WP API functions only (`get_post_meta`, `update_post_meta`, `get_posts`, etc.). |

---

## 8. Build Order (Phased)

### Phase 1: Foundation
1. `smart-accessibility-checker.php` — plugin bootstrap with constants, requires, hooks.
2. `includes/class-a11y-storage.php` — all postmeta CRUD methods.

### Phase 2: REST API
3. `includes/class-a11y-rest.php` — register all 3 endpoints with full validation/sanitization.

### Phase 3: Admin UI
4. `includes/class-a11y-admin.php` — menu registration, conditional asset enqueue, localize script data.
5. `templates/admin-scan-page.php` — HTML shell for admin page.
6. `assets/admin/scan.css` — admin page styling.
7. `assets/admin/scan.js` — content picker + iframe scanner + results table.
8. `assets/vendor/axe.min.js` — download & bundle axe-core.

### Phase 4: Front-End Overlay
9. `includes/class-a11y-frontend.php` — conditional front-end asset enqueue.
10. `assets/frontend/overlay.js` — toggle button, pin rendering, tooltip.
11. `assets/frontend/overlay.css` — overlay styling.

### Phase 5: Polish & Finalize
12. "Re-scan this page" per-row action in admin.
13. X-Frame-Options / CSP detection and clear error messaging.
14. Stale selector handling (skip silently on front-end, flag in admin).
15. `readme.txt` — plugin readme.
16. Uninstall cleanup hook implementation.

---

## 9. Verification Plan

### 9.1 Automated / Script-Based Tests
- **PHP**: Verify plugin activates without errors on a clean WP install (PHP 7.4+, WP 5.8+).
- **REST API**: Use `curl` or WP test framework to verify all 3 endpoints return correct responses with proper auth/nonce.
- **Storage**: Unit-test `A11y_Storage` methods — save, read, summary computation, delete, cleanup.

### 9.2 Manual Testing Matrix

| Test Case | Steps | Expected Result |
|-----------|-------|-----------------|
| **Plugin activation** | Activate plugin in WP admin | No errors, menu item appears |
| **Content picker loads** | Navigate to Accessibility Checker page | Checkbox list of published pages appears |
| **Single page scan** | Select 1 page, click "Run Scan Now" | iframe appears briefly, progress shows, results appear in table |
| **Multi-page scan** | Select 5+ pages, run scan | Sequential scanning with progress bar, all results saved |
| **Page builder page** | Scan a page built with Elementor | axe-core runs after render settle — no false negatives from lazy content |
| **X-Frame-Options block** | Scan a page protected by security plugin | Clear warning message, scan continues with remaining pages |
| **Mid-scan tab close** | Start scan of 10 pages, close tab after 3 | Re-open admin page — first 3 pages have saved results |
| **Re-scan single page** | Click "Re-scan" on a result row | Page re-scanned, results updated (old results overwritten) |
| **Front-end overlay toggle** | Visit a scanned page, click toggle button | Numbered pins appear on elements with violations |
| **Pin tooltip** | Hover/click a pin | Tooltip shows rule, severity, description, selector, help link |
| **Scroll/resize tracking** | Toggle overlay, then scroll page | Pins reposition correctly to track their elements |
| **Stale selector** | Edit page content after scan, visit page, toggle overlay | Pins for now-missing elements are silently skipped |
| **Uninstall cleanup** | Delete plugin | All `_a11y_*` meta keys removed from database |

### 9.3 Browser Compatibility
- Test admin scanning in: Chrome (latest), Firefox (latest), Edge (latest).
- Test front-end overlay in the same + Safari (latest).

---

## 10. Open Questions for User

> [!IMPORTANT]
> **1. axe-core version**: Should we pin to a specific version (e.g., 4.10.x) or use the latest stable? Pinning is safer for reproducibility; latest gets newest rules.

> [!IMPORTANT]
> **2. Front-end overlay visibility**: Should the toggle button be visible to **all visitors** or only to **logged-in admins**? The spec says the read endpoint "can be public," but the toggle button itself could be restricted.

> [!NOTE]
> **3. Post type scope**: The spec mentions "pages" primarily but also says "post types." Should we support **all public post types** (pages, posts, custom post types) or just pages/posts? Current plan assumes all public post types.

> [!NOTE]
> **4. Admin results persistence**: When the admin navigates to the Accessibility Checker page, should it show results from the **last scan session** (all pages that have ever been scanned) or only prompt for a new scan? Current plan shows all pages that have stored results.
