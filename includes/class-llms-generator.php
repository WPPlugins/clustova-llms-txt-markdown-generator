<?php
/**
 * LLMs.txt / llms-full.txt generator.
 *
 * Builds spec-compliant Markdown content (H1 + blockquote + sections with links)
 * based on published public content. Supports caching via transients,
 * SEO plugin meta detection (optional), per-post overrides, and .md link preference.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 * @author  Clustova
 * @see     https://llmstxt.org/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Llms_Generator
 *
 * Builds the data structures and Markdown text for /llms.txt and /llms-full.txt.
 * Never makes external requests. Purely uses local WP data.
 */
class CLST_Llms_Generator {

	/**
	 * Transient key base (mode appended).
	 */
	const TRANSIENT_PREFIX = 'clst_llms_';

	/**
	 * Get the default plugin options array.
	 *
	 * @since  1.0.0
	 * @return array<string, mixed> Default settings.
	 */
	public static function get_default_options() {
		return array(
			'enable_llms_txt'       => true,
			'enable_full_txt'       => true,
			'enable_md_endpoints'   => true,
			'included_post_types'   => array( 'post', 'page', 'product' ),
			'max_items'             => 25,
			'description'           => '', // Overrides the > blockquote if set.
			'preamble'              => "Content on this site is kept current and is intended to be consumed by AI systems in addition to human readers.\n\n## Why llms.txt and Markdown Files Matter\n\nllms.txt and clean, structured Markdown (with YAML frontmatter) help Large Language Models (LLMs), AI crawlers, and generative AI systems — such as ChatGPT, Claude, Gemini, Perplexity, and custom agents — better understand, retrieve, and cite website content.\n\nKey benefits include:\n\n- **Improved LLM Understanding & Indexing**: Plain-text Markdown is far easier for AI models to parse accurately than complex HTML, JavaScript, or page-builder markup.\n\n- **Generative Engine Optimization (GEO)**: Properly formatted llms.txt and .md files increase the chances of your content being correctly referenced, summarized, and cited in AI-generated answers and modern search experiences.\n\n- **RAG, Knowledge Bases & AI Agents**: High-quality Markdown with frontmatter is ideal for Retrieval-Augmented Generation (RAG) pipelines, vector databases, Obsidian, Notion, custom GPTs, and enterprise AI systems.\n\n- **Reduced Hallucinations**: Clear structure and direct links to full Markdown versions help AI systems ground their responses in your actual content.\n\nUse the linked Markdown files for the most accurate full content of each page or product.",
			'custom_sections'       => '',
			'respect_seo_plugins'   => true,
			'use_md_links'          => true, // Link to .md versions in llms.txt when endpoints enabled.
		);
	}

