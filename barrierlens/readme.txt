=== BarrierLens – Local EAA & Web Accessibility Auditor ===
Contributors: xianyuhouse
Tags: accessibility, wcag, eaa, bfsg, pdf-ua
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

100% local, zero-overlay WCAG 2.2 & EU EAA/BFSG auditor with bundled axe-core, pure-PHP PDF/UA checks, 6-language statements, and manual checklists.

== Description ==

BarrierLens is a privacy-first, **zero-overlay** WordPress accessibility auditor built for site owners, European SMBs preparing for the European Accessibility Act (EAA) / BFSG / RGAA, and web agencies delivering transparent remediation reports.

**Important Accuracy Notice (No Automated Tool Guarantees Compliance):**
Automated browser and PHP checks typically detect **approximately 30–50% of WCAG 2.2 issues**. BarrierLens cannot certify legal compliance or eliminate litigation risk. It adds no visitor-facing widgets or toolbars. Every report pairs automated findings with a **Manual Keyboard & Screen-Reader Sign-Off Checklist** so real testing guides remediation.

**Zero Frontend Overlays & Zero Visitor Tracking:**
BarrierLens injects **no** public visitor JavaScript widgets or toolbars. All page audits execute locally inside your WordPress Admin browser using bundled `axe-core` and local PHP. Your page HTML, Media Library PDFs, and visitor data never leave your server.

**Free Local Features (No License Key Required):**

* Unlimited local single-page rendered-DOM WCAG 2.2 audits using bundled `axe-core` (`assets/vendor/axe.min.js`)
* Custom WCAG 2.2 checks: **SC 2.5.8 Target Size** (`<24x24px` with inline & spacing exceptions), **SC 2.4.11 Focus Not Obscured** sticky header heuristic, and **effective RGBA contrast** with nearest-passing hex color suggestions
* 4-bucket source attribution (`Content`, `Theme`, `Plugin`, `PDF Media`) with plain-language remediation guidance
* Pure-PHP Media Library **PDF/UA structural inspector** (first 10 PDF attachments on Free; parses plain dicts and PDF 1.5+ FlateDecode `/ObjStm` streams, flags `/StructTreeRoot`, `/MarkInfo`, `/Lang`, `/Title`, XMP `pdfuaid:part`, image-only scans, and encryption)
* Basic English Accessibility Statement draft shortcode (`[barrierlens_statement]`) that refuses to claim full conformance without manual sign-off metadata
* Gutenberg Pre-Publish Panel (with WCAG 3.1.5 multi-language readability grade & optional critical publish-block gate), Classic Editor metabox check, and logged-in-only WP Admin Bar On-Page Highlighter with visual Keyboard Tab-Order Overlay
* 8 opt-in Safe Automated Theme Fixes (all OFF by default — zero public assets or DOM nodes injected unless explicitly enabled): skip link, visible `:focus-visible` ring, search/comment form labels, positive `tabindex` & redundant `title` cleanup, `target="_blank"` `noopener` + SR hint, `<html lang>`, viewport pinch-zoom unlock, and main-content link underlines
* Single-row Media Library Alt-Text Editor (Free)

**Optional Paid Plans (Server-Side Verified License):**

* **Solo ($59/yr · 1 site):** Resumable whole-site crawl (Posts/Pages/CPTs/Archives/WooCommerce) with automatic `iframe` -> `window.open()` fallback, unlimited Media Library PDF/UA checks, bulk Alt-Text Editor with `WP_HTML_Tag_Processor` post-content sync, read-only active theme PHP/CSS static source scanner, all 6 EU Accessibility Statement languages (`EN/DE/FR/ES/NL/IT` including German BFSG Marktüberwachungsstelle / Schlichtungsstelle BGG and French RGAA / Défenseur des droits fields) with WPML/Polylang/TranslatePress auto-detection, accessible `[barrierlens_feedback]` barrier report form, Ignore Ledger audit trail, formula-safe CSV and multi-sheet Excel (`.xlsx`) exports, and weekly WP-Cron static HTML regression digest.
* **Studio ($149/yr · 5 sites):** Everything in Solo + client-ready offline print-CSS branded PDF audit report (custom logo/color/executive summary, PDF/UA appendix, Ignore Ledger appendix, and Manual Keyboard & Screen-Reader Sign-Off Checklist page), 30/90-day pure-PHP SVG history trends, and one-click third-party theme/plugin vendor bug draft generator.
* **Agency ($299/yr · 25 sites):** Everything in Studio + white-label mode (removes BarrierLens branding and links from admin headers and PDF exports) + WP Multisite network summary & CSV export.

== Installation ==

1. Upload the `barrierlens` folder to `/wp-content/plugins/` or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
2. Activate **BarrierLens** from the **Plugins** screen.
3. Open **BarrierLens** in WP Admin and click **Audit Single Page** to run your first local rendered-DOM check.
4. Use **PDF/UA Media Inspector** to inspect Media Library PDFs locally and **Accessibility Statement** to configure and create your statement page.

== External Services ==

BarrierLens runs **100% locally** and never transmits page content, PDFs, analytics, or visitor data to any external service.

The **only** external HTTP request the plugin ever makes is optional Creem license activation and daily validation when a site administrator enters a paid license key under **BarrierLens -> License & Support**:

