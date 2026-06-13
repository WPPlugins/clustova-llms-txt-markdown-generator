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
