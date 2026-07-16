# Suggested Fix — Feature Extension Spec
### Extension to: Smart Accessibility Checker (WordPress Plugin)

## 0. Relationship to Base Plugin Spec

This document extends `info.md` (the base plugin spec). It does **not** replace or override
any of the base spec's hard constraints. In particular:

- Base spec section 5 lists "No auto-remediation" as an MVP non-goal. This feature does
  **not** violate that: nothing is ever written to a post automatically. Every fix is a
  **suggestion** that a human admin reviews, edits, and explicitly approves before anything
  is saved. "Suggested fix," not "auto-fix."
- No new hard infrastructure constraints are introduced: still no headless browser, no cron,
  no Node.js, no accessibility score.
- Storage still lives in postmeta (base spec 3.3) — this feature adds fields to the existing
  JSON shape, not a new table.

If anything below appears to conflict with `info.md`, `info.md` wins — flag it and resolve
before implementing.

---

## 1. Feature Summary

For a subset of axe-core violations, the plugin generates a **draft fix value** (e.g. draft
alt text, draft accessible link text, draft form label) at scan time or on-demand, and
displays it to the admin as an **editable, reviewable suggestion** attached to that
violation. The admin can edit the suggestion inline and click **Apply** to write the
approved value into the page's `post_content`. Nothing is written without this explicit
admin action.

No AI/LLM calls are used to generate suggestions. All suggestions come from
**deterministic, rule-based extraction and heuristics** run against data already present
on the page or in WordPress (see Section 4).

---

## 2. Core Principles

1. **Propose, never impose.** The system never modifies `post_content` without an explicit
   admin click on "Apply" for that specific violation.
2. **Every suggestion is editable before it's applied.** The suggested value is shown in an
   editable field, not a static label — admins are expected to correct/improve it.
3. **Honesty about confidence.** Suggestions generated from reliable data (existing alt/title
   attributes, WP locale, associated labels) are visually distinguished from weaker,
   filename-derived guesses. UI copy should say "Draft suggestion — please review," never
   imply the value is verified-correct.
4. **Admin-only, wp-admin-only.** The Apply action is only available in the admin results
   table (base spec 3.5). The front-end pin overlay (base spec 3.6) may *display* a
   suggestion read-only, but never offers an Apply button — this keeps the public-facing
   toggle strictly read-only, consistent with the base spec's audit-tool framing.
5. **Content-sourced fixes only.** Suggestions/fixes only target violations traceable to a
   post's own `post_content` (see Section 3). Violations coming from theme templates,
   builder-saved layouts, widgets, or plugin-rendered markup are explicitly out of scope for
   the Apply flow — the tooltip explains the issue but offers no fix button. This boundary
   must be detected and respected (see Section 3.1).
6. **WordPress revisions are the undo mechanism.** No custom rollback system is built.
   Applying a fix goes through the standard `wp_update_post()` path so that WP's native
   post-revision history captures every applied fix and lets an admin roll back manually
   through the existing WP revisions UI.

---

## 3. Scope Boundary: Content-Sourced vs Template-Sourced Violations

### 3.1 Why this boundary exists

The scan (base spec 3.2) runs axe-core against a fully rendered iframe — that DOM mixes
content from `post_content`, the active theme, any page builder's saved output, and other
plugins' rendered markup. Only `post_content` is safely and predictably rewritable via
WordPress's own content APIs. Everything else risks corrupting theme files or builder JSON
that this plugin has no business touching.

### 3.2 Detection approach

At the time a suggestion is generated (Section 5, step 2), before showing an Apply-eligible
suggestion, the plugin must confirm the violation's HTML snippet/selector can be matched
inside the *stored* `post_content` (parsed server-side, not the live iframe DOM) for that
post — not merely present somewhere in the rendered page.

