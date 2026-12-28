<?php
/**
 * Zero-dependency pure-PHP multi-sheet OOXML (.xlsx) workbook writer using ZipArchive.
 *
 * Uses inlineStr cells with formula-injection neutralization via
 * BarrierLens_Reports::sanitize_csv_cell() on every cell.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Xlsx_Writer {

	/**
	 * Escape XML text and strip control characters illegal in XML 1.0.
	 *
	 * @param string $value Raw cell text.
	 * @return string
	 */
	private static function xml_escape( $value ) {
		$clean = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value );
		return htmlspecialchars( $clean, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Convert 1-based column index to Excel column letter(s) (1 -> A, 27 -> AA).
	 *
	 * @param int $col 1-based column number.
	 * @return string
	 */
	private static function col_letter( $col ) {
		$str = '';
		while ( $col > 0 ) {
			$mod = ( $col - 1 ) % 26;
			$str = chr( 65 + $mod ) . $str;
			$col = (int) floor( ( $col - 1 ) / 26 );
		}
		return $str;
	}

	/**
	 * Sanitize worksheet tab name (<= 31 chars, no forbidden Excel characters).
	 *
	 * @param string $name Sheet name.
	 * @param int    $idx  Fallback index.
	 * @return string
	 */
	private static function clean_sheet_name( $name, $idx ) {
		$clean = trim( (string) preg_replace( '/[:\\\\\/?*\[\]]/', '-', (string) $name ) );
		if ( '' === $clean ) {
			$clean = 'Sheet' . $idx;
		}
		return substr( $clean, 0, 31 );
	}

	/**
	 * Build sheet XML payload using inlineStr cells with formula neutralization.
	 *
	 * @param array $rows List of rows (each an indexed array of scalars).
	 * @return string
	 */
	private static function build_sheet_xml( $rows ) {
		$xml  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

		$r_num = 1;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$xml  .= '<row r="' . $r_num . '">';
			$c_num = 1;
			foreach ( $row as $val ) {
				$ref      = self::col_letter( $c_num ) . $r_num;
				$style_id = ( 1 === $r_num ) ? ' s="1"' : '';
				if ( is_int( $val ) || is_float( $val ) ) {
					$xml .= '<c r="' . $ref . '"' . $style_id . '><v>' . (string) $val . '</v></c>';
				} else {
					$safe = BarrierLens_Reports::sanitize_csv_cell( $val );
					$xml .= '<c r="' . $ref . '"' . $style_id . ' t="inlineStr"><is><t xml:space="preserve">' . self::xml_escape( $safe ) . '</t></is></c>';
				}
				++$c_num;
			}
			$xml .= '</row>';
			++$r_num;
		}

		$xml .= '</sheetData></worksheet>';
		return $xml;
	}

	/**
	 * Write a multi-sheet .xlsx archive to $target_path.
	 *
	 * @param array  $sheets      Associative array: sheet name => array of rows.
	 * @param string $target_path Destination file path.
	 * @return bool True on success.
	 */
	public static function write_to_path( $sheets, $target_path ) {
		if ( ! class_exists( 'ZipArchive' ) || ! is_array( $sheets ) || empty( $sheets ) ) {
			return false;
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $target_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return false;
		}

		$sheet_names = array();
		$sheet_idx   = 1;
		foreach ( $sheets as $raw_name => $rows ) {
			$sheet_names[ $sheet_idx ] = self::clean_sheet_name( $raw_name, $sheet_idx );
			$zip->addFromString( 'xl/worksheets/sheet' . $sheet_idx . '.xml', self::build_sheet_xml( $rows ) );
			++$sheet_idx;
		}

		// [Content_Types].xml
		$ct  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$ct .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
		$ct .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
		$ct .= '<Default Extension="xml" ContentType="application/xml"/>';
		$ct .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
		$ct .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
		foreach ( array_keys( $sheet_names ) as $i ) {
			$ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}
		$ct .= '</Types>';
		$zip->addFromString( '[Content_Types].xml', $ct );

		// _rels/.rels
		$rels  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$rels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
		$rels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
		$rels .= '</Relationships>';
		$zip->addFromString( '_rels/.rels', $rels );

		// xl/workbook.xml & xl/_rels/workbook.xml.rels
		$wb     = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$wb    .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
		$wbrels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$wbrels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
		foreach ( $sheet_names as $i => $sname ) {
			$wb     .= '<sheet name="' . self::xml_escape( $sname ) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
			$wbrels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
		}
		$styles_rid = count( $sheet_names ) + 1;
		$wbrels    .= '<Relationship Id="rId' . $styles_rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
		$wb        .= '</sheets></workbook>';
		$wbrels    .= '</Relationships>';
		$zip->addFromString( 'xl/workbook.xml', $wb );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $wbrels );

		// Minimal xl/styles.xml (index 0 = regular, index 1 = bold header).
		$styles  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$styles .= '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
		$styles .= '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>';
		$styles .= '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>';
		$styles .= '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>';
		$styles .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
		$styles .= '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>';
		$styles .= '</styleSheet>';
		$zip->addFromString( 'xl/styles.xml', $styles );

		return $zip->close();
	}

	/**
	 * Build a temporary .xlsx file using wp_tempnam() and return its path.
	 * Caller is responsible for deleting it via wp_delete_file().
	 *
	 * @param array $sheets Associative sheet name => rows array.
	 * @return string|false Temp file path or false on error.
	 */
	public static function build_temp_file( $sheets ) {
		if ( function_exists( 'wp_tempnam' ) ) {
			$tmp = wp_tempnam( 'barrierlens-report.xlsx' );
		} else {
			$tmp = tempnam( sys_get_temp_dir(), 'blxlsx_' );
		}
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return false;
		}
		if ( ! self::write_to_path( $sheets, $tmp ) ) {
			self::cleanup_temp_file( $tmp );
			return false;
		}
		return $tmp;
	}

	/**
	 * Delete temporary .xlsx file cleanly using wp_delete_file() when available.
	 *
	 * @param string $path Temp file path.
	 */
	public static function cleanup_temp_file( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $path );
		} elseif ( is_file( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- CLI fallback when wp_delete_file is unavailable.
		}
	}
}
