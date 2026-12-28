<?php
/**
 * 4-bucket source attribution, plain-language remediation, and Studio+ vendor bug drafts.
 *
 * Buckets: content | theme | plugin | pdf_media
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Attribution {

	/**
	 * Known plugin class/ID prefixes mapped to friendly component names.
	 *
	 * @var array
	 */
	const PLUGIN_PATTERNS = array(
		'elementor-'       => 'Elementor',
		'e-con'            => 'Elementor',
		'woocommerce'      => 'WooCommerce',
		'wc-block-'        => 'WooCommerce Blocks',
		'add_to_cart'      => 'WooCommerce',
		'wpcf7'            => 'Contact Form 7',
		'wpforms-'         => 'WPForms',
		'gform_'           => 'Gravity Forms',
		'nf-'              => 'Ninja Forms',
		'ninja-forms'      => 'Ninja Forms',
		'rev_slider'       => 'Slider Revolution',
		'cmplz-'           => 'Complianz',
		'cky-'             => 'CookieYes',
		'moove_gdpr'       => 'Moove GDPR',
		'yoast-'           => 'Yoast SEO',
		'rank-math'        => 'Rank Math',
		'jetpack-'         => 'Jetpack',
		'et_pb_'           => 'Divi Builder',
		'fl-builder'       => 'Beaver Builder',
		'tribe-events'     => 'The Events Calendar',
	);

	/**
	 * Theme chrome selector markers.
	 *
	 * @var array
	 */
	const THEME_MARKERS = array(
		'#masthead',
		'#colophon',
		'.site-header',
		'.site-footer',
		'.site-navigation',
		'.main-navigation',
		'.menu-item',
		'.widget-area',
		'#secondary',
		'.ast-',
		'.generate-',
		'.kadence-',
		'.wp-block-template-part',
	);

	/**
	 * Document-level rule IDs generally owned by the active theme.
	 *
	 * @var array
	 */
	const THEME_RULES = array(
		'html-has-lang',
		'html-lang-valid',
		'document-title',
		'bypass',
		'landmark-one-main',
		'region',
		'barrierlens-focus-not-obscured-2411',
	);

	/**
	 * Plain-language remediation dictionary keyed by rule_id.
	 *
	 * @var array
	 */
	const REMEDIATION = array(
		'image-alt' => array(
			'wcag_sc'     => '1.1.1 Non-text Content (A)',
			'plain_title' => 'Image is missing alternative text',
			'how_to_fix'  => 'Add a concise alt attribute describing the purpose of informative images, or use an empty alt="" for purely decorative images.',
			'who_fixes'   => 'Content Editor or Theme/Plugin Author',
		),
		'color-contrast' => array(
			'wcag_sc'     => '1.4.3 Contrast (Minimum) (AA)',
			'plain_title' => 'Text contrast is below WCAG AA threshold',
			'how_to_fix'  => 'Adjust the foreground text color or background color to achieve at least 4.5:1 contrast for normal text (3:1 for large text 24px+ or 18.66px+ bold).',
			'who_fixes'   => 'Designer / Theme Author / Block Settings',
		),
		'barrierlens-contrast-suggest' => array(
			'wcag_sc'     => '1.4.3 Contrast (Minimum) (AA)',
			'plain_title' => 'Text contrast is below WCAG AA threshold',
			'how_to_fix'  => 'Darken or lighten the text color to reach at least 4.5:1 (normal text) or 3:1 (large text).',
			'who_fixes'   => 'Designer / Theme Author / Block Settings',
		),
		'barrierlens-target-size-258' => array(
			'wcag_sc'     => '2.5.8 Target Size (Minimum) (AA)',
			'plain_title' => 'Interactive control is smaller than 24x24 CSS pixels',
			'how_to_fix'  => 'Increase clickable padding or min-width/min-height to at least 24x24px, or provide sufficient spacing between adjacent targets.',
			'who_fixes'   => 'Theme or Plugin Developer',
		),
		'barrierlens-focus-not-obscured-2411' => array(
			'wcag_sc'     => '2.4.11 Focus Not Obscured (Minimum) (AA)',
			'plain_title' => 'Focused element may be hidden behind a sticky header or footer',
			'how_to_fix'  => 'Add CSS scroll-padding-top matching the sticky header height (and scroll-padding-bottom for sticky footers) so keyboard focus stays visible.',
			'who_fixes'   => 'Theme Developer',
		),
		'link-name' => array(
			'wcag_sc'     => '2.4.4 Link Purpose (In Context) (A)',
			'plain_title' => 'Link has no discernible text',
			'how_to_fix'  => 'Add descriptive visible link text, alt text on a wrapped image, or a clear aria-label describing where the link goes.',
			'who_fixes'   => 'Content Editor or Theme/Plugin Author',
		),
		'button-name' => array(
			'wcag_sc'     => '4.1.2 Name, Role, Value (A)',
			'plain_title' => 'Button has no accessible name',
			'how_to_fix'  => 'Provide visible button text or an aria-label attribute for icon-only buttons so screen readers announce the action.',
			'who_fixes'   => 'Theme or Plugin Developer',
		),
		'label' => array(
			'wcag_sc'     => '1.3.1 Info and Relationships (A) / 3.3.2 Labels (A)',
			'plain_title' => 'Form control is missing an associated label',
			'how_to_fix'  => 'Associate a visible <label for="id"> with the input, or provide aria-label / aria-labelledby if a visual label is not possible.',
			'who_fixes'   => 'Form Plugin or Theme Developer',
		),
		'barrierlens-placeholder-label-332' => array(
			'wcag_sc'     => '3.3.2 Labels or Instructions (A) / 1.3.1 (A)',
			'plain_title' => 'Form input relies on placeholder text instead of a visible label',
			'how_to_fix'  => 'Add a persistent visible <label for="id"> linked to the input. Placeholder text disappears during typing and is not a substitute for an accessible label.',
			'who_fixes'   => 'Form Plugin or Theme Developer',
		),
		'heading-order' => array(
			'wcag_sc'     => '1.3.1 Info and Relationships (A)',
			'plain_title' => 'Heading level skips a rank',
			'how_to_fix'  => 'Nest headings sequentially (H1 -> H2 -> H3) instead of jumping levels (for example H2 -> H4) to preserve document outline.',
			'who_fixes'   => 'Content Editor or Theme Template',
		),
		'html-has-lang' => array(
			'wcag_sc'     => '3.1.1 Language of Page (A)',
			'plain_title' => 'HTML document is missing a lang attribute',
			'how_to_fix'  => 'Use language_attributes() on the <html> tag in your theme header.php so screen readers choose the right pronunciation voice.',
			'who_fixes'   => 'Theme Developer',
		),
		'document-title' => array(
			'wcag_sc'     => '2.4.2 Page Titled (A)',
			'plain_title' => 'Page is missing a non-empty <title>',
			'how_to_fix'  => 'Enable add_theme_support( "title-tag" ) in your theme and set descriptive titles for every page.',
			'who_fixes'   => 'Theme Developer / Site Admin',
		),
		'frame-title' => array(
			'wcag_sc'     => '4.1.2 Name, Role, Value (A)',
			'plain_title' => 'Embedded iframe is missing a title attribute',
			'how_to_fix'  => 'Add a concise title attribute describing the embedded video, map, or form content.',
			'who_fixes'   => 'Content Editor or Embed Plugin',
		),
		'bypass' => array(
			'wcag_sc'     => '2.4.1 Bypass Blocks (A)',
			'plain_title' => 'Page lacks a skip link to main content',
			'how_to_fix'  => 'Add a visually hidden (focus-visible) "Skip to content" link as the first focusable element inside <body>.',
			'who_fixes'   => 'Theme Developer',
		),
		'pdfua-no-struct-tree' => array(
			'wcag_sc'     => 'PDF/UA-1 (ISO 14289-1) / 1.3.1',
			'plain_title' => 'PDF has no tag structure tree (/StructTreeRoot)',
			'how_to_fix'  => 'Re-export the source document as a tagged PDF or add structural tags (H1, P, Table, Figure) in a PDF accessibility tool.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-not-marked' => array(
			'wcag_sc'     => 'PDF/UA-1 (ISO 14289-1) / 1.3.1',
			'plain_title' => 'PDF is not marked as tagged (/MarkInfo /Marked true)',
			'how_to_fix'  => 'Ensure the PDF marks /MarkInfo << /Marked true >> after tagging all content artifacts and semantic elements.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-missing-lang' => array(
			'wcag_sc'     => 'PDF/UA-1 / 3.1.1 Language of Page (A)',
			'plain_title' => 'PDF document language (/Lang) is missing',
			'how_to_fix'  => 'Set the document primary language (for example "en-US" or "de-DE") in the PDF Document Properties -> Advanced.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-missing-title' => array(
			'wcag_sc'     => 'PDF/UA-1 / 2.4.2 Page Titled (A)',
			'plain_title' => 'PDF metadata title is missing',
			'how_to_fix'  => 'Set a descriptive document title in PDF Info / XMP metadata (dc:title) rather than leaving it blank or a filename.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-display-doc-title' => array(
			'wcag_sc'     => 'PDF/UA-1 / 2.4.2 Page Titled (A)',
			'plain_title' => 'PDF window does not prefer document title (/DisplayDocTitle)',
			'how_to_fix'  => 'Enable "Display: Document Title" under PDF Initial View / ViewerPreferences.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-missing-identifier' => array(
			'wcag_sc'     => 'PDF/UA-1 (ISO 14289-1)',
			'plain_title' => 'XMP PDF/UA identifier (pdfuaid:part) is missing',
			'how_to_fix'  => 'Add the pdfuaid:part XMP metadata identifier ONLY after completing full PDF/UA verification (including manual reading-order and alt-text checks).',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-scanned-image-only' => array(
			'wcag_sc'     => 'PDF/UA-1 / 1.4.5 Images of Text (AA)',
			'plain_title' => 'PDF appears to be an image-only scan without selectable text',
			'how_to_fix'  => 'Run OCR, verify every recognized character manually, add structural tags, or publish an accessible HTML version alongside the PDF.',
			'who_fixes'   => 'Document Author / PDF Media Owner',
		),
		'pdfua-encrypted' => array(
			'wcag_sc'     => 'PDF/UA-1',
			'plain_title' => 'PDF is encrypted and cannot be inspected locally',
			'how_to_fix'  => 'Provide an unencrypted copy or ensure accessibility permissions allow assistive technologies to extract content.',
			'who_fixes'   => 'Document Author / Site Admin',
		),
		'pdfua-unreadable' => array(
			'wcag_sc'     => 'PDF/UA-1',
			'plain_title' => 'PDF file is missing, invalid, or exceeds local memory cap',
			'how_to_fix'  => 'Verify the attachment exists on disk, begins with %PDF-, and is not corrupted.',
			'who_fixes'   => 'Site Admin',
		),
		'barrierlens-readability-315' => array(
			'wcag_sc'     => '3.1.5 Reading Level (AAA Advisory)',
			'plain_title' => 'Main copy may exceed lower-secondary reading complexity',
			'how_to_fix'  => 'Shorten long sentences, prefer plain everyday wording, or provide a brief summary for complex content.',
			'who_fixes'   => 'Content Editor',
		),
		'theme-missing-wp-body-open' => array(
			'wcag_sc'     => '2.4.1 Bypass Blocks (A) / Theme Compatibility',
			'plain_title' => 'header.php does not call wp_body_open()',
			'how_to_fix'  => 'Add <?php wp_body_open(); ?> immediately after the opening <body> tag in header.php so skip links and core hooks can render cleanly.',
			'who_fixes'   => 'Theme Developer',
		),
		'theme-missing-main-landmark' => array(
			'wcag_sc'     => '1.3.1 Info and Relationships (A) / 2.4.1',
			'plain_title' => 'Active theme templates may lack a <main> landmark',
			'how_to_fix'  => 'Wrap primary page content in a single <main id="main"> element (or role="main") in theme templates.',
			'who_fixes'   => 'Theme Developer',
		),
		'theme-focus-outline-none' => array(
			'wcag_sc'     => '2.4.7 Focus Visible (AA)',
			'plain_title' => 'Theme CSS removes :focus outline without visible replacement',
			'how_to_fix'  => 'Avoid outline: none / outline: 0 on :focus unless replaced by a high-contrast box-shadow or border indicator using :focus-visible.',
			'who_fixes'   => 'Theme Developer',
		),
		'theme-img-missing-alt' => array(
			'wcag_sc'     => '1.1.1 Non-text Content (A)',
			'plain_title' => 'Hardcoded theme <img> tag is missing an alt attribute',
			'how_to_fix'  => 'Add a descriptive alt attribute (or alt="" for purely decorative graphics) directly in the theme template file.',
			'who_fixes'   => 'Theme Developer',
		),
		'theme-blank-target-hint' => array(
			'wcag_sc'     => '3.2.5 / Best Practice (rel=noopener & new-tab hint)',
			'plain_title' => 'Hardcoded target="_blank" link lacks noopener or screen-reader hint',
			'how_to_fix'  => 'Add rel="noopener noreferrer" and indicate in visible or screen-reader text that the link opens in a new tab.',
			'who_fixes'   => 'Theme Developer',
		),
		'theme-positive-tabindex' => array(
			'wcag_sc'     => '2.4.3 Focus Order (A)',
			'plain_title' => 'Theme template uses a positive tabindex attribute',
			'how_to_fix'  => 'Remove positive tabindex (>0) values and rely on natural DOM order with tabindex="0" only where needed.',
			'who_fixes'   => 'Theme Developer',
		),
	);

	/**
	 * Classify an issue into one of 4 buckets: content, theme, plugin, pdf_media.
	 *
	 * @param array $issue Raw or normalized issue array.
	 * @return array{bucket: string, source_name: string}
	 */
	public static function classify( $issue ) {
		$rule_id     = strtolower( isset( $issue['rule_id'] ) ? (string) $issue['rule_id'] : '' );
		$source_type = strtolower( isset( $issue['source_type'] ) ? (string) $issue['source_type'] : '' );
		$selector    = isset( $issue['selector'] ) ? (string) $issue['selector'] : '';
		$html        = isset( $issue['html_snippet'] ) ? (string) $issue['html_snippet'] : '';
		$ancestors   = isset( $issue['ancestors'] ) ? (string) $issue['ancestors'] : '';
		$asset_hint  = isset( $issue['asset_hint'] ) ? (string) $issue['asset_hint'] : '';
		$landmark    = strtolower( isset( $issue['landmark'] ) ? (string) $issue['landmark'] : '' );

		// 1. PDF Media bucket.
		if ( 0 === strpos( $rule_id, 'pdfua-' ) || 'pdf' === $source_type ) {
			$file = isset( $issue['source_name'] ) && '' !== $issue['source_name']
				? (string) $issue['source_name']
				: ( isset( $issue['file_name'] ) ? (string) $issue['file_name'] : 'PDF Attachment' );
			return array(
				'bucket'      => 'pdf_media',
				'source_name' => $file,
			);
		}

		$element_haystack = $selector . ' ' . $html . ' ' . $ancestors;
		$element_lower    = strtolower( $element_haystack );

		// 2. Plugin bucket: element-specific matches first (ignoring $asset_hint).
		if ( preg_match( '#/wp-content/plugins/([a-z0-9_-]+)#i', $element_haystack, $matches ) ) {
			$slug = strtolower( $matches[1] );
			return array(
				'bucket'      => 'plugin',
				'source_name' => self::humanize_slug( $slug ),
			);
		}

		// Known plugin class/ID signatures on the element/ancestors.
		foreach ( self::PLUGIN_PATTERNS as $pattern => $label ) {
			if ( false !== strpos( $element_lower, strtolower( $pattern ) ) ) {
				return array(
					'bucket'      => 'plugin',
					'source_name' => $label,
				);
			}
		}

		// 3. Theme bucket: element-specific theme path first.
		if ( preg_match( '#/wp-content/themes/([a-z0-9_-]+)#i', $element_haystack, $matches ) ) {
			$slug = strtolower( $matches[1] );
			return array(
				'bucket'      => 'theme',
				'source_name' => self::humanize_slug( $slug ),
			);
		}

		$active_theme = self::get_active_theme_label();

		// Document-level rules.
		if ( in_array( $rule_id, self::THEME_RULES, true ) ) {
			return array(
				'bucket'      => 'theme',
				'source_name' => $active_theme,
			);
		}

		// Structural chrome selectors & landmarks.
		foreach ( self::THEME_MARKERS as $marker ) {
			if ( false !== strpos( $element_lower, $marker ) ) {
				return array(
					'bucket'      => 'theme',
					'source_name' => $active_theme,
				);
			}
		}

		if (
			in_array( $landmark, array( 'banner', 'contentinfo', 'navigation', 'complementary' ), true )
			|| preg_match( '/\b(header|footer|nav|html|head)\b/i', $selector )
		) {
			// Guard: do not classify article/main body elements containing "nav" inside a Gutenberg class incorrectly.
			if ( false === strpos( $element_lower, '.entry-content' ) && false === strpos( $element_lower, '.wp-block-post-content' ) ) {
				return array(
					'bucket'      => 'theme',
					'source_name' => $active_theme,
				);
			}
		}

		// 4. Content bucket (Gutenberg blocks and post content).
		if ( preg_match( '/wp-block-([a-z0-9-]+)/i', $element_haystack, $block_match ) ) {
			return array(
				'bucket'      => 'content',
				'source_name' => 'Block: ' . $block_match[1],
			);
		}

		// 5. Fallback: inspect element-scoped $asset_hint only when no element-specific rule matched.
		if ( '' !== $asset_hint ) {
			if ( preg_match( '#/wp-content/plugins/([a-z0-9_-]+)#i', $asset_hint, $matches ) ) {
				$slug = strtolower( $matches[1] );
				return array(
					'bucket'      => 'plugin',
					'source_name' => self::humanize_slug( $slug ),
				);
			}
			if ( preg_match( '#/wp-content/themes/([a-z0-9_-]+)#i', $asset_hint, $matches ) ) {
				$slug = strtolower( $matches[1] );
				return array(
					'bucket'      => 'theme',
					'source_name' => self::humanize_slug( $slug ),
				);
			}
		}

		return array(
			'bucket'      => 'content',
			'source_name' => 'Page / Post Content',
		);
	}

	/**
	 * Return plain-language remediation guidance, enriched with live metrics when provided.
	 *
	 * @param string $rule_id Rule identifier.
	 * @param array  $extra   Optional metrics (ratio, requiredRatio, suggestedFgHex, width, height, etc.).
	 * @return array{wcag_sc: string, plain_title: string, how_to_fix: string, who_fixes: string}
	 */
	public static function get_remediation( $rule_id, $extra = array() ) {
		$key = strtolower( trim( (string) $rule_id ) );
		if ( isset( self::REMEDIATION[ $key ] ) ) {
			$entry = self::REMEDIATION[ $key ];
		} else {
			$entry = array(
				'wcag_sc'     => isset( $extra['wcag_sc'] ) && '' !== $extra['wcag_sc'] ? (string) $extra['wcag_sc'] : 'WCAG 2.2',
				'plain_title' => 'Accessibility issue detected (' . $key . ')',
				'how_to_fix'  => isset( $extra['help'] ) && '' !== $extra['help']
					? (string) $extra['help']
					: 'Review the flagged element and update semantics, contrast, or keyboard behavior to meet WCAG 2.2 AA.',
				'who_fixes'   => 'Content Editor or Developer',
			);
		}

		if ( ( 'color-contrast' === $key || 'barrierlens-contrast-suggest' === $key ) && is_array( $extra ) ) {
			$parts = array();
			if ( ! empty( $extra['fgHex'] ) && ! empty( $extra['bgHex'] ) ) {
				$parts[] = sprintf( 'Measured %s on %s', sanitize_text_field( $extra['fgHex'] ), sanitize_text_field( $extra['bgHex'] ) );
			}
			if ( isset( $extra['ratio'] ) ) {
				$req     = isset( $extra['requiredRatio'] ) ? (float) $extra['requiredRatio'] : 4.5;
				$parts[] = sprintf( 'ratio %.2f:1 (needs %.1f:1)', (float) $extra['ratio'], $req );
			}
			if ( ! empty( $extra['suggestedFgHex'] ) ) {
				$sug_ratio = isset( $extra['suggestedRatio'] ) ? sprintf( ' (%.2f:1)', (float) $extra['suggestedRatio'] ) : '';
				$parts[]   = sprintf( 'try %s%s', sanitize_text_field( $extra['suggestedFgHex'] ), $sug_ratio );
			}
			if ( ! empty( $parts ) ) {
				$entry['how_to_fix'] .= ' [' . implode( ', ', $parts ) . ']';
			}
		}

		if ( 'barrierlens-target-size-258' === $key && is_array( $extra ) && isset( $extra['width'], $extra['height'] ) ) {
			$entry['how_to_fix'] .= sprintf(
				' [Measured target size: %spx x %spx; minimum is 24px x 24px.]',
				round( (float) $extra['width'], 1 ),
				round( (float) $extra['height'], 1 )
			);
		}

		return $entry;
	}

	/**
	 * Generate a Studio+ Markdown bug report draft for a third-party theme/plugin vendor.
	 *
	 * @param array $issue        Issue row from database.
	 * @param array $site_context Optional environment metadata (wp_version, theme_name, site_url).
	 * @return array{ok: bool, error?: string, draft?: string}
	 */
	public static function generate_vendor_bug_draft( $issue, $site_context = array() ) {
		if ( ! BarrierLens_License::can_use( 'vendor_bug_draft' ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Vendor bug draft generation requires a BarrierLens Studio or Agency license.', 'barrierlens' ),
			);
		}

		$rule_id     = isset( $issue['rule_id'] ) ? sanitize_text_field( (string) $issue['rule_id'] ) : 'unknown';
		$extra       = array();
		if ( ! empty( $issue['extra_json'] ) && is_string( $issue['extra_json'] ) ) {
			$decoded = json_decode( $issue['extra_json'], true );
			if ( is_array( $decoded ) ) {
				$extra = $decoded;
			}
		} elseif ( isset( $issue['extra'] ) && is_array( $issue['extra'] ) ) {
			$extra = $issue['extra'];
		}

		$remediation = self::get_remediation( $rule_id, $extra );
		$source_name = isset( $issue['source_name'] ) && '' !== $issue['source_name'] ? sanitize_text_field( (string) $issue['source_name'] ) : 'Theme / Plugin Component';
		$bucket      = isset( $issue['bucket'] ) ? sanitize_text_field( (string) $issue['bucket'] ) : 'plugin';
		$wcag_sc     = isset( $issue['wcag_sc'] ) && '' !== $issue['wcag_sc'] ? sanitize_text_field( (string) $issue['wcag_sc'] ) : $remediation['wcag_sc'];
		$impact      = isset( $issue['impact'] ) ? strtoupper( sanitize_text_field( (string) $issue['impact'] ) ) : 'MODERATE';
		$page_url    = isset( $issue['page_url'] ) ? esc_url_raw( (string) $issue['page_url'] ) : '';
		$selector    = isset( $issue['selector'] ) ? sanitize_text_field( (string) $issue['selector'] ) : '';
		$snippet     = isset( $issue['html_snippet'] ) ? substr( trim( (string) $issue['html_snippet'] ), 0, 500 ) : '';
		$wp_ver      = isset( $site_context['wp_version'] ) ? sanitize_text_field( (string) $site_context['wp_version'] ) : ( isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : 'WordPress 6.x' );
		$theme_label = isset( $site_context['theme_name'] ) ? sanitize_text_field( (string) $site_context['theme_name'] ) : self::get_active_theme_label();

		$lines = array(
			sprintf( '## Accessibility Bug Report: %s (%s)', $remediation['plain_title'], $wcag_sc ),
			'',
			'- **Component:** ' . $source_name . ' (' . $bucket . ')',
			'- **Severity:** ' . $impact,
			'- **WCAG Criterion:** ' . $wcag_sc,
			'- **Rule ID:** `' . $rule_id . '`',
			'- **Reproducible URL:** ' . ( '' !== $page_url ? $page_url : '(provide affected URL)' ),
			'- **CSS Selector:** `' . ( '' !== $selector ? $selector : 'N/A' ) . '`',
			'- **Environment:** WordPress ' . $wp_ver . ' | Active Theme: ' . $theme_label,
			'',
			'### Observed HTML Snippet',
			'```html',
			'' !== $snippet ? $snippet : '<!-- Inspect element at the selector above -->',
			'```',
			'',
			'### Expected Accessible Behavior',
			$remediation['plain_title'] . ' should be resolved so keyboard, screen-reader, and low-vision users can perceive and operate the control reliably.',
			'',
			'### Suggested Fix',
			$remediation['how_to_fix'],
			'',
			'### Verification Note',
			'Detected locally using automated checks (which typically catch ~30-50% of WCAG issues). Please verify the fix manually with keyboard-only navigation and a screen reader (NVDA, VoiceOver, or JAWS).',
		);

		return array(
			'ok'    => true,
			'draft' => implode( "\n", $lines ),
		);
	}

	/**
	 * Humanize a plugin or theme directory slug.
	 *
	 * @param string $slug Directory slug.
	 * @return string
	 */
	private static function humanize_slug( $slug ) {
		$label = str_replace( array( '-', '_' ), ' ', trim( (string) $slug ) );
		return ucwords( $label );
	}

	/**
	 * Resolve active WordPress theme name safely.
	 *
	 * @return string
	 */
	private static function get_active_theme_label() {
		if ( function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme();
			if ( is_object( $theme ) && method_exists( $theme, 'get' ) ) {
				$name = (string) $theme->get( 'Name' );
				if ( '' !== $name ) {
					return $name;
				}
			}
		}
		return 'Active Theme';
	}
}
