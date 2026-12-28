<?php
/**
 * Reports, CSV export (formula-neutralized), 30/90-day SVG trends,
 * client-ready print-CSS PDF audit report, white-label mode, and Multisite summary.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Reports {

	const BRANDING_OPTION = 'barrierlens_branding';

	/**
	 * Register admin-post export endpoints.
	 */
	public static function init() {
		add_action( 'admin_post_barrierlens_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_barrierlens_export_xlsx', array( __CLASS__, 'handle_export_xlsx' ) );
		add_action( 'admin_post_barrierlens_print_report', array( __CLASS__, 'handle_print_report' ) );
		add_action( 'admin_post_barrierlens_export_multisite_csv', array( __CLASS__, 'handle_export_multisite_csv' ) );
	}

	/**
	 * Default Agency/Studio report branding settings.
	 *
	 * @return array
	 */
	public static function default_branding() {
		return array(
			'company_name'      => get_bloginfo( 'name' ),
			'logo_url'          => '',
			'accent_color'      => '#0f766e',
			'executive_summary' => 'Automated WCAG 2.2 checks typically catch 30–50% of accessibility barriers. This report pairs local automated findings and PDF/UA structural checks with a manual keyboard and screen-reader sign-off checklist.',
			'white_label'       => false,
		);
	}

	/**
	 * Load branding settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_branding() {
		$stored = get_option( self::BRANDING_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return self::default_branding();
		}
		return array_merge( self::default_branding(), $stored );
	}

	/**
	 * Neutralize CSV formula injection (=, +, -, @, \t, \r, or leading spaces before trigger chars).
	 *
	 * @param mixed $value Raw cell value.
	 * @return string Safe CSV cell text.
	 */
	public static function sanitize_csv_cell( $value ) {
		$str = (string) $value;
		$str = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str );
		if ( null === $str ) {
			$str = '';
		}
		if ( '' === $str ) {
			return '';
		}
		if ( preg_match( '/^[\t\r]/', $str ) || preg_match( '/^[\s]*[=+\-@]/', $str ) ) {
			return "'" . $str;
		}
		return $str;
	}

	/**
	 * Handle CSV export download (Solo+).
	 */
	public static function handle_export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_export_csv' );
		if ( ! BarrierLens_License::can_use( 'csv_export' ) ) {
			wp_die( esc_html__( 'CSV export requires a BarrierLens Solo, Studio, or Agency license.', 'barrierlens' ), 403 );
		}

		$scan_id = isset( $_GET['scan_id'] ) ? absint( $_GET['scan_id'] ) : 0;
		$issues  = BarrierLens_DB::get_issues(
			array(
				'scan_id' => $scan_id,
				'limit'   => 5000,
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="barrierlens-issues-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		$headers = array( 'Scan ID', 'Page URL', 'Rule ID', 'WCAG SC', 'Impact', 'Bucket', 'Source', 'Selector', 'Message', 'Remediation', 'Ignored', 'HTML Snippet' );
		fputcsv( $out, array_map( array( __CLASS__, 'sanitize_csv_cell' ), $headers ) );

		foreach ( $issues as $row ) {
			$line = array(
				$row['scan_id'],
				$row['page_url'],
				$row['rule_id'],
				$row['wcag_sc'],
				$row['impact'],
				$row['bucket'],
				$row['source_name'],
				$row['selector'],
				$row['message'],
				$row['help_text'],
				! empty( $row['is_ignored'] ) ? 'yes' : 'no',
				$row['html_snippet'],
			);
			fputcsv( $out, array_map( array( __CLASS__, 'sanitize_csv_cell' ), $line ) );
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Build the 4-sheet data structure for multi-sheet .xlsx export.
	 *
	 * @param int $scan_id Optional scan ID (0 = latest/all).
	 * @return array<string, array>
	 */
	public static function build_xlsx_sheets( $scan_id = 0 ) {
		$scan    = $scan_id > 0 ? BarrierLens_DB::get_scan( $scan_id ) : BarrierLens_DB::get_latest_scan();
		$issues  = BarrierLens_DB::get_issues( array( 'scan_id' => $scan_id, 'limit' => 5000 ) );
		$pdfs    = BarrierLens_DB::get_pdf_audits( array( 'limit' => 2000 ) );
		$ignores = BarrierLens_DB::get_ignores();

		$buckets = array(
			'content'   => 0,
			'theme'     => 0,
			'plugin'    => 0,
			'pdf_media' => 0,
		);
		foreach ( $issues as $row ) {
			if ( empty( $row['is_ignored'] ) && isset( $buckets[ $row['bucket'] ] ) ) {
				++$buckets[ $row['bucket'] ];
			}
		}

		$summary_rows = array(
			array( 'Metric', 'Value' ),
			array( 'Site URL', home_url( '/' ) ),
			array( 'Generated (UTC)', gmdate( 'Y-m-d H:i:s' ) ),
			array( 'Latest Scan ID', is_array( $scan ) ? (int) $scan['id'] : 0 ),
			array( 'Pages Audited', is_array( $scan ) ? (int) $scan['pages_scanned'] : 0 ),
			array( 'Critical Issues', is_array( $scan ) ? (int) $scan['issues_critical'] : 0 ),
			array( 'Serious Issues', is_array( $scan ) ? (int) $scan['issues_serious'] : 0 ),
			array( 'Moderate Issues', is_array( $scan ) ? (int) $scan['issues_moderate'] : 0 ),
			array( 'Minor Issues', is_array( $scan ) ? (int) $scan['issues_minor'] : 0 ),
			array( 'Heuristic Score (Automated Only)', is_array( $scan ) ? (int) $scan['score'] : 100 ),
			array( 'Source: Content', $buckets['content'] ),
			array( 'Source: Theme', $buckets['theme'] ),
			array( 'Source: Plugin', $buckets['plugin'] ),
			array( 'Source: PDF Media', $buckets['pdf_media'] ),
			array( 'Accuracy Note', 'Automated checks catch ~30-50% of WCAG 2.2 issues; manual testing required.' ),
		);

		$issue_rows = array(
			array( 'Scan ID', 'Page URL', 'Rule ID', 'WCAG SC', 'Impact', 'Bucket', 'Source', 'Selector', 'Message', 'Remediation', 'Ignored', 'HTML Snippet' ),
		);
		foreach ( $issues as $row ) {
			$issue_rows[] = array(
				(int) $row['scan_id'],
				(string) $row['page_url'],
				(string) $row['rule_id'],
				(string) $row['wcag_sc'],
				(string) $row['impact'],
				(string) $row['bucket'],
				(string) $row['source_name'],
				(string) $row['selector'],
				(string) $row['message'],
				(string) $row['help_text'],
				! empty( $row['is_ignored'] ) ? 'yes' : 'no',
				(string) $row['html_snippet'],
			);
		}

		$pdf_rows = array(
			array( 'Attachment ID', 'File Name', 'Status', 'StructTreeRoot', 'Marked', 'Lang', 'Title', 'DisplayDocTitle', 'pdfuaid', 'Scanned Image-Only', 'Encrypted', 'Issues' ),
		);
		foreach ( $pdfs as $pdf ) {
			$pdf_rows[] = array(
				(int) $pdf['attachment_id'],
				(string) $pdf['file_name'],
				(string) $pdf['status'],
				! empty( $pdf['has_struct_tree'] ) ? 'yes' : 'no',
				! empty( $pdf['is_marked'] ) ? 'yes' : 'no',
				! empty( $pdf['has_lang'] ) ? (string) $pdf['lang_value'] : 'missing',
				! empty( $pdf['has_title'] ) ? (string) $pdf['title_value'] : 'missing',
				! empty( $pdf['display_doc_title'] ) ? 'yes' : 'no',
				! empty( $pdf['has_pdfua_id'] ) ? 'yes' : 'no',
				! empty( $pdf['is_scanned'] ) ? 'yes' : 'no',
				! empty( $pdf['is_encrypted'] ) ? 'yes' : 'no',
				(string) $pdf['issues_json'],
			);
		}

		$ignore_rows = array(
			array( 'ID', 'Rule ID', 'Page URL', 'Selector', 'Reason', 'Ignored By (User ID)', 'Ignored At (UTC)', 'Expires At' ),
		);
		foreach ( $ignores as $ign ) {
			$ignore_rows[] = array(
				(int) $ign['id'],
				(string) $ign['rule_id'],
				(string) $ign['page_url'],
				(string) $ign['selector'],
				(string) $ign['reason'],
				(int) $ign['ignored_by'],
				(string) $ign['ignored_at'],
				(string) ( isset( $ign['expires_at'] ) ? $ign['expires_at'] : '' ),
			);
		}

		return array(
			'Summary'       => $summary_rows,
			'Page Issues'   => $issue_rows,
			'PDF-UA Media'  => $pdf_rows,
			'Ignore Ledger' => $ignore_rows,
		);
	}

	/**
	 * Handle multi-sheet Excel (.xlsx) export download (Solo+).
	 */
	public static function handle_export_xlsx() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_export_xlsx' );
		if ( ! BarrierLens_License::can_use( 'xlsx_export' ) ) {
			wp_die( esc_html__( 'Excel (.xlsx) export requires a BarrierLens Solo, Studio, or Agency license.', 'barrierlens' ), 403 );
		}

		$scan_id = isset( $_GET['scan_id'] ) ? absint( $_GET['scan_id'] ) : 0;
		$sheets  = self::build_xlsx_sheets( $scan_id );
		$tmp     = BarrierLens_Xlsx_Writer::build_temp_file( $sheets );
		if ( false === $tmp ) {
			wp_die( esc_html__( 'Could not generate Excel (.xlsx) workbook.', 'barrierlens' ), 500 );
		}

		try {
			global $wp_filesystem;
			if ( function_exists( 'WP_Filesystem' ) && ! is_object( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}
			$binary = ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'get_contents' ) )
				? $wp_filesystem->get_contents( $tmp )
				: file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fallback when WP_Filesystem fails to initialize.

			if ( false === $binary ) {
				wp_die( esc_html__( 'Could not read generated Excel (.xlsx) file.', 'barrierlens' ), 500 );
			}

			nocache_headers();
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="barrierlens-report-' . gmdate( 'Ymd-His' ) . '.xlsx"' );
			header( 'Content-Length: ' . strlen( $binary ) );
			echo $binary; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary OOXML ZIP stream generated locally.
		} finally {
			BarrierLens_Xlsx_Writer::cleanup_temp_file( $tmp );
		}
		exit;
	}

	/**
	 * Render accessible pure-PHP SVG trend chart for 30 or 90 days (Studio+).
	 *
	 * @param int        $days          Window in days (30 or 90).
	 * @param array|null $scans_override Optional scan list for unit tests.
	 * @return string SVG + accessible HTML summary table markup.
	 */
	public static function render_trend_svg( $days = 30, $scans_override = null ) {
		if ( ! BarrierLens_License::can_use( 'trend_charts' ) ) {
			return '<p class="barrierlens-muted">' . esc_html__( '30/90-day audit history trends require a Studio or Agency license.', 'barrierlens' ) . '</p>';
		}

		$days  = 90 === (int) $days ? 90 : 30;
		$scans = is_array( $scans_override ) ? $scans_override : BarrierLens_DB::get_scans_since( $days );

		if ( empty( $scans ) ) {
			return '<p class="barrierlens-muted">' . esc_html__( 'No scan history recorded inside this window yet.', 'barrierlens' ) . '</p>';
		}

		$points = array();
		$max_y  = 1;
		foreach ( $scans as $s ) {
			$crit_ser = (int) ( isset( $s['issues_critical'] ) ? $s['issues_critical'] : 0 ) + (int) ( isset( $s['issues_serious'] ) ? $s['issues_serious'] : 0 );
			$total    = $crit_ser + (int) ( isset( $s['issues_moderate'] ) ? $s['issues_moderate'] : 0 ) + (int) ( isset( $s['issues_minor'] ) ? $s['issues_minor'] : 0 );
			$date     = isset( $s['started_at'] ) ? substr( (string) $s['started_at'], 0, 10 ) : '';
			$points[] = array(
				'date'     => $date,
				'total'    => $total,
				'crit_ser' => $crit_ser,
				'score'    => isset( $s['score'] ) ? (int) $s['score'] : 100,
			);
			if ( $total > $max_y ) {
				$max_y = $total;
			}
		}

		$w      = 720;
		$h      = 240;
		$pad_l  = 46;
		$pad_r  = 20;
		$pad_t  = 30;
		$pad_b  = 38;
		$plot_w = $w - $pad_l - $pad_r;
		$plot_h = $h - $pad_t - $pad_b;
		$count  = count( $points );

		$branding = self::get_branding();
		$accent   = sanitize_hex_color( (string) $branding['accent_color'] );
		if ( ! $accent ) {
			$accent = '#0f766e';
		}

		$total_coords = array();
		$cs_coords    = array();
		$circles      = '';

		foreach ( $points as $i => $pt ) {
			$x = $count > 1
				? $pad_l + ( ( $i / ( $count - 1 ) ) * $plot_w )
				: $pad_l + ( $plot_w / 2 );
			$y_total = $pad_t + $plot_h - ( ( $pt['total'] / $max_y ) * $plot_h );
			$y_cs    = $pad_t + $plot_h - ( ( $pt['crit_ser'] / $max_y ) * $plot_h );

			$total_coords[] = round( $x, 1 ) . ',' . round( $y_total, 1 );
			$cs_coords[]    = round( $x, 1 ) . ',' . round( $y_cs, 1 );
			$circles       .= '<circle cx="' . esc_attr( round( $x, 1 ) ) . '" cy="' . esc_attr( round( $y_total, 1 ) ) . '" r="3.5" fill="' . esc_attr( $accent ) . '"><title>' . esc_html( $pt['date'] . ': ' . $pt['total'] . ' total, ' . $pt['crit_ser'] . ' critical/serious' ) . '</title></circle>';
		}

		$grid = '';
		for ( $g = 0; $g <= 4; $g++ ) {
			$val = (int) round( ( $max_y / 4 ) * $g );
			$gy  = round( $pad_t + $plot_h - ( ( $g / 4 ) * $plot_h ), 1 );
			$grid .= '<line x1="' . $pad_l . '" y1="' . $gy . '" x2="' . ( $w - $pad_r ) . '" y2="' . $gy . '" stroke="#e2e8f0" stroke-width="1" />';
			$grid .= '<text x="' . ( $pad_l - 8 ) . '" y="' . ( $gy + 4 ) . '" text-anchor="end" font-size="11" fill="#475569">' . esc_html( (string) $val ) . '</text>';
		}

		$first_date = $points[0]['date'];
		$last_date  = $points[ $count - 1 ]['date'];
		$title_txt  = sprintf( '%d-day accessibility issue trend', $days );

		$svg  = '<svg class="barrierlens-trend-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr( $title_txt ) . '" width="100%" height="240" xmlns="http://www.w3.org/2000/svg">';
		$svg .= '<title>' . esc_html( $title_txt ) . '</title>';
		$svg .= '<desc>' . esc_html( sprintf( 'Shows %d scan snapshots from %s to %s. Latest scan: %d findings, %d critical or serious.', $count, $first_date, $last_date, $points[ $count - 1 ]['total'], $points[ $count - 1 ]['crit_ser'] ) ) . '</desc>';
		$svg .= $grid;
		$svg .= '<line x1="230" y1="10" x2="255" y2="10" stroke="' . esc_attr( $accent ) . '" stroke-width="3" />';
		$svg .= '<text x="262" y="14" font-size="12" fill="#354c53">' . esc_html( __( 'All findings', 'barrierlens' ) ) . '</text>';
		$svg .= '<line x1="360" y1="10" x2="385" y2="10" stroke="#b91c1c" stroke-width="2" stroke-dasharray="5,4" />';
		$svg .= '<text x="392" y="14" font-size="12" fill="#354c53">' . esc_html( __( 'Critical and serious', 'barrierlens' ) ) . '</text>';
		if ( $count > 1 ) {
			$svg .= '<polyline fill="none" stroke="' . esc_attr( $accent ) . '" stroke-width="2.5" points="' . esc_attr( implode( ' ', $total_coords ) ) . '" />';
			$svg .= '<polyline fill="none" stroke="#b91c1c" stroke-width="2" stroke-dasharray="5,4" points="' . esc_attr( implode( ' ', $cs_coords ) ) . '" />';
		}
		$svg .= $circles;
		$svg .= '<text x="' . $pad_l . '" y="' . ( $h - 12 ) . '" font-size="11" fill="#475569">' . esc_html( $first_date ) . '</text>';
		$svg .= '<text x="' . ( $w - $pad_r ) . '" y="' . ( $h - 12 ) . '" text-anchor="end" font-size="11" fill="#475569">' . esc_html( $last_date ) . '</text>';
		$svg .= '</svg>';

		return $svg;
	}

	/**
	 * wp_kses allowlist for rendering pure-PHP trend SVG safely.
	 *
	 * @return array
	 */
	public static function svg_allowed_html() {
		return array(
			'p'        => array( 'class' => true ),
			'svg'      => array(
				'class'      => true,
				'viewbox'    => true,
				'role'       => true,
				'aria-label' => true,
				'width'      => true,
				'height'     => true,
				'xmlns'      => true,
			),
			'title'    => array(),
			'desc'     => array(),
			'line'     => array(
				'x1'           => true,
				'y1'           => true,
				'x2'           => true,
				'y2'           => true,
				'stroke'       => true,
				'stroke-width' => true,
				'stroke-dasharray' => true,
			),
			'polyline' => array(
				'fill'             => true,
				'stroke'           => true,
				'stroke-width'     => true,
				'stroke-dasharray' => true,
				'points'           => true,
			),
			'circle'   => array(
				'cx'   => true,
				'cy'   => true,
				'r'    => true,
				'fill' => true,
			),
			'text'     => array(
				'x'           => true,
				'y'           => true,
				'text-anchor' => true,
				'font-size'   => true,
				'fill'        => true,
			),
		);
	}

	/**
	 * Render standalone offline Print-CSS branded PDF audit report (Studio+).
	 * Respects Agency Pure White-Label mode.
	 */
	public static function handle_print_report() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_print_report' );
		if ( ! BarrierLens_License::can_use( 'branded_pdf_report' ) ) {
			wp_die( esc_html__( 'Branded PDF audit reports require a Studio or Agency license.', 'barrierlens' ), 403 );
		}

		$scan_id = isset( $_GET['scan_id'] ) ? absint( $_GET['scan_id'] ) : 0;
		$scan    = $scan_id > 0 ? BarrierLens_DB::get_scan( $scan_id ) : BarrierLens_DB::get_latest_scan();
		$issues  = is_array( $scan ) ? BarrierLens_DB::get_issues( array( 'scan_id' => (int) $scan['id'], 'limit' => 500 ) ) : array();
		$pdfs    = BarrierLens_DB::get_pdf_audits( array( 'limit' => 200 ) );
		$ignores = BarrierLens_DB::get_ignores();

		$branding    = self::get_branding();
		$white_label = BarrierLens_License::can_use( 'white_label' ) && ! empty( $branding['white_label'] );
		$accent      = sanitize_hex_color( (string) $branding['accent_color'] );
		if ( ! $accent ) {
			$accent = '#0f766e';
		}

		$brand_title = '' !== trim( (string) $branding['company_name'] )
			? (string) $branding['company_name']
			: get_bloginfo( 'name' );

		$buckets = array(
			'content'   => 0,
			'theme'     => 0,
			'plugin'    => 0,
			'pdf_media' => 0,
		);
		foreach ( $issues as $iss ) {
			if ( ! empty( $iss['is_ignored'] ) ) {
				continue;
			}
			if ( isset( $buckets[ $iss['bucket'] ] ) ) {
				++$buckets[ $iss['bucket'] ];
			}
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title><?php echo esc_html( $brand_title . ' — WCAG 2.2 Accessibility Audit Report' ); ?></title>
<?php
// Standalone print document. Output only the report handle, without admin chrome.
wp_enqueue_style( 'barrierlens-print-report', BARRIERLENS_URL . 'assets/css/print-report.css', array(), BARRIERLENS_VERSION );
wp_print_styles( array( 'barrierlens-print-report' ) );
?>
</head>
<body class="barrierlens-report" style="--accent:<?php echo esc_attr( $accent ); ?>;">
<div class="toolbar">
	<button type="button" onclick="window.print();"><?php esc_html_e( 'Print / Save as PDF', 'barrierlens' ); ?></button>
	<span><?php esc_html_e( 'Uses your browser print dialog locally — zero data leaves this server.', 'barrierlens' ); ?></span>
</div>

<header class="report-header">
	<div>
		<h1><?php echo esc_html( $brand_title ); ?></h1>
		<div><?php esc_html_e( 'WCAG 2.2 & EU EAA/BFSG Accessibility Audit Report', 'barrierlens' ); ?> — <?php echo esc_html( home_url( '/' ) ); ?></div>
		<div style="color:#475569;font-size:12px;"><?php echo esc_html( 'Generated: ' . gmdate( 'Y-m-d H:i' ) . ' UTC' ); ?></div>
	</div>
	<?php if ( ! empty( $branding['logo_url'] ) ) : ?>
		<img src="<?php echo esc_url( (string) $branding['logo_url'] ); ?>" alt="<?php echo esc_attr( $brand_title ); ?>" />
	<?php endif; ?>
</header>

<section>
	<h2><?php esc_html_e( 'Executive Summary', 'barrierlens' ); ?></h2>
	<p><?php echo nl2br( esc_html( (string) $branding['executive_summary'] ) ); ?></p>
	<div class="disclosure">
		<strong><?php esc_html_e( 'Scope of this report.', 'barrierlens' ); ?></strong>
		<?php esc_html_e( 'Automated browser and PHP checks typically identify approximately 30–50% of WCAG 2.2 issues. This report does not certify legal compliance or eliminate litigation risk. Manual keyboard navigation, screen-reader testing, media caption review, and document verification are required (see the Sign-Off Checklist on the final page).', 'barrierlens' ); ?>
	</div>

	<div class="kpi-grid">
		<div class="kpi"><span><?php esc_html_e( 'Critical', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) ( $scan ? $scan['issues_critical'] : 0 ) ); ?></strong></div>
		<div class="kpi"><span><?php esc_html_e( 'Serious', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) ( $scan ? $scan['issues_serious'] : 0 ) ); ?></strong></div>
		<div class="kpi"><span><?php esc_html_e( 'Moderate / Minor', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) ( $scan ? ( (int) $scan['issues_moderate'] + (int) $scan['issues_minor'] ) : 0 ) ); ?></strong></div>
		<div class="kpi"><span><?php esc_html_e( 'Heuristic Score*', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) ( $scan ? $scan['score'] : 100 ) ); ?>/100</strong></div>
	</div>
	<p style="font-size:11px;color:#475569;">* <?php esc_html_e( 'Automated checks only. Active findings in this report:', 'barrierlens' ); ?>
		Content: <?php echo esc_html( (string) $buckets['content'] ); ?> |
		Theme: <?php echo esc_html( (string) $buckets['theme'] ); ?> |
		Plugin: <?php echo esc_html( (string) $buckets['plugin'] ); ?> |
		PDF Media: <?php echo esc_html( (string) $buckets['pdf_media'] ); ?>
	</p>
