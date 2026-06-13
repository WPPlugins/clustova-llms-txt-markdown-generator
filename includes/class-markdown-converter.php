<?php
/**
 * HTML to Markdown converter + YAML frontmatter builder.
 *
 * Converts post_content (HTML) to clean, LLM-friendly Markdown.
 * Includes YAML frontmatter with title, dates, taxonomies, custom LLM notes.
 * Uses DOMDocument for structure-aware conversion (no external libs).
 * Suitable for .md endpoints and bulk ZIP exports.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 * @author  Clustova
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Markdown_Converter
 *
 * Converts post HTML content to clean Markdown suitable for LLMs and archives.
 * No external libraries. Uses DOMDocument for structure.
 */
class CLST_Markdown_Converter {

	/**
	 * Generate full Markdown representation of a post.
	 *
	 * Includes YAML frontmatter + converted body.
	 *
	 * @since  1.0.0
	 * @param  int|WP_Post $post_id Post ID or WP_Post object.
	 * @return string                Complete Markdown (frontmatter + body), or empty on failure.
	 */
	public static function get_markdown( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return '';
		}

		$frontmatter = self::build_frontmatter( $post );
		$html        = $post->post_content;

		// Strip shortcodes and known noise early.
		$html = strip_shortcodes( $html );

		$md_body = self::convert_html_to_markdown( $html, get_permalink( $post ) );

