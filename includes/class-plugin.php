<?php
/**
 * Main plugin orchestrator class.
 *
 * Handles loading, hooks registration (rewrites, REST, cache busting, admin UI, etc.),
 * and coordination between all components.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 * @author  Clustova
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Plugin
 *
 * Orchestrates rewrites, generators, REST, cache invalidation, admin, and CLI.
 */
class CLST_Plugin {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->version = CLST_VERSION;
		$this->load_dependencies();
		$this->define_core_hooks();
		$this->define_admin_hooks();
		$this->define_public_hooks();
	}

	/**
	 * Load required dependencies (core classes are already required in main plugin file).
	 */
	private function load_dependencies() {
		require_once CLST_PLUGIN_DIR . 'includes/class-admin.php';
		require_once CLST_PLUGIN_DIR . 'includes/class-public.php';
	}

	/**
	 * Register core hooks that always run.
	 *
	 * Includes rewrite rules for llms.txt and .md endpoints,
	 * query vars, template_redirect handler, REST routes,
	 * cache invalidation on content changes, and post meta registration.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function define_core_hooks() {
		// Claim this dedicated plugin's virtual endpoints before generic discovery plugins.
		add_action( 'init', array( 'CLST_Rewrites', 'handle_direct_request' ), 9 );

		// Register rewrite rules (also called on activation).
		add_action( 'init', array( 'CLST_Rewrites', 'add_rewrite_rules' ), 10 );

		// Add our custom query vars.
		add_filter( 'query_vars', array( 'CLST_Rewrites', 'add_query_vars' ) );

		// Serve llms.txt / .md endpoints before template.
		add_action( 'template_redirect', array( 'CLST_Rewrites', 'template_redirect' ), 1 );

		// REST API routes (preview, regenerate, export, single md).
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Bust llms cache when relevant content changes.
		add_action( 'save_post', array( $this, 'maybe_bust_cache_on_save' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'maybe_bust_cache_on_status' ), 10, 3 );

		// Register post meta for per-post LLM controls.
		add_action( 'init', array( $this, 'register_post_meta' ) );
	}

	/**
	 * Register admin-only hooks.
	 */
	private function define_admin_hooks() {
		if ( ! is_admin() ) {
			return;
		}
		$admin = new CLST_Admin( $this->version );
		add_action( 'admin_enqueue_scripts', array( $admin, 'enqueue_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $admin, 'enqueue_scripts' ) );
		add_action( 'admin_menu', array( $admin, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $admin, 'register_settings' ) );

		// Metaboxes for LLM/Markdown control per post.
		add_action( 'add_meta_boxes', array( $admin, 'add_meta_boxes' ) );
		add_action( 'save_post', array( $admin, 'save_metabox' ), 10, 2 );

		// Custom columns in post lists.
		add_filter( 'manage_posts_columns', array( $admin, 'add_llm_columns' ) );
		add_filter( 'manage_pages_columns', array( $admin, 'add_llm_columns' ) );
		add_action( 'manage_posts_custom_column', array( $admin, 'render_llm_column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( $admin, 'render_llm_column' ), 10, 2 );

		// Export form handler (admin-post.php).
		add_action( 'admin_post_clst_export_markdown', array( $admin, 'handle_export_form' ) );

		// Bulk actions (future expansion point).
		add_filter( 'bulk_actions-edit-post', array( $admin, 'add_bulk_actions' ) );
		add_filter( 'bulk_actions-edit-page', array( $admin, 'add_bulk_actions' ) );
	}

	/**
	 * Register public hooks (currently minimal — most work is virtual endpoints).
	 */
	private function define_public_hooks() {
		if ( is_admin() ) {
			return;
		}
		$public = new CLST_Public( $this->version );
		add_action( 'wp_head', array( $public, 'output_discovery_links' ), 2 );
		add_action( 'wp_enqueue_scripts', array( $public, 'enqueue_styles' ) );
		add_action( 'wp_enqueue_scripts', array( $public, 'enqueue_scripts' ) );
	}

	/**
	 * Register REST routes (all have required permission callbacks).
	 */
	public function register_rest_routes() {
		// Preview current llms.txt (admin only).
		register_rest_route(
			'clustova/v1',
			'/llms/preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'CLST_Admin', 'rest_preview_llms' ),
				'permission_callback' => array( 'CLST_Admin', 'rest_can_manage' ),
			)
		);

		// Force regenerate cache.
		register_rest_route(
			'clustova/v1',
			'/llms/regenerate',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'CLST_Admin', 'rest_regenerate' ),
				'permission_callback' => array( 'CLST_Admin', 'rest_can_manage' ),
			)
		);

		// Single post Markdown (admin download).
		register_rest_route(
			'clustova/v1',
			'/markdown/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'CLST_Admin', 'rest_get_markdown' ),
				'permission_callback' => array( 'CLST_Admin', 'rest_can_manage' ),
			)
		);

		// Export ZIP (admin only) - returns streamed file.
		register_rest_route(
			'clustova/v1',
			'/export',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'CLST_Admin', 'rest_export_zip' ),
				'permission_callback' => array( 'CLST_Admin', 'rest_can_manage' ),
			)
		);
	}

	/**
	 * Register private post meta keys (for include + custom notes).
	 */
	public function register_post_meta() {
		$args = array(
			'show_in_rest'  => false,
			'single'        => true,
			'type'          => 'string',
			'auth_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
		);
		register_post_meta( '', '_clst_include_in_llms', $args );
		register_post_meta( '', '_clst_llm_notes', $args );
	}

	/**
	 * Bust cache when a post is saved (if it is a tracked type).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function maybe_bust_cache_on_save( $post_id, $post ) {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$this->bust_if_relevant( $post );
	}

	/**
	 * Bust cache on status transitions (publish/unpublish).
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post object.
	 */
	public function maybe_bust_cache_on_status( $new_status, $old_status, $post ) {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			$this->bust_if_relevant( $post );
		}
	}

	/**
	 * Helper: bust cache only for relevant public post types.
	 *
	 * @param WP_Post $post Post.
	 */
	private function bust_if_relevant( $post ) {
		$options     = get_option( CLST_OPTION_NAME, array() );
		$post_types  = isset( $options['included_post_types'] ) ? (array) $options['included_post_types'] : array( 'post', 'page' );
		$post_type   = $post->post_type;

		if ( in_array( $post_type, $post_types, true ) && 'publish' === $post->post_status ) {
			CLST_Llms_Generator::bust_cache();
		}
	}

	/**
	 * Run the plugin.
	 */
	public function run() {
		do_action( 'CLST_loaded' );
	}
}