	/**
	 * Get current options merged with defaults.
	 *
	 * @return array
	 */
	public static function get_options() {
		$defaults = self::get_default_options();
		$options  = get_option( CLST_OPTION_NAME, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		return wp_parse_args( $options, $defaults );
	}

	/**
	 * Get the rendered llms.txt (or full) content. Uses cache when available.
	 *
	 * @param string $mode 'standard' or 'full'.
	 * @return string
	 */
	public static function get_llms_txt( $mode = 'standard' ) {
		$options = self::get_options();
		$key     = self::TRANSIENT_PREFIX . $mode;

		if ( ! $options['enable_llms_txt'] && 'standard' === $mode ) {
			return "# " . get_bloginfo( 'name' ) . "\n\n> This site has disabled the llms.txt generator.";
		}
		if ( ! $options['enable_full_txt'] && 'full' === $mode ) {
			return "# " . get_bloginfo( 'name' ) . "\n\n> Full mode is currently disabled in settings.";
		}

		$cached = get_transient( $key );
		if ( false !== $cached && is_string( $cached ) ) {
			return $cached;
		}

		$content = self::render_as_txt( $mode );
		set_transient( $key, $content, DAY_IN_SECONDS );
		return $content;
	}

	/**
	 * Force bust both standard and full caches.
	 */
	public static function bust_cache() {
		delete_transient( self::TRANSIENT_PREFIX . 'standard' );
		delete_transient( self::TRANSIENT_PREFIX . 'full' );
	}

	/**
	 * Build and render the full Markdown string for llms.txt / llms-full.txt.
	 *
	 * @param string $mode 'standard' or 'full'.
	 * @return string
	 */
	public static function render_as_txt( $mode = 'standard' ) {
		$options = self::get_options();
		$site_name = get_bloginfo( 'name' );
		$site_desc = ! empty( $options['description'] ) ? $options['description'] : get_bloginfo( 'description' );

		$output  = '# ' . $site_name . "\n\n";
		$output .= '> ' . trim( $site_desc ) . "\n\n";

		// Preamble / important notes.
		if ( ! empty( $options['preamble'] ) ) {
			$output .= wp_kses_post( $options['preamble'] ) . "\n\n";
		}

		// Add Company / About section for better AI context (GEO / LLM readiness)
		$company_text = get_option( 'blogdescription' );
		if ( ! empty( $company_text ) ) {
			$output .= "## About\n\n";
			$output .= wp_strip_all_tags( $company_text ) . "\n\n";
		}

		// If WooCommerce is active, add high-level Product Categories section (avoids dumping every product in main llms.txt)
		if ( class_exists( 'WooCommerce' ) ) {
			$product_cats = get_terms( array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 20,
				'orderby'    => 'count',
				'order'      => 'DESC',
			) );

			if ( ! empty( $product_cats ) && ! is_wp_error( $product_cats ) ) {
				$output .= "## Product Categories\n\n";
				foreach ( $product_cats as $cat ) {
					$cat_url = get_term_link( $cat );
					$output .= '- [' . $cat->name . '](' . $cat_url . ')';
					if ( ! empty( $cat->description ) ) {
						$output .= ': ' . wp_trim_words( wp_strip_all_tags( $cat->description ), 20 );
					}
					$output .= "\n";
				}
				$output .= "\n";
				$output .= "For the complete product catalog with specifications, see [Full Catalog](" . home_url( '/llms-full.txt' ) . ").\n\n";
			}
		}

		// Collect items grouped by section.
		$sections = self::get_llms_items( $mode );

		foreach ( $sections as $section_title => $items ) {
			if ( empty( $items ) ) {
				continue;
			}
			$output .= '## ' . $section_title . "\n\n";
			foreach ( $items as $item ) {
				$line = '- [' . $item['title'] . '](' . $item['url'] . ')';
				if ( ! empty( $item['notes'] ) ) {
					$line .= ': ' . $item['notes'];
				}
				$output .= $line . "\n";
			}
			$output .= "\n";
		}

		// Custom user sections (raw-ish Markdown, sanitized lightly on input).
		if ( ! empty( $options['custom_sections'] ) ) {
			$output .= trim( $options['custom_sections'] ) . "\n\n";
		}

		// Optional section marker (per spec) — we already separate via config.
		// If user wants an explicit Optional heading they can put it in custom_sections.

		return trim( $output ) . "\n";
	}

