<?php
/**
 * Read-Only Active Theme PHP/CSS Static Source Scanner (Solo+).
 *
 * Strictly confined inside realpath(get_stylesheet_directory()) with symlink
 * prefix verification, skip lists, file count cap (150), and size cap (512 KB).
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Theme_Scanner {

	const MAX_FILES = 150;
	const MAX_BYTES = 524288; // 512 KB per file.

	/**
	 * Directories skipped during theme traversal.
	 *
	 * @var array
	 */
	const SKIP_DIRS = array(
		'vendor',
		'node_modules',
		'.git',
		'.svn',
		'tests',
		'dist',
		'build',
	);

	/**
	 * Register AJAX hook.
	 */
	public static function init() {
		add_action( 'wp_ajax_barrierlens_scan_theme_source', array( __CLASS__, 'ajax_scan_theme_source' ) );
	}

	/**
	 * Verify if candidate real path stays strictly inside normalized base directory.
	 *
	 * @param string $base_real Normalized realpath of allowed root directory.
	 * @param string $cand_real Realpath of candidate file.
	 * @return bool
	 */
	public static function is_within_base( $base_real, $cand_real ) {
		if ( ! is_string( $base_real ) || ! is_string( $cand_real ) || '' === $base_real || '' === $cand_real ) {
			return false;
		}
		$norm_base = rtrim( str_replace( '\\', '/', $base_real ), '/' ) . '/';
		$norm_cand = str_replace( '\\', '/', $cand_real );
		return 0 === strpos( $norm_cand, $norm_base );
	}

	/**
	 * Read file contents using WP_Filesystem when available (read-only).
	 *
	 * @param string $path Validated absolute file path.
	 * @return string|false
	 */
	private static function read_file_readonly( $path ) {
		global $wp_filesystem;
		if ( function_exists( 'WP_Filesystem' ) ) {
			if ( ! is_object( $wp_filesystem ) ) {
				if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
				}
				WP_Filesystem();
			}
			if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'get_contents' ) ) {
				return $wp_filesystem->get_contents( $path );
			}
		}
		return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI unit-test fallback only when WP_Filesystem is unavailable.
	}

	/**
	 * Compute 1-based line number for a byte offset.
	 *
	 * @param string $content File text.
	 * @param int    $offset  Byte offset.
	 * @return int
	 */
	private static function line_of( $content, $offset ) {
		return substr_count( substr( $content, 0, max( 0, $offset ) ), "\n" ) + 1;
	}

	/**
	 * Scan a theme directory read-only and return normalized findings with bucket='theme'.
	 *
	 * @param string $dir        Directory path to scan.
	 * @param string $theme_name Optional human-readable theme label.
	 * @return array{ok: bool, files_scanned: int, skipped_large: int, findings: array, error?: string}
	 */
	public static function scan_directory( $dir, $theme_name = '' ) {
		$base_real = realpath( (string) $dir );
		if ( false === $base_real || ! is_dir( $base_real ) ) {
			return array(
				'ok'            => false,
				'files_scanned' => 0,
				'skipped_large' => 0,
				'findings'      => array(),
				'error'         => __( 'Active theme directory could not be resolved.', 'barrierlens' ),
			);
		}

		$source_label  = '' !== $theme_name ? $theme_name : basename( $base_real );
		$norm_base     = rtrim( str_replace( '\\', '/', $base_real ), '/' ) . '/';
		$findings      = array();
		$files_scanned = 0;
		$skipped_large = 0;
		$has_header    = false;
		$header_body   = false;
		$has_main_tag  = false;
		$php_count     = 0;

		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $base_real, FilesystemIterator::SKIP_DOTS ),
				static function ( $current ) {
					if ( $current->isLink() ) {
						return false;
					}
					if ( $current->isDir() ) {
						$name = strtolower( $current->getFilename() );
						return ! in_array( $name, self::SKIP_DIRS, true );
					}
					$ext = strtolower( pathinfo( $current->getFilename(), PATHINFO_EXTENSION ) );
					return in_array( $ext, array( 'php', 'css' ), true );
				}
			)
		);

		foreach ( $iterator as $fileinfo ) {
			if ( $files_scanned >= self::MAX_FILES ) {
				break;
			}
			if ( ! $fileinfo->isFile() || $fileinfo->isLink() ) {
				continue;
			}
			$file_real = realpath( $fileinfo->getPathname() );
			if ( false === $file_real || ! self::is_within_base( $base_real, $file_real ) ) {
				continue;
			}

			$size = $fileinfo->getSize();
			if ( false === $size || $size > self::MAX_BYTES ) {
				++$skipped_large;
				continue;
			}

			$content = self::read_file_readonly( $file_real );
			if ( ! is_string( $content ) || '' === $content ) {
				continue;
			}

			++$files_scanned;
			$norm_file = str_replace( '\\', '/', $file_real );
			$rel_path  = ltrim( substr( $norm_file, strlen( $norm_base ) ), '/' );
			$ext       = strtolower( pathinfo( $rel_path, PATHINFO_EXTENSION ) );

			if ( 'php' === $ext ) {
				++$php_count;
				if ( 'header.php' === strtolower( basename( $rel_path ) ) ) {
					$has_header = true;
					if ( false !== strpos( $content, 'wp_body_open' ) ) {
						$header_body = true;
					}
				}
				if ( preg_match( '/<main\b|role\s*=\s*["\']main["\']/i', $content ) ) {
					$has_main_tag = true;
				}

				// Check hardcoded <img> without alt attribute.
				if ( preg_match_all( '/<img\b([^>]*)>/is', $content, $img_matches, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $img_matches[0] as $idx => $full_hit ) {
						$attrs = $img_matches[1][ $idx ][0];
						// Skip dynamic PHP attribute injection calls that likely emit alt.
						if ( preg_match( '/\balt\s*=/i', $attrs ) || false !== strpos( $attrs, 'wp_get_attachment_image' ) || false !== strpos( $attrs, 'the_post_thumbnail' ) ) {
							continue;
						}
						$line       = self::line_of( $content, $full_hit[1] );
						$findings[] = self::make_finding(
							'theme-img-missing-alt',
							'critical',
							$rel_path . ':' . $line,
							$source_label,
							substr( trim( preg_replace( '/\s+/', ' ', $full_hit[0] ) ), 0, 240 ),
							sprintf( 'Hardcoded <img> missing alt attribute in %s (line %d).', $rel_path, $line )
						);
					}
				}

				// Check hardcoded target="_blank" links missing noopener or new-tab hint.
				if ( preg_match_all( '/<a\b[^>]*target\s*=\s*["\']_blank["\'][^>]*>.*?<\/a>/is', $content, $lnk_matches, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $lnk_matches[0] as $hit ) {
						$tag_html = $hit[0];
						$has_rel  = ( 1 === preg_match( '/\brel\s*=\s*["\'][^"\']*noopener[^"\']*["\']/i', $tag_html ) );
						$has_hint = ( false !== stripos( $tag_html, 'new tab' ) || false !== stripos( $tag_html, 'new window' ) || false !== stripos( $tag_html, 'sr-only' ) || false !== stripos( $tag_html, 'screen-reader-text' ) );
						if ( ! $has_rel || ! $has_hint ) {
							$line       = self::line_of( $content, $hit[1] );
							$findings[] = self::make_finding(
								'theme-blank-target-hint',
								'moderate',
								$rel_path . ':' . $line,
								$source_label,
								substr( trim( preg_replace( '/\s+/', ' ', $tag_html ) ), 0, 240 ),
								sprintf( 'Hardcoded target="_blank" link in %s (line %d) lacks rel="noopener" or screen-reader new-tab hint.', $rel_path, $line )
							);
						}
					}
				}

				// Check positive tabindex > 0.
				if ( preg_match_all( '/\btabindex\s*=\s*["\']?([1-9][0-9]*)["\']?/i', $content, $ti_matches, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $ti_matches[0] as $idx => $hit ) {
						$line       = self::line_of( $content, $hit[1] );
						$val        = $ti_matches[1][ $idx ][0];
						$findings[] = self::make_finding(
							'theme-positive-tabindex',
							'serious',
							$rel_path . ':' . $line,
							$source_label,
							$hit[0],
							sprintf( 'Positive tabindex="%s" in %s (line %d) disrupts natural keyboard focus order.', $val, $rel_path, $line )
						);
					}
				}
			} elseif ( 'css' === $ext ) {
				// Check :focus blocks disabling outline without box-shadow or border compensation.
				if ( preg_match_all( '/([^{}]*:focus(?:-visible|-within)?[^{]*)\{([^}]*)\}/is', $content, $css_matches, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $css_matches[2] as $idx => $body_hit ) {
						$decls = $body_hit[0];
						if ( preg_match( '/\boutline\s*:\s*(?:none|0)(?:\s*!important)?\s*(?:;|$)/i', $decls ) ) {
							$has_comp = ( 1 === preg_match( '/\b(?:box-shadow|border(?:-color|-width)?)\s*:/i', $decls ) );
							if ( ! $has_comp ) {
								$line       = self::line_of( $content, $body_hit[1] );
								$sel_raw    = trim( preg_replace( '/\s+/', ' ', $css_matches[1][ $idx ][0] ) );
								$findings[] = self::make_finding(
									'theme-focus-outline-none',
									'serious',
									$rel_path . ':' . $line,
									$source_label,
									substr( $sel_raw . ' { ' . trim( $decls ) . ' }', 0, 240 ),
									sprintf( 'CSS disables :focus outline without visible replacement in %s (line %d).', $rel_path, $line )
								);
							}
						}
					}
				}
			}
		}

		if ( $has_header && ! $header_body ) {
			$findings[] = self::make_finding(
				'theme-missing-wp-body-open',
				'moderate',
				'header.php:1',
				$source_label,
				'header.php',
				'header.php does not invoke wp_body_open() immediately after <body>.'
			);
		}

		if ( $php_count > 0 && ! $has_main_tag ) {
			$findings[] = self::make_finding(
				'theme-missing-main-landmark',
				'moderate',
				'templates:1',
				$source_label,
				$source_label,
				'No <main> landmark or role="main" was detected in scanned theme PHP templates.'
			);
		}

		return array(
			'ok'            => true,
			'theme_name'    => $source_label,
			'files_scanned' => $files_scanned,
			'skipped_large' => $skipped_large,
			'findings'      => $findings,
		);
	}

	/**
	 * Build a standardized theme-bucket finding record.
	 *
	 * @param string $rule_id      Rule ID.
	 * @param string $impact       Severity.
	 * @param string $selector     relpath:line locator.
	 * @param string $source_name  Active theme name.
	 * @param string $snippet      Source excerpt.
	 * @param string $message      Plain-language message.
	 * @return array
	 */
	private static function make_finding( $rule_id, $impact, $selector, $source_name, $snippet, $message ) {
		$remediation = BarrierLens_Attribution::get_remediation( $rule_id );
		$page_url    = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		return array(
			'page_url'     => $page_url,
			'post_id'      => 0,
			'rule_id'      => $rule_id,
			'wcag_sc'      => $remediation['wcag_sc'],
			'impact'       => $impact,
			'bucket'       => 'theme',
			'source_name'  => $source_name,
			'selector'     => $selector,
			'html_snippet' => $snippet,
			'message'      => $message,
			'help_text'    => $remediation['how_to_fix'],
			'extra'        => array( 'engine' => 'theme_source' ),
		);
	}

	/**
	 * Scan active WordPress stylesheet directory and persist results under bucket='theme'.
	 *
	 * @return array
	 */
	public static function scan_active_theme() {
		$theme      = wp_get_theme();
		$theme_name = is_object( $theme ) && method_exists( $theme, 'get' ) ? (string) $theme->get( 'Name' ) : 'Active Theme';
		$result     = self::scan_directory( get_stylesheet_directory(), $theme_name );
		if ( empty( $result['ok'] ) ) {
			return $result;
		}

		$latest  = BarrierLens_DB::get_latest_scan();
		$scan_id = is_array( $latest ) ? (int) $latest['id'] : 0;
		if ( $scan_id <= 0 ) {
			$scan_id = BarrierLens_DB::create_scan(
				array(
					'scan_type'     => 'theme_source',
					'status'        => 'completed',
					'pages_total'   => 1,
					'pages_scanned' => 1,
					'completed_at'  => current_time( 'mysql', true ),
					'meta'          => array( 'theme_name' => $theme_name ),
				)
			);
		}

		$theme_marker_url = add_query_arg( 'barrierlens_source', 'theme', home_url( '/' ) );
		BarrierLens_DB::replace_page_issues( $scan_id, $theme_marker_url, $result['findings'] );
		$result['scan_id'] = $scan_id;
		$result['issues']  = BarrierLens_DB::get_issues( array( 'scan_id' => $scan_id, 'limit' => 300 ) );
		return $result;
	}

	/**
	 * Handle admin-ajax request to run read-only active theme source scan (Solo+).
	 */
	public static function ajax_scan_theme_source() {
		check_ajax_referer( BarrierLens_Scanner_Ajax::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'theme_source_scan' ) ) {
			wp_send_json_error( array( 'message' => __( 'Theme PHP/CSS source scanning requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$res = self::scan_active_theme();
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $res['error'] ) ? $res['error'] : __( 'Theme scan failed.', 'barrierlens' ) ), 500 );
		}

		wp_send_json_success( $res );
	}
}
