<?php
/**
 * Custom database schema and query helpers for BarrierLens.
 *
 * Uses WordPress 6.2+ %i identifier placeholders and explicit wp_cache_get/set/delete
 * caching for read/write helpers across the 5 plugin custom tables.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_DB {

	const CACHE_GROUP = 'barrierlens_db';

	/**
	 * Allowed custom table suffixes.
	 *
	 * @var array
	 */
	const TABLES = array(
		'scans',
		'issues',
		'ignores',
		'pdf_audits',
		'feedback',
	);

	/**
	 * Return full table name for a whitelisted suffix.
	 *
	 * @param string $key Suffix key.
	 * @return string
	 */
	public static function table( $key ) {
		global $wpdb;
		if ( ! in_array( $key, self::TABLES, true ) ) {
			return '';
		}
		return $wpdb->prefix . 'barrierlens_' . $key;
	}

	/**
	 * Bump per-table cache version token cleanly for invalidation.
	 *
	 * @param string $bucket Cache bucket name.
	 */
	private static function invalidate_cache( $bucket ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'latest_scan', self::CACHE_GROUP );
			wp_cache_delete( 'active_crawl', self::CACHE_GROUP );
			wp_cache_delete( 'ignores_all', self::CACHE_GROUP );
			wp_cache_delete( 'pdf_audits_200', self::CACHE_GROUP );
			wp_cache_delete( 'pdf_audits_2000', self::CACHE_GROUP );
			wp_cache_delete( 'feedback_100', self::CACHE_GROUP );
			wp_cache_delete( 'feedback_200', self::CACHE_GROUP );
			wp_cache_delete( 'ver_' . $bucket, self::CACHE_GROUP );
		}
	}

	/**
	 * Upgrade schema if plugin DB version changed.
	 */
	public static function maybe_upgrade() {
		$current = get_option( 'barrierlens_db_version', '' );
		if ( BARRIERLENS_DB_VERSION !== (string) $current ) {
			self::install();
		}
	}

	/**
	 * Create or update all 5 BarrierLens custom tables via dbDelta.
	 */
	public static function install() {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset_collate = $wpdb->get_charset_collate();
		$t_scans         = self::table( 'scans' );
		$t_issues        = self::table( 'issues' );
		$t_ignores       = self::table( 'ignores' );
		$t_pdfs          = self::table( 'pdf_audits' );
		$t_feedback      = self::table( 'feedback' );

		$sql_scans = "CREATE TABLE {$t_scans} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			scan_type varchar(32) NOT NULL DEFAULT 'single',
			status varchar(24) NOT NULL DEFAULT 'running',
			pages_total int(10) unsigned NOT NULL DEFAULT 0,
			pages_scanned int(10) unsigned NOT NULL DEFAULT 0,
			issues_critical int(10) unsigned NOT NULL DEFAULT 0,
			issues_serious int(10) unsigned NOT NULL DEFAULT 0,
			issues_moderate int(10) unsigned NOT NULL DEFAULT 0,
			issues_minor int(10) unsigned NOT NULL DEFAULT 0,
			score tinyint(3) unsigned NOT NULL DEFAULT 100,
			queue_json longtext NULL,
			meta_json longtext NULL,
			started_at datetime NOT NULL,
			completed_at datetime NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY scan_type_status (scan_type, status),
			KEY started_at (started_at)
		) {$charset_collate};";

		$sql_issues = "CREATE TABLE {$t_issues} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			scan_id bigint(20) unsigned NOT NULL,
			page_url varchar(500) NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			rule_id varchar(100) NOT NULL,
			wcag_sc varchar(64) NOT NULL DEFAULT '',
			impact varchar(20) NOT NULL DEFAULT 'moderate',
			bucket varchar(24) NOT NULL DEFAULT 'content',
			source_name varchar(160) NOT NULL DEFAULT '',
			selector varchar(500) NOT NULL DEFAULT '',
			html_snippet text NULL,
			message text NOT NULL,
			help_text text NULL,
			extra_json longtext NULL,
			fingerprint char(64) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY scan_id (scan_id),
			KEY fingerprint (fingerprint),
			KEY bucket_impact (bucket, impact),
			KEY page_url (page_url(191))
		) {$charset_collate};";

		$sql_ignores = "CREATE TABLE {$t_ignores} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			fingerprint char(64) NOT NULL,
			rule_id varchar(100) NOT NULL DEFAULT '',
			page_url varchar(500) NOT NULL DEFAULT '',
			selector varchar(500) NOT NULL DEFAULT '',
			reason text NOT NULL,
			ignored_by bigint(20) unsigned NOT NULL DEFAULT 0,
			ignored_at datetime NOT NULL,
			expires_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY fingerprint (fingerprint),
			KEY rule_id (rule_id)
		) {$charset_collate};";

		$sql_pdfs = "CREATE TABLE {$t_pdfs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			file_name varchar(255) NOT NULL DEFAULT '',
			file_size bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(24) NOT NULL DEFAULT 'fail',
			has_struct_tree tinyint(1) NOT NULL DEFAULT 0,
			is_marked tinyint(1) NOT NULL DEFAULT 0,
			has_lang tinyint(1) NOT NULL DEFAULT 0,
			lang_value varchar(40) NOT NULL DEFAULT '',
			has_title tinyint(1) NOT NULL DEFAULT 0,
			title_value varchar(255) NOT NULL DEFAULT '',
			display_doc_title tinyint(1) NOT NULL DEFAULT 0,
			has_pdfua_id tinyint(1) NOT NULL DEFAULT 0,
			is_scanned tinyint(1) NOT NULL DEFAULT 0,
			is_encrypted tinyint(1) NOT NULL DEFAULT 0,
			issues_json longtext NULL,
			scanned_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY attachment_id (attachment_id),
			KEY status (status)
		) {$charset_collate};";

		$sql_feedback = "CREATE TABLE {$t_feedback} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			page_url varchar(500) NOT NULL DEFAULT '',
			reporter_name varchar(160) NOT NULL DEFAULT '',
			reporter_email varchar(190) NOT NULL DEFAULT '',
			assistive_tech varchar(160) NOT NULL DEFAULT '',
			description text NOT NULL,
			status varchar(24) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_scans );
		dbDelta( $sql_issues );
		dbDelta( $sql_ignores );
		dbDelta( $sql_pdfs );
		dbDelta( $sql_feedback );

		update_option( 'barrierlens_db_version', BARRIERLENS_DB_VERSION, false );
	}

	/**
	 * Compute deterministic SHA-256 fingerprint for an issue.
	 *
	 * @param string $page_url Page URL.
	 * @param string $rule_id  Rule identifier.
	 * @param string $selector CSS selector.
	 * @return string
	 */
	public static function compute_fingerprint( $page_url, $rule_id, $selector ) {
		$normalized_url = strtolower( trim( (string) $page_url ) );
		$normalized_url = rtrim( $normalized_url, '/' );
		$raw            = $normalized_url . '|' . strtolower( trim( (string) $rule_id ) ) . '|' . trim( (string) $selector );
		return hash( 'sha256', $raw );
	}

	/**
	 * Create a new scan row and return its ID.
	 *
	 * @param array $args Scan fields.
	 * @return int
	 */
	public static function create_scan( $args = array() ) {
		global $wpdb;
		$table = self::table( 'scans' );
		$now   = current_time( 'mysql', true );

		$data = array(
			'scan_type'       => isset( $args['scan_type'] ) ? sanitize_key( $args['scan_type'] ) : 'single',
			'status'          => isset( $args['status'] ) ? sanitize_key( $args['status'] ) : 'running',
			'pages_total'     => isset( $args['pages_total'] ) ? absint( $args['pages_total'] ) : 0,
			'pages_scanned'   => isset( $args['pages_scanned'] ) ? absint( $args['pages_scanned'] ) : 0,
			'issues_critical' => isset( $args['issues_critical'] ) ? absint( $args['issues_critical'] ) : 0,
			'issues_serious'  => isset( $args['issues_serious'] ) ? absint( $args['issues_serious'] ) : 0,
			'issues_moderate' => isset( $args['issues_moderate'] ) ? absint( $args['issues_moderate'] ) : 0,
			'issues_minor'    => isset( $args['issues_minor'] ) ? absint( $args['issues_minor'] ) : 0,
			'score'           => isset( $args['score'] ) ? min( 100, absint( $args['score'] ) ) : 100,
			'queue_json'      => isset( $args['queue'] ) ? wp_json_encode( $args['queue'] ) : ( isset( $args['queue_json'] ) ? (string) $args['queue_json'] : null ),
			'meta_json'       => isset( $args['meta'] ) ? wp_json_encode( $args['meta'] ) : ( isset( $args['meta_json'] ) ? (string) $args['meta_json'] : null ),
			'started_at'      => isset( $args['started_at'] ) ? (string) $args['started_at'] : $now,
			'completed_at'    => isset( $args['completed_at'] ) ? (string) $args['completed_at'] : null,
			'created_by'      => isset( $args['created_by'] ) ? absint( $args['created_by'] ) : get_current_user_id(),
		);

		$formats = array( '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table insert.
		$wpdb->insert( $table, $data, $formats );
		self::invalidate_cache( 'scans' );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an existing scan row.
	 *
	 * @param int   $scan_id Scan ID.
	 * @param array $fields  Fields to update.
	 * @return bool
	 */
	public static function update_scan( $scan_id, $fields ) {
		global $wpdb;
		$table   = self::table( 'scans' );
		$scan_id = absint( $scan_id );
		if ( $scan_id <= 0 || ! is_array( $fields ) || empty( $fields ) ) {
			return false;
		}

		$data    = array();
		$formats = array();

		$int_fields = array( 'pages_total', 'pages_scanned', 'issues_critical', 'issues_serious', 'issues_moderate', 'issues_minor', 'score', 'created_by' );
		$str_fields = array( 'scan_type', 'status', 'queue_json', 'meta_json', 'started_at', 'completed_at' );

		foreach ( $fields as $k => $v ) {
			if ( 'queue' === $k ) {
				$data['queue_json'] = wp_json_encode( $v );
				$formats[]          = '%s';
			} elseif ( 'meta' === $k ) {
				$data['meta_json'] = wp_json_encode( $v );
				$formats[]         = '%s';
			} elseif ( in_array( $k, $int_fields, true ) ) {
				$data[ $k ] = 'score' === $k ? min( 100, absint( $v ) ) : absint( $v );
				$formats[]  = '%d';
			} elseif ( in_array( $k, $str_fields, true ) ) {
				$data[ $k ] = is_null( $v ) ? null : (string) $v;
				$formats[]  = '%s';
			}
		}

		if ( empty( $data ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table update; cache invalidated below.
		$result = $wpdb->update( $table, $data, array( 'id' => $scan_id ), $formats, array( '%d' ) );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'scan_' . $scan_id, self::CACHE_GROUP );
		}
		self::invalidate_cache( 'scans' );
		return false !== $result;
	}

	/**
	 * Fetch a single scan row by ID.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array|null
	 */
	public static function get_scan( $scan_id ) {
		global $wpdb;
		$scan_id = absint( $scan_id );
		$ckey    = 'scan_' . $scan_id;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $ckey, self::CACHE_GROUP );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : null;
			}
		}

		$table = self::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $scan_id ),
			ARRAY_A
		);
		$val = is_array( $row ) ? $row : null;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $ckey, null === $val ? 'none' : $val, self::CACHE_GROUP, 60 );
		}
		return $val;
	}

	/**
	 * Fetch a single issue row by ID.
	 *
	 * @param int $issue_id Issue ID.
	 * @return array|null
	 */
	public static function get_issue( $issue_id ) {
		global $wpdb;
		$issue_id = absint( $issue_id );
		$ckey     = 'issue_' . $issue_id;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $ckey, self::CACHE_GROUP );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : null;
			}
		}

		$table = self::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $issue_id ),
			ARRAY_A
		);
		$val = is_array( $row ) ? $row : null;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $ckey, null === $val ? 'none' : $val, self::CACHE_GROUP, 60 );
		}
		return $val;
	}

	/**
	 * Fetch the latest scan row, optionally filtered by a single scan_type.
	 *
	 * @param array $types Optional scan types.
	 * @return array|null
	 */
	public static function get_latest_scan( $types = array() ) {
		global $wpdb;
		$table = self::table( 'scans' );
		if ( ! empty( $types ) && is_array( $types ) ) {
			$clean = array_values( array_map( 'sanitize_key', $types ) );
			$t0    = isset( $clean[0] ) ? $clean[0] : '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Filtered lookup on custom table.
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE scan_type = %s ORDER BY id DESC LIMIT 1', $table, $t0 ),
				ARRAY_A
			);
			return is_array( $row ) ? $row : null;
		}

		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( 'latest_scan', self::CACHE_GROUP );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : null;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', $table ),
			ARRAY_A
		);
		$val = is_array( $row ) ? $row : null;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'latest_scan', null === $val ? 'none' : $val, self::CACHE_GROUP, 60 );
		}
		return $val;
	}

	/**
	 * Fetch the most recent completed/running scan timestamp string.
	 *
	 * @return string
	 */
	public static function get_latest_scan_date() {
		$scan = self::get_latest_scan();
		if ( ! is_array( $scan ) ) {
			return '';
		}
		if ( ! empty( $scan['completed_at'] ) ) {
			return (string) $scan['completed_at'];
		}
		return isset( $scan['started_at'] ) ? (string) $scan['started_at'] : '';
	}

	/**
	 * Fetch scans started within the last N days for SVG trends.
	 *
	 * @param int $days Number of days (e.g. 30 or 90).
	 * @return array
	 */
	public static function get_scans_since( $days = 30 ) {
		global $wpdb;
		$table  = self::table( 'scans' );
		$days   = max( 1, min( 365, absint( $days ) ) );
		$ckey   = 'scans_since_' . $days;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $ckey, self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE started_at >= %s ORDER BY started_at ASC, id ASC', $table, $cutoff ),
			ARRAY_A
		);
		$out  = is_array( $rows ) ? $rows : array();
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $ckey, $out, self::CACHE_GROUP, 60 );
		}
		return $out;
	}

	/**
	 * Fetch active (running or paused) crawl scan.
	 *
	 * @return array|null
	 */
	public static function get_active_crawl() {
		global $wpdb;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( 'active_crawl', self::CACHE_GROUP );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : null;
			}
		}

		$table = self::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE scan_type = %s AND status IN (%s, %s) ORDER BY id DESC LIMIT 1',
				$table,
				'crawl',
				'running',
				'paused'
			),
			ARRAY_A
		);
		$val = is_array( $row ) ? $row : null;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'active_crawl', null === $val ? 'none' : $val, self::CACHE_GROUP, 60 );
		}
		return $val;
	}

	/**
	 * Replace issues recorded for a given scan_id and page_url.
	 *
	 * @param int    $scan_id  Scan ID.
	 * @param string $page_url Page URL.
	 * @param array  $issues   Normalized issue rows.
	 * @return int Number inserted.
	 */
	public static function replace_page_issues( $scan_id, $page_url, $issues ) {
		global $wpdb;
		$table    = self::table( 'issues' );
		$scan_id  = absint( $scan_id );
		$page_url = substr( esc_url_raw( $page_url ), 0, 500 );
		$now      = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Replacing page rows in custom table.
		$wpdb->delete(
			$table,
			array(
				'scan_id'  => $scan_id,
				'page_url' => $page_url,
			),
			array( '%d', '%s' )
		);

		$count = 0;
		if ( ! is_array( $issues ) ) {
			return 0;
		}

		foreach ( $issues as $issue ) {
			if ( ! is_array( $issue ) ) {
				continue;
			}
			$rule_id     = substr( sanitize_text_field( isset( $issue['rule_id'] ) ? $issue['rule_id'] : 'unknown' ), 0, 100 );
			$selector    = substr( sanitize_text_field( isset( $issue['selector'] ) ? $issue['selector'] : '' ), 0, 500 );
			$fingerprint = isset( $issue['fingerprint'] ) && 64 === strlen( (string) $issue['fingerprint'] )
				? (string) $issue['fingerprint']
				: self::compute_fingerprint( $page_url, $rule_id, $selector );

			$impact = isset( $issue['impact'] ) ? sanitize_key( $issue['impact'] ) : 'moderate';
			if ( ! in_array( $impact, array( 'critical', 'serious', 'moderate', 'minor' ), true ) ) {
				$impact = 'moderate';
			}

			$bucket = isset( $issue['bucket'] ) ? sanitize_key( $issue['bucket'] ) : 'content';
			if ( ! in_array( $bucket, array( 'content', 'theme', 'plugin', 'pdf_media' ), true ) ) {
				$bucket = 'content';
			}

			$extra_json = isset( $issue['extra'] ) ? wp_json_encode( $issue['extra'] ) : ( isset( $issue['extra_json'] ) ? (string) $issue['extra_json'] : null );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
			$wpdb->insert(
				$table,
				array(
					'scan_id'      => $scan_id,
					'page_url'     => $page_url,
					'post_id'      => isset( $issue['post_id'] ) ? absint( $issue['post_id'] ) : 0,
					'rule_id'      => $rule_id,
					'wcag_sc'      => substr( sanitize_text_field( isset( $issue['wcag_sc'] ) ? $issue['wcag_sc'] : '' ), 0, 64 ),
					'impact'       => $impact,
					'bucket'       => $bucket,
					'source_name'  => substr( sanitize_text_field( isset( $issue['source_name'] ) ? $issue['source_name'] : '' ), 0, 160 ),
					'selector'     => $selector,
					'html_snippet' => substr( (string) ( isset( $issue['html_snippet'] ) ? $issue['html_snippet'] : '' ), 0, 1000 ),
					'message'      => sanitize_text_field( isset( $issue['message'] ) ? $issue['message'] : '' ),
					'help_text'    => sanitize_text_field( isset( $issue['help_text'] ) ? $issue['help_text'] : '' ),
					'extra_json'   => $extra_json,
					'fingerprint'  => $fingerprint,
					'created_at'   => $now,
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			++$count;
		}

		self::recalculate_scan_totals( $scan_id );
		return $count;
	}

	/**
	 * Recalculate severity counts and heuristic score for a scan (excluding active ignores).
	 *
	 * @param int $scan_id Scan ID.
	 * @return array
	 */
	public static function recalculate_scan_totals( $scan_id ) {
		global $wpdb;
		$table   = self::table( 'issues' );
		$scan_id = absint( $scan_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation immediately following write.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT impact, fingerprint FROM %i WHERE scan_id = %d', $table, $scan_id ),
			ARRAY_A
		);

		$ignored = self::get_ignored_fingerprints();
		$counts  = array(
			'critical' => 0,
			'serious'  => 0,
			'moderate' => 0,
			'minor'    => 0,
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $ignored[ $row['fingerprint'] ] ) ) {
					continue;
				}
				$imp = isset( $counts[ $row['impact'] ] ) ? $row['impact'] : 'moderate';
				++$counts[ $imp ];
			}
		}

		$penalty = ( $counts['critical'] * 12 ) + ( $counts['serious'] * 6 ) + ( $counts['moderate'] * 3 ) + ( $counts['minor'] * 1 );
		$score   = max( 0, min( 100, 100 - $penalty ) );

		self::update_scan(
			$scan_id,
			array(
				'issues_critical' => $counts['critical'],
				'issues_serious'  => $counts['serious'],
				'issues_moderate' => $counts['moderate'],
				'issues_minor'    => $counts['minor'],
				'score'           => $score,
			)
		);

		return array(
			'counts' => $counts,
			'score'  => $score,
		);
	}

	/**
	 * Query issues with optional filters.
	 *
	 * @param array $args Filter parameters.
	 * @return array
	 */
	public static function get_issues( $args = array() ) {
		global $wpdb;
		$table   = self::table( 'issues' );
		$limit   = isset( $args['limit'] ) ? max( 1, min( 5000, absint( $args['limit'] ) ) ) : 500;
		$scan_id = ! empty( $args['scan_id'] ) ? absint( $args['scan_id'] ) : 0;

		if ( $scan_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic scan result read on custom table.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE scan_id = %d ORDER BY id DESC LIMIT %d', $table, $scan_id, $limit ),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic issue list read on custom table.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ),
				ARRAY_A
			);
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$filter_bucket   = ! empty( $args['bucket'] ) && in_array( $args['bucket'], array( 'content', 'theme', 'plugin', 'pdf_media' ), true ) ? $args['bucket'] : '';
		$filter_impact   = ! empty( $args['impact'] ) && in_array( $args['impact'], array( 'critical', 'serious', 'moderate', 'minor' ), true ) ? $args['impact'] : '';
		$filter_page_url = ! empty( $args['page_url'] ) ? (string) $args['page_url'] : '';
		$exclude_ignored = ! empty( $args['exclude_ignored'] );
		$ignored         = self::get_ignored_fingerprints();
		$out             = array();

		foreach ( $rows as $row ) {
			if ( '' !== $filter_bucket && $row['bucket'] !== $filter_bucket ) {
				continue;
			}
			if ( '' !== $filter_impact && $row['impact'] !== $filter_impact ) {
				continue;
			}
			if ( '' !== $filter_page_url && $row['page_url'] !== $filter_page_url ) {
				continue;
			}
			$is_ignored        = isset( $ignored[ $row['fingerprint'] ] );
			$row['is_ignored'] = $is_ignored;
			if ( $exclude_ignored && $is_ignored ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Fetch open non-ignored issues grouped for the public Accessibility Statement.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function get_open_issues_for_statement( $limit = 15 ) {
		$latest = self::get_latest_scan();
		if ( ! is_array( $latest ) ) {
			return array();
		}
		$issues  = self::get_issues(
			array(
				'scan_id'         => (int) $latest['id'],
				'exclude_ignored' => true,
				'limit'           => 200,
			)
		);
		$grouped = array();
		foreach ( $issues as $issue ) {
			$key = $issue['rule_id'];
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'rule_id'  => $issue['rule_id'],
					'wcag_sc'  => $issue['wcag_sc'],
					'impact'   => $issue['impact'],
					'message'  => $issue['message'],
					'bucket'   => $issue['bucket'],
					'count'    => 0,
					'page_url' => $issue['page_url'],
				);
			}
			++$grouped[ $key ]['count'];
		}
		return array_slice( array_values( $grouped ), 0, max( 1, absint( $limit ) ) );
	}

	/**
	 * Add or update an Ignore Ledger entry.
	 *
	 * @param array $args Ignore fields.
	 * @return int|false
	 */
	public static function add_ignore( $args ) {
		global $wpdb;
		$table       = self::table( 'ignores' );
		$fingerprint = isset( $args['fingerprint'] ) ? sanitize_text_field( (string) $args['fingerprint'] ) : '';
		$reason      = isset( $args['reason'] ) ? sanitize_textarea_field( (string) $args['reason'] ) : '';

		if ( '' === $fingerprint || '' === $reason ) {
			return false;
		}

		$now        = current_time( 'mysql', true );
		$expires_at = ! empty( $args['expires_at'] ) ? sanitize_text_field( (string) $args['expires_at'] ) : null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking unique fingerprint before upsert.
		$existing = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE fingerprint = %s', $table, $fingerprint )
		);

		$data = array(
			'fingerprint' => substr( $fingerprint, 0, 64 ),
			'rule_id'     => substr( sanitize_text_field( isset( $args['rule_id'] ) ? $args['rule_id'] : '' ), 0, 100 ),
			'page_url'    => substr( esc_url_raw( isset( $args['page_url'] ) ? $args['page_url'] : '' ), 0, 500 ),
			'selector'    => substr( sanitize_text_field( isset( $args['selector'] ) ? $args['selector'] : '' ), 0, 500 ),
			'reason'      => $reason,
			'ignored_by'  => isset( $args['ignored_by'] ) ? absint( $args['ignored_by'] ) : get_current_user_id(),
			'ignored_at'  => $now,
			'expires_at'  => $expires_at,
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update; cache invalidated below.
			$wpdb->update( $table, $data, array( 'id' => absint( $existing ) ), array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ), array( '%d' ) );
			self::invalidate_cache( 'ignores' );
			return absint( $existing );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
		$wpdb->insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ) );
		self::invalidate_cache( 'ignores' );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Remove an Ignore Ledger entry by ID.
	 *
	 * @param int $ignore_id Ignore ID.
	 * @return bool
	 */
	public static function remove_ignore( $ignore_id ) {
		global $wpdb;
		$table = self::table( 'ignores' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete; cache invalidated below.
		$res = $wpdb->delete( $table, array( 'id' => absint( $ignore_id ) ), array( '%d' ) );
		self::invalidate_cache( 'ignores' );
		return false !== $res;
	}

	/**
	 * List Ignore Ledger entries.
	 *
	 * @return array
	 */
	public static function get_ignores() {
		global $wpdb;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( 'ignores_all', self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$table = self::table( 'ignores' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY ignored_at DESC, id DESC LIMIT 500', $table ),
			ARRAY_A
		);
		$out  = is_array( $rows ) ? $rows : array();
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'ignores_all', $out, self::CACHE_GROUP, 60 );
		}
		return $out;
	}

	/**
	 * Map of active (non-expired) ignored fingerprints.
	 *
	 * @return array
	 */
	public static function get_ignored_fingerprints() {
		$rows = self::get_ignores();
		$now  = gmdate( 'Y-m-d H:i:s' );
		$map  = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['expires_at'] ) && $row['expires_at'] < $now ) {
				continue;
			}
			$map[ $row['fingerprint'] ] = true;
		}
		return $map;
	}

	/**
	 * Upsert a PDF/UA audit record keyed by attachment_id.
	 *
	 * @param array $record PDF audit fields.
	 * @return int
	 */
	public static function upsert_pdf_audit( $record ) {
		global $wpdb;
		$table         = self::table( 'pdf_audits' );
		$attachment_id = isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0;
		$now           = current_time( 'mysql', true );

		$data = array(
			'attachment_id'     => $attachment_id,
			'file_name'         => substr( sanitize_file_name( isset( $record['file_name'] ) ? $record['file_name'] : '' ), 0, 255 ),
			'file_size'         => isset( $record['file_size'] ) ? absint( $record['file_size'] ) : 0,
			'status'            => isset( $record['status'] ) ? sanitize_key( $record['status'] ) : 'fail',
			'has_struct_tree'   => ! empty( $record['has_struct_tree'] ) ? 1 : 0,
			'is_marked'         => ! empty( $record['is_marked'] ) ? 1 : 0,
			'has_lang'          => ! empty( $record['has_lang'] ) ? 1 : 0,
			'lang_value'        => substr( sanitize_text_field( isset( $record['lang_value'] ) ? $record['lang_value'] : '' ), 0, 40 ),
			'has_title'         => ! empty( $record['has_title'] ) ? 1 : 0,
			'title_value'       => substr( sanitize_text_field( isset( $record['title_value'] ) ? $record['title_value'] : '' ), 0, 255 ),
			'display_doc_title' => ! empty( $record['display_doc_title'] ) ? 1 : 0,
			'has_pdfua_id'      => ! empty( $record['has_pdfua_id'] ) ? 1 : 0,
			'is_scanned'        => ! empty( $record['is_scanned'] ) ? 1 : 0,
			'is_encrypted'      => ! empty( $record['is_encrypted'] ) ? 1 : 0,
			'issues_json'       => wp_json_encode( isset( $record['issues'] ) && is_array( $record['issues'] ) ? $record['issues'] : array() ),
			'scanned_at'        => $now,
		);

		$formats = array( '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s' );

		$existing_id = 0;
		if ( $attachment_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking unique attachment before upsert.
			$existing_id = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE attachment_id = %d', $table, $attachment_id )
			);
		}

		if ( $existing_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update; cache invalidated below.
			$wpdb->update( $table, $data, array( 'id' => $existing_id ), $formats, array( '%d' ) );
			self::invalidate_cache( 'pdf_audits' );
			return $existing_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
		$wpdb->insert( $table, $data, $formats );
		self::invalidate_cache( 'pdf_audits' );
		return (int) $wpdb->insert_id;
	}

	/**
	 * List stored PDF/UA audits.
	 *
	 * @param array $args Query options.
	 * @return array
	 */
	public static function get_pdf_audits( $args = array() ) {
		global $wpdb;
		$limit = isset( $args['limit'] ) ? max( 1, min( 2000, absint( $args['limit'] ) ) ) : 200;
		$ckey  = 'pdf_audits_' . $limit;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $ckey, self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$table = self::table( 'pdf_audits' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY scanned_at DESC, id DESC LIMIT %d', $table, $limit ),
			ARRAY_A
		);
		$out  = is_array( $rows ) ? $rows : array();
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $ckey, $out, self::CACHE_GROUP, 60 );
		}
		return $out;
	}

	/**
	 * Summarize stored PDF/UA results.
	 *
	 * @return array
	 */
	public static function get_pdf_summary() {
		$rows    = self::get_pdf_audits( array( 'limit' => 2000 ) );
		$summary = array(
			'total'     => 0,
			'pass'      => 0,
			'warn'      => 0,
			'fail'      => 0,
			'scanned'   => 0,
			'encrypted' => 0,
			'error'     => 0,
		);
		foreach ( $rows as $row ) {
			++$summary['total'];
			$status = isset( $row['status'] ) ? $row['status'] : 'fail';
			if ( isset( $summary[ $status ] ) ) {
				++$summary[ $status ];
			}
			if ( ! empty( $row['is_scanned'] ) ) {
				++$summary['scanned'];
			}
		}
		return $summary;
	}

	/**
	 * Store an accessibility barrier feedback submission.
	 *
	 * @param array $entry Submission fields.
	 * @return int
	 */
	public static function insert_feedback( $entry ) {
		global $wpdb;
		$table = self::table( 'feedback' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
		$wpdb->insert(
			$table,
			array(
				'page_url'       => substr( esc_url_raw( isset( $entry['page_url'] ) ? $entry['page_url'] : '' ), 0, 500 ),
				'reporter_name'  => substr( sanitize_text_field( isset( $entry['reporter_name'] ) ? $entry['reporter_name'] : '' ), 0, 160 ),
				'reporter_email' => substr( sanitize_email( isset( $entry['reporter_email'] ) ? $entry['reporter_email'] : '' ), 0, 190 ),
				'assistive_tech' => substr( sanitize_text_field( isset( $entry['assistive_tech'] ) ? $entry['assistive_tech'] : '' ), 0, 160 ),
				'description'    => sanitize_textarea_field( isset( $entry['description'] ) ? $entry['description'] : '' ),
				'status'         => 'open',
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		self::invalidate_cache( 'feedback' );
		return (int) $wpdb->insert_id;
	}

	/**
	 * List accessibility feedback submissions.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function get_feedback_items( $limit = 100 ) {
		global $wpdb;
		$limit = max( 1, absint( $limit ) );
		$ckey  = 'feedback_' . $limit;
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $ckey, self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$table = self::table( 'feedback' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table read with object cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d', $table, $limit ),
			ARRAY_A
		);
		$out  = is_array( $rows ) ? $rows : array();
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $ckey, $out, self::CACHE_GROUP, 60 );
		}
		return $out;
	}

	/**
	 * Update status of a feedback submission.
	 *
	 * @param int    $id     Feedback ID.
	 * @param string $status Status ('open', 'in_progress', 'resolved').
	 * @return bool
	 */
	public static function update_feedback_status( $id, $status ) {
		global $wpdb;
		$table = self::table( 'feedback' );
		if ( ! in_array( $status, array( 'open', 'in_progress', 'resolved' ), true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update; cache invalidated below.
		$res = $wpdb->update(
			$table,
			array( 'status' => $status ),
			array( 'id' => absint( $id ) ),
			array( '%s' ),
			array( '%d' )
		);
		self::invalidate_cache( 'feedback' );
		return false !== $res;
	}

	/**
	 * Drop all 5 custom tables (called on uninstall when keep_data is disabled).
	 */
	public static function drop_all_tables() {
		global $wpdb;
		foreach ( self::TABLES as $suffix ) {
			$table = self::table( $suffix );
			if ( '' !== $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall cleanup.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		}
	}
}
