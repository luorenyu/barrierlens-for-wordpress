<?php
/**
 * Honest static HTML accessibility regression checker (used by WP-Cron digest
 * and Gutenberg/Classic fallback checks).
 *
 * Clearly labeled: "Static HTML check (does not compute live CSS contrast or JS states)".
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Static_Scanner {

	const DISCLAIMER_LABEL = 'Static HTML check (does not compute live CSS contrast or JS states)';

	/**
	 * Analyze an HTML string or fragment for common static accessibility regressions.
	 *
	 * @param string $html             HTML document or fragment.
	 * @param string $page_url         Source page URL.
	 * @param bool   $is_full_document True to inspect <html> and <title>.
	 * @param int    $post_id          Optional WP post ID.
	 * @return array Normalized issues enriched with 4-bucket attribution & remediation.
	 */
	public static function analyze_html( $html, $page_url = '', $is_full_document = true, $post_id = 0 ) {
		if ( ! is_string( $html ) || '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return array();
		}

		$prev_errors = libxml_use_internal_errors( true );
		$doc         = new DOMDocument();
		$flags       = LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR;
		$wrapped     = '<?xml encoding="utf-8" ?>' . ( $is_full_document ? $html : '<html><body>' . $html . '</body></html>' );

		$doc->loadHTML( $wrapped, $flags );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev_errors );

		$xpath  = new DOMXPath( $doc );
		$issues = array();

		// 1. Missing <html lang> and <title> for full documents.
		if ( $is_full_document ) {
			$html_nodes = $xpath->query( '//html' );
			$has_lang   = false;
			if ( $html_nodes && $html_nodes->length > 0 ) {
				$lang_attr = trim( (string) $html_nodes->item( 0 )->getAttribute( 'lang' ) );
				$has_lang  = '' !== $lang_attr;
			}
			if ( ! $has_lang ) {
				$issues[] = self::build_issue( $page_url, $post_id, 'html-has-lang', 'serious', 'html', '<html>', 'Document <html> element is missing a non-empty lang attribute.' );
			}

			$title_nodes = $xpath->query( '//head/title' );
			$title_text  = ( $title_nodes && $title_nodes->length > 0 ) ? trim( (string) $title_nodes->item( 0 )->textContent ) : '';
			if ( '' === $title_text ) {
				$issues[] = self::build_issue( $page_url, $post_id, 'document-title', 'serious', 'head > title', '<title></title>', 'Document is missing a non-empty <title> element.' );
			}
		}

		// 2. <img> missing alt attribute (decorative alt="" is explicitly allowed).
		$imgs = $xpath->query( '//img' );
		if ( $imgs ) {
			foreach ( $imgs as $idx => $img ) {
				if ( ! $img->hasAttribute( 'alt' ) ) {
					$selector = self::node_selector( $img, $idx );
					$snippet  = self::node_snippet( $doc, $img );
					$issues[] = self::build_issue( $page_url, $post_id, 'image-alt', 'critical', $selector, $snippet, 'Image element is missing an alt attribute.' );
				}
			}
		}

		// 3. Empty <a> links with no text, aria-label, aria-labelledby, or image alt.
		$links = $xpath->query( '//a[@href]' );
		if ( $links ) {
			foreach ( $links as $idx => $link ) {
				if ( ! self::has_accessible_name( $link, $xpath ) ) {
					$selector = self::node_selector( $link, $idx );
					$snippet  = self::node_snippet( $doc, $link );
					$issues[] = self::build_issue( $page_url, $post_id, 'link-name', 'serious', $selector, $snippet, 'Link has no discernible text or accessible name.' );
				}
			}
		}

		// 4. Empty <button> and <input type="button|submit|reset">.
		$buttons = $xpath->query( '//button | //input[@type="button" or @type="submit" or @type="reset"]' );
		if ( $buttons ) {
			foreach ( $buttons as $idx => $btn ) {
				$tag = strtolower( $btn->tagName );
				if ( 'input' === $tag ) {
					$val = trim( (string) $btn->getAttribute( 'value' ) );
					$ok  = '' !== $val || '' !== trim( (string) $btn->getAttribute( 'aria-label' ) ) || '' !== trim( (string) $btn->getAttribute( 'aria-labelledby' ) );
				} else {
					$ok = self::has_accessible_name( $btn, $xpath );
				}
				if ( ! $ok ) {
					$selector = self::node_selector( $btn, $idx );
					$snippet  = self::node_snippet( $doc, $btn );
					$issues[] = self::build_issue( $page_url, $post_id, 'button-name', 'critical', $selector, $snippet, 'Button has no accessible name.' );
				}
			}
		}

		// 5. Unlabeled form controls (<input>, <select>, <textarea>).
		$labels_for = array();
		$label_list = $xpath->query( '//label[@for]' );
		if ( $label_list ) {
			foreach ( $label_list as $lbl ) {
				$for = trim( (string) $lbl->getAttribute( 'for' ) );
				if ( '' !== $for ) {
					$labels_for[ $for ] = true;
				}
			}
		}

		$controls = $xpath->query( '//input | //select | //textarea' );
		if ( $controls ) {
			foreach ( $controls as $idx => $ctrl ) {
				$tag  = strtolower( $ctrl->tagName );
				$type = strtolower( trim( (string) $ctrl->getAttribute( 'type' ) ) );
				if ( 'input' === $tag && in_array( $type, array( 'hidden', 'submit', 'reset', 'button', 'image' ), true ) ) {
					continue;
				}

				$id          = trim( (string) $ctrl->getAttribute( 'id' ) );
				$has_for     = '' !== $id && isset( $labels_for[ $id ] );
				$has_aria    = '' !== trim( (string) $ctrl->getAttribute( 'aria-label' ) ) || '' !== trim( (string) $ctrl->getAttribute( 'aria-labelledby' ) );
				$has_title   = '' !== trim( (string) $ctrl->getAttribute( 'title' ) );
				$has_wrapped = self::is_wrapped_by_label( $ctrl );

				if ( ! $has_for && ! $has_aria && ! $has_title && ! $has_wrapped ) {
					$selector = self::node_selector( $ctrl, $idx );
					$snippet  = self::node_snippet( $doc, $ctrl );
					$issues[] = self::build_issue( $page_url, $post_id, 'label', 'critical', $selector, $snippet, 'Form control is missing an associated label.' );
				}
			}
		}

		// 6. Skipped heading levels.
		$headings   = $xpath->query( '//h1 | //h2 | //h3 | //h4 | //h5 | //h6' );
		$prev_level = 0;
		if ( $headings ) {
			foreach ( $headings as $idx => $h ) {
				$level = (int) substr( $h->tagName, 1 );
				if ( $prev_level > 0 && $level > ( $prev_level + 1 ) ) {
					$selector = self::node_selector( $h, $idx );
					$snippet  = self::node_snippet( $doc, $h );
					$issues[] = self::build_issue(
						$page_url,
						$post_id,
						'heading-order',
						'moderate',
						$selector,
						$snippet,
						sprintf( 'Heading jumps from H%d to H%d.', $prev_level, $level )
					);
				}
				$prev_level = $level;
			}
		}

		// 7. <iframe> missing title.
		$iframes = $xpath->query( '//iframe' );
		if ( $iframes ) {
			foreach ( $iframes as $idx => $iframe ) {
				$title = trim( (string) $iframe->getAttribute( 'title' ) );
				$aria  = trim( (string) $iframe->getAttribute( 'aria-label' ) );
				if ( '' === $title && '' === $aria ) {
					$selector = self::node_selector( $iframe, $idx );
					$snippet  = self::node_snippet( $doc, $iframe );
					$issues[] = self::build_issue( $page_url, $post_id, 'frame-title', 'serious', $selector, $snippet, 'Embedded iframe is missing a title attribute.' );
				}
			}
		}

		return $issues;
	}

	/**
	 * Diff two static issue snapshots using issue fingerprints.
	 *
	 * @param array $prev_issues Previous snapshot issues.
	 * @param array $curr_issues Current snapshot issues.
	 * @return array{added_count: int, resolved_count: int, net_delta: int, new_issues: array, resolved_issues: array}
	 */
	public static function diff_snapshots( $prev_issues, $curr_issues ) {
		$prev_map = array();
		$curr_map = array();

		foreach ( (array) $prev_issues as $item ) {
			if ( is_array( $item ) && ! empty( $item['fingerprint'] ) ) {
				$prev_map[ $item['fingerprint'] ] = $item;
			}
		}
		foreach ( (array) $curr_issues as $item ) {
			if ( is_array( $item ) && ! empty( $item['fingerprint'] ) ) {
				$curr_map[ $item['fingerprint'] ] = $item;
			}
		}

		$new_issues      = array();
		$resolved_issues = array();

		foreach ( $curr_map as $fp => $item ) {
			if ( ! isset( $prev_map[ $fp ] ) ) {
				$new_issues[] = $item;
			}
		}
		foreach ( $prev_map as $fp => $item ) {
			if ( ! isset( $curr_map[ $fp ] ) ) {
				$resolved_issues[] = $item;
			}
		}

		$added    = count( $new_issues );
		$resolved = count( $resolved_issues );

		return array(
			'added_count'     => $added,
			'resolved_count'  => $resolved,
			'net_delta'       => $added - $resolved,
			'new_issues'      => $new_issues,
			'resolved_issues' => $resolved_issues,
		);
	}

	/**
	 * Build a normalized, attributed static issue entry.
	 *
	 * @param string $page_url Page URL.
	 * @param int    $post_id  Post ID.
	 * @param string $rule_id  Rule ID.
	 * @param string $impact   Impact level.
	 * @param string $selector Selector approximation.
	 * @param string $snippet  HTML snippet.
	 * @param string $message  Message.
	 * @return array
	 */
	private static function build_issue( $page_url, $post_id, $rule_id, $impact, $selector, $snippet, $message ) {
		$raw = array(
			'rule_id'      => $rule_id,
			'selector'     => $selector,
			'html_snippet' => $snippet,
		);
		$attr        = BarrierLens_Attribution::classify( $raw );
		$remediation = BarrierLens_Attribution::get_remediation( $rule_id );

		return array(
			'page_url'     => $page_url,
			'post_id'      => (int) $post_id,
			'rule_id'      => $rule_id,
			'wcag_sc'      => $remediation['wcag_sc'],
			'impact'       => $impact,
			'bucket'       => $attr['bucket'],
			'source_name'  => $attr['source_name'],
			'selector'     => $selector,
			'html_snippet' => substr( $snippet, 0, 500 ),
			'message'      => $message,
			'help_text'    => $remediation['how_to_fix'],
			'engine'       => 'static_html',
			'disclaimer'   => self::DISCLAIMER_LABEL,
			'extra'        => array(
				'engine'     => 'static_html',
				'disclaimer' => self::DISCLAIMER_LABEL,
			),
			'fingerprint'  => BarrierLens_DB::compute_fingerprint( $page_url, $rule_id, $selector ),
		);
	}

	/**
	 * Determine whether an <a> or <button> node has an accessible name.
	 *
	 * @param DOMElement $node  Element.
	 * @param DOMXPath   $xpath XPath helper.
	 * @return bool
	 */
	private static function has_accessible_name( $node, $xpath ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $node->textContent ) );
		if ( '' !== $text ) {
			return true;
		}
		if ( '' !== trim( (string) $node->getAttribute( 'aria-label' ) ) ) {
			return true;
		}
		if ( '' !== trim( (string) $node->getAttribute( 'aria-labelledby' ) ) ) {
			return true;
		}
		if ( '' !== trim( (string) $node->getAttribute( 'title' ) ) ) {
			return true;
		}
		$imgs = $xpath->query( './/img[@alt]', $node );
		if ( $imgs ) {
			foreach ( $imgs as $img ) {
				if ( '' !== trim( (string) $img->getAttribute( 'alt' ) ) ) {
					return true;
				}
			}
		}
		$svgs = $xpath->query( './/svg[@aria-label or .//*[local-name()="title"]]', $node );
		if ( $svgs && $svgs->length > 0 ) {
			return true;
		}
		return false;
	}

	/**
	 * Check if a form control is nested inside a <label>.
	 *
	 * @param DOMNode $node Node.
	 * @return bool
	 */
	private static function is_wrapped_by_label( $node ) {
		$curr = $node->parentNode;
		while ( $curr && $curr instanceof DOMElement ) {
			if ( 'label' === strtolower( $curr->tagName ) ) {
				return true;
			}
			$curr = $curr->parentNode;
		}
		return false;
	}

	/**
	 * Build a readable CSS-like selector for a DOMElement.
	 *
	 * @param DOMElement $node  Element.
	 * @param int        $index Fallback node index.
	 * @return string
	 */
	private static function node_selector( $node, $index ) {
		$tag = strtolower( $node->tagName );
		$id  = trim( (string) $node->getAttribute( 'id' ) );
		if ( '' !== $id ) {
			return $tag . '#' . $id;
		}
		$class = trim( (string) $node->getAttribute( 'class' ) );
		if ( '' !== $class ) {
			$parts = preg_split( '/\s+/', $class );
			if ( is_array( $parts ) && ! empty( $parts[0] ) ) {
				return $tag . '.' . implode( '.', array_slice( $parts, 0, 2 ) );
			}
		}
		return sprintf( '%s:nth-of-type(%d)', $tag, $index + 1 );
	}

	/**
	 * Extract truncated HTML snippet for a node.
	 *
	 * @param DOMDocument $doc  Document.
	 * @param DOMElement  $node Element.
	 * @return string
	 */
	private static function node_snippet( $doc, $node ) {
		$raw = (string) $doc->saveHTML( $node );
		return substr( trim( preg_replace( '/\s+/', ' ', $raw ) ), 0, 300 );
	}
}