- **Match found in `post_content`** → eligible for suggestion + Apply.
- **No match** (element originates in theme/template/widget/builder output) → violation is
  still reported and explained as normal, but flagged `fix_scope: "not_editable"` and shown
  with no suggestion field, just the existing rule explanation and a short note (e.g. "This
  element isn't part of the page content and can't be fixed here — check your
  theme/template.").

This check runs once per violation per scan and is stored, not recomputed on every page
load of the admin results table.

---

## 4. Suggestion Sources (No AI)

Every generatable suggestion comes from one of these deterministic sources, evaluated in
priority order — first match wins. If none apply, no suggestion is generated and the
violation shows explanation only (same as any non-fixable rule today).

| Priority | Source | Applies to (example rules) | Reliability |
|---|---|---|---|
| 1 | **Existing WP Media Library metadata** — alt/title/caption already stored on the attachment, just not wired to the `<img>` in content | `image-alt` | High — real authored data |
| 2 | **Sibling/associated markup already on the page** — `<figcaption>`, a `title` attribute present but not linked, a `<label>` that exists but isn't `for`/`id`-linked to its input | `image-alt`, `label`, `form-field-multiple-labels` | High — real authored data, just disconnected |
| 3 | **WordPress site configuration** — `get_locale()` for `lang`, site defaults | `html-has-lang`, `html-lang-valid` | High — authoritative, not a guess |
| 4 | **Structural/mechanical templates** — no content judgment needed | `button-name` (missing `type`), duplicate `id`, skipped heading levels | High — mechanically correct |
| 5 | **Icon-class lookup table** — small hand-maintained mapping of common icon font/SVG class names to accessible labels (`fa-search` → "Search", `icon-close` → "Close") | `button-name`, `link-name` on icon-only controls | Medium — depends on lookup table coverage |
| 6 | **URL/slug parsing** — last path segment of an `href`, humanized (hyphens → spaces, title case) | `link-name` (empty link text) | Medium — plausible but not verified |
| 7 | **Filename parsing** — image filename with extension/numbers/junk tokens (`final`, `v2`, `img`, `copy`) stripped, hyphens/underscores → spaces | `image-alt` (fallback only, if priorities 1–2 found nothing) | Low — clearly a draft, must be marked as such |

Rules not covered by any source above (contrast issues, complex ARIA relationship issues,
most structural/manual-review rules) are unaffected by this feature — they continue to show
explanation-only, exactly as in the base plugin.

**UI confidence labeling:** suggestions from priority 1–4 are labeled "Suggested" in the UI;
suggestions from priority 5–7 are labeled "Draft guess — please review" to set the right
expectation.

---

## 5. End-to-End Flow

1. **Scan runs** exactly as in base spec 3.2 — no changes to the scanning mechanism itself.
2. **Suggestion generation** — immediately after a page's violations are collected (still
   client-side, before the POST to the REST endpoint) or as a lazy step when the admin opens
   a violation's detail row (either is acceptable; recommend generating at scan time since
   the data needed — DOM state, WP media data via a lookup call — is already available and
   it avoids an extra round trip later). For each violation:
   a. Run the `fix_scope` check (Section 3.2).
   b. If content-sourced, walk the Section 4 priority list and generate the first match.
   c. Attach `fix_suggestion`, `fix_source`, `fix_confidence`, `fix_scope` to the violation
      object.
3. **Storage** — the enriched violation object (with fix fields) is stored in the existing
   `_a11y_scan_results` postmeta, same write path as base spec 3.3.
4. **Admin review** — in the admin results table (base spec 3.5), each fixable violation row
   shows:
   - The existing issue explanation (rule, severity, selector, help text).
   - An editable text field pre-filled with `fix_suggestion` (empty if none generated).
   - The confidence label ("Suggested" / "Draft guess — please review").
   - An **Apply** button (disabled until the field is non-empty).
5. **Apply action** — admin optionally edits the field, clicks Apply. Sends the post ID,
   violation identifier, and final (possibly edited) value to the fix REST endpoint
   (Section 6).
6. **Server-side write** — endpoint parses `post_content` server-side (PHP DOM parser, e.g.
   `DOMDocument`), locates the matching element, applies the specific change (set `alt=`,
   set link text, add `for`/`id` pairing, etc.), and saves via `wp_update_post()` — this
   creates a WP revision automatically.
7. **Status update** — the violation's stored record is marked `fix_status: "applied"`
   immediately (optimistic), and the admin UI shows a "Re-scan to confirm" prompt, since the
   only way to verify the fix actually resolved the axe-core violation is a fresh scan of
   that single page (reusing the existing single-URL scan mechanism from base spec 3.2 —
   no new scanning infrastructure).
8. **Front-end pin overlay** (base spec 3.6) — unaffected in behavior, but may optionally
   display `fix_status` in its tooltip (e.g. a "Fix pending re-scan" note) for admins
   browsing the front end. No Apply capability is exposed here, per Section 2, principle 4.

---

## 6. Data Model Changes

Extends the violation object shape defined in base spec 3.3. Additive only — no changes to
existing fields.