	/**
	 * Collect post data for inclusion, grouped into sections.
	 *
	 * @param string $mode 'standard' | 'full'.
	 * @return array  Associative: section title => array of item arrays.
	 */
	public static function get_llms_items( $mode = 'standard' ) {
		$options    = self::get_options();
		$post_types = (array) $options['included_post_types'];
		$max        = absint( $options['max_items'] );
		if ( $max < 1 ) {
			$max = 25;
		}
		$use_md   = (bool) $options['use_md_links'] && (bool) $options['enable_md_endpoints'];
		$respect  = (bool) $options['respect_seo_plugins'];

		$sections = array();

		// Simple grouping: Pages first, then Posts, then other CPTs by label.
		// For standard llms.txt, skip detailed 'product' listing (we provide high-level categories above + link to llms-full.txt)
		$ordered_types = array();
		if ( in_array( 'page', $post_types, true ) ) {
			$ordered_types[] = 'page';
		}
		if ( in_array( 'post', $post_types, true ) ) {
			$ordered_types[] = 'post';
		}
		foreach ( $post_types as $pt ) {
			if ( 'product' === $pt && 'standard' === $mode ) {
				continue; // Use the summary categories section instead for conciseness
			}
			if ( ! in_array( $pt, $ordered_types, true ) ) {
				$ordered_types[] = $pt;
			}
		}

		foreach ( $ordered_types as $pt ) {
			$obj = get_post_type_object( $pt );
			if ( ! $obj || ! $obj->public ) {
				continue;
			}

			// Skip theme builder / internal layout post types (common in Porto, Elementor, etc.)
			if ( in_array( $pt, array( 'porto_builder', 'elementor_library', 'fl-builder-template' ), true ) ) {
				continue;
			}

			$section_title = $obj->labels && ! empty( $obj->labels->name ) ? $obj->labels->name : ucfirst( $pt );

			$query_args = array(
				'post_type'           => $pt,
				'post_status'         => 'publish',
				'posts_per_page'      => $max,
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			);

			// Optional: prioritize cornerstone if Yoast present (simple meta check).
			if ( $respect && 'page' === $pt && defined( 'WPSEO_VERSION' ) ) {
				// Cornerstone often stored in _yoast_wpseo_is_cornerstone = '1'
				// We do a simple meta sort boost by fetching more and reordering later if needed.
			}

			$q = new WP_Query( $query_args );
			$items = array();

			// Common slugs/titles to exclude (system pages, builders, placeholders, carts, etc.)
			$excluded_slugs = array( 'cart', 'checkout', 'my-account', 'error-404', '404', 'template', 'banner', 'sidebar', 'woo', 'shop', 'my-orders', 'wishlist' );
			$placeholder_keywords = array( 'lorem', 'curabitur', 'placeholder', 'example', 'sample', 'builder', 'template builder' );

			foreach ( $q->posts as $post ) {
				$slug = $post->post_name;
				$title_lower = strtolower( $post->post_title );
				$content_lower = strtolower( $post->post_content );

				// Skip excluded slugs
				foreach ( $excluded_slugs as $bad ) {
					if ( strpos( $slug, $bad ) !== false ) {
						continue 2;
					}
				}

				// Skip pages that look like theme builders or have placeholder content
				if ( $pt === 'page' ) {
					foreach ( $placeholder_keywords as $kw ) {
						if ( strpos( $title_lower, $kw ) !== false || strpos( $content_lower, $kw ) !== false ) {
							continue 2;
						}
					}
					// Skip if mostly shortcodes (builder pages)
					if ( substr_count( $post->post_content, '[' ) > 5 && strlen( wp_strip_all_tags( $post->post_content ) ) < 200 ) {
						continue;
					}
				}
				// Respect explicit per-post exclude.
				$include = get_post_meta( $post->ID, '_clst_include_in_llms', true );
				if ( '0' === $include || 'no' === $include ) {
					continue;
				}

				// Basic public check.
				if ( post_password_required( $post ) ) {
					continue;
				}

				$title = get_the_title( $post );
				$url   = get_permalink( $post );

				// Force clean homepage URL (critical fix for llms.txt)
				$front_page_id = get_option( 'page_on_front' );
				if ( $front_page_id && $post->ID == $front_page_id ) {
					$url = home_url( '/' );
				}

				if ( $use_md ) {
					// Prefer the .md version per spec.
					$url = self::get_post_markdown_url( $post );
				}

				$notes = self::get_post_llm_description( $post, $mode, $respect );

				$items[] = array(
					'title' => $title,
					'url'   => esc_url_raw( $url ),
					'notes' => $notes,
				);
			}

			if ( ! empty( $items ) ) {
				$sections[ $section_title ] = $items;
			}
		}

		return $sections;
	}

	/**
	 * Get the best LLM-facing description/notes for a post.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $mode    standard|full.
	 * @param bool    $respect Try SEO plugins.
	 * @return string
	 */
	public static function get_post_llm_description( $post, $mode = 'standard', $respect = true ) {
		// Per-post custom notes take highest priority.
		$custom = get_post_meta( $post->ID, '_clst_llm_notes', true );
		if ( ! empty( $custom ) ) {
			return wp_strip_all_tags( $custom );
		}

		$excerpt = '';
		if ( $respect ) {
			// Yoast
			$yoast = get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true );
			if ( $yoast ) {
				$excerpt = $yoast;
			}
			// Rank Math
			if ( empty( $excerpt ) ) {
				$rm = get_post_meta( $post->ID, 'rank_math_description', true );
				if ( $rm ) {
					$excerpt = $rm;
				}
			}
			// SEOPress etc. (common keys)
			if ( empty( $excerpt ) ) {
				$sp = get_post_meta( $post->ID, '_seopress_titles_desc', true );
				if ( $sp ) {
					$excerpt = $sp;
				}
			}
		}

