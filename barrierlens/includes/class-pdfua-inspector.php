<?php
/**
 * Pure-PHP local PDF/UA structural inspector for BarrierLens (Gate B 20/20 verified).
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_PDFUA_Inspector {

	/**
	 * Static helper returning Gate B native structure report.
	 *
	 * @param string $file_path Absolute path to PDF file.
	 * @return array<string, mixed>
	 */
	public static function inspect_structure( $file_path ) {
		$instance = new self();
		return $instance->inspect( $file_path );
	}

	/**
	 * Inspect a PDF file on disk and return BarrierLens DB/UI normalized audit report.
	 *
	 * @param string $file_path     Absolute path to PDF file.
	 * @param int    $attachment_id Optional WP attachment ID.
	 * @return array<string, mixed>
	 */
	public static function inspect_file( $file_path, $attachment_id = 0 ) {
		$file_name = basename( (string) $file_path );
		$raw       = self::inspect_structure( $file_path );
		return self::map_structure_to_report( $raw, $file_name, (int) $attachment_id );
	}

	/**
	 * Inspect raw PDF bytes via an isolated temp file using the exact Gate B parser path.
	 *
	 * @param string $bytes         Raw PDF bytes.
	 * @param string $file_name     Display filename.
	 * @param int    $attachment_id Optional WP attachment ID.
	 * @param int    $file_size     Optional explicit byte size.
	 * @return array<string, mixed>
	 */
	public static function inspect_bytes( $bytes, $file_name = 'document.pdf', $attachment_id = 0, $file_size = -1 ) {
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return self::build_error_report( $attachment_id, $file_name, 0, 'Invalid PDF byte buffer.' );
		}
		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'barrierlens-pdf-' ) : tempnam( sys_get_temp_dir(), 'blpdf_' );
		if ( false === $tmp ) {
			return self::build_error_report( $attachment_id, $file_name, strlen( $bytes ), 'Could not allocate temp buffer for PDF inspection.' );
		}
		try {
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$report = self::inspect_file( $tmp, $attachment_id );
			$report['file_name'] = $file_name;
			if ( $file_size >= 0 ) {
				$report['file_size'] = (int) $file_size;
			}
			return $report;
		} finally {
			if ( is_file( $tmp ) ) {
				barrierlens_remove_temp_pdf( $tmp );
			}
		}
	}

	/**
	 * Scan a batch of WordPress Media Library PDF attachments (Free: first 10, Solo+: unlimited).
	 *
	 * @param int $offset Zero-based offset into PDF attachment list.
	 * @param int $limit  Batch size.
	 * @return array<string, mixed>
	 */
	public static function scan_media_batch( $offset = 0, $limit = 5 ) {
		$offset     = max( 0, absint( $offset ) );
		$limit      = max( 1, min( 20, absint( $limit ) ) );
		$unlimited  = BarrierLens_License::can_use( 'unlimited_pdfua' );
		$free_limit = defined( 'BARRIERLENS_FREE_PDF_LIMIT' ) ? (int) BARRIERLENS_FREE_PDF_LIMIT : 10;

		$all_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'application/pdf',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$total_pdfs  = is_array( $all_ids ) ? count( $all_ids ) : 0;
		$allowed_max = $unlimited ? $total_pdfs : min( $total_pdfs, $free_limit );
		$capped      = ( ! $unlimited && $total_pdfs > $free_limit );

		$slice   = array_slice( is_array( $all_ids ) ? $all_ids : array(), $offset, max( 0, min( $limit, $allowed_max - $offset ) ) );
		$results = array();

		foreach ( $slice as $att_id ) {
			$path = get_attached_file( (int) $att_id );
			$res  = self::inspect_file( is_string( $path ) ? $path : '', (int) $att_id );
			BarrierLens_DB::upsert_pdf_audit( $res );
			$results[] = $res;
		}

		$next_offset = $offset + count( $slice );

		return array(
			'total_pdfs'  => $total_pdfs,
			'allowed_max' => $allowed_max,
			'offset'      => $offset,
			'next_offset' => $next_offset,
			'done'        => $next_offset >= $allowed_max,
			'capped_free' => $capped,
			'scanned_now' => count( $results ),
			'results'     => $results,
			'summary'     => BarrierLens_DB::get_pdf_summary(),
		);
	}

	/**
	 * Map Gate B structural result into plugin DB/UI schema.
	 *
	 * @param array<string, mixed> $raw           Output from inspect().
	 * @param string               $file_name     Display filename.
	 * @param int                  $attachment_id WP attachment ID.
	 * @return array<string, mixed>
	 */
	private static function map_structure_to_report( $raw, $file_name, $attachment_id ) {
		$sig            = isset( $raw['signals'] ) && is_array( $raw['signals'] ) ? $raw['signals'] : array();
		$classification = isset( $raw['status'] ) ? (string) $raw['status'] : 'unreadable';
		$has_struct     = ! empty( $sig['has_struct_tree_root'] );
		$is_marked      = ! empty( $sig['is_marked'] );
		$lang           = isset( $sig['lang'] ) ? (string) $sig['lang'] : '';
		$title          = isset( $sig['title'] ) ? (string) $sig['title'] : '';
		$disp_doc_title = ! empty( $sig['display_doc_title'] );
		$has_pdfua_id   = isset( $sig['pdfua_part'] ) && null !== $sig['pdfua_part'];
		$is_encrypted   = ! empty( $sig['is_encrypted'] ) || 'encrypted' === $classification;
		$is_scanned     = ( 'scanned_image_only' === $classification );

		$issues = array();
		if ( 'unreadable' === $classification ) {
			$note     = ! empty( $raw['parse_notes'] ) ? implode( ' ', $raw['parse_notes'] ) : 'PDF could not be parsed.';
			$issues[] = self::make_issue( 'pdfua-unreadable', 'serious', $note );
			$status   = 'error';
		} elseif ( $is_encrypted ) {
			$issues[] = self::make_issue( 'pdfua-encrypted', 'serious', 'PDF is encrypted (/Encrypt dictionary present); structural checks cannot run reliably.' );
			$status   = 'encrypted';
		} else {
			if ( $is_scanned ) {
				$issues[] = self::make_issue( 'pdfua-scanned-image-only', 'critical', 'PDF appears to be an image-only scan without selectable text operators.' );
			}
			if ( ! $has_struct ) {
				$issues[] = self::make_issue( 'pdfua-no-struct-tree', 'critical', 'Catalog is missing /StructTreeRoot (untagged PDF).' );
			}
			if ( ! $is_marked ) {
				$issues[] = self::make_issue( 'pdfua-not-marked', 'critical', 'Catalog is missing /MarkInfo << /Marked true >>.' );
			}
			if ( '' === $lang ) {
				$issues[] = self::make_issue( 'pdfua-missing-lang', 'serious', 'Catalog is missing /Lang primary document language.' );
			}
			if ( '' === $title ) {
				$issues[] = self::make_issue( 'pdfua-missing-title', 'serious', 'Document is missing /Title metadata (Info dictionary or XMP dc:title).' );
			}
			if ( ! $disp_doc_title ) {
				$issues[] = self::make_issue( 'pdfua-display-doc-title', 'moderate', 'ViewerPreferences is missing /DisplayDocTitle true.' );
			}
			if ( ! $has_pdfua_id ) {
				$issues[] = self::make_issue( 'pdfua-missing-identifier', 'moderate', 'XMP metadata is missing pdfuaid:part declaration.' );
			}

			if ( empty( $issues ) ) {
				$status = 'pass';
			} elseif ( 'tagged' === $classification ) {
				$status = 'warn';
			} else {
				$status = 'fail';
			}
		}

		return array(
			'attachment_id'     => (int) $attachment_id,
			'file_name'         => $file_name,
			'file_size'         => isset( $raw['file_bytes'] ) ? (int) $raw['file_bytes'] : 0,
			'pdf_version'       => isset( $raw['pdf_version'] ) ? (string) $raw['pdf_version'] : '',
			'classification'    => $classification,
			'status'            => $status,
			'used_objstm'       => ! empty( $raw['used_objstm'] ),
			'objstm_count'      => isset( $raw['objstm_count'] ) ? (int) $raw['objstm_count'] : 0,
			'has_struct_tree'   => $has_struct,
			'is_marked'         => $is_marked,
			'has_lang'          => '' !== $lang,
			'lang_value'        => substr( $lang, 0, 40 ),
			'has_title'         => '' !== $title,
			'title_value'       => substr( $title, 0, 255 ),
			'display_doc_title' => $disp_doc_title,
			'has_pdfua_id'      => $has_pdfua_id,
			'is_scanned'        => $is_scanned,
			'is_encrypted'      => $is_encrypted,
			'missing_signals'   => isset( $raw['missing_signals'] ) ? $raw['missing_signals'] : array(),
			'parse_notes'       => isset( $raw['parse_notes'] ) ? $raw['parse_notes'] : array(),
			'issues'            => $issues,
		);
	}

	/**
	 * Build a standardized PDF/UA issue entry.
	 *
	 * @param string $rule_id Rule ID.
	 * @param string $impact  Severity.
	 * @param string $message Message.
	 * @return array<string, string>
	 */
	private static function make_issue( $rule_id, $impact, $message ) {
		$remediation = BarrierLens_Attribution::get_remediation( $rule_id );
		return array(
			'rule_id'    => $rule_id,
			'wcag_sc'    => $remediation['wcag_sc'],
			'impact'     => $impact,
			'bucket'     => 'pdf_media',
			'message'    => $message,
			'how_to_fix' => $remediation['how_to_fix'],
		);
	}

	/**
	 * Build an error report record.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file_name     Filename.
	 * @param int    $file_size     Size in bytes.
	 * @param string $message       Error message.
	 * @return array<string, mixed>
	 */
	private static function build_error_report( $attachment_id, $file_name, $file_size, $message ) {
		return array(
			'attachment_id'     => (int) $attachment_id,
			'file_name'         => $file_name,
			'file_size'         => (int) $file_size,
			'classification'    => 'unreadable',
			'status'            => 'error',
			'used_objstm'       => false,
			'objstm_count'      => 0,
			'has_struct_tree'   => false,
			'is_marked'         => false,
			'has_lang'          => false,
			'lang_value'        => '',
			'has_title'         => false,
			'title_value'       => '',
			'display_doc_title' => false,
			'has_pdfua_id'      => false,
			'is_scanned'        => false,
			'is_encrypted'      => false,
			'missing_signals'   => array(),
			'parse_notes'       => array( $message ),
			'issues'            => array(
				self::make_issue( 'pdfua-unreadable', 'serious', $message ),
			),
		);
	}


	/** @var int */
	private $max_file_bytes;

	/** @var int */
	private $direct_read_threshold;

	/** @var int */
	private $max_inflate_bytes;

	/** @var int */
	private $max_objstm_count;

	/** @var int */
	private $max_pages_scan;

	/** @var int */
	private $max_prev_depth = 16;

	/** @var string|null */
	private $file_data = null;

	/** @var resource|null */
	private $fh = null;

	/** @var int */
	private $file_size = 0;

	/** @var array<int, array<string, int>> */
	private $xref = array();

	/** @var array<int, array<int, string>> */
	private $objstm_cache = array();

	/** @var array<int, bool> */
	private $objstm_seen = array();

	/** @var array<int, string> */
	private $obj_cache = array();

	/** @var array<int, string> */
	private $parse_notes = array();

	/** @var array<int, string> */
	private $trailers = array();

	/**
	 * @param array<string, int> $options Optional limits.
	 */
	public function __construct( $options = array() ) {
		$this->max_file_bytes        = isset( $options['max_file_bytes'] ) ? (int) $options['max_file_bytes'] : 52428800; // 50 MB
		$this->direct_read_threshold = isset( $options['direct_read_threshold'] ) ? (int) $options['direct_read_threshold'] : 8388608; // 8 MB
		$this->max_inflate_bytes     = isset( $options['max_inflate_bytes'] ) ? (int) $options['max_inflate_bytes'] : 4194304; // 4 MB
		$this->max_objstm_count      = isset( $options['max_objstm_count'] ) ? (int) $options['max_objstm_count'] : 64;
		$this->max_pages_scan        = isset( $options['max_pages_scan'] ) ? (int) $options['max_pages_scan'] : 10;
	}

	/**
	 * Reset per-file parser state.
	 */
	private function reset_state() {
		if ( is_resource( $this->fh ) ) {
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$this->fh           = null;
		$this->file_data    = null;
		$this->file_size    = 0;
		$this->xref         = array();
		$this->objstm_cache = array();
		$this->objstm_seen  = array();
		$this->obj_cache    = array();
		$this->parse_notes  = array();
		$this->trailers     = array();
	}

	/**
	 * Inspect a PDF file on disk and return a structured classification array.
	 *
	 * @param string $path Absolute path to PDF file.
	 * @return array<string, mixed>
	 */
	public function inspect( $path ) {
		$start = microtime( true );
		$this->reset_state();

		$signals = array(
			'has_struct_tree_root' => false,
			'has_mark_info'        => false,
			'is_marked'            => false,
			'mark_info_indirect'   => false,
			'mark_info_suspects'   => false,
			'lang'                 => '',
			'title'                => '',
			'title_source'         => '',
			'display_doc_title'    => false,
			'pdfua_part'           => null,
			'is_encrypted'         => false,
			'pages_inspected'      => 0,
			'image_count'          => 0,
			'text_char_count'      => 0,
			'text_operator_count'  => 0,
		);

		$result = array(
			'status'          => 'unreadable',
			'pdf_version'     => '',
			'file_bytes'      => 0,
			'used_objstm'     => false,
			'objstm_count'    => 0,
			'signals'         => $signals,
			'missing_signals' => array(),
			'parse_notes'     => array(),
			'elapsed_ms'      => 0.0,
		);

		if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			$result['parse_notes'][] = 'File does not exist or is not readable.';
			$result['elapsed_ms']    = round( ( microtime( true ) - $start ) * 1000, 3 );
			return $result;
		}

		clearstatcache( true, $path );
		$size = $this->safe_filesize( $path );
		if ( $size <= 0 ) {
			$result['parse_notes'][] = 'File is empty or size could not be determined.';
			$result['elapsed_ms']    = round( ( microtime( true ) - $start ) * 1000, 3 );
			return $result;
		}

		$result['file_bytes'] = $size;
		$this->file_size      = $size;

		if ( $size > $this->max_file_bytes ) {
			$result['parse_notes'][] = 'File exceeds max_file_bytes cap (' . $this->max_file_bytes . ' bytes).';
			$result['elapsed_ms']    = round( ( microtime( true ) - $start ) * 1000, 3 );
			return $result;
		}

		if ( ! $this->open_source( $path, $size ) ) {
			$result['parse_notes'][] = 'Failed to open PDF source safely.';
			$result['elapsed_ms']    = round( ( microtime( true ) - $start ) * 1000, 3 );
			return $result;
		}

		try {
			$header = $this->read_slice( 0, min( 1024, $size ) );
			if ( ! preg_match( '/%PDF-(\d+\.\d+)/', $header, $hm ) ) {
				$this->parse_notes[] = 'Missing %PDF-X.Y header in first 1024 bytes.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}
			$result['pdf_version'] = $hm[1];

			$startxref = $this->find_startxref();
			if ( null === $startxref || $startxref < 0 || $startxref >= $size ) {
				$this->parse_notes[] = 'Missing or out-of-bounds startxref offset.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}

			$this->parse_xref_chain( $startxref, 0, array() );
			if ( empty( $this->trailers ) ) {
				$this->parse_notes[] = 'Unable to parse any xref table or cross-reference stream trailer.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}

			// Detect /Encrypt across trailer chain before traversing compressed objects.
			foreach ( $this->trailers as $tr_dict ) {
				$tr_map = $this->parse_dict_top_level( $tr_dict );
				if ( isset( $tr_map['Encrypt'] ) && 'null' !== trim( $tr_map['Encrypt'] ) ) {
					$signals['is_encrypted'] = true;
					$this->parse_notes[]     = 'Trailer contains /Encrypt dictionary.';
					return $this->finalize( $result, 'encrypted', $signals, $start );
				}
			}

			// Resolve /Root (/Catalog) and /Info references from trailer chain.
			$root_ref = null;
			$info_ref = null;
			foreach ( $this->trailers as $tr_dict ) {
				$tr_map = $this->parse_dict_top_level( $tr_dict );
				if ( null === $root_ref && isset( $tr_map['Root'] ) ) {
					$root_ref = $this->parse_ref( $tr_map['Root'] );
				}
				if ( null === $info_ref && isset( $tr_map['Info'] ) ) {
					$info_ref = $this->parse_ref( $tr_map['Info'] );
				}
			}

			if ( null === $root_ref ) {
				$this->parse_notes[] = 'Trailer missing /Root catalog reference.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}

			$catalog_raw = $this->get_object_body( $root_ref );
			if ( null === $catalog_raw ) {
				$this->parse_notes[] = 'Unable to locate or decompress /Catalog object ' . $root_ref . '.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}

			$catalog_dict = $this->extract_first_dict( $catalog_raw );
			if ( null === $catalog_dict ) {
				$this->parse_notes[] = '/Catalog object does not contain a valid dictionary.';
				return $this->finalize( $result, 'unreadable', $signals, $start );
			}

			$cat = $this->parse_dict_top_level( $catalog_dict );

			// /StructTreeRoot
			if ( isset( $cat['StructTreeRoot'] ) ) {
				$struct_val = trim( $cat['StructTreeRoot'] );
				if ( 'null' !== $struct_val && '' !== $struct_val ) {
					$struct_raw = $this->resolve_value_to_raw( $struct_val );
					if ( is_string( $struct_raw ) ) {
						$struct_dict = $this->extract_first_dict( $struct_raw );
						if ( null !== $struct_dict ) {
							$sd = $this->parse_dict_top_level( $struct_dict );
							$is_type_ok = isset( $sd['Type'] ) && false !== strpos( $sd['Type'], '/StructTreeRoot' );
							$has_k      = isset( $sd['K'] ) && 'null' !== trim( $sd['K'] );
							if ( $is_type_ok || $has_k ) {
								$signals['has_struct_tree_root'] = true;
							} else {
								$this->parse_notes[] = '/StructTreeRoot dict found without /Type /StructTreeRoot or /K.';
							}
						}
					}
				}
			}

			// /MarkInfo (direct dictionary OR indirect reference, including inside /ObjStm)
			if ( isset( $cat['MarkInfo'] ) ) {
				$mi_val = trim( $cat['MarkInfo'] );
				$mi_ref = $this->parse_ref( $mi_val );
				if ( null !== $mi_ref ) {
					$signals['mark_info_indirect'] = true;
				}
				$mi_raw = $this->resolve_value_to_raw( $mi_val );
				if ( is_string( $mi_raw ) ) {
					$mi_dict = $this->extract_first_dict( $mi_raw );
					if ( null !== $mi_dict ) {
						$signals['has_mark_info'] = true;
						$mi_map                   = $this->parse_dict_top_level( $mi_dict );
						if ( isset( $mi_map['Marked'] ) && 'true' === strtolower( trim( $mi_map['Marked'] ) ) ) {
							$signals['is_marked'] = true;
						} elseif ( isset( $mi_map['Marked'] ) && 'false' === strtolower( trim( $mi_map['Marked'] ) ) ) {
							$this->parse_notes[] = '/MarkInfo /Marked is false.';
						}
						if ( isset( $mi_map['Suspects'] ) && 'true' === strtolower( trim( $mi_map['Suspects'] ) ) ) {
							$signals['mark_info_suspects'] = true;
							$this->parse_notes[]           = '/MarkInfo /Suspects is true.';
						}
					}
				}
			}

			// /Lang
			if ( isset( $cat['Lang'] ) ) {
				$lang_raw = $this->resolve_value_to_raw( $cat['Lang'] );
				if ( is_string( $lang_raw ) ) {
					$signals['lang'] = trim( $this->decode_pdf_string( $lang_raw ) );
				}
			}

			// /ViewerPreferences -> /DisplayDocTitle
			if ( isset( $cat['ViewerPreferences'] ) ) {
				$vp_raw = $this->resolve_value_to_raw( $cat['ViewerPreferences'] );
				if ( is_string( $vp_raw ) ) {
					$vp_dict = $this->extract_first_dict( $vp_raw );
					if ( null !== $vp_dict ) {
						$vp_map = $this->parse_dict_top_level( $vp_dict );
						if ( isset( $vp_map['DisplayDocTitle'] ) && 'true' === strtolower( trim( $vp_map['DisplayDocTitle'] ) ) ) {
							$signals['display_doc_title'] = true;
						}
					}
				}
			}

			// /Info -> /Title
			if ( null !== $info_ref ) {
				$info_raw = $this->get_object_body( $info_ref );
				if ( is_string( $info_raw ) ) {
					$info_dict = $this->extract_first_dict( $info_raw );
					if ( null !== $info_dict ) {
						$info_map = $this->parse_dict_top_level( $info_dict );
						if ( isset( $info_map['Title'] ) ) {
							$title_raw = $this->resolve_value_to_raw( $info_map['Title'] );
							if ( is_string( $title_raw ) ) {
								$decoded_title = trim( $this->decode_pdf_string( $title_raw ) );
								if ( '' !== $decoded_title ) {
									$signals['title']        = $decoded_title;
									$signals['title_source'] = 'info';
								}
							}
						}
					}
				}
			}

			// /Metadata XMP stream (pdfuaid:part and fallback dc:title)
			if ( isset( $cat['Metadata'] ) ) {
				$meta_ref = $this->parse_ref( $cat['Metadata'] );
				if ( null !== $meta_ref ) {
					$xmp_data = $this->get_decoded_stream_by_obj( $meta_ref );
					if ( is_string( $xmp_data ) && '' !== $xmp_data ) {
						if ( preg_match( '/<pdfuaid:part>\s*(\d+)\s*<\/pdfuaid:part>/i', $xmp_data, $pm ) ) {
							$signals['pdfua_part'] = (int) $pm[1];
						} elseif ( preg_match( '/pdfuaid:part\s*=\s*["\'](\d+)["\']/i', $xmp_data, $pm2 ) ) {
							$signals['pdfua_part'] = (int) $pm2[1];
						}
						if ( '' === $signals['title'] ) {
							$xmp_title = $this->extract_xmp_dc_title( $xmp_data );
							if ( '' !== $xmp_title ) {
								$signals['title']        = $xmp_title;
								$signals['title_source'] = 'xmp';
							}
						}
					}
				}
			}

			$result['used_objstm']  = count( $this->objstm_seen ) > 0;
			$result['objstm_count'] = count( $this->objstm_seen );

			// Classification for tagged / partially_tagged PDFs.
			if ( $signals['has_struct_tree_root'] && $signals['is_marked'] ) {
				$missing = array();
				if ( '' === $signals['lang'] ) {
					$missing[] = 'lang';
				}
				if ( '' === $signals['title'] ) {
					$missing[] = 'title';
				}
				$result['missing_signals'] = $missing;
				$status                    = empty( $missing ) ? 'tagged' : 'partially_tagged';
				return $this->finalize( $result, $status, $signals, $start );
			}

			// Not fully tagged: inspect pages for text operators vs image XObjects / inline images.
			if ( isset( $cat['Pages'] ) ) {
				$pages_ref = $this->parse_ref( $cat['Pages'] );
				if ( null !== $pages_ref ) {
					$this->inspect_pages_tree( $pages_ref, array(), $signals, array() );
				}
			}

			$missing = array();
			if ( ! $signals['has_struct_tree_root'] ) {
				$missing[] = 'struct_tree_root';
			}
			if ( ! $signals['is_marked'] ) {
				$missing[] = 'marked';
			}
			if ( '' === $signals['lang'] ) {
				$missing[] = 'lang';
			}
			if ( '' === $signals['title'] ) {
				$missing[] = 'title';
			}
			$result['missing_signals'] = $missing;

			if ( $signals['text_char_count'] > 0 ) {
				$status = 'untagged_text';
			} elseif ( $signals['image_count'] > 0 ) {
				$status = 'scanned_image_only';
			} else {
				$status              = 'untagged_text';
				$this->parse_notes[] = 'No text characters or image objects detected in inspected pages.';
			}

			return $this->finalize( $result, $status, $signals, $start );
		} finally {
			$this->reset_state();
		}
	}

	/**
	 * Assemble final response array.
	 *
	 * @param array<string, mixed> $result  Result buffer.
	 * @param string               $status  Final status.
	 * @param array<string, mixed> $signals Extracted signals.
	 * @param float                $start   Start microtime.
	 * @return array<string, mixed>
	 */
	private function finalize( $result, $status, $signals, $start ) {
		$result['status']      = $status;
		$result['signals']     = $signals;
		$result['parse_notes'] = array_values( array_unique( array_merge( $result['parse_notes'], $this->parse_notes ) ) );
		$result['elapsed_ms']  = round( ( microtime( true ) - $start ) * 1000, 3 );
		return $result;
	}

	/**
	 * Safe filesize wrapper suppressing warnings.
	 *
	 * @param string $path File path.
	 * @return int
	 */
	private function safe_filesize( $path ) {
		$size = 0;
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			 function () { return true; } );
		try {
			$fs = filesize( $path );
			if ( false !== $fs ) {
				$size = (int) $fs;
			}
		} finally {
			restore_error_handler();
		}
		return $size;
	}

	/**
	 * Open source either in-memory (<= threshold) or stream handle (> threshold).
	 *
	 * @param string $path File path.
	 * @param int    $size File size.
	 * @return bool
	 */
	private function open_source( $path, $size ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			 function () { return true; } );
		try {
			if ( $size <= $this->direct_read_threshold ) {
				$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false === $data ) {
					return false;
				}
				$this->file_data = $data;
				return true;
			}
			$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $fh ) {
				return false;
			}
			$this->fh = $fh;
			return true;
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Read bounded byte slice from file.
	 *
	 * @param int $offset Start byte offset.
	 * @param int $length Length to read.
	 * @return string
	 */
	private function read_slice( $offset, $length ) {
		if ( $offset < 0 || $length <= 0 || $offset >= $this->file_size ) {
			return '';
		}
		$actual_len = min( $length, $this->file_size - $offset );
		if ( null !== $this->file_data ) {
			return substr( $this->file_data, $offset, $actual_len );
		}
		if ( is_resource( $this->fh ) ) {
			set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			 function () { return true; } );
			try {
				fseek( $this->fh, $offset, SEEK_SET );
				$buf = fread( $this->fh, $actual_len ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				return ( false === $buf ) ? '' : $buf;
			} finally {
				restore_error_handler();
			}
		}
		return '';
	}

	/**
	 * Find the last startxref offset inside the tail 64 KB window.
	 *
	 * @return int|null
	 */
	private function find_startxref() {
		$window = min( 65536, $this->file_size );
		$tail   = $this->read_slice( $this->file_size - $window, $window );
		if ( preg_match_all( '/startxref\s+(\d+)\s*%%EOF/s', $tail, $matches ) && ! empty( $matches[1] ) ) {
			return (int) end( $matches[1] );
		}
		if ( preg_match_all( '/startxref\s+(\d+)/s', $tail, $matches2 ) && ! empty( $matches2[1] ) ) {
			return (int) end( $matches2[1] );
		}
		return null;
	}

	/**
	 * Parse classic xref tables, hybrid /XRefStm, and PDF 1.5+ /Type /XRef streams along /Prev chain.
	 *
	 * @param int             $offset  Byte offset of xref table or stream object.
	 * @param int             $depth   Current recursion depth.
	 * @param array<int,bool> $visited Seen offsets for cycle protection.
	 */
	private function parse_xref_chain( $offset, $depth, $visited ) {
		if ( $depth >= $this->max_prev_depth || isset( $visited[ $offset ] ) || $offset < 0 || $offset >= $this->file_size ) {
			return;
		}
		$visited[ $offset ] = true;

		$probe = $this->read_slice( $offset, 64 );
		$trim  = ltrim( $probe );

		if ( 0 === strpos( $trim, 'xref' ) ) {
			$trailer_dict = $this->parse_classic_xref( $offset );
			if ( null !== $trailer_dict ) {
				$this->trailers[] = $trailer_dict;
				$tr_map           = $this->parse_dict_top_level( $trailer_dict );
				// Hybrid-reference PDF 1.5 support: /XRefStm points to compressed object xref stream.
				if ( isset( $tr_map['XRefStm'] ) && ctype_digit( trim( $tr_map['XRefStm'] ) ) ) {
					$this->parse_xref_stream( (int) trim( $tr_map['XRefStm'] ), false );
				}
				if ( isset( $tr_map['Prev'] ) && ctype_digit( trim( $tr_map['Prev'] ) ) ) {
					$this->parse_xref_chain( (int) trim( $tr_map['Prev'] ), $depth + 1, $visited );
				}
			}
			return;
		}

		$trailer_dict = $this->parse_xref_stream( $offset, true );
		if ( null !== $trailer_dict ) {
			$tr_map = $this->parse_dict_top_level( $trailer_dict );
			if ( isset( $tr_map['Prev'] ) && ctype_digit( trim( $tr_map['Prev'] ) ) ) {
				$this->parse_xref_chain( (int) trim( $tr_map['Prev'] ), $depth + 1, $visited );
			}
		}
	}

	/**
	 * Parse a classic ASCII xref table starting at $offset and return trailer dictionary string.
	 *
	 * @param int $offset File byte offset.
	 * @return string|null
	 */
	private function parse_classic_xref( $offset ) {
		// Read in bounded window; classic xref tables for typical PDFs are well under 2 MB.
		$chunk = $this->read_slice( $offset, min( 2097152, $this->file_size - $offset ) );
		$pos   = strpos( $chunk, 'xref' );
		if ( false === $pos ) {
			return null;
		}
		$trailer_pos = strpos( $chunk, 'trailer', $pos );
		if ( false === $trailer_pos ) {
			return null;
		}

		$table = substr( $chunk, $pos + 4, $trailer_pos - ( $pos + 4 ) );
		$lines = preg_split( '/\r\n|\r|\n/', trim( $table ) );
		if ( ! is_array( $lines ) ) {
			return null;
		}

		$idx   = 0;
		$total = count( $lines );
		while ( $idx < $total ) {
			$line = trim( $lines[ $idx ] );
			$idx++;
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^(\d+)\s+(\d+)$/', $line, $hdr ) ) {
				continue;
			}
			$start_obj = (int) $hdr[1];
			$count     = (int) $hdr[2];
			for ( $i = 0; $i < $count && $idx < $total; $i++ ) {
				$entry = trim( $lines[ $idx ] );
				$idx++;
				if ( preg_match( '/^(\d{10})\s+(\d{5})\s+([nf])/', $entry, $em ) ) {
					$obj_num = $start_obj + $i;
					if ( 'n' === $em[3] && ! isset( $this->xref[ $obj_num ] ) ) {
						$this->xref[ $obj_num ] = array(
							'type'   => 1,
							'offset' => (int) $em[1],
							'gen'    => (int) $em[2],
						);
					}
				}
			}
		}

		$trailer_tail = substr( $chunk, $trailer_pos + 7 );
		return $this->extract_first_dict( $trailer_tail );
	}

	/**
	 * Parse a PDF 1.5+ Cross-Reference Stream (/Type /XRef) at byte $offset.
	 *
	 * @param int  $offset         Byte offset of XRef stream object.
	 * @param bool $append_trailer Whether to record dict in $this->trailers.
	 * @return string|null
	 */
	private function parse_xref_stream( $offset, $append_trailer ) {
		$obj_slice = $this->read_slice( $offset, min( 1048576, $this->file_size - $offset ) );
		if ( ! preg_match( '/^\s*\d+\s+\d+\s+obj\b/', $obj_slice ) ) {
			return null;
		}
		$dict_str = $this->extract_first_dict( $obj_slice );
		if ( null === $dict_str ) {
			return null;
		}
		$dict = $this->parse_dict_top_level( $dict_str );
		if ( ! isset( $dict['Type'] ) || false === strpos( $dict['Type'], '/XRef' ) ) {
			return null;
		}
		if ( $append_trailer ) {
			$this->trailers[] = $dict_str;
		}

		// Record /Encrypt immediately without failing if stream decode fails.
		if ( ! isset( $dict['W'] ) ) {
			return $dict_str;
		}
		$w_vals = $this->parse_int_array( $dict['W'] );
		if ( count( $w_vals ) < 3 ) {
			return $dict_str;
		}
		$w0 = (int) $w_vals[0];
		$w1 = (int) $w_vals[1];
		$w2 = (int) $w_vals[2];
		$entry_len = $w0 + $w1 + $w2;
		if ( $entry_len <= 0 ) {
			return $dict_str;
		}

		$raw_stream = $this->extract_stream_bytes_from_raw( $obj_slice, $dict );
		if ( null === $raw_stream ) {
			$this->parse_notes[] = 'Failed to extract /XRef stream bytes at offset ' . $offset . '.';
			return $dict_str;
		}
		$decoded = $this->decode_stream( $raw_stream, $dict );
		if ( null === $decoded ) {
			$this->parse_notes[] = 'Failed to decompress /XRef stream at offset ' . $offset . '.';
			return $dict_str;
		}

		$size = isset( $dict['Size'] ) ? (int) trim( $dict['Size'] ) : 0;
		$index_pairs = array();
		if ( isset( $dict['Index'] ) ) {
			$idx_vals = $this->parse_int_array( $dict['Index'] );
			for ( $i = 0; $i + 1 < count( $idx_vals ); $i += 2 ) {
				$index_pairs[] = array( (int) $idx_vals[ $i ], (int) $idx_vals[ $i + 1 ] );
			}
		} else {
			$index_pairs[] = array( 0, $size );
		}

		$pos     = 0;
		$dec_len = strlen( $decoded );
		foreach ( $index_pairs as $pair ) {
			$first = $pair[0];
			$count = $pair[1];
			for ( $i = 0; $i < $count; $i++ ) {
				if ( $pos + $entry_len > $dec_len ) {
					break 2;
				}
				$type = ( $w0 > 0 ) ? $this->read_uint_be( $decoded, $pos, $w0 ) : 1;
				$f1   = ( $w1 > 0 ) ? $this->read_uint_be( $decoded, $pos + $w0, $w1 ) : 0;
				$f2   = ( $w2 > 0 ) ? $this->read_uint_be( $decoded, $pos + $w0 + $w1, $w2 ) : 0;
				$pos += $entry_len;

				$obj_num = $first + $i;
				if ( isset( $this->xref[ $obj_num ] ) ) {
					continue;
				}
				if ( 1 === $type ) {
					$this->xref[ $obj_num ] = array(
						'type'   => 1,
						'offset' => $f1,
						'gen'    => $f2,
					);
				} elseif ( 2 === $type ) {
					$this->xref[ $obj_num ] = array(
						'type'     => 2,
						'objstm'   => $f1,
						'index'    => $f2,
					);
				}
			}
		}

		return $dict_str;
	}

	/**
	 * Convert big-endian unsigned integer slice.
	 *
	 * @param string $buf    Binary string.
	 * @param int    $offset Start offset.
	 * @param int    $len    Byte width.
	 * @return int
	 */
	private function read_uint_be( $buf, $offset, $len ) {
		$val = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$val = ( $val << 8 ) | ord( $buf[ $offset + $i ] );
		}
		return $val;
	}

	/**
	 * Read raw indirect object body (everything between "N G obj" and "endobj") for uncompressed object $obj_num.
	 *
	 * @param int $obj_num Object number.
	 * @return string|null
	 */
	private function read_uncompressed_object_raw( $obj_num ) {
		if ( ! isset( $this->xref[ $obj_num ] ) || 1 !== $this->xref[ $obj_num ]['type'] ) {
			return null;
		}
		$offset = $this->xref[ $obj_num ]['offset'];
		if ( $offset < 0 || $offset >= $this->file_size ) {
			return null;
		}

		// Read in expanding chunks up to max_inflate_bytes + 256 KB if endobj isn't found immediately.
		$max_read   = min( $this->file_size - $offset, $this->max_inflate_bytes + 262144 );
		$chunk_size = min( 65536, $max_read );
		$data       = '';
		while ( $chunk_size > 0 && $chunk_size <= $max_read ) {
			$data = $this->read_slice( $offset, $chunk_size );
			$end  = $this->find_endobj_outside_stream( $data );
			if ( null !== $end ) {
				$data = substr( $data, 0, $end );
				break;
			}
			if ( $chunk_size === $max_read ) {
				break;
			}
			$chunk_size = min( $chunk_size * 4, $max_read );
		}

		if ( ! preg_match( '/^\s*' . $obj_num . '\s+\d+\s+obj\b\s*/', $data, $m ) ) {
			return null;
		}
		return substr( $data, strlen( $m[0] ) );
	}

	/**
	 * Locate endobj marker skipping over stream...endstream bodies.
	 *
	 * @param string $data Raw object slice.
	 * @return int|null
	 */
	private function find_endobj_outside_stream( $data ) {
		$stream_pos = strpos( $data, 'stream' );
		$endobj_pos = strpos( $data, 'endobj' );
		if ( false === $endobj_pos ) {
			return null;
		}
		if ( false !== $stream_pos && $stream_pos < $endobj_pos ) {
			$endstream_pos = strpos( $data, 'endstream', $stream_pos + 6 );
			if ( false === $endstream_pos ) {
				return null;
			}
			$after_endobj = strpos( $data, 'endobj', $endstream_pos + 9 );
			return ( false === $after_endobj ) ? null : $after_endobj;
		}
		return $endobj_pos;
	}

	/**
	 * Load and cache objects inside an /ObjStm compressed object stream, resolving /Extends chains.
	 *
	 * @param int             $objstm_num Object number of the /ObjStm.
	 * @param array<int,bool> $stack      Recursion cycle guard.
	 * @return array<int,string>
	 */
	private function load_objstm( $objstm_num, $stack = array() ) {
		if ( isset( $this->objstm_cache[ $objstm_num ] ) ) {
			return $this->objstm_cache[ $objstm_num ];
		}
		if ( isset( $stack[ $objstm_num ] ) ) {
			$this->parse_notes[] = 'Cycle detected in /ObjStm /Extends chain at object ' . $objstm_num . '.';
			return array();
		}
		if ( count( $this->objstm_seen ) >= $this->max_objstm_count ) {
			$this->parse_notes[] = 'Reached max_objstm_count cap (' . $this->max_objstm_count . ').';
			return array();
		}

		$stack[ $objstm_num ]             = true;
		$this->objstm_seen[ $objstm_num ] = true;
		$map                              = array();

		$raw = $this->read_uncompressed_object_raw( $objstm_num );
		if ( null === $raw ) {
			$this->parse_notes[] = 'Missing /ObjStm object ' . $objstm_num . '.';
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}
		$dict_str = $this->extract_first_dict( $raw );
		if ( null === $dict_str ) {
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}
		$dict = $this->parse_dict_top_level( $dict_str );

		// Resolve /Extends parent first so child entries override parent entries if duplicated.
		if ( isset( $dict['Extends'] ) ) {
			$ext_ref = $this->parse_ref( $dict['Extends'] );
			if ( null !== $ext_ref ) {
				$parent_map = $this->load_objstm( $ext_ref, $stack );
				foreach ( $parent_map as $p_num => $p_body ) {
					$map[ $p_num ] = $p_body;
				}
			}
		}

		$n     = isset( $dict['N'] ) ? (int) trim( $dict['N'] ) : 0;
		$first = isset( $dict['First'] ) ? (int) trim( $dict['First'] ) : -1;
		if ( $n <= 0 || $first < 0 ) {
			$this->parse_notes[] = 'Invalid /N or /First in /ObjStm ' . $objstm_num . '.';
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}

		$stream_bytes = $this->extract_stream_bytes_from_raw( $raw, $dict );
		if ( null === $stream_bytes ) {
			$this->parse_notes[] = 'Missing stream bytes in /ObjStm ' . $objstm_num . '.';
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}
		$decoded = $this->decode_stream( $stream_bytes, $dict );
		if ( null === $decoded || $first > strlen( $decoded ) ) {
			$this->parse_notes[] = 'Corrupt or truncated /ObjStm stream in object ' . $objstm_num . '.';
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}

		$header_part = substr( $decoded, 0, $first );
		$tokens      = preg_split( '/\s+/', trim( $header_part ) );
		if ( ! is_array( $tokens ) || count( $tokens ) < $n * 2 ) {
			$this->parse_notes[] = 'Incomplete index header in /ObjStm ' . $objstm_num . '.';
			$this->objstm_cache[ $objstm_num ] = $map;
			return $map;
		}

		$pairs = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$o_num = (int) $tokens[ $i * 2 ];
			$o_off = (int) $tokens[ $i * 2 + 1 ];
			$pairs[] = array( $o_num, $o_off );
		}

		$dec_len = strlen( $decoded );
		for ( $i = 0; $i < count( $pairs ); $i++ ) {
			$o_num = $pairs[ $i ][0];
			$start = $first + $pairs[ $i ][1];
			$end   = ( $i + 1 < count( $pairs ) ) ? ( $first + $pairs[ $i + 1 ][1] ) : $dec_len;
			if ( $start >= $first && $end >= $start && $end <= $dec_len ) {
				$map[ $o_num ] = trim( substr( $decoded, $start, $end - $start ) );
			}
		}

		$this->objstm_cache[ $objstm_num ] = $map;
		return $map;
	}

	/**
	 * Fetch object body by object number (supports both uncompressed type-1 and /ObjStm type-2).
	 *
	 * @param int $obj_num Object number.
	 * @return string|null
	 */
	private function get_object_body( $obj_num ) {
		if ( isset( $this->obj_cache[ $obj_num ] ) ) {
			return $this->obj_cache[ $obj_num ];
		}
		if ( ! isset( $this->xref[ $obj_num ] ) ) {
			return null;
		}
		$entry = $this->xref[ $obj_num ];
		$body  = null;
		if ( 1 === $entry['type'] ) {
			$body = $this->read_uncompressed_object_raw( $obj_num );
		} elseif ( 2 === $entry['type'] ) {
			$map = $this->load_objstm( $entry['objstm'] );
			if ( isset( $map[ $obj_num ] ) ) {
				$body = $map[ $obj_num ];
			}
		}
		if ( null !== $body ) {
			$this->obj_cache[ $obj_num ] = $body;
		}
		return $body;
	}

	/**
	 * Return raw bytes of a decoded stream object.
	 *
	 * @param int $obj_num Stream object number.
	 * @return string|null
	 */
	private function get_decoded_stream_by_obj( $obj_num ) {
		$raw = $this->read_uncompressed_object_raw( $obj_num );
		if ( null === $raw ) {
			return null;
		}
		$dict_str = $this->extract_first_dict( $raw );
		if ( null === $dict_str ) {
			return null;
		}
		$dict         = $this->parse_dict_top_level( $dict_str );
		$stream_bytes = $this->extract_stream_bytes_from_raw( $raw, $dict );
		if ( null === $stream_bytes ) {
			return null;
		}
		return $this->decode_stream( $stream_bytes, $dict );
	}

	/**
	 * Extract raw bytes between "stream" EOL and "endstream".
	 *
	 * @param string               $raw  Raw object text.
	 * @param array<string,string> $dict Parsed object dictionary.
	 * @return string|null
	 */
	private function extract_stream_bytes_from_raw( $raw, $dict ) {
		$s_pos = strpos( $raw, 'stream' );
		if ( false === $s_pos ) {
			return null;
		}
		$data_start = $s_pos + 6;
		if ( substr( $raw, $data_start, 2 ) === "\r\n" ) {
			$data_start += 2;
		} elseif ( substr( $raw, $data_start, 1 ) === "\n" || substr( $raw, $data_start, 1 ) === "\r" ) {
			$data_start += 1;
		} else {
			return null;
		}

		// Try declared /Length first when available.
		$len = null;
		if ( isset( $dict['Length'] ) ) {
			$l_raw = trim( $dict['Length'] );
			if ( ctype_digit( $l_raw ) ) {
				$len = (int) $l_raw;
			} else {
				$l_ref = $this->parse_ref( $l_raw );
				if ( null !== $l_ref ) {
					$l_body = $this->get_object_body( $l_ref );
					if ( is_string( $l_body ) && ctype_digit( trim( $l_body ) ) ) {
						$len = (int) trim( $l_body );
					}
				}
			}
		}

		if ( null !== $len && $len >= 0 && $data_start + $len <= strlen( $raw ) ) {
			$tail = ltrim( substr( $raw, $data_start + $len, 16 ) );
			if ( 0 === strpos( $tail, 'endstream' ) ) {
				return substr( $raw, $data_start, $len );
			}
		}

		// Fallback: locate endstream marker and trim single trailing EOL.
		$e_pos = strpos( $raw, 'endstream', $data_start );
		if ( false === $e_pos ) {
			return null;
		}
		$bytes = substr( $raw, $data_start, $e_pos - $data_start );
		if ( substr( $bytes, -2 ) === "\r\n" ) {
			$bytes = substr( $bytes, 0, -2 );
		} elseif ( substr( $bytes, -1 ) === "\n" || substr( $bytes, -1 ) === "\r" ) {
			$bytes = substr( $bytes, 0, -1 );
		}
		return $bytes;
	}

	/**
	 * Decode PDF stream according to /Filter and /DecodeParms (supports FlateDecode + PNG/TIFF predictors).
	 *
	 * @param string               $bytes Raw stream bytes.
	 * @param array<string,string> $dict  Stream dictionary.
	 * @return string|null
	 */
	private function decode_stream( $bytes, $dict ) {
		if ( ! isset( $dict['Filter'] ) ) {
			return $bytes;
		}
		$filter_val = trim( $dict['Filter'] );
		$filters    = array();
		if ( 0 === strpos( $filter_val, '[' ) ) {
			if ( preg_match_all( '/\/([A-Za-z0-9]+)/', $filter_val, $fm ) ) {
				$filters = $fm[1];
			}
		} elseif ( preg_match( '/\/([A-Za-z0-9]+)/', $filter_val, $fm2 ) ) {
			$filters[] = $fm2[1];
		}

		$data = $bytes;
		foreach ( $filters as $filter ) {
			if ( 'FlateDecode' === $filter || 'Fl' === $filter ) {
				$inflated = $this->safe_inflate( $data );
				if ( null === $inflated ) {
					return null;
				}
				$data = $inflated;
			} elseif ( 'ASCIIHexDecode' === $filter ) {
				$hex  = preg_replace( '/[^0-9A-Fa-f]/', '', $data );
				$data = ( '' === $hex ) ? '' : pack( 'H*', ( 1 === strlen( $hex ) % 2 ) ? $hex . '0' : $hex );
			} else {
				$this->parse_notes[] = 'Unsupported stream filter: /' . $filter;
				return null;
			}
		}

		if ( isset( $dict['DecodeParms'] ) ) {
			$dp_raw  = $this->resolve_value_to_raw( $dict['DecodeParms'] );
			$dp_dict = is_string( $dp_raw ) ? $this->extract_first_dict( $dp_raw ) : null;
			if ( null !== $dp_dict ) {
				$dp        = $this->parse_dict_top_level( $dp_dict );
				$predictor = isset( $dp['Predictor'] ) ? (int) trim( $dp['Predictor'] ) : 1;
				$columns   = isset( $dp['Columns'] ) ? (int) trim( $dp['Columns'] ) : 1;
				$colors    = isset( $dp['Colors'] ) ? (int) trim( $dp['Colors'] ) : 1;
				$bpc       = isset( $dp['BitsPerComponent'] ) ? (int) trim( $dp['BitsPerComponent'] ) : 8;
				if ( $predictor >= 10 ) {
					$data = $this->apply_png_unfilter( $data, $columns, $colors, $bpc );
				} elseif ( 2 === $predictor ) {
					$data = $this->apply_tiff_unfilter( $data, $columns, $colors, $bpc );
				}
			}
		}

		return $data;
	}

	/**
	 * Safely inflate zlib/deflate/gzip payload with zero PHP warnings and bounded max size.
	 *
	 * @param string $data Compressed bytes.
	 * @return string|null
	 */
	private function safe_inflate( $data ) {
		if ( '' === $data || ! function_exists( 'gzuncompress' ) ) {
			return null;
		}
		$max = $this->max_inflate_bytes;
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			 function () { return true; } );
		try {
			$out = gzuncompress( $data, $max );
			if ( is_string( $out ) ) {
				return $out;
			}
			$out = gzinflate( $data, $max );
			if ( is_string( $out ) ) {
				return $out;
			}
			if ( strlen( $data ) >= 2 && "\x1f\x8b" === substr( $data, 0, 2 ) && function_exists( 'gzdecode' ) ) {
				$out = gzdecode( $data, $max );
				if ( is_string( $out ) ) {
					return $out;
				}
			}
		} finally {
			restore_error_handler();
		}
		return null;
	}

	/**
	 * Reverse PNG Predictor (10-15) row filtering.
	 *
	 * @param string $data    Filtered bytes.
	 * @param int    $columns Columns count.
	 * @param int    $colors  Color components.
	 * @param int    $bpc     Bits per component.
	 * @return string|null
	 */
	private function apply_png_unfilter( $data, $columns, $colors, $bpc ) {
		$bpp      = max( 1, (int) ceil( ( $colors * $bpc ) / 8 ) );
		$row_len  = max( 1, (int) ceil( ( $columns * $colors * $bpc ) / 8 ) );
		$stride   = $row_len + 1;
		$data_len = strlen( $data );
		if ( $stride <= 1 || $data_len < $stride ) {
			return $data;
		}

		$out  = '';
		$prev = array_fill( 0, $row_len, 0 );
		$rows = (int) floor( $data_len / $stride );

		for ( $r = 0; $r < $rows; $r++ ) {
			$base   = $r * $stride;
			$filter = ord( $data[ $base ] );
			$cur    = array_fill( 0, $row_len, 0 );
			for ( $i = 0; $i < $row_len; $i++ ) {
				$raw  = ord( $data[ $base + 1 + $i ] );
				$left = ( $i >= $bpp ) ? $cur[ $i - $bpp ] : 0;
				$up   = $prev[ $i ];
				$ul   = ( $i >= $bpp ) ? $prev[ $i - $bpp ] : 0;

				if ( 0 === $filter ) {
					$val = $raw;
				} elseif ( 1 === $filter ) {
					$val = $raw + $left;
				} elseif ( 2 === $filter ) {
					$val = $raw + $up;
				} elseif ( 3 === $filter ) {
					$val = $raw + (int) floor( ( $left + $up ) / 2 );
				} elseif ( 4 === $filter ) {
					$val = $raw + $this->paeth_predictor( $left, $up, $ul );
				} else {
					$val = $raw;
				}
				$cur[ $i ] = $val & 0xFF;
			}
			$row_str = '';
			for ( $i = 0; $i < $row_len; $i++ ) {
				$row_str .= chr( $cur[ $i ] );
			}
			$out .= $row_str;
			$prev = $cur;
		}
		return $out;
	}

	/**
	 * Paeth predictor helper for PNG filter 4.
	 *
	 * @param int $a Left byte.
	 * @param int $b Up byte.
	 * @param int $c Upper-left byte.
	 * @return int
	 */
	private function paeth_predictor( $a, $b, $c ) {
		$p  = $a + $b - $c;
		$pa = abs( $p - $a );
		$pb = abs( $p - $b );
		$pc = abs( $p - $c );
		if ( $pa <= $pb && $pa <= $pc ) {
			return $a;
		}
		if ( $pb <= $pc ) {
			return $b;
		}
		return $c;
	}

	/**
	 * Reverse TIFF Predictor 2 (horizontal differencing, 8-bit).
	 *
	 * @param string $data    Filtered bytes.
	 * @param int    $columns Columns count.
	 * @param int    $colors  Color components.
	 * @param int    $bpc     Bits per component.
	 * @return string
	 */
	private function apply_tiff_unfilter( $data, $columns, $colors, $bpc ) {
		if ( 8 !== $bpc ) {
			return $data;
		}
		$row_len = max( 1, $columns * $colors );
		$len     = strlen( $data );
		$out     = $data;
		for ( $base = 0; $base < $len; $base += $row_len ) {
			$limit = min( $len, $base + $row_len );
			for ( $i = $base + $colors; $i < $limit; $i++ ) {
				$out[ $i ] = chr( ( ord( $out[ $i ] ) + ord( $out[ $i - $colors ] ) ) & 0xFF );
			}
		}
		return $out;
	}

	/**
	 * Walk /Pages tree up to max_pages_scan pages, inheriting /Resources and scanning content streams.
	 *
	 * @param int                  $node_ref            Pages/Page object ref.
	 * @param array<string,string> $inherited_resources Inherited /Resources dict map.
	 * @param array<string,mixed>  $signals             Mutable signals accumulator.
	 * @param array<int,bool>      $visited             Cycle protection.
	 */
	private function inspect_pages_tree( $node_ref, $inherited_resources, &$signals, $visited ) {
		if ( $signals['pages_inspected'] >= $this->max_pages_scan || isset( $visited[ $node_ref ] ) ) {
			return;
		}
		$visited[ $node_ref ] = true;

		$raw = $this->get_object_body( $node_ref );
		if ( ! is_string( $raw ) ) {
			return;
		}
		$dict_str = $this->extract_first_dict( $raw );
		if ( null === $dict_str ) {
			return;
		}
		$node = $this->parse_dict_top_level( $dict_str );

		$resources = $inherited_resources;
		if ( isset( $node['Resources'] ) ) {
			$res_raw  = $this->resolve_value_to_raw( $node['Resources'] );
			$res_dict = is_string( $res_raw ) ? $this->extract_first_dict( $res_raw ) : null;
			if ( null !== $res_dict ) {
				$res_map = $this->parse_dict_top_level( $res_dict );
				foreach ( $res_map as $rk => $rv ) {
					$resources[ $rk ] = $rv;
				}
			}
		}

		$type = isset( $node['Type'] ) ? trim( $node['Type'] ) : '';
		if ( false !== strpos( $type, '/Pages' ) && isset( $node['Kids'] ) ) {
			$kids_raw = $this->resolve_value_to_raw( $node['Kids'] );
			if ( is_string( $kids_raw ) && preg_match_all( '/(\d+)\s+\d+\s+R/', $kids_raw, $km ) ) {
				foreach ( $km[1] as $kid_str ) {
					$this->inspect_pages_tree( (int) $kid_str, $resources, $signals, $visited );
					if ( $signals['pages_inspected'] >= $this->max_pages_scan ) {
						break;
					}
				}
			}
			return;
		}

		if ( false !== strpos( $type, '/Page' ) ) {
			$signals['pages_inspected']++;

			// Identify /Image XObjects available on this page.
			$image_xobjects = array();
			if ( isset( $resources['XObject'] ) ) {
				$xo_raw  = $this->resolve_value_to_raw( $resources['XObject'] );
				$xo_dict = is_string( $xo_raw ) ? $this->extract_first_dict( $xo_raw ) : null;
				if ( null !== $xo_dict ) {
					$xo_map = $this->parse_dict_top_level( $xo_dict );
					foreach ( $xo_map as $name => $xo_val ) {
						$xo_obj_raw  = $this->resolve_value_to_raw( $xo_val );
						$xo_obj_dict = is_string( $xo_obj_raw ) ? $this->extract_first_dict( $xo_obj_raw ) : null;
						if ( null !== $xo_obj_dict ) {
							$xo_obj_map = $this->parse_dict_top_level( $xo_obj_dict );
							if ( isset( $xo_obj_map['Subtype'] ) && false !== strpos( $xo_obj_map['Subtype'], '/Image' ) ) {
								$image_xobjects[ $name ] = true;
							}
						}
					}
				}
			}

			// Collect /Contents streams (single indirect ref OR array of indirect refs).
			$content_refs = array();
			if ( isset( $node['Contents'] ) ) {
				$c_val = trim( $node['Contents'] );
				if ( 0 === strpos( $c_val, '[' ) ) {
					if ( preg_match_all( '/(\d+)\s+\d+\s+R/', $c_val, $cm ) ) {
						foreach ( $cm[1] as $c_num ) {
							$content_refs[] = (int) $c_num;
						}
					}
				} else {
					$single_ref = $this->parse_ref( $c_val );
					if ( null !== $single_ref ) {
						$content_refs[] = $single_ref;
					} else {
						$arr_raw = $this->resolve_value_to_raw( $c_val );
						if ( is_string( $arr_raw ) && preg_match_all( '/(\d+)\s+\d+\s+R/', $arr_raw, $cm2 ) ) {
							foreach ( $cm2[1] as $c_num2 ) {
								$content_refs[] = (int) $c_num2;
							}
						}
					}
				}
			}

			$page_images_drawn = 0;
			foreach ( $content_refs as $c_ref ) {
				$decoded_content = $this->get_decoded_stream_by_obj( $c_ref );
				if ( ! is_string( $decoded_content ) || '' === $decoded_content ) {
					continue;
				}
				$stats = $this->scan_content_stream( $decoded_content, $image_xobjects );
				$signals['text_char_count']     += $stats['text_chars'];
				$signals['text_operator_count'] += $stats['text_ops'];
				$page_images_drawn              += $stats['images'];
			}

			if ( $page_images_drawn > 0 ) {
				$signals['image_count'] += $page_images_drawn;
			} elseif ( count( $image_xobjects ) > 0 ) {
				// Fallback if resource dict declared /Image XObjects even with minimal content stream.
				$signals['image_count'] += count( $image_xobjects );
			}
		}
	}

	/**
	 * Count non-whitespace text characters drawn inside BT..ET, XObject image Do ops, and inline BI..ID..EI images.
	 *
	 * @param string            $content        Decoded content stream.
	 * @param array<string,bool> $image_xobjects Map of XObject names whose Subtype is /Image.
	 * @return array<string,int>
	 */
	private function scan_content_stream( $content, $image_xobjects ) {
		$text_chars = 0;
		$text_ops   = 0;
		$images     = 0;

		// Count inline images (BI ... ID ... EI) outside strings.
		if ( preg_match_all( '/(?:^|\s)BI\s+.*?\sID[\s\x00-\xff]*?\sEI(?:\s|$)/s', $content, $bi_matches ) ) {
			$images += count( $bi_matches[0] );
		}

		// Count /Name Do operations referencing known /Image XObjects.
		if ( ! empty( $image_xobjects ) && preg_match_all( '/\/([A-Za-z0-9_.+-]+)\s+Do\b/', $content, $do_matches ) ) {
			foreach ( $do_matches[1] as $xo_name ) {
				if ( isset( $image_xobjects[ $xo_name ] ) ) {
					$images++;
				}
			}
		}

		// Extract BT ... ET blocks and inspect Tj / TJ / ' / " text showing operators.
		if ( preg_match_all( '/\bBT\b(.*?)\bET\b/s', $content, $bt_blocks ) ) {
			foreach ( $bt_blocks[1] as $block ) {
				// Literal string followed by Tj, ', or "
				if ( preg_match_all( '/\(((?:\\\\.|[^\\\\()])*)\)\s*(Tj|\'|")/', $block, $lm ) ) {
					foreach ( $lm[1] as $lit ) {
						$decoded = $this->unescape_pdf_literal( $lit );
						$trimmed = preg_replace( '/\s+/u', '', $decoded );
						if ( null === $trimmed ) {
							$trimmed = preg_replace( '/\s+/', '', $decoded );
						}
						if ( '' !== $trimmed ) {
							$text_chars += strlen( $trimmed );
							$text_ops++;
						}
					}
				}
				// Hex string followed by Tj, ', or "
				if ( preg_match_all( '/<([0-9A-Fa-f\s]+)>\s*(Tj|\'|")/', $block, $hm ) ) {
					foreach ( $hm[1] as $hex ) {
						$decoded = $this->decode_pdf_hex_string( $hex );
						$trimmed = preg_replace( '/\s+/', '', $decoded );
						if ( '' !== $trimmed ) {
							$text_chars += strlen( $trimmed );
							$text_ops++;
						}
					}
				}
				// Array followed by TJ
				if ( preg_match_all( '/\[(.*?)\]\s*TJ/s', $block, $tm ) ) {
					foreach ( $tm[1] as $arr ) {
						$piece_text = '';
						if ( preg_match_all( '/\(((?:\\\\.|[^\\\\()])*)\)/', $arr, $al ) ) {
							foreach ( $al[1] as $lit ) {
								$piece_text .= $this->unescape_pdf_literal( $lit );
							}
						}
						if ( preg_match_all( '/<([0-9A-Fa-f\s]+)>/', $arr, $ah ) ) {
							foreach ( $ah[1] as $hex ) {
								$piece_text .= $this->decode_pdf_hex_string( $hex );
							}
						}
						$trimmed = preg_replace( '/\s+/', '', $piece_text );
						if ( '' !== $trimmed ) {
							$text_chars += strlen( $trimmed );
							$text_ops++;
						}
					}
				}
			}
		}

		return array(
			'text_chars' => $text_chars,
			'text_ops'   => $text_ops,
			'images'     => $images,
		);
	}

	/**
	 * Extract dc:title from XMP metadata XML.
	 *
	 * @param string $xmp Raw XMP XML string.
	 * @return string
	 */
	private function extract_xmp_dc_title( $xmp ) {
		if ( preg_match( '/<dc:title[^>]*>(.*?)<\/dc:title>/is', $xmp, $tm ) ) {
			if ( preg_match( '/<rdf:li[^>]*>(.*?)<\/rdf:li>/is', $tm[1], $lm ) ) {
				return trim( html_entity_decode( preg_replace( '/<[^>]*>/', '', $lm[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
			}
			return trim( html_entity_decode( preg_replace( '/<[^>]*>/', '', $tm[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
		}
		return '';
	}

	/**
	 * Resolve either an indirect ref ("N G R") or return the inline value as-is.
	 *
	 * @param string $value Raw PDF value string.
	 * @return string|null
	 */
	private function resolve_value_to_raw( $value ) {
		$ref = $this->parse_ref( $value );
		if ( null !== $ref ) {
			return $this->get_object_body( $ref );
		}
		return $value;
	}

	/**
	 * Parse indirect object reference "N G R".
	 *
	 * @param string $value PDF token.
	 * @return int|null
	 */
	private function parse_ref( $value ) {
		if ( preg_match( '/^\s*(\d+)\s+\d+\s+R\s*$/', $value, $m ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/**
	 * Parse integer array "[1 2 3]".
	 *
	 * @param string $value PDF array token.
	 * @return array<int,int>
	 */
	private function parse_int_array( $value ) {
		$out = array();
		if ( preg_match_all( '/-?\d+/', $value, $m ) ) {
			foreach ( $m[0] as $num ) {
				$out[] = (int) $num;
			}
		}
		return $out;
	}

	/**
	 * Extract the first balanced top-level << ... >> dictionary content (excluding outer delimiters).
	 * Properly skips literal strings (...), hex strings <...>, and % comments.
	 *
	 * @param string $data Raw PDF snippet.
	 * @return string|null
	 */
	private function extract_first_dict( $data ) {
		$len   = strlen( $data );
		$start = -1;
		$depth = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch   = $data[ $i ];
			$next = ( $i + 1 < $len ) ? $data[ $i + 1 ] : '';

			if ( '%' === $ch ) {
				while ( $i < $len && "\n" !== $data[ $i ] && "\r" !== $data[ $i ] ) {
					$i++;
				}
				continue;
			}
			if ( $depth > 0 && '(' === $ch ) {
				$i = $this->skip_literal_string( $data, $i );
				continue;
			}
			if ( '<' === $ch && '<' === $next ) {
				if ( 0 === $depth ) {
					$start = $i + 2;
				}
				$depth++;
				$i++;
				continue;
			}
			if ( '>' === $ch && '>' === $next && $depth > 0 ) {
				$depth--;
				if ( 0 === $depth ) {
					return substr( $data, $start, $i - $start );
				}
				$i++;
				continue;
			}
		}
		return null;
	}

	/**
	 * Advance index past balanced PDF literal string (...) starting at '('.
	 *
	 * @param string $data  Input string.
	 * @param int    $start Index of opening '('.
	 * @return int Index of closing ')'.
	 */
	private function skip_literal_string( $data, $start ) {
		$len   = strlen( $data );
		$depth = 1;
		$i     = $start + 1;
		while ( $i < $len && $depth > 0 ) {
			$ch = $data[ $i ];
			if ( '\\' === $ch ) {
				$i += 2;
				continue;
			}
			if ( '(' === $ch ) {
				$depth++;
			} elseif ( ')' === $ch ) {
				$depth--;
				if ( 0 === $depth ) {
					return $i;
				}
			}
			$i++;
		}
		return $len - 1;
	}

	/**
	 * Parse top-level key => raw_value entries from inner dictionary text.
	 *
	 * @param string $dict_str Inner contents of << ... >>.
	 * @return array<string,string>
	 */
	private function parse_dict_top_level( $dict_str ) {
		$map = array();
		$len = strlen( $dict_str );
		$i   = 0;

		while ( $i < $len ) {
			$i = $this->skip_ws_and_comments( $dict_str, $i );
			if ( $i >= $len ) {
				break;
			}
			if ( '/' !== $dict_str[ $i ] ) {
				$i++;
				continue;
			}

			// Read key name.
			$key_start = $i + 1;
			$i         = $key_start;
			while ( $i < $len && false === strpos( " \t\r\n\f\x00/<>[]()", $dict_str[ $i ] ) ) {
				$i++;
			}
			$key = substr( $dict_str, $key_start, $i - $key_start );
			$i   = $this->skip_ws_and_comments( $dict_str, $i );
			if ( '' === $key || $i >= $len ) {
				break;
			}

			$val_start = $i;
			$ch        = $dict_str[ $i ];
			$next      = ( $i + 1 < $len ) ? $dict_str[ $i + 1 ] : '';

			if ( '<' === $ch && '<' === $next ) {
				$d = 0;
				while ( $i < $len ) {
					if ( '(' === $dict_str[ $i ] ) {
						$i = $this->skip_literal_string( $dict_str, $i ) + 1;
						continue;
					}
					if ( $i + 1 < $len && '<' === $dict_str[ $i ] && '<' === $dict_str[ $i + 1 ] ) {
						$d++;
						$i += 2;
						continue;
					}
					if ( $i + 1 < $len && '>' === $dict_str[ $i ] && '>' === $dict_str[ $i + 1 ] ) {
						$d--;
						$i += 2;
						if ( 0 === $d ) {
							break;
						}
						continue;
					}
					$i++;
				}
			} elseif ( '[' === $ch ) {
				$d = 0;
				while ( $i < $len ) {
					if ( '(' === $dict_str[ $i ] ) {
						$i = $this->skip_literal_string( $dict_str, $i ) + 1;
						continue;
					}
					if ( '[' === $dict_str[ $i ] ) {
						$d++;
					} elseif ( ']' === $dict_str[ $i ] ) {
						$d--;
						if ( 0 === $d ) {
							$i++;
							break;
						}
					}
					$i++;
				}
			} elseif ( '(' === $ch ) {
				$i = $this->skip_literal_string( $dict_str, $i ) + 1;
			} elseif ( '<' === $ch ) {
				$close = strpos( $dict_str, '>', $i + 1 );
				$i     = ( false === $close ) ? $len : ( $close + 1 );
			} elseif ( '/' === $ch ) {
				// PDF Name value (e.g., /XRef, /StructTreeRoot, /FlateDecode).
				$i++;
				while ( $i < $len && false === strpos( " \t\r\n\f\x00/<>[]()", $dict_str[ $i ] ) ) {
					$i++;
				}
			} else {
				// Read atom, possibly followed by "G R" indirect reference.
				while ( $i < $len && false === strpos( " \t\r\n\f\x00/<>[]()", $dict_str[ $i ] ) ) {
					$i++;
				}
				$first_tok = substr( $dict_str, $val_start, $i - $val_start );
				if ( ctype_digit( $first_tok ) ) {
					$save_i = $i;
					$j      = $this->skip_ws_and_comments( $dict_str, $i );
					$g_st   = $j;
					while ( $j < $len && ctype_digit( $dict_str[ $j ] ) ) {
						$j++;
					}
					if ( $j > $g_st ) {
						$k = $this->skip_ws_and_comments( $dict_str, $j );
						if ( $k < $len && 'R' === $dict_str[ $k ] && ( $k + 1 >= $len || false !== strpos( " \t\r\n\f\x00/<>[]()", $dict_str[ $k + 1 ] ) ) ) {
							$i = $k + 1;
						} else {
							$i = $save_i;
						}
					}
				}
			}

			$map[ $key ] = trim( substr( $dict_str, $val_start, $i - $val_start ) );
		}

		return $map;
	}

	/**
	 * Skip PDF whitespace and % comments.
	 *
	 * @param string $s Input string.
	 * @param int    $i Start index.
	 * @return int
	 */
	private function skip_ws_and_comments( $s, $i ) {
		$len = strlen( $s );
		while ( $i < $len ) {
			$c = $s[ $i ];
			if ( false !== strpos( " \t\r\n\f\x00", $c ) ) {
				$i++;
				continue;
			}
			if ( '%' === $c ) {
				while ( $i < $len && "\n" !== $s[ $i ] && "\r" !== $s[ $i ] ) {
					$i++;
				}
				continue;
			}
			break;
		}
		return $i;
	}

	/**
	 * Decode a PDF string value (literal (...) or hex <...>, with UTF-16BE BOM conversion).
	 *
	 * @param string $raw Raw PDF token.
	 * @return string
	 */
	private function decode_pdf_string( $raw ) {
		$t = trim( $raw );
		if ( '' === $t ) {
			return '';
		}
		$bytes = '';
		if ( '(' === $t[0] ) {
			$end   = $this->skip_literal_string( $t, 0 );
			$inner = substr( $t, 1, max( 0, $end - 1 ) );
			$bytes = $this->unescape_pdf_literal( $inner );
		} elseif ( '<' === $t[0] && ( strlen( $t ) < 2 || '<' !== $t[1] ) ) {
			$end   = strpos( $t, '>', 1 );
			$inner = ( false === $end ) ? substr( $t, 1 ) : substr( $t, 1, $end - 1 );
			$bytes = $this->decode_pdf_hex_string( $inner );
		} else {
			return '';
		}

		// UTF-16BE BOM -> UTF-8.
		if ( strlen( $bytes ) >= 2 && "\xFE\xFF" === substr( $bytes, 0, 2 ) ) {
			$utf16 = substr( $bytes, 2 );
			if ( function_exists( 'mb_convert_encoding' ) ) {
				return (string) mb_convert_encoding( $utf16, 'UTF-8', 'UTF-16BE' );
			}
			if ( function_exists( 'iconv' ) ) {
				$conv = iconv( 'UTF-16BE', 'UTF-8//IGNORE', $utf16 );
				return ( false === $conv ) ? '' : $conv;
			}
		}
		return $bytes;
	}

	/**
	 * Unescape PDF literal string contents.
	 *
	 * @param string $s Inner literal string without surrounding parentheses.
	 * @return string
	 */
	private function unescape_pdf_literal( $s ) {
		$out = '';
		$len = strlen( $s );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( '\\' !== $c ) {
				$out .= $c;
				continue;
			}
			if ( $i + 1 >= $len ) {
				break;
			}
			$i++;
			$n = $s[ $i ];
			if ( 'n' === $n ) {
				$out .= "\n";
			} elseif ( 'r' === $n ) {
				$out .= "\r";
			} elseif ( 't' === $n ) {
				$out .= "\t";
			} elseif ( 'b' === $n ) {
				$out .= "\x08";
			} elseif ( 'f' === $n ) {
				$out .= "\x0C";
			} elseif ( "\n" === $n ) {
				// Line continuation.
			} elseif ( "\r" === $n ) {
				if ( $i + 1 < $len && "\n" === $s[ $i + 1 ] ) {
					$i++;
				}
			} elseif ( $n >= '0' && $n <= '7' ) {
				$oct = $n;
				for ( $k = 0; $k < 2 && $i + 1 < $len && $s[ $i + 1 ] >= '0' && $s[ $i + 1 ] <= '7'; $k++ ) {
					$i++;
					$oct .= $s[ $i ];
				}
				$out .= chr( octdec( $oct ) & 0xFF );
			} else {
				$out .= $n;
			}
		}
		return $out;
	}

	/**
	 * Decode PDF hex string content to raw bytes.
	 *
	 * @param string $hex Hex digits (may contain whitespace).
	 * @return string
	 */
	private function decode_pdf_hex_string( $hex ) {
		$clean = preg_replace( '/[^0-9A-Fa-f]/', '', $hex );
		if ( null === $clean || '' === $clean ) {
			return '';
		}
		if ( 1 === ( strlen( $clean ) % 2 ) ) {
			$clean .= '0';
		}
		return (string) pack( 'H*', $clean );
	}
}

/**
 * Remove temporary file safely in both WordPress and CLI test environments.
 *
 * @param string $path Temp file path.
 */
function barrierlens_remove_temp_pdf( $path ) {
	if ( function_exists( 'wp_delete_file' ) ) {
		wp_delete_file( $path );
		return;
	}
	if ( is_file( $path ) ) {
		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
}