```json
{
  "rule_id": "image-alt",
  "impact": "critical",
  "wcag_tags": ["wcag2a", "wcag111"],
  "help_text": "Images must have alternate text",
  "help_url": "https://dequeuniversity.com/rules/axe/...",
  "selector": "#main > img:nth-child(3)",
  "html_snippet": "<img src=\"...\">",

  "fix_scope": "content_sourced",
  "fix_suggestion": "red bicycle leaning against brick wall",
  "fix_source": "media_library_alt",
  "fix_confidence": "high",
  "fix_status": "unfixed"
}
```

New fields:

| Field | Values | Notes |
|---|---|---|
| `fix_scope` | `content_sourced` \| `not_editable` \| `no_suggestion_available` | Determines whether a fix UI shows at all |
| `fix_suggestion` | string \| null | Editable draft value shown to admin; null if no source matched |
| `fix_source` | one of the Section 4 source keys \| null | For debugging/UI confidence labeling, not shown verbatim to end users necessarily |
| `fix_confidence` | `high` \| `medium` \| `low` \| null | Drives the "Suggested" vs "Draft guess" UI label |
| `fix_status` | `unfixed` \| `applied` \| `pending_rescan_confirmation` | Tracked per violation; reset to `unfixed` on re-scan if the issue still detected |

No changes to `_a11y_scan_summary` or `_a11y_scan_timestamp` shapes. No new postmeta keys —
everything lives inside the existing `_a11y_scan_results` JSON blob.

---

## 7. REST API Additions

Extends base spec 3.4. One new endpoint:

- `POST /wp-json/a11y-checker/v1/apply-fix`
  - **Body:** `{ post_id, rule_id, selector, approved_value }`
  - **Auth:** capability-checked identically to the results-write endpoint (`manage_options`
    or the plugin's custom capability) — **write-permission required, no exceptions**, since
    this endpoint modifies published content.
  - **Behavior:**
    1. Validate nonce + capability.
    2. Load `post_content` for `post_id`.
    3. Parse with PHP `DOMDocument`, locate the element matching `selector`/snippet.
    4. If no match found (content changed since scan) → return an error indicating a
       re-scan is needed; do **not** guess or apply to the wrong element.
    5. Apply the rule-specific change (see Section 8 for per-rule apply logic).
    6. `wp_update_post()` with the modified content.
    7. Update the violation's `fix_status` to `pending_rescan_confirmation` in
       `_a11y_scan_results`.
    8. Return success + the updated post content diff (for optional admin-side confirmation
       display).

No changes needed to the existing three endpoints from base spec 3.4.

---

## 8. Per-Rule Apply Logic (initial coverage set)

This is the concrete "what does Apply actually do to the HTML" table for the rules covered
in Section 4. Each is a small, well-defined DOM mutation via `DOMDocument` — no generic
"replace HTML blob" logic, to keep changes minimal and auditable in the WP revision diff.

| Rule ID | Apply action |
|---|---|
| `image-alt` | Set `alt="<approved_value>"` on the matched `<img>` |
| `label` / `form-field-multiple-labels` | Insert or correct a `<label for="{input-id}">` associated with the input; generate an `id` on the input if missing |
| `link-name` | Replace the link's inner text (or add `aria-label` if the link wraps only an icon/image) with `<approved_value>` |
| `button-name` | Same as `link-name`, applied to `<button>` elements; if missing `type` was also flagged, add `type="button"` |
| `html-has-lang` / `html-lang-valid` | Set `lang="<site-locale-derived-value>"` on the `<html>` element — note: this one is typically theme-controlled, so in practice it will usually be flagged `fix_scope: not_editable` unless the theme happens to output it from filterable content |
| Duplicate `id` | Rename the duplicate `id` and update any same-page references (`for`, `href="#id"`, `aria-describedby`, etc.) that point to it |
| Skipped heading level | Change the heading tag level (e.g. `<h4>` → `<h3>`) — flagged as `medium` confidence since changing heading level can have visual/CSS side effects the admin should verify |

Rules not in this table have no Apply logic implemented and will never reach `fix_scope:
content_sourced` with a non-null suggestion — they remain explanation-only.

---

## 9. Admin UI Changes

Extends base spec 3.5 (Results table).

- Each violation row gains, when `fix_scope === "content_sourced"` and a suggestion exists:
  - A confidence badge ("Suggested" / "Draft guess — please review").
  - An editable single-line or multi-line text field (multi-line for longer content like alt
    text) pre-filled with `fix_suggestion`.
  - An **Apply** button.
  - Post-apply: the row shows a "✓ Applied — re-scan to confirm" status, with a per-page
    "Re-scan this page" shortcut (already exists per base spec 3.5) surfaced inline.
- Rows where `fix_scope === "not_editable"` show a small note explaining why no fix button
  is available (theme/template-sourced), pointing to the help URL as today.
- No changes to the scan-picker UI or progress bar.

---

## 10. Front-End Overlay Changes

Extends base spec 3.6. Minimal, optional:

- Tooltip may show `fix_status` if `applied`/`pending_rescan_confirmation`, so an admin
  Browse ing the live site can see a fix is in flight.
- **No Apply button, no editable field, no write capability** is added to the front-end
  overlay. This is a deliberate boundary (Section 2, principle 4) and should not be revisited
  without a specific reason — it's what keeps the public-facing surface read-only.

---

## 11. Risks & Edge Cases

- **Selector drift**: if content changed between scan time and Apply time, the selector may
  no longer match, or may match a different element. The Apply endpoint must fail safely
  (Section 7, step 4) rather than guess. Consider re-validating the snippet/selector
  immediately before applying, not just at scan time.
- **Rich content editors (Gutenberg blocks)**: `post_content` for block-based posts is
  serialized block markup (HTML comments + HTML). `DOMDocument` parsing/writing must
  preserve block comment delimiters exactly, or Gutenberg will treat the block as invalid/
  "unrecognized" on next edit. This needs explicit testing against block-based content, not
  just classic-editor HTML.
- **Page builder content stored as post meta, not post_content** (e.g. some builders store
  their layout as serialized data in a different meta key rather than `post_content`). These
  should be detected during the `fix_scope` check and treated as `not_editable`, same as
  theme-sourced content — the check in Section 3.2 only searches `post_content`, so this
  should already fall out correctly, but worth a specific test case per builder you intend to
  support.
- **Concurrent edits**: if an admin is actively editing the post in the block editor while a
  fix is applied via this feature, there's a race condition (editor autosave could overwrite
  the applied fix, or vice versa). MVP mitigation: no special handling — rely on WP's
  standard revision/conflict UI — but call this out as a known limitation, not silently
  ignored.
