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
			'included_post_types'   => array( 'post', 'page' ),
			'max_items'             => 25,
			'description'           => '', // Overrides the > blockquote if set.
			'preamble'              => "Content on this site is kept current and is intended to be consumed by AI systems in addition to human readers.\n\nUse the linked Markdown files for the most accurate full content.",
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
		$ordered_types = array();
		if ( in_array( 'page', $post_types, true ) ) {
			$ordered_types[] = 'page';
		}
		if ( in_array( 'post', $post_types, true ) ) {
			$ordered_types[] = 'post';
		}
		foreach ( $post_types as $pt ) {
			if ( ! in_array( $pt, $ordered_types, true ) ) {
				$ordered_types[] = $pt;
			}
		}

		foreach ( $ordered_types as $pt ) {
			$obj = get_post_type_object( $pt );
			if ( ! $obj || ! $obj->public ) {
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

			foreach ( $q->posts as $post ) {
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

				if ( $use_md ) {
					// Prefer the .md version per spec.
					$url = self::make_md_url( $url );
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
		if ( empty( $excerpt ) ) {
			// Fall back to trimmed content (no shortcodes).
			$content = strip_shortcodes( $post->post_content );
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
		// Remove trailing slash then append .md, or handle home.
		$url = untrailingslashit( $url );
		if ( '/' === substr( $url, -1 ) ) {
			$url = untrailingslashit( $url );
		}
		// If it already ends with .md or is feed etc, leave it.
		if ( preg_match( '#\.(md|txt|xml|json)$#i', $url ) ) {
			return $url;
		}
		return $url . '.md';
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