* **Endpoint:** `https://barrierlens.xianyuhouse.site/api/validate-license`
* **When Called:** Only when an administrator clicks Activate / Revalidate, or automatically once per 24 hours after a paid key is stored (with a 7-day offline grace window during server outages).
* **Data Transmitted:** License key, activation instance ID (if assigned), and site URL (`home_url()`).
* **Data NOT Transmitted:** Zero visitor PII, zero page HTML, zero Media Library files, zero user emails, and zero embedded merchant API keys.
* **Privacy Policy:** https://barrierlens.xianyuhouse.site/privacy.html
* **Terms of Service:** https://barrierlens.xianyuhouse.site/terms.html
* **Support & Bug Reports:** https://github.com/luorenyu/barrierlens-for-wordpress/issues | mailto:xianyuhouse@gmail.com

== Frequently Asked Questions ==

= Does BarrierLens guarantee legal compliance or remove legal risk? =
No. No automated WordPress plugin or overlay can guarantee ADA, EAA, BFSG, or WCAG compliance. Automated tools catch roughly 30–50% of WCAG 2.2 issues. BarrierLens helps you find technical barriers locally, inspect PDFs, publish an honest accessibility statement, and track manual keyboard and screen-reader verification.

= Does BarrierLens inject an accessibility overlay widget for visitors? =
No. Zero JavaScript widgets or toolbars are injected for anonymous visitors. The on-page highlighter loads only for logged-in editors/administrators via a nonce-gated Admin Bar link.

= What if my hosting proxy sends X-Frame-Options: DENY? =
BarrierLens sends a nonce-gated `X-Frame-Options: SAMEORIGIN` header for authorized admin audit requests. If an upstream proxy, Nginx config, or CDN overrides that header, BarrierLens automatically detects framing failure, shows a Proxy Header Diagnostic Notice, and falls back to same-origin `window.open()` tab scanning.

= Does the weekly WP-Cron check run axe-core or compute CSS contrast? =
No. WP-Cron runs in PHP without a browser, so it performs an honest static HTML regression check (missing `alt`, empty links/buttons, missing labels, skipped headings, `<html lang>`, iframe `title`) and clearly labels every email digest: "Static HTML check (does not compute live CSS contrast or JS states)".

= What happens when I delete the plugin? =
By default, uninstalling BarrierLens cleanly removes all 5 custom database tables, options, transients, and scheduled cron hooks. An opt-in toggle under **Automation & Digest** lets you preserve data during uninstall if desired.

== Third-Party Libraries ==

* **axe-core v4.14.1** — Bundled locally at `assets/vendor/axe.min.js` under the Mozilla Public License 2.0 (MPL-2.0). Full license and SHA-256 provenance are included at `assets/vendor/LICENSE-axe-core-MPL-2.0.txt`. Zero CDN requests are made.

== Screenshots ==

1. Main Site Audit Dashboard showing 4-bucket source attribution (Content, Theme, Plugin, PDF Media), severity KPIs, theme source scanner trigger, and plain-language WCAG 2.2 remediation guidance.
2. Centralized Media Library Bulk Alt-Text Editor with KPIs, filters, decorative flags, and optional post HTML alt sync.
3. Opt-In Safe Automated Theme Fixes tab (all 8 toggles default OFF for zero public injection unless enabled).
4. Logged-in-only On-Page Issue Highlighter & Visual Keyboard Tab-Order Overlay showing numbered stops and SVG focus connector lines (never visible to anonymous visitors).
5. Agency Branded / White-Label Print PDF Report Preview with PDF/UA appendix, Ignore Ledger, and Manual Keyboard & Screen-Reader Sign-Off Checklist.

== Changelog ==

= 1.1.0 =
* Added 8 opt-in Safe Automated Theme Fixes (100% Free, all OFF by default so zero frontend assets or DOM nodes inject unless enabled).
* Added centralized Media Library Bulk Alt-Text Editor (single save Free; bulk save up to 100 items + safe WP_HTML_Tag_Processor post-content sync Solo+).
* Added interactive visual Keyboard Tab-Order Overlay inside the logged-in-only Admin Bar Inspector with numbered stop badges, SVG connector paths, and positive-tabindex / large-jump / obscured anomaly highlights.
* Added WPML, Polylang, TranslatePress, and WP locale auto-language detection for `[barrierlens_statement lang="auto"]` and `auto_detect_language` setting (still EN-gated on Free).
* Added zero-dependency WCAG 3.1.5 multi-language Readability Analyzer (Flesch-Kincaid Grade / Reading Ease for EN, LIX for DE/FR/ES/NL/IT) in editors and non-blocking advisory audit checks.
* Added optional `block_publish_on_critical` publish-block gate for Gutenberg (`lockPostSaving`) and Classic Editor with administrator override.
* Added read-only active theme PHP/CSS static source scanner (strict `realpath()` confined, Solo+) and pure-PHP multi-sheet OOXML `.xlsx` export (4 sheets, formula-neutralized, Solo+).

= 1.0.0 =
* Initial release of BarrierLens: bundled local axe-core engine, custom WCAG 2.2 SC 2.5.8 / SC 2.4.11 / nearest-passing contrast hex suggestions, logged-in-only admin highlighter, Gutenberg/Classic pre-publish checks, resumable whole-site crawler with iframe-to-tab fallback, 4-bucket attribution, pure-PHP PDF/UA inspector (including FlateDecode `/ObjStm` streams), 6-language EAA/BFSG/RGAA statement engine, accessible `[barrierlens_feedback]` form, Ignore Ledger, formula-safe CSV export, weekly WP-Cron static HTML regression digest, 30/90-day SVG trends, print-CSS branded PDF report with Manual Sign-Off Checklist, vendor bug drafts, Agency white-label mode, WP Multisite network summary, and clean uninstall.