- **Filename-parsed suggestions being applied verbatim**: since these are explicitly
  low-confidence, worth considering a soft guard (e.g. a confirmation step) specifically for
  `fix_confidence: low` suggestions, even though the general flow already requires a manual
  click.

---

## 12. Explicit Non-Goals (This Feature)

- No AI/LLM-generated suggestions (by requirement — see Section 4).
- No auto-apply without explicit admin action, ever.
- No fix capability on the front-end overlay.
- No fixes to theme, template, builder-layout, or widget-sourced markup.
- No custom undo/versioning system — relies entirely on native WP post revisions.
- No bulk "apply all suggestions" action in MVP — each fix is reviewed and applied
  individually to keep the human-review guarantee meaningful. (Could be revisited later as
  "select multiple high-confidence suggestions and apply together," but that's a deliberate
  v2 decision, not a default.)

---

## 13. File/Folder Additions

Extends base spec Section 6:

```
smart-accessibility-checker/
├── includes/
│   ├── class-a11y-fix-suggester.php     # priority-ordered suggestion generation (Section 4)
│   ├── class-a11y-fix-applier.php       # DOMDocument-based per-rule apply logic (Section 8)
│   ├── class-a11y-rest.php              # + apply-fix endpoint registration
│   └── ... (existing files unchanged)
├── assets/
│   ├── admin/
│   │   ├── scan.js                      # unchanged
│   │   ├── fix-review.js                # editable suggestion fields + Apply button wiring
│   │   └── fix-review.css
```

---

## 14. Build Order (additive to base spec Section 7)

Assumes base plugin MVP (steps 1–9 in `info.md` Section 7) is already built.

1. Extend violation data shape with the new `fix_*` fields (Section 6) — no behavior yet,
   just schema.
2. Implement `fix_scope` detection (Section 3.2) — content-sourced vs not-editable
   classification, tested against a normal post and a page-builder page.
3. Implement Section 4 suggestion sources in priority order, starting with priorities 1–4
   (high reliability, no lookup tables needed) before 5–7.
4. Wire suggestion generation into the scan flow (Section 5, steps 1–3).
5. Build the `apply-fix` REST endpoint (Section 7) with the Section 8 per-rule apply logic,
   starting with `image-alt` only (highest value, simplest mutation) end-to-end before adding
   other rules.
6. Build the admin UI review/Apply flow (Section 9).
7. Test the Gutenberg block-preservation edge case (Section 11) explicitly before adding more
   rules.
8. Add remaining Section 8 rules one at a time, each tested against a real page.
9. Add front-end read-only `fix_status` display (Section 10) — lowest priority, purely
   informational.