		return $frontmatter . "\n" . trim( $md_body ) . "\n";
	}

	/**
	 * Build YAML frontmatter block.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function build_frontmatter( $post ) {
		$lines = array();
		$lines[] = '---';
		$lines[] = 'title: ' . self::yaml_escape( get_the_title( $post ) );
		$lines[] = 'date: ' . get_post_time( 'c', true, $post );
		$lines[] = 'modified: ' . get_post_modified_time( 'c', true, $post );
		$lines[] = 'type: ' . $post->post_type;
		$lines[] = 'url: ' . esc_url_raw( get_permalink( $post ) );
		$lines[] = 'slug: ' . $post->post_name;

		// Categories / tags.
		$cats = get_the_category_list( ', ', '', $post->ID );
		if ( $cats ) {
			$lines[] = 'categories: ' . self::yaml_escape( wp_strip_all_tags( $cats ) );
		}
		$tags = get_the_tag_list( '', ', ', '', $post->ID );
		if ( $tags ) {
			$lines[] = 'tags: ' . self::yaml_escape( wp_strip_all_tags( $tags ) );
		}

		// Custom LLM notes if present.
		$notes = get_post_meta( $post->ID, '_clst_llm_notes', true );
		if ( $notes ) {
			$lines[] = 'llm_notes: ' . self::yaml_escape( wp_strip_all_tags( $notes ) );
		}

		$lines[] = '---';
		return implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * Escape a value for YAML (simple).
	 *
	 * @param string $str String.
	 * @return string
	 */
	private static function yaml_escape( $str ) {
		$str = trim( (string) $str );
		if ( '' === $str ) {
			return '""';
		}
		// Quote if contains special chars or colon.
		if ( preg_match( '/[:#\-\[\]{}>|&*!,?"\'\s]/', $str ) ) {
			return '"' . str_replace( '"', '\"', $str ) . '"';
		}
		return $str;
	}

	/**
	 * Main HTML to Markdown converter.
	 *
	 * @param string $html     Raw post content HTML.
	 * @param string $base_url For making image/link URLs absolute.
	 * @return string Markdown.
	 */
	public static function convert_html_to_markdown( $html, $base_url = '' ) {
		if ( empty( $html ) ) {
			return '';
		}

		// Load into DOM (with encoding hint).
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		// Prepend meta to help encoding.
		$wrapped = '<?xml encoding="utf-8" ?><div id="clst-root">' . $html . '</div>';
		$doc->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$root = $doc->getElementById( 'clst-root' );
		if ( ! $root ) {
			// Fallback: just strip tags.
			return wp_strip_all_tags( $html );
		}

		$md = self::node_to_markdown( $root, $base_url );
		// Collapse multiple blank lines.
		$md = preg_replace( "/\n{3,}/", "\n\n", $md );
		return trim( $md );
	}

	/**
	 * Recursive node walker producing Markdown.
	 *
	 * @param DOMNode $node     Current node.
	 * @param string  $base_url .
	 * @return string
	 */
	private static function node_to_markdown( $node, $base_url ) {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			return htmlspecialchars_decode( $node->nodeValue );
		}
		if ( XML_COMMENT_NODE === $node->nodeType ) {
			return ''; // Drop comments (incl. many Gutenberg markers).
		}

		$name = strtolower( $node->nodeName );
		$out  = '';

		switch ( $name ) {
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = (int) substr( $name, 1 );
				$text  = self::inner_text( $node, $base_url );
				$out   = str_repeat( '#', $level ) . ' ' . trim( $text ) . "\n\n";
				break;

			case 'p':
				$text = self::inner_text( $node, $base_url );
				if ( trim( $text ) ) {
					$out = trim( $text ) . "\n\n";
				}
				break;

			case 'br':
				$out = "  \n"; // Markdown line break.
				break;

			case 'hr':
				$out = "---\n\n";
				break;

			case 'strong':
			case 'b':
				$out = '**' . self::inner_text( $node, $base_url ) . '**';
				break;

			case 'em':
			case 'i':
				$out = '*' . self::inner_text( $node, $base_url ) . '*';
				break;

			case 'code':
				// Inline code.
				$out = '`' . self::inner_text( $node, $base_url ) . '`';
				break;

			case 'pre':
				$code = self::inner_text( $node, $base_url );
				$out  = "```\n" . trim( $code ) . "\n```\n\n";
				break;

			case 'blockquote':
				$text = self::inner_text( $node, $base_url );
				$lines = preg_split( '/\r?\n/', trim( $text ) );
				$out   = '';
				foreach ( $lines as $l ) {
					$out .= '> ' . $l . "\n";
				}
				$out .= "\n";
				break;

			case 'a':
				$href = $node->getAttribute( 'href' );
				$text = self::inner_text( $node, $base_url );
				if ( $base_url && 0 === strpos( $href, '/' ) ) {
					$href = rtrim( $base_url, '/' ) . $href;
				}
				$out = '[' . trim( $text ) . '](' . esc_url_raw( $href ) . ')';
				break;

			case 'img':
				$src = $node->getAttribute( 'src' );
				$alt = $node->getAttribute( 'alt' );
				if ( $base_url && 0 === strpos( $src, '/' ) ) {
					$src = rtrim( $base_url, '/' ) . $src;
				}
				$out = '![' . $alt . '](' . esc_url_raw( $src ) . ')';
				break;

			case 'ul':
				$out = self::list_to_md( $node, $base_url, false );
				break;

			case 'ol':
				$out = self::list_to_md( $node, $base_url, true );
				break;

			case 'li':
				// Handled by list walker.
				$out = self::inner_text( $node, $base_url );
				break;

			case 'table':
				$out = self::table_to_md( $node, $base_url ) . "\n";
				break;

			default:
				// Generic container: just process children.
				if ( $node->hasChildNodes() ) {
					foreach ( $node->childNodes as $child ) {
						$out .= self::node_to_markdown( $child, $base_url );
					}
				}
				break;
		}

		return $out;
	}

	/**
	 * Get inner text recursively (for links etc inside headings).
	 *
	 * @param DOMNode $node .
	 * @param string  $base_url .
	 * @return string
	 */
	private static function inner_text( $node, $base_url ) {
		$text = '';
		if ( $node->hasChildNodes() ) {
			foreach ( $node->childNodes as $child ) {
				$text .= self::node_to_markdown( $child, $base_url );
			}
		} else {
			$text = $node->nodeValue;
		}
		return $text;
	}

	/**
	 * Convert ul/ol to Markdown list.
	 */
	private static function list_to_md( $list_node, $base_url, $ordered = false ) {
		$md   = '';
		$idx  = 1;
		foreach ( $list_node->childNodes as $child ) {
			if ( 'li' !== strtolower( $child->nodeName ) ) {
				continue;
			}
			$content = self::inner_text( $child, $base_url );
			$content = preg_replace( '/\s+/', ' ', trim( $content ) );
			if ( $ordered ) {
				$md .= $idx . '. ' . $content . "\n";
				$idx++;
			} else {
				$md .= '- ' . $content . "\n";
			}
		}
		return $md . "\n";
	}

	/**
	 * Very basic table support (header + rows).
	 */
	private static function table_to_md( $table, $base_url ) {
		$rows = array();
		$thead = $table->getElementsByTagName( 'thead' )->item( 0 );
		$tbody = $table->getElementsByTagName( 'tbody' )->item( 0 ) ?: $table;

		if ( $thead ) {
			$header_cells = $thead->getElementsByTagName( 'th' );
			if ( $header_cells->length ) {
				$hdr = array();
				foreach ( $header_cells as $th ) {
					$hdr[] = trim( self::inner_text( $th, $base_url ) );
				}
				$rows[] = $hdr;
			}
		}

		$tr_nodes = $tbody->getElementsByTagName( 'tr' );
		foreach ( $tr_nodes as $tr ) {
			$cells = $tr->getElementsByTagName( 'td' );
			if ( ! $cells->length ) {
				$cells = $tr->getElementsByTagName( 'th' );
			}
			if ( ! $cells->length ) {
				continue;
			}
			$row = array();
			foreach ( $cells as $cell ) {
				$row[] = trim( self::inner_text( $cell, $base_url ) );
			}
			$rows[] = $row;
		}

		if ( count( $rows ) < 1 ) {
			return '';
		}

		$md = '';
		// Header row.
		$md .= '| ' . implode( ' | ', $rows[0] ) . " |\n";
		// Separator.
		$md .= '| ' . implode( ' | ', array_fill( 0, count( $rows[0] ), '---' ) ) . " |\n";
		// Data rows.
		for ( $i = 1; $i < count( $rows ); $i++ ) {
			$md .= '| ' . implode( ' | ', $rows[ $i ] ) . " |\n";
		}
		return $md;
	}
}