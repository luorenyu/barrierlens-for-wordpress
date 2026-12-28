<?php
/**
 * 8 Opt-In Safe Automated Theme Accessibility Fixes (100% Free).
 *
 * Hard invariant: ALL 8 toggles default to false. When all 8 are false,
 * ZERO frontend hooks, CSS, JS, or DOM nodes are added to public pages.
 * Never injects any floating toolbar or overlay widget.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Safe_Fixes {

	const OPTION_KEY = 'barrierlens_safe_fixes';

	/**
	 * Ordered list of supported safe fix keys and metadata.
	 *
	 * @return array
	 */
	public static function get_definitions() {
		return array(
			'skip_link'                => array(
				'label' => __( 'Inject Skip-to-Content Link', 'barrierlens' ),
				'desc'  => __( 'Adds a focus-visible skip link via wp_body_open targeting #main (falls back to main, [role="main"], #content, article, or first H1).', 'barrierlens' ),
			),
			'focus_outline'            => array(
				'label' => __( 'Restore Visible Keyboard Focus Outline', 'barrierlens' ),
				'desc'  => __( 'Applies a 2px solid #0f766e :focus-visible ring overriding theme outline: none rules (WCAG 2.4.7).', 'barrierlens' ),
			),
			'label_forms'              => array(
				'label' => __( 'Ensure Search & Comment Form Labels', 'barrierlens' ),
				'desc'  => __( 'Adds missing accessible labels to WordPress search forms, search blocks, and comment forms (WCAG 3.3.2).', 'barrierlens' ),
			),
			'remove_positive_tabindex' => array(
				'label' => __( 'Normalize Positive Tabindex & Redundant Titles', 'barrierlens' ),
				'desc'  => __( 'Resets tabindex > 0 to 0 to preserve natural DOM focus order and strips title attributes duplicating visible text or aria-label.', 'barrierlens' ),
			),
			'external_link_indicator'  => array(
				'label' => __( 'Harden target="_blank" External Links', 'barrierlens' ),
				'desc'  => __( 'Ensures rel="noopener noreferrer" and appends idempotent screen-reader-only "(opens in a new tab)" text.', 'barrierlens' ),
			),
			'enforce_html_lang'        => array(
				'label' => __( 'Enforce <html lang> Attribute', 'barrierlens' ),
				'desc'  => __( 'Guarantees language_attributes outputs a valid lang="..." attribute derived from site locale (WCAG 3.1.1).', 'barrierlens' ),
			),
			'prevent_zoom_lock'        => array(
				'label' => __( 'Remove Viewport Pinch-Zoom Locks', 'barrierlens' ),
				'desc'  => __( 'Removes user-scalable=no and maximum-scale=1 restrictions from the viewport meta tag (WCAG 1.4.4).', 'barrierlens' ),
			),
			'underline_main_links'     => array(
				'label' => __( 'Underline Links in Main Content', 'barrierlens' ),
				'desc'  => __( 'Restores visible underlines on inline links inside main and article regions, excluding buttons (WCAG 1.4.1).', 'barrierlens' ),
			),
		);
	}

	/**
	 * Default option array — ALL 8 strictly false.
	 *
	 * @return array<string, bool>
	 */
	public static function defaults() {
		return array(
			'skip_link'                => false,
			'focus_outline'            => false,
			'label_forms'              => false,
			'remove_positive_tabindex' => false,
			'external_link_indicator'  => false,
			'enforce_html_lang'        => false,
			'prevent_zoom_lock'        => false,
			'underline_main_links'     => false,
		);
	}

	/**
	 * Read normalized safe fix toggles.
	 *
	 * @return array<string, bool>
	 */
	public static function get_settings() {
		$stored = get_option( self::OPTION_KEY, array() );
		$out    = self::defaults();
		if ( ! is_array( $stored ) ) {
			return $out;
		}
		foreach ( array_keys( $out ) as $key ) {
			$out[ $key ] = ! empty( $stored[ $key ] );
		}
		return $out;
	}

	/**
	 * Determine whether any fix toggle is enabled.
	 *
	 * @param array|null $settings Optional settings array.
	 * @return bool
	 */
	public static function has_any_enabled( $settings = null ) {
		$s = is_array( $settings ) ? $settings : self::get_settings();
		foreach ( self::defaults() as $key => $default ) {
			if ( ! empty( $s[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Register ONLY the hooks needed by enabled toggles.
	 * Returns immediately with ZERO frontend hooks when all 8 are false.
	 */
	public static function init() {
		$settings = self::get_settings();
		if ( ! self::has_any_enabled( $settings ) ) {
			return;
		}

		if ( ! empty( $settings['skip_link'] ) ) {
			add_action( 'wp_body_open', array( __CLASS__, 'render_skip_link' ), 1 );
		}

		if ( ! empty( $settings['focus_outline'] ) || ! empty( $settings['underline_main_links'] ) ) {
			add_filter( 'body_class', array( __CLASS__, 'add_body_classes' ) );
		}

		if ( ! empty( $settings['label_forms'] ) ) {
			add_filter( 'get_search_form', array( __CLASS__, 'filter_search_form' ) );
			add_filter( 'render_block_core/search', array( __CLASS__, 'filter_search_block' ), 10, 1 );
			add_filter( 'comment_form_defaults', array( __CLASS__, 'filter_comment_form_defaults' ) );
		}

		if ( ! empty( $settings['enforce_html_lang'] ) ) {
			add_filter( 'language_attributes', array( __CLASS__, 'filter_language_attributes' ), 20, 1 );
		}

		if ( self::needs_css( $settings ) || self::needs_js( $settings ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend_assets' ) );
		}
	}

	/**
	 * Check whether frontend CSS is needed for current settings.
	 *
	 * @param array $settings Settings map.
	 * @return bool
	 */
	public static function needs_css( $settings ) {
		return ! empty( $settings['skip_link'] )
			|| ! empty( $settings['focus_outline'] )
			|| ! empty( $settings['external_link_indicator'] )
			|| ! empty( $settings['underline_main_links'] );
	}

	/**
	 * Check whether frontend JS is needed for current settings.
	 *
	 * @param array $settings Settings map.
	 * @return bool
	 */
	public static function needs_js( $settings ) {
		return ! empty( $settings['skip_link'] )
			|| ! empty( $settings['label_forms'] )
			|| ! empty( $settings['remove_positive_tabindex'] )
			|| ! empty( $settings['external_link_indicator'] )
			|| ! empty( $settings['prevent_zoom_lock'] );
	}

	/**
	 * Enqueue minimal opt-in frontend CSS/JS only when specific toggles are ON.
	 */
	public static function enqueue_frontend_assets() {
		if ( is_admin() ) {
			return;
		}
		$settings = self::get_settings();
		if ( self::needs_css( $settings ) ) {
			wp_enqueue_style(
				'barrierlens-safe-fixes',
				BARRIERLENS_URL . 'assets/css/safe-fixes.css',
				array(),
				BARRIERLENS_VERSION
			);
		}
		if ( self::needs_js( $settings ) ) {
			wp_enqueue_script(
				'barrierlens-safe-fixes',
				BARRIERLENS_URL . 'assets/js/safe-fixes.js',
				array(),
				BARRIERLENS_VERSION,
				true
			);
			wp_localize_script(
				'barrierlens-safe-fixes',
				'barrierlensSafeFixes',
				array(
					'skipLink'               => ! empty( $settings['skip_link'] ),
					'labelForms'             => ! empty( $settings['label_forms'] ),
					'removePositiveTabindex' => ! empty( $settings['remove_positive_tabindex'] ),
					'externalLinkIndicator'  => ! empty( $settings['external_link_indicator'] ),
					'preventZoomLock'        => ! empty( $settings['prevent_zoom_lock'] ),
					'newTabText'             => __( '(opens in a new tab)', 'barrierlens' ),
					'searchLabel'            => __( 'Search', 'barrierlens' ),
					'commentLabel'           => __( 'Comment', 'barrierlens' ),
				)
			);
		}
	}

	/**
	 * Output skip-to-content link at wp_body_open.
	 */
	public static function render_skip_link() {
		if ( is_admin() ) {
			return;
		}
		echo '<a class="barrierlens-skip-link" href="#main">' . esc_html__( 'Skip to main content', 'barrierlens' ) . '</a>' . "\n";
	}

	/**
	 * Add body classes for CSS-only safe fixes.
	 *
	 * @param array $classes Existing body classes.
	 * @return array
	 */
	public static function add_body_classes( $classes ) {
		if ( ! is_array( $classes ) ) {
			$classes = array();
		}
		$settings = self::get_settings();
		if ( ! empty( $settings['focus_outline'] ) ) {
			$classes[] = 'bl-fix-focus-outline';
		}
		if ( ! empty( $settings['underline_main_links'] ) ) {
			$classes[] = 'bl-fix-underline-links';
		}
		return $classes;
	}

	/**
	 * Guarantee classic search form input has an accessible label.
	 *
	 * @param string $html Search form HTML.
	 * @return string
	 */
	public static function filter_search_form( $html ) {
		return self::ensure_search_input_label( (string) $html );
	}

	/**
	 * Guarantee Gutenberg core/search block input has an accessible label.
	 *
	 * @param string $html Search block HTML.
	 * @return string
	 */
	public static function filter_search_block( $html ) {
		return self::ensure_search_input_label( (string) $html );
	}

	/**
	 * Ensure search input elements carry aria-label when no explicit label is set.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public static function ensure_search_input_label( $html ) {
		if ( '' === trim( $html ) ) {
			return $html;
		}
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag( 'input' ) ) {
				$type = strtolower( (string) $tags->get_attribute( 'type' ) );
				$name = strtolower( (string) $tags->get_attribute( 'name' ) );
				if ( 'search' === $type || 's' === $name ) {
					$aria  = (string) $tags->get_attribute( 'aria-label' );
					$lby   = (string) $tags->get_attribute( 'aria-labelledby' );
					if ( '' === trim( $aria ) && '' === trim( $lby ) ) {
						$tags->set_attribute( 'aria-label', __( 'Search', 'barrierlens' ) );
					}
				}
			}
			return $tags->get_updated_html();
		}

		// CLI fallback when WP_HTML_Tag_Processor is unavailable.
		return (string) preg_replace_callback(
			'/<input\b([^>]*\b(?:type=["\']search["\']|name=["\']s["\'])[^>]*)>/i',
			static function ( $m ) {
				if ( preg_match( '/\baria-label(?:ledby)?\s*=/i', $m[1] ) ) {
					return $m[0];
				}
				return '<input aria-label="Search"' . $m[1] . '>';
			},
			$html
		);
	}

	/**
	 * Ensure comment textarea includes an explicit <label for="comment">.
	 *
	 * @param array $defaults Comment form default args.
	 * @return array
	 */
	public static function filter_comment_form_defaults( $defaults ) {
		if ( ! is_array( $defaults ) ) {
			return $defaults;
		}
		$field = isset( $defaults['comment_field'] ) ? (string) $defaults['comment_field'] : '';
		if ( '' !== $field && false === stripos( $field, '<label' ) ) {
			$label                     = '<label for="comment">' . esc_html__( 'Comment', 'barrierlens' ) . '</label> ';
			$defaults['comment_field'] = str_replace( '<textarea', $label . '<textarea', $field );
		}
		return $defaults;
	}

	/**
	 * Guarantee language_attributes string includes a valid lang="..." attribute.
	 *
	 * @param string $output Existing language attributes.
	 * @return string
	 */
	public static function filter_language_attributes( $output ) {
		$output = (string) $output;
		if ( preg_match( '/\blang\s*=\s*["\'][^"\']+["\']/i', $output ) ) {
			return $output;
		}
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : 'en-US' );
		$tag    = str_replace( '_', '-', trim( (string) $locale ) );
		if ( '' === $tag ) {
			$tag = 'en-US';
		}
		$attr = 'lang="' . esc_attr( $tag ) . '"';
		return '' === trim( $output ) ? $attr : trim( $output ) . ' ' . $attr;
	}
}
