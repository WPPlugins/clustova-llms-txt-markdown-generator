<?php
/**
 * Bulk Markdown ZIP exporter for site content.
 *
 * Generates downloadable ZIP archives containing .md files (with YAML frontmatter)
 * for selected post types. Useful for RAG, Obsidian, static migrations, or feeding
 * entire sites to LLMs.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Exporter
 */
class CLST_Exporter {

	/**
	 * Generate a ZIP of Markdown files for given query args and stream it to browser.
	 *
	 * @param array $args WP_Query style args (post_type, posts_per_page, etc).
	 */
	public static function stream_zip_download( $args = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'ZIP creation is not available on this server (ZipArchive missing).', 'clustova-llms-txt-markdown-generator' ) );
		}

		$defaults = array(
			'post_type'      => array( 'post', 'page' ),
			'post_status'    => 'publish',
			'posts_per_page' => 300, // Safety limit for v1.
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		$args = wp_parse_args( $args, $defaults );

		$q = new WP_Query( $args );
		if ( ! $q->have_posts() ) {
			wp_die( esc_html__( 'No published content found to export.', 'clustova-llms-txt-markdown-generator' ) );
		}

		$zip = new ZipArchive();
		$tmp = wp_tempnam( 'clustova-md-export' );
		if ( ! $tmp ) {
			wp_die( esc_html__( 'Could not create temporary file for export.', 'clustova-llms-txt-markdown-generator' ) );
		}

		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $tmp );
			wp_die( esc_html__( 'Failed to open ZIP archive for writing.', 'clustova-llms-txt-markdown-generator' ) );
		}

		$added = 0;
		$manifest = "# Clustova Markdown Export\n\nExported: " . gmdate( 'Y-m-d H:i:s' ) . " UTC\n\n";

		foreach ( $q->posts as $post ) {
			if ( post_password_required( $post ) ) {
				continue;
			}
			$include = get_post_meta( $post->ID, '_clst_include_in_llms', true );
			if ( '0' === $include || 'no' === $include ) {
				continue;
			}

			$md = CLST_Markdown_Converter::get_markdown( $post );
			if ( '' === $md ) {
				continue;
			}

			$folder = sanitize_title( $post->post_type );
			$filename = $folder . '/' . sanitize_file_name( $post->post_name ) . '.md';

			$zip->addFromString( $filename, $md );
			$added++;

			$manifest .= '- [' . get_the_title( $post ) . '](' . get_permalink( $post ) . ")\n";
		}

		if ( $added > 0 ) {
			$zip->addFromString( 'README.md', $manifest );
		}

		$zip->close();

		$download_name = 'clustova-markdown-export-' . gmdate( 'Y-m-d' ) . '.zip';

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $download_name . '"' );
		header( 'Content-Length: ' . filesize( $tmp ) );
		header( 'Pragma: public' );

		// Stream the file (acceptable for controlled temp download before immediate deletion).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		readfile( $tmp );
		wp_delete_file( $tmp );
		exit;
	}

	/**
	 * Helper for admin: build args from posted filters (post_types array).
	 *
	 * @param array $post_types Selected post types.
	 * @return array
	 */
	public static function build_query_args_from_types( $post_types ) {
		$types = array_filter( (array) $post_types );
		if ( empty( $types ) ) {
			$types = array( 'post', 'page' );
		}
		return array(
			'post_type'      => $types,
			'posts_per_page' => 500,
			'post_status'    => 'publish',
		);
	}
}