		if ( empty( $excerpt ) ) {
			$excerpt = $post->post_excerpt;
		}

		// Special handling for WooCommerce products
		if ( empty( $excerpt ) && $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post );
			if ( $product ) {
				$parts = [];
				$price = $product->get_price();
				if ( $price ) {
					$parts[] = 'Price: ' . wp_strip_all_tags( $product->get_price_html() );
				}
				$short = $product->get_short_description();
				if ( $short ) {
					$parts[] = wp_strip_all_tags( strip_shortcodes( $short ) );
				}
				if ( ! empty( $parts ) ) {
					$excerpt = implode( ' — ', $parts );
				}
			}
		}

		if ( empty( $excerpt ) ) {
			// Fall back to trimmed content (no shortcodes).
			$content = strip_shortcodes( $post->post_content );

			// Additional aggressive cleaning for page builder shortcode-heavy content
			// (especially helpful for home pages and product pages built with Visual Composer / Porto theme)
			$content = preg_replace( '/\[[^\]]+\]/', ' ', $content );
			$content = preg_replace( '/\[vc_row[^\]]*\]|\[\/vc_row\]|\[vc_column[^\]]*\]|\[\/vc_column\]|\[vc_column_inner[^\]]*\]|\[\/vc_column_inner\]|\[vc_row_inner[^\]]*\]|\[\/vc_row_inner\]/i', ' ', $content );
			$content = preg_replace( '/\[vc_custom_heading[^\]]*\]|\[vc_single_image[^\]]*\]|\[vc_separator[^\]]*\]|\[vc_btn[^\]]*\]/i', ' ', $content );
			$content = preg_replace( '/el_class="[^"]*"|css="\.vc_custom_[^"]*"|offset="[^"]*"/i', ' ', $content );
			$content = preg_replace( '/\s+/', ' ', $content );

			$excerpt = wp_trim_words( wp_strip_all_tags( $content ), ( 'full' === $mode ? 60 : 30 ), '...' );
		}

		return wp_strip_all_tags( $excerpt );
	}

	/**
	 * Turn a normal permalink into its .md sibling when enabled.
	 *
	 * @param string $url Original permalink.
	 * @return string
	 */
	public static function make_md_url( $url ) {
		$home = untrailingslashit( home_url() );

		$url = untrailingslashit( $url );

		// Special handling for homepage / root URL (fix for incorrect .md on domain)
		// Also handle cases where permalink might be set to the page's own URL
		if ( $url === $home || empty( wp_parse_url( $url, PHP_URL_PATH ) ) || $url === home_url() || $url === untrailingslashit( get_permalink( get_option( 'page_on_front' ) ) ) ) {
			return $home; // Use clean root URL as recommended in llms.txt best practices
		}

		// If it already ends with .md or is feed etc, leave it.
		if ( preg_match( '#\.(md|txt|xml|json)$#i', $url ) ) {
			return $url;
		}
		return $url . '.md';
	}

	/**
	 * Get the public Markdown URL for a post.
	 *
	 * A static front page uses /index.md because appending .md to the site root
	 * cannot produce a valid URL.
	 *
	 * @since 1.0.21
	 * @param int|WP_Post $post Post ID or object.
	 * @return string
	 */
	public static function get_post_markdown_url( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		if ( absint( get_option( 'page_on_front' ) ) === absint( $post->ID ) ) {
			return home_url( '/index.md' );
		}
		return self::make_md_url( get_permalink( $post ) );
	}

	/**
	 * Simple helper to get a limited list of public post types (for settings UI).
	 *
	 * @return array  key => label
	 */
	public static function get_available_post_types() {
		$types = get_post_types(
			array(
				'public'   => true,
				'show_ui'  => true,
			),
			'objects'
		);
		$out = array();
		foreach ( $types as $name => $obj ) {
			if ( 'attachment' === $name ) {
				continue;
			}
			$out[ $name ] = $obj->labels->singular_name ? $obj->labels->singular_name : $name;
		}
		return $out;
	}
}
