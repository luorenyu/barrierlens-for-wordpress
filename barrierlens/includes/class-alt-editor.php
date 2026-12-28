<?php
/**
 * Centralized Media Library Bulk Alt-Text Editor.
 *
 * Single-row save: Free+.
 * Bulk save (up to 100 items) & post-content WP_HTML_Tag_Processor sync: Solo+ (bulk_alt_editor).
 * Uses zero meta_query clauses (avoids WP slow query warnings).
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Alt_Editor {

	const DECORATIVE_META = '_barrierlens_decorative';
	const ALT_META        = '_wp_attachment_image_alt';

	/**
	 * Register admin-ajax handlers.
	 */
	public static function init() {
		add_action( 'wp_ajax_barrierlens_alt_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_barrierlens_alt_save_single', array( __CLASS__, 'ajax_save_single' ) );
		add_action( 'wp_ajax_barrierlens_alt_save_bulk', array( __CLASS__, 'ajax_save_bulk' ) );
	}

	/**
	 * Verify required capabilities after nonce verification.
	 */
	private static function check_capabilities() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
	}

	/**
	 * Build a map of image basename -> image-alt issue count from the latest scan.
	 *
	 * @return array<string, int>
	 */
	private static function get_scan_alt_issue_counts() {
		$counts = array();
		$latest = BarrierLens_DB::get_latest_scan();
		if ( ! is_array( $latest ) ) {
			return $counts;
		}
		$issues = BarrierLens_DB::get_issues(
			array(
				'scan_id'         => (int) $latest['id'],
				'exclude_ignored' => true,
				'limit'           => 1000,
			)
		);
		foreach ( $issues as $issue ) {
			if ( 'image-alt' !== $issue['rule_id'] ) {
				continue;
			}
			$snippet = isset( $issue['html_snippet'] ) ? (string) $issue['html_snippet'] : '';
			if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $snippet, $m ) ) {
				$base = strtolower( basename( (string) wp_parse_url( $m[1], PHP_URL_PATH ) ) );
				if ( '' !== $base ) {
					$counts[ $base ] = isset( $counts[ $base ] ) ? $counts[ $base ] + 1 : 1;
				}
			}
		}
		return $counts;
	}

	/**
	 * List Media Library images with KPIs, filters (missing|all|decorative), search, and pagination.
	 */
	public static function ajax_list() {
		check_ajax_referer( BarrierLens_Scanner_Ajax::ADMIN_NONCE_ACTION, 'nonce' );
		self::check_capabilities();

		$filter   = isset( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'missing';
		$search   = isset( $_POST['search'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['search'] ) ) ) ) : '';
		$page     = isset( $_POST['page'] ) ? max( 1, absint( $_POST['page'] ) ) : 1;
		$per_page = isset( $_POST['per_page'] ) ? max( 1, min( 50, absint( $_POST['per_page'] ) ) ) : 25;

		if ( ! in_array( $filter, array( 'missing', 'all', 'decorative' ), true ) ) {
			$filter = 'missing';
		}

		$all_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'inherit',
				'posts_per_page' => 500,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$all_ids = is_array( $all_ids ) ? $all_ids : array();

		if ( ! empty( $all_ids ) && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $all_ids );
		}

		$scan_counts = self::get_scan_alt_issue_counts();
		$kpis        = array(
			'total'      => 0,
			'missing'    => 0,
			'decorative' => 0,
			'with_alt'   => 0,
		);
		$matched     = array();

		foreach ( $all_ids as $att_id ) {
			$att_id     = (int) $att_id;
			$alt        = (string) get_post_meta( $att_id, self::ALT_META, true );
			$decorative = ( '1' === (string) get_post_meta( $att_id, self::DECORATIVE_META, true ) );
			$file_path  = (string) get_attached_file( $att_id );
			$file_name  = '' !== $file_path ? basename( $file_path ) : '';
			$title      = (string) get_the_title( $att_id );

			++$kpis['total'];
			if ( $decorative ) {
				++$kpis['decorative'];
			} elseif ( '' === trim( $alt ) ) {
				++$kpis['missing'];
			} else {
				++$kpis['with_alt'];
			}

			if ( 'missing' === $filter && ( $decorative || '' !== trim( $alt ) ) ) {
				continue;
			}
			if ( 'decorative' === $filter && ! $decorative ) {
				continue;
			}

			if ( '' !== $search ) {
				$hay = strtolower( $title . ' ' . $file_name . ' ' . $alt );
				if ( false === strpos( $hay, $search ) ) {
					continue;
				}
			}

			$matched[] = array(
				'id'          => $att_id,
				'title'       => $title,
				'file_name'   => $file_name,
				'alt'         => $alt,
				'decorative'  => $decorative,
				'scan_issues' => ( '' !== $file_name && isset( $scan_counts[ strtolower( $file_name ) ] ) ) ? (int) $scan_counts[ strtolower( $file_name ) ] : 0,
			);
		}

		$total_matched = count( $matched );
		$total_pages   = max( 1, (int) ceil( $total_matched / $per_page ) );
		$page          = min( $page, $total_pages );
		$slice         = array_slice( $matched, ( $page - 1 ) * $per_page, $per_page );
		$items         = array();

		foreach ( $slice as $row ) {
			$post_obj     = get_post( $row['id'] );
			$parent_id    = ( $post_obj && ! empty( $post_obj->post_parent ) ) ? (int) $post_obj->post_parent : 0;
			$thumb_url    = wp_get_attachment_image_url( $row['id'], 'thumbnail' );
			$row['thumb'] = $thumb_url ? (string) $thumb_url : '';
			$row['parent_id']    = $parent_id;
			$row['parent_title'] = $parent_id > 0 ? (string) get_the_title( $parent_id ) : '';
			$row['parent_edit']  = $parent_id > 0 ? (string) get_edit_post_link( $parent_id, 'raw' ) : '';
			$items[]             = $row;
		}

		wp_send_json_success(
			array(
				'kpis'        => $kpis,
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total_matched,
				'total_pages' => $total_pages,
				'can_bulk'    => BarrierLens_License::can_use( 'bulk_alt_editor' ),
			)
		);
	}

	/**
	 * Persist alt text and decorative marker for one attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Raw alt text.
	 * @param bool   $decorative    Whether marked purely decorative.
	 * @return array{ok: bool, alt: string, decorative: bool}
	 */
	public static function save_item_meta( $attachment_id, $alt, $decorative ) {
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id <= 0 ) {
			return array( 'ok' => false, 'alt' => '', 'decorative' => false );
		}
		if ( $decorative ) {
			update_post_meta( $attachment_id, self::ALT_META, '' );
			update_post_meta( $attachment_id, self::DECORATIVE_META, '1' );
			return array( 'ok' => true, 'alt' => '', 'decorative' => true );
		}
		$clean = sanitize_text_field( (string) $alt );
		update_post_meta( $attachment_id, self::ALT_META, $clean );
		delete_post_meta( $attachment_id, self::DECORATIVE_META );
		return array( 'ok' => true, 'alt' => $clean, 'decorative' => false );
	}

	/**
	 * Update matching <img> alt attributes inside HTML using WP_HTML_Tag_Processor.
	 * Preserves Gutenberg block comments and unrelated markup untouched.
	 *
	 * @param string $content       Post HTML content.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           New alt value (empty string for decorative).
	 * @param string $basename      Optional attachment filename fallback match.
	 * @return array{changed: bool, content: string, updated_count: int}
	 */
	public static function replace_img_alt_in_html( $content, $attachment_id, $alt, $basename = '' ) {
		$content       = (string) $content;
		$attachment_id = absint( $attachment_id );
		$alt           = sanitize_text_field( (string) $alt );
		$basename      = strtolower( trim( (string) $basename ) );

		if ( '' === $content || $attachment_id <= 0 ) {
			return array( 'changed' => false, 'content' => $content, 'updated_count' => 0 );
		}

		$class_marker  = 'wp-image-' . $attachment_id;
		$updated_count = 0;

		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $content );
			while ( $tags->next_tag( 'img' ) ) {
				$class_attr = ' ' . (string) $tags->get_attribute( 'class' ) . ' ';
				$src_attr   = (string) $tags->get_attribute( 'src' );
				$src_base   = '' !== $src_attr ? strtolower( basename( (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $src_attr, PHP_URL_PATH ) : parse_url( $src_attr, PHP_URL_PATH ) ) ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

				$matches_class = ( false !== strpos( $class_attr, ' ' . $class_marker . ' ' ) );
				$matches_base  = ( '' !== $basename && '' !== $src_base && $src_base === $basename );
				if ( $matches_class || $matches_base ) {
					$existing = $tags->get_attribute( 'alt' );
					if ( $existing !== $alt ) {
						$tags->set_attribute( 'alt', $alt );
						++$updated_count;
					}
				}
			}
			$new_content = $tags->get_updated_html();
			return array(
				'changed'       => $updated_count > 0 && $new_content !== $content,
				'content'       => $new_content,
				'updated_count' => $updated_count,
			);
		}

		// Safe CLI fallback when WP_HTML_Tag_Processor is absent.
		$new_content = (string) preg_replace_callback(
			'/<img\b([^>]*)>/i',
			static function ( $m ) use ( $class_marker, $basename, $alt, &$updated_count ) {
				$attrs         = $m[1];
				$matches_class = ( 1 === preg_match( '/\bclass\s*=\s*["\'][^"\']*\b' . preg_quote( $class_marker, '/' ) . '\b/i', $attrs ) );
				$matches_base  = ( '' !== $basename && false !== stripos( $attrs, $basename ) );
				if ( ! $matches_class && ! $matches_base ) {
					return $m[0];
				}
				++$updated_count;
				$esc_alt = htmlspecialchars( $alt, ENT_QUOTES, 'UTF-8' );
				if ( 1 === preg_match( '/\balt\s*=\s*["\'][^"\']*["\']/i', $attrs ) ) {
					$attrs = (string) preg_replace( '/\balt\s*=\s*["\'][^"\']*["\']/i', 'alt="' . $esc_alt . '"', $attrs, 1 );
				} else {
					$attrs .= ' alt="' . $esc_alt . '"';
				}
				return '<img' . $attrs . '>';
			},
			$content
		);

		return array(
			'changed'       => $updated_count > 0 && $new_content !== $content,
			'content'       => $new_content,
			'updated_count' => $updated_count,
		);
	}

	/**
	 * Sync updated alt text into the attached parent post (and posts referencing wp-image-{id}).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Updated alt text.
	 * @return int Number of updated posts.
	 */
	public static function sync_attachment_alt_in_posts( $attachment_id, $alt ) {
		$attachment_id = absint( $attachment_id );
		$post_obj      = get_post( $attachment_id );
		$file_path     = (string) get_attached_file( $attachment_id );
		$basename      = '' !== $file_path ? basename( $file_path ) : '';
		$candidate_ids = array();

		if ( $post_obj && ! empty( $post_obj->post_parent ) ) {
			$candidate_ids[] = (int) $post_obj->post_parent;
		}

		// Find published posts/pages referencing wp-image-{id} via lightweight WP_Query search.
		$found = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => array( 'publish', 'draft' ),
				's'              => 'wp-image-' . $attachment_id,
				'posts_per_page' => 25,
				'fields'         => 'ids',
			)
		);
		if ( is_array( $found ) ) {
			foreach ( $found as $fid ) {
				$candidate_ids[] = (int) $fid;
			}
		}

		$candidate_ids = array_values( array_unique( array_filter( $candidate_ids ) ) );
		$updated_posts = 0;

		foreach ( $candidate_ids as $pid ) {
			$p = get_post( $pid );
			if ( ! $p || 'attachment' === $p->post_type ) {
				continue;
			}
			$res = self::replace_img_alt_in_html( (string) $p->post_content, $attachment_id, $alt, $basename );
			if ( ! empty( $res['changed'] ) ) {
				wp_update_post(
					array(
						'ID'           => $pid,
						'post_content' => wp_slash( $res['content'] ),
					)
				);
				++$updated_posts;
			}
		}

		return $updated_posts;
	}

	/**
	 * Save one attachment alt text & decorative flag (Free+).
	 */
	public static function ajax_save_single() {
		check_ajax_referer( BarrierLens_Scanner_Ajax::ADMIN_NONCE_ACTION, 'nonce' );
		self::check_capabilities();

		$att_id     = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;
		$alt        = isset( $_POST['alt'] ) ? sanitize_text_field( wp_unslash( $_POST['alt'] ) ) : '';
		$decorative = ! empty( $_POST['decorative'] );

		$post_obj = get_post( $att_id );
		if ( ! $post_obj || 'attachment' !== $post_obj->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Attachment not found.', 'barrierlens' ) ), 404 );
		}

		$saved = self::save_item_meta( $att_id, $alt, $decorative );
		wp_send_json_success( $saved );
	}

	/**
	 * Bulk-save up to 100 attachments and optionally sync post HTML alt attributes (Solo+).
	 */
	public static function ajax_save_bulk() {
		check_ajax_referer( BarrierLens_Scanner_Ajax::ADMIN_NONCE_ACTION, 'nonce' );
		self::check_capabilities();
		if ( ! BarrierLens_License::can_use( 'bulk_alt_editor' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bulk Alt-Text Editor & post HTML sync require a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$raw_items    = isset( $_POST['items_json'] ) ? wp_unslash( $_POST['items_json'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$decoded      = json_decode( (string) $raw_items, true );
		$sync_content = ! empty( $_POST['sync_post_content'] );

		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'No image rows provided to save.', 'barrierlens' ) ), 400 );
		}

		$saved_count  = 0;
		$synced_posts = 0;

		foreach ( array_slice( $decoded, 0, 100 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$att_id     = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$alt        = isset( $row['alt'] ) ? sanitize_text_field( (string) $row['alt'] ) : '';
			$decorative = ! empty( $row['decorative'] );

			$post_obj = get_post( $att_id );
			if ( ! $post_obj || 'attachment' !== $post_obj->post_type ) {
				continue;
			}

			$res = self::save_item_meta( $att_id, $alt, $decorative );
			if ( $res['ok'] ) {
				++$saved_count;
				if ( $sync_content ) {
					$synced_posts += self::sync_attachment_alt_in_posts( $att_id, $res['alt'] );
				}
			}
		}

		wp_send_json_success(
			array(
				'saved_count'  => $saved_count,
				'synced_posts' => $synced_posts,
			)
		);
	}
}
