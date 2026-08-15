<?php
/**
 * Public-facing functionality.
 *
 * @package Clustova LLMs.txt & Markdown Generator
 * (Public assets are minimal; most functionality is virtual endpoints.)
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Public
 */
class CLST_Public {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Constructor.
	 *
	 * @param string $version Plugin version.
	 */
	public function __construct( $version ) {
		$this->version = $version;
	}

	/**
	 * Advertise the Markdown representation and the applicable llms.txt file.
	 *
	 * @since 1.0.21
	 * @return void
	 */
	public function output_discovery_links() {
		$options = CLST_Llms_Generator::get_options();

		if ( ! empty( $options['enable_md_endpoints'] ) ) {
			$post = $this->get_current_public_post( $options );
			if ( $post ) {
				printf(
					'<link rel="alternate" type="text/markdown" href="%s" />' . "\n",
					esc_url( CLST_Llms_Generator::get_post_markdown_url( $post ) )
				);
			}
		}

		if ( ! empty( $options['enable_llms_txt'] ) ) {
			printf(
				'<link rel="describedby" type="text/plain" href="%s" />' . "\n",
				esc_url( home_url( '/llms.txt' ) )
			);
		}
	}

	/**
	 * Get the current post when it is eligible for a public Markdown endpoint.
	 *
	 * @param array $options Plugin options.
	 * @return WP_Post|false
	 */
	private function get_current_public_post( $options ) {
		if ( ! is_singular() && ! is_front_page() ) {
			return false;
		}

		$post = get_post( get_queried_object_id() );
		if ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return false;
		}

		$post_type = get_post_type_object( $post->post_type );
		$included  = array_map( 'sanitize_key', (array) $options['included_post_types'] );
		$include   = get_post_meta( $post->ID, '_clst_include_in_llms', true );

		if ( ! $post_type || ! $post_type->public || ! in_array( $post->post_type, $included, true ) ) {
			return false;
		}
		if ( '0' === $include || 'no' === $include ) {
			return false;
		}

		return $post;
	}

	/**
	 * Enqueue public styles.
	 */
	public function enqueue_styles() {
		wp_enqueue_style(
			'clst-public',
			CLST_PLUGIN_URL . 'public/css/public.css',
			array(),
			$this->version
		);
	}

	/**
	 * Enqueue public scripts.
	 */
	public function enqueue_scripts() {
		wp_enqueue_script(
			'clst-public',
			CLST_PLUGIN_URL . 'public/js/public.js',
			array( 'jquery' ),
			$this->version,
			true
		);
	}
}