</section>

<section>
	<h2><?php esc_html_e( '30-Day Audit History Trend', 'barrierlens' ); ?></h2>
	<?php echo wp_kses( self::render_trend_svg( 30 ), self::svg_allowed_html() ); ?>
</section>

<section>
	<h2><?php esc_html_e( 'Detailed Automated Findings', 'barrierlens' ); ?></h2>
	<table class="findings">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Severity', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'WCAG / Rule', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Source', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'URL & Selector', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Remediation', 'barrierlens' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $issues ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No automated findings recorded for this scan.', 'barrierlens' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $issues as $row ) : ?>
					<tr>
						<td><?php echo esc_html( strtoupper( (string) $row['impact'] ) . ( ! empty( $row['is_ignored'] ) ? ' (IGNORED)' : '' ) ); ?></td>
						<td><strong><?php echo esc_html( (string) $row['wcag_sc'] ); ?></strong><br /><?php echo esc_html( (string) $row['rule_id'] ); ?></td>
						<td><?php echo esc_html( (string) $row['bucket'] ); ?><br /><?php echo esc_html( (string) $row['source_name'] ); ?></td>
						<td><?php echo esc_html( (string) $row['page_url'] ); ?><br /><code><?php echo esc_html( (string) $row['selector'] ); ?></code></td>
						<td><?php echo esc_html( (string) $row['help_text'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</section>

<section class="page-break">
	<h2><?php esc_html_e( 'Appendix A: Media Library PDF/UA Inspection Summary', 'barrierlens' ); ?></h2>
	<table class="pdf-inventory">
		<thead>
			<tr>
				<th><?php esc_html_e( 'File', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Status', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Tagged', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Marked', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Lang', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Title', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'pdfuaid', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Scanned?', 'barrierlens' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $pdfs ) ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'No Media Library PDFs inspected yet.', 'barrierlens' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $pdfs as $pdf ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $pdf['file_name'] ); ?></td>
						<td><?php echo esc_html( strtoupper( (string) $pdf['status'] ) ); ?></td>
						<td><?php echo ! empty( $pdf['has_struct_tree'] ) ? 'Yes' : 'No'; ?></td>
						<td><?php echo ! empty( $pdf['is_marked'] ) ? 'Yes' : 'No'; ?></td>
						<td><?php echo ! empty( $pdf['has_lang'] ) ? esc_html( (string) $pdf['lang_value'] ) : 'No'; ?></td>
						<td><?php echo ! empty( $pdf['has_title'] ) ? esc_html( (string) $pdf['title_value'] ) : 'No'; ?></td>
						<td><?php echo ! empty( $pdf['has_pdfua_id'] ) ? 'Yes' : 'No'; ?></td>
						<td><?php echo ! empty( $pdf['is_scanned'] ) ? 'Yes' : 'No'; ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<h2><?php esc_html_e( 'Appendix B: Ignore Ledger Audit Trail', 'barrierlens' ); ?></h2>
	<table>
		<thead>
			<tr>
				<th><?php esc_html_e( 'Rule', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Page / Selector', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Reason', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Date (UTC)', 'barrierlens' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $ignores ) ) : ?>
				<tr><td colspan="4"><?php esc_html_e( 'No ignored findings.', 'barrierlens' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $ignores as $ign ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $ign['rule_id'] ); ?></td>
						<td><?php echo esc_html( (string) $ign['page_url'] ); ?><br /><code><?php echo esc_html( (string) $ign['selector'] ); ?></code></td>
						<td><?php echo esc_html( (string) $ign['reason'] ); ?></td>
						<td><?php echo esc_html( (string) $ign['ignored_at'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</section>

<section class="page-break checklist">
	<h2><?php esc_html_e( 'Manual Keyboard & Screen-Reader Sign-Off Checklist', 'barrierlens' ); ?></h2>
	<p><?php esc_html_e( 'Complete every manual verification item below before signing off an accessibility statement update:', 'barrierlens' ); ?></p>
	<table>
		<thead>
			<tr>
				<th><?php esc_html_e( 'Done', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Manual Check (WCAG 2.2 AA)', 'barrierlens' ); ?></th>
				<th><?php esc_html_e( 'Notes / Evidence', 'barrierlens' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			$checks = array(
				'Keyboard-only navigation: all menus, filters, forms, and checkout controls operable without a mouse (SC 2.1.1 / 2.1.2)',
				'Logical focus order and clearly visible focus indicator on every interactive control (SC 2.4.3 / 2.4.7)',
				'Focus not obscured by sticky headers, cookie banners, or floating buttons (SC 2.4.11)',
				'Skip-to-content link works on first Tab press and moves focus to main content (SC 2.4.1)',
				'Modals, drawers, and dropdowns trap focus appropriately and close with Escape',
				'Screen reader walkthrough (NVDA, VoiceOver, or JAWS) verifies headings, landmarks, form errors, and live regions',
				'Meaningful alt text reviewed for informative images; decorative images use alt="" (SC 1.1.1)',
				'Audio/video media verified for accurate captions, transcripts, and audio descriptions (SC 1.2.2–1.2.5)',
				'320px viewport & 400% browser zoom reflow verified without horizontal scroll or clipped text (SC 1.4.10)',
				'PDF documents manually inspected for reading order, table headers, and figure alt text (PDF/UA-1)',
			);
			foreach ( $checks as $c ) :
				?>
				<tr>
					<td style="text-align:center;">&#9744;</td>
					<td><?php echo esc_html( $c ); ?></td>
					<td>&nbsp;</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<div class="sig-grid">
		<div class="sig-box"><?php esc_html_e( 'Reviewer Name & Role', 'barrierlens' ); ?></div>
		<div class="sig-box"><?php esc_html_e( 'Review Date (YYYY-MM-DD)', 'barrierlens' ); ?></div>
		<div class="sig-box"><?php esc_html_e( 'Assistive Technologies Tested (e.g., NVDA, VoiceOver)', 'barrierlens' ); ?></div>
		<div class="sig-box"><?php esc_html_e( 'Reviewer Signature', 'barrierlens' ); ?></div>
	</div>
</section>

<div class="footer-note">
	<?php
	if ( $white_label ) {
		echo esc_html( $brand_title . ' — Accessibility Audit Report' );
	} else {
		echo 'Generated locally by <a href="https://github.com/luorenyu/barrierlens-for-wordpress">BarrierLens</a> v' . esc_html( BARRIERLENS_VERSION ) . ' — Zero overlays, zero visitor tracking.';
	}
	?>
</div>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Gather multisite network accessibility summary across subsites (Agency).
	 *
	 * @return array
	 */
	public static function get_multisite_summary() {
		if ( ! is_multisite() || ! BarrierLens_License::can_use( 'multisite_summary' ) ) {
			return array();
		}

		$sites = get_sites( array( 'number' => 200 ) );
		$rows  = array();
		if ( ! is_array( $sites ) ) {
			return array();
		}

		foreach ( $sites as $site ) {
			$blog_id = (int) $site->blog_id;
			switch_to_blog( $blog_id );
			try {
				$latest      = BarrierLens_DB::get_latest_scan();
				$pdf_summary = BarrierLens_DB::get_pdf_summary();
				$stmt        = BarrierLens_Statement::get_settings();
				$feedback    = BarrierLens_DB::get_feedback_items( 200 );
				$open_fb     = 0;
				foreach ( $feedback as $fb ) {
					if ( isset( $fb['status'] ) && 'open' === $fb['status'] ) {
						++$open_fb;
					}
				}
				$rows[] = array(
					'blog_id'           => $blog_id,
					'site_name'         => get_bloginfo( 'name' ),
					'site_url'          => home_url( '/' ),
					'latest_scan_date'  => is_array( $latest ) && ! empty( $latest['started_at'] ) ? $latest['started_at'] : '',
					'issues_critical'   => is_array( $latest ) ? (int) $latest['issues_critical'] : 0,
					'issues_serious'    => is_array( $latest ) ? (int) $latest['issues_serious'] : 0,
					'issues_moderate'   => is_array( $latest ) ? (int) $latest['issues_moderate'] : 0,
					'issues_minor'      => is_array( $latest ) ? (int) $latest['issues_minor'] : 0,
					'pdf_fail'          => (int) $pdf_summary['fail'],
					'conformance_level' => BarrierLens_Statement::resolve_conformance_level( $stmt ),
					'open_feedback'     => $open_fb,
				);
			} finally {
				restore_current_blog();
			}
		}

		return $rows;
	}

	/**
	 * Handle WP Multisite network CSV export (Agency).
	 */
	public static function handle_export_multisite_csv() {
		if ( ! is_multisite() || ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_export_multisite_csv' );
		if ( ! BarrierLens_License::can_use( 'multisite_summary' ) ) {
			wp_die( esc_html__( 'Multisite network summary export requires an Agency license.', 'barrierlens' ), 403 );
		}

		$rows = self::get_multisite_summary();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="barrierlens-network-summary-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		$headers = array( 'Blog ID', 'Site Name', 'Site URL', 'Latest Scan (UTC)', 'Critical', 'Serious', 'Moderate', 'Minor', 'PDF Fail', 'Statement Status', 'Open Feedback' );
		fputcsv( $out, array_map( array( __CLASS__, 'sanitize_csv_cell' ), $headers ) );

		foreach ( $rows as $r ) {
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'sanitize_csv_cell' ),
					array(
						$r['blog_id'],
						$r['site_name'],
						$r['site_url'],
						$r['latest_scan_date'],
						$r['issues_critical'],
						$r['issues_serious'],
						$r['issues_moderate'],
						$r['issues_minor'],
						$r['pdf_fail'],
						$r['conformance_level'],
						$r['open_feedback'],
					)
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
