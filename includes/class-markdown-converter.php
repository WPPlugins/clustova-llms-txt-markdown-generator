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

		// Additional aggressive cleaning for page builders (VC, Elementor, etc.)
		$html = self::clean_page_builder_content( $html );

		$md_body = self::convert_html_to_markdown( $html, get_permalink( $post ) );

		// For WooCommerce products, append a clean structured specifications section
		// (in addition to the rich frontmatter)
		if ( $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post );
			if ( $product ) {
				$specs = "\n\n## Product Specifications\n\n";

				// Clean price display (strip HTML from Woo's formatted price)
				$price_display = $product->get_price() ? wp_strip_all_tags( $product->get_price_html() ) : 'N/A';
				$specs .= "- **Price**: " . $price_display . "\n";

				if ( $sku = $product->get_sku() ) {
					$specs .= "- **SKU**: " . $sku . "\n";
				}

				// Nicer stock status
				$stock_raw = $product->get_stock_status();
				$stock_display = ( $stock_raw === 'instock' ) ? 'In Stock' : ( ( $stock_raw === 'outofstock' ) ? 'Out of Stock' : ucfirst( $stock_raw ) );
				$specs .= "- **Stock Status**: " . $stock_display . "\n";

				$specs .= "- **Type**: " . $product->get_type() . "\n";

				// Attributes
				$attributes = $product->get_attributes();
				if ( ! empty( $attributes ) ) {
					$specs .= "\n**Attributes**:\n";
					foreach ( $attributes as $attribute ) {
						$terms = $attribute->is_taxonomy() ? wc_get_product_terms( $post->ID, $attribute->get_name(), array( 'fields' => 'names' ) ) : $attribute->get_options();
						$specs .= "- " . wc_attribute_label( $attribute->get_name() ) . ": " . implode( ', ', $terms ) . "\n";
					}
				}

				$md_body .= $specs;
			}
		}

		// Every representation gets one clear document title when the body does not
		// already provide an H1. This keeps page-builder content useful to readers.
		if ( ! preg_match( '/^#\s+\S/m', $md_body ) ) {
			$md_body = '# ' . get_the_title( $post ) . "\n\n" . $md_body;
		}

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

		// WooCommerce product specific fields (if available)
		if ( $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post );
			if ( $product ) {
				$price = $product->get_price();
				if ( $price !== '' ) {
					$lines[] = 'price: ' . self::yaml_escape( $price );
				}
				if ( $product->is_on_sale() ) {
					$lines[] = 'regular_price: ' . self::yaml_escape( $product->get_regular_price() );
					$lines[] = 'sale_price: ' . self::yaml_escape( $product->get_sale_price() );
				}
				$sku = $product->get_sku();
				if ( $sku ) {
					$lines[] = 'sku: ' . self::yaml_escape( $sku );
				}
				$stock_raw = $product->get_stock_status();
				$stock_display = ( $stock_raw === 'instock' ) ? 'In Stock' : ( ( $stock_raw === 'outofstock' ) ? 'Out of Stock' : ucfirst( $stock_raw ) );
				$lines[] = 'stock_status: ' . self::yaml_escape( $stock_display );

				// Product categories (WooCommerce uses product_cat)
				$product_cats = get_the_terms( $post->ID, 'product_cat' );
				if ( $product_cats && ! is_wp_error( $product_cats ) ) {
					$cat_names = wp_list_pluck( $product_cats, 'name' );
					$lines[] = 'categories: ' . self::yaml_escape( implode( ', ', $cat_names ) );
				}

				// Featured image
				$thumb_id = get_post_thumbnail_id( $post );
				if ( $thumb_id ) {
					$lines[] = 'image: ' . esc_url_raw( wp_get_attachment_url( $thumb_id ) );
				}
			}
		}

		$lines[] = '---';
		return implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * Aggressive cleaning for page builder shortcode-heavy content (VC/WPBakery, Divi, etc.).
	 * Extracts useful text from common attributes and removes leftover shortcode syntax.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function clean_page_builder_content( $html ) {
		if ( empty( $html ) ) {
			return '';
		}

		// Extract text from common shortcode attributes used by page builders
		$patterns = [
			// VC style text= or title=
			'/\[[^\]]*?(?:text|title|heading_text)=["\']([^"\']+)["\'][^\]]*\]/i',
			// Image alt or custom_src
			'/\[[^\]]*?custom_src=["\']([^"\']+)["\'][^\]]*\]/i',
			// General content inside some shortcodes
			'/\[et_pb_[^\]]+\](.*?)\[\/et_pb_[^\]]+\]/is',
		];

		foreach ( $patterns as $pattern ) {
			$html = preg_replace_callback( $pattern, function( $matches ) {
				return isset( $matches[1] ) ? ' ' . $matches[1] . ' ' : ' ';
			}, $html );
		}

		// Remove any remaining shortcode tags
		$html = preg_replace( '/\[[^\]]+\]/', ' ', $html );

		// Extra aggressive cleanup for common Porto / Visual Composer / WPBakery artifacts
		// (especially on home pages and product pages that use heavy page builders)
		$html = preg_replace( '/\[vc_row[^\]]*\]|\[\/vc_row\]|\[vc_column[^\]]*\]|\[\/vc_column\]|\[vc_column_inner[^\]]*\]|\[\/vc_column_inner\]|\[vc_row_inner[^\]]*\]|\[\/vc_row_inner\]/i', ' ', $html );
		$html = preg_replace( '/\[vc_custom_heading[^\]]*\]/i', ' ', $html );
		$html = preg_replace( '/\[vc_single_image[^\]]*\]/i', ' ', $html );
		$html = preg_replace( '/\[vc_separator[^\]]*\]/i', ' ', $html );
		$html = preg_replace( '/\[vc_btn[^\]]*\]/i', ' ', $html );
		$html = preg_replace( '/el_class="[^"]*"/i', ' ', $html );
		$html = preg_replace( '/css="\.vc_custom_[^"]*"/i', ' ', $html );
		$html = preg_replace( '/offset="[^"]*"/i', ' ', $html );
		$html = preg_replace( '/wrap_container="[^"]*"/i', ' ', $html );

		// Collapse extra whitespace
		$html = preg_replace( '/\s+/', ' ', $html );

		return trim( $html );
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
