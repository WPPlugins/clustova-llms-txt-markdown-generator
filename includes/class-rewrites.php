<?php
/**
 * Handles custom rewrite rules and virtual file serving.
 *
 * Provides:
 * - /llms.txt (curated list)
 * - /llms-full.txt (extended content)
 * - *.md endpoints for individual posts/pages/CPTs (per llmstxt.org spec)
 *
 * All serving is virtual (no physical files written) using template_redirect.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 * @author  Clustova
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Rewrites
 */
class CLST_Rewrites {

	/**
	 * Register the virtual rewrite rules for llms.txt, llms-full.txt and .md files.
	 *
	 * Must be called on 'init' and during activation.
	 * Uses 'top' priority so rules are evaluated before standard page rules.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function add_rewrite_rules() {
		// llms.txt
		add_rewrite_rule( '^llms\.txt/?$', 'index.php?clst_llms=standard', 'top' );
		// llms-full.txt
		add_rewrite_rule( '^llms-full\.txt/?$', 'index.php?clst_llms=full', 'top' );
		// Any path ending .md -> our markdown handler (catch before page rules).
		add_rewrite_rule( '^(.+)\.md/?$', 'index.php?clst_md_path=$matches[1]', 'top' );
	}

	/**
	 * Register custom query vars.
	 *
	 * @param array $vars Existing vars.
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[] = 'clst_llms';
		$vars[] = 'clst_md_path';
		return $vars;
	}

	/**
	 * template_redirect handler. Serve if our query vars are present.
	 */
	public static function template_redirect() {
		$llms_mode = get_query_var( 'clst_llms' );
		$md_path   = get_query_var( 'clst_md_path' );

		if ( $llms_mode ) {
			self::serve_llms( $llms_mode );
			return;
		}

		if ( $md_path ) {
			self::serve_markdown( $md_path );
			return;
		}
	}

	/**
	 * Serve llms.txt or llms-full.txt as plain text.
	 *
	 * @param string $mode standard|full.
	 */
	private static function serve_llms( $mode ) {
		$mode = ( 'full' === $mode ) ? 'full' : 'standard';

		$options = CLST_Llms_Generator::get_options();
		if ( ( 'standard' === $mode && ! $options['enable_llms_txt'] ) ||
		     ( 'full' === $mode && ! $options['enable_full_txt'] ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		$content = CLST_Llms_Generator::get_llms_txt( $mode );

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' ); // Optional: AI only, not for general search indexing.
		nocache_headers(); // We already use internal caching; allow fresh on explicit regen.

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- this is intentional plain-text file content for LLMs.
		echo $content;
		exit;
	}

	/**
	 * Serve a Markdown version of a post for a given path.
	 *
	 * @param string $path The path portion (e.g. "about-us" or "blog/my-post").
	 */
	private static function serve_markdown( $path ) {
		$options = CLST_Llms_Generator::get_options();
		if ( ! $options['enable_md_endpoints'] ) {
			status_header( 404 );
			exit;
		}

		// Resolve the path to a post.
		// Try direct url_to_postid first (most reliable with pretty permalinks).
		$full_url = home_url( $path );
		$post_id  = url_to_postid( $full_url );

		if ( ! $post_id ) {
			// Fallback: try adding trailing slash or query the DB by name.
			$maybe = get_page_by_path( $path );
			if ( $maybe ) {
				$post_id = $maybe->ID;
			}
		}

		if ( ! $post_id ) {
			status_header( 404 );
			exit;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			status_header( 404 );
			exit;
		}

		// Respect per-post opt-out.
		$include = get_post_meta( $post_id, '_clst_include_in_llms', true );
		if ( '0' === $include || 'no' === $include ) {
			status_header( 404 );
			exit;
		}

		$markdown = CLST_Markdown_Converter::get_markdown( $post );

		if ( '' === $markdown ) {
			status_header( 404 );
			exit;
		}

		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $post->post_name ) . '.md"' );
		nocache_headers();

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markdown file content for LLMs / export.
		echo $markdown;
		exit;
	}
}