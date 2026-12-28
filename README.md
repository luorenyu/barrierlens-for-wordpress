# BarrierLens – Local EAA & Web Accessibility Auditor for WordPress

A privacy-first, **zero-overlay** WordPress WCAG 2.2 & EU EAA/BFSG accessibility auditor with bundled `axe-core`, pure-PHP Media Library PDF/UA structural checks, 6-language accessibility statements, and manual sign-off checklists.

- **Website & Free Static Preflight Checker:** https://barrierlens.xianyuhouse.site
- **Documentation:** https://barrierlens.xianyuhouse.site/docs.html
- **Support & Feedback Form:** https://barrierlens.xianyuhouse.site/support.html
- **Privacy Policy:** https://barrierlens.xianyuhouse.site/privacy.html
- **Terms of Service:** https://barrierlens.xianyuhouse.site/terms.html
- **Support Email:** xianyuhouse@gmail.com
- **License:** GPLv2 or later (`LICENSE`)

## Accuracy Notice

Automated browser and PHP checks typically detect **approximately 30–50% of WCAG 2.2 issues**. BarrierLens does not inject frontend accessibility widgets or toolbars and never claims full legal compliance or lawsuit immunity. Every audit pairs automated findings with a **Manual Keyboard & Screen-Reader Sign-Off Checklist**.

## Free Local Features (v1.1.0)

- Unlimited local single-page rendered-DOM WCAG 2.2 audits using bundled `axe-core` (`assets/vendor/axe.min.js`, zero CDN requests)
- Custom WCAG 2.2 checks: **SC 2.5.8 Target Size** (`<24x24px` with inline and spacing exceptions), **SC 2.4.11 Focus Not Obscured** sticky-header heuristic, and effective RGBA contrast with nearest-passing hex color suggestions
- 4-bucket source attribution (`Content`, `Theme`, `Plugin`, `PDF Media`) with plain-language remediation guidance
- **8 opt-in Safe Automated Theme Fixes** (all OFF by default so zero frontend assets or DOM nodes inject unless explicitly enabled)
- Centralized **Media Library Bulk Alt-Text Editor** (single save free; bulk save up to 100 items + safe `WP_HTML_Tag_Processor` post-content sync on Solo+)
- Interactive visual **Keyboard Tab-Order Overlay** inside the logged-in-only Admin Bar Inspector (numbered stops, SVG focus connector paths, positive-tabindex / large-jump / obscured anomaly highlights)
- Zero-dependency WCAG 3.1.5 multi-language **Readability Analyzer** (Flesch-Kincaid for EN, LIX for DE/FR/ES/NL/IT) plus optional `block_publish_on_critical` publish-block gate with administrator override
- Pure-PHP Media Library **PDF/UA structural inspector** (first 10 PDF attachments on Free; parses plain dicts and PDF 1.5+ FlateDecode `/ObjStm` streams)
- Basic English Accessibility Statement draft shortcode (`[barrierlens_statement]`) with WPML, Polylang, TranslatePress, and WP locale auto-language detection (`lang="auto"`; non-EN templates unlocked on Solo+)
- Gutenberg Pre-Publish Panel, Classic Editor metabox check, and logged-in-only WP Admin Bar On-Page Highlighter

## Optional Annual Paid Plans

- **Solo ($59/yr · 1 site):** Resumable whole-site crawl with `iframe` to `window.open()` fallback, unlimited Media Library PDF/UA checks, bulk alt-text saving (up to 100 items + post HTML sync), read-only active theme PHP/CSS static source scanner, all 6 EU statement languages (`EN/DE/FR/ES/NL/IT`), accessible `[barrierlens_feedback]` barrier report form, Ignore Ledger audit trail, formula-safe CSV and pure-PHP multi-sheet OOXML `.xlsx` export, and weekly WP-Cron static HTML regression digest.
- **Studio ($149/yr · 5 sites):** Everything in Solo plus offline print-CSS branded PDF audit reports (with Manual Sign-Off Checklist and PDF/UA appendix), 30/90-day pure-PHP SVG history trends, and one-click vendor bug draft generator.
- **Agency ($299/yr · 25 sites):** Everything in Studio plus white-label mode and WP Multisite network summary & CSV export.

## External Services

All page audits, PDF inspections, and visitor traffic remain **100% local**. The only optional external HTTP call occurs when an administrator activates or validates a paid license key under **BarrierLens -> License & Support**:

- **Endpoint:** `https://barrierlens.xianyuhouse.site/api/validate-license`
- **Data transmitted:** License key, activation instance ID (if assigned), and site URL (`home_url()`).
- **Data never transmitted:** Visitor PII, page HTML, Media Library files, user emails, or embedded merchant API keys.

## Third-Party Libraries

- **axe-core v4.14.1** bundled locally at `barrierlens/assets/vendor/axe.min.js` under the Mozilla Public License 2.0 (MPL-2.0).

## Download Release

Download the ready-to-install plugin archive from [GitHub Releases](https://github.com/luorenyu/barrierlens-for-wordpress/releases) and install it under **Plugins -> Add New -> Upload Plugin**.

## Report a Bug or Request a Feature

- Open an issue on [GitHub Issues](https://github.com/luorenyu/barrierlens-for-wordpress/issues)
- Submit without a GitHub account at https://barrierlens.xianyuhouse.site/support.html
- Email `xianyuhouse@gmail.com`
