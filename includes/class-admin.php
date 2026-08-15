<?php
/**
 * Admin UI and REST handlers.
 *
 * Provides:
 * - Settings page with tabs (LLMs.txt config, Markdown, Export, Advanced)
 * - Live preview + regenerate via REST
 * - Per-post metabox for include/exclude + custom LLM notes
 * - Custom columns and quick actions in post lists
 * - Bulk/REST export for Markdown ZIP
 * - Strict sanitization + nonce/capability enforcement
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 * @author  Clustova
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLST_Admin
 */
class CLST_Admin {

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
	 * Enqueue admin styles (prefixed).
	 */
	public function enqueue_styles() {
		wp_enqueue_style(
			'clst-admin',
			CLST_PLUGIN_URL . 'admin/css/admin.css',
			array(),
			$this->version
		);
	}

	/**
	 * Enqueue admin scripts + localize data for REST + nonces.
	 */
	public function enqueue_scripts() {
		wp_enqueue_script(
			'clst-admin',
			CLST_PLUGIN_URL . 'admin/js/admin.js',
			array( 'jquery' ),
			$this->version,
			true
		);

		wp_localize_script(
			'clst-admin',
			'clstAdmin',
			array(
				'restUrl'   => esc_url_raw( rest_url( 'clustova/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'ajaxurl'   => admin_url( 'admin-ajax.php' ),
				'strings'   => array(
					'regenerating' => esc_html__( 'Regenerating...', 'clustova-llms-txt-markdown-generator' ),
					'copied'       => esc_html__( 'Copied to clipboard!', 'clustova-llms-txt-markdown-generator' ),
					'error'        => esc_html__( 'Error. Please try again.', 'clustova-llms-txt-markdown-generator' ),
				),
			)
		);
	}

	/**
	 * Register the options page.
	 */
	public function add_admin_menu() {
		add_options_page(
			esc_html__( 'Clustova LLMs.txt Settings', 'clustova-llms-txt-markdown-generator' ),
			esc_html__( 'Clustova LLMs.txt', 'clustova-llms-txt-markdown-generator' ),
			'manage_options',
			'clustova-llms-txt-markdown-generator',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register the export form handler (called from main plugin hooks).
	 * Note: actual add_action is done in CLST_Plugin to keep concerns clean.
	 */
	public function register_export_handler() {
		// The hook is registered from class-plugin for this instance.
	}

	/**
	 * Register settings (we use a single array option + custom form handling for complex UI).
	 */
	public function register_settings() {
		register_setting(
			'clustova_llms_txt_settings',
			CLST_OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_options' ),
				'default'           => CLST_Llms_Generator::get_default_options(),
			)
		);
	}

	/**
	 * Strict sanitize using the required isset + wp_unslash + sanitize pattern.
	 *
	 * @param array $input Raw POST data.
	 * @return array
	 */
	public function sanitize_options( $input ) {
		$defaults  = CLST_Llms_Generator::get_default_options();
		$sanitized = array();

		// Boolean toggles.
		$bool_keys = array( 'enable_llms_txt', 'enable_full_txt', 'enable_md_endpoints', 'respect_seo_plugins', 'use_md_links' );
		foreach ( $bool_keys as $key ) {
			$sanitized[ $key ] = isset( $input[ $key ] ) ? rest_sanitize_boolean( wp_unslash( $input[ $key ] ) ) : $defaults[ $key ];
		}

		// Post types (array of valid public types).
		if ( isset( $input['included_post_types'] ) ) {
			$raw_types = (array) wp_unslash( $input['included_post_types'] );
			$valid     = array_keys( CLST_Llms_Generator::get_available_post_types() );
			$sanitized['included_post_types'] = array_values( array_intersect( $valid, array_map( 'sanitize_key', $raw_types ) ) );
		} else {
			$sanitized['included_post_types'] = $defaults['included_post_types'];
		}

		// Integers.
		$sanitized['max_items'] = isset( $input['max_items'] )
			? absint( wp_unslash( $input['max_items'] ) )
			: $defaults['max_items'];
		if ( $sanitized['max_items'] < 5 ) {
			$sanitized['max_items'] = 5;
		}
		if ( $sanitized['max_items'] > 100 ) {
			$sanitized['max_items'] = 100;
		}

		// Text / textarea.
		$sanitized['description'] = isset( $input['description'] )
			? sanitize_text_field( wp_unslash( $input['description'] ) )
			: $defaults['description'];

		$sanitized['preamble'] = isset( $input['preamble'] )
			? sanitize_textarea_field( wp_unslash( $input['preamble'] ) )
			: $defaults['preamble'];

		// Custom sections: allow limited Markdown-ish (headings, lists, links). We store as-is after light sanitize.
		$sanitized['custom_sections'] = isset( $input['custom_sections'] )
			? wp_kses_post( wp_unslash( $input['custom_sections'] ) )
			: $defaults['custom_sections'];

		return $sanitized;
	}

	/**
	 * Render the full settings page with tabs + live preview + export form.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions.', 'clustova-llms-txt-markdown-generator' ) );
		}

		$options = CLST_Llms_Generator::get_options();
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'llms';
		$available_types = CLST_Llms_Generator::get_available_post_types();

		// Handle manual actions (regenerate, flush) with nonce.
		if ( isset( $_POST['clst_action'] ) && check_admin_referer( 'clst_settings_action', 'clst_nonce' ) ) {
			$action = sanitize_key( wp_unslash( $_POST['clst_action'] ) );
			if ( 'regenerate' === $action ) {
				CLST_Llms_Generator::bust_cache();
				add_settings_error( 'clst', 'regenerated', esc_html__( 'Caches regenerated.', 'clustova-llms-txt-markdown-generator' ), 'updated' );
			} elseif ( 'flush_rewrites' === $action ) {
				CLST_Rewrites::add_rewrite_rules();
				flush_rewrite_rules( true ); // hard flush to ensure .htaccess is updated, important for subdirectory installs
				add_settings_error( 'clst', 'flushed', esc_html__( 'Rewrite rules flushed.', 'clustova-llms-txt-markdown-generator' ), 'updated' );
			}
		}

		?>
		<div class="wrap clst-wrap clustova-llms">
			<h1><?php esc_html_e( 'Clustova LLMs.txt & Markdown Generator', 'clustova-llms-txt-markdown-generator' ); ?></h1>

			<?php settings_errors( 'clst' ); ?>

			<nav class="nav-tab-wrapper">
				<a href="?page=clustova-llms-txt-markdown-generator&tab=llms" class="nav-tab <?php echo 'llms' === $tab ? 'nav-tab-active' : ''; ?>">
					<span class="dashicons dashicons-admin-page"></span>
					<?php esc_html_e( 'LLMs.txt', 'clustova-llms-txt-markdown-generator' ); ?>
				</a>
				<a href="?page=clustova-llms-txt-markdown-generator&tab=markdown" class="nav-tab <?php echo 'markdown' === $tab ? 'nav-tab-active' : ''; ?>">
					<span class="dashicons dashicons-editor-code"></span>
					<?php esc_html_e( 'Markdown & Endpoints', 'clustova-llms-txt-markdown-generator' ); ?>
				</a>
				<a href="?page=clustova-llms-txt-markdown-generator&tab=export" class="nav-tab <?php echo 'export' === $tab ? 'nav-tab-active' : ''; ?>">
					<span class="dashicons dashicons-download"></span>
					<?php esc_html_e( 'Export Tool', 'clustova-llms-txt-markdown-generator' ); ?>
				</a>
				<a href="?page=clustova-llms-txt-markdown-generator&tab=advanced" class="nav-tab <?php echo 'advanced' === $tab ? 'nav-tab-active' : ''; ?>">
					<span class="dashicons dashicons-admin-tools"></span>
					<?php esc_html_e( 'Advanced', 'clustova-llms-txt-markdown-generator' ); ?>
				</a>
			</nav>

			<div class="clst-content">
				<?php if ( 'llms' === $tab ) : ?>
					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">
								<span class="dashicons dashicons-admin-page"></span>
								LLMs.txt Configuration
							</h3>
						</div>

						<form method="post" action="options.php">
							<?php settings_fields( 'clustova_llms_txt_settings' ); ?>

							<div class="aiw-field">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[enable_llms_txt]" value="1" <?php checked( $options['enable_llms_txt'] ); ?> />
									Enable /llms.txt
								</label>
								<p class="aiw-help">Serve the curated llms.txt at yoursite.com/llms.txt</p>
							</div>

							<div class="aiw-field">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[enable_full_txt]" value="1" <?php checked( $options['enable_full_txt'] ); ?> />
									Enable /llms-full.txt
								</label>
								<p class="aiw-help">Serve the extended version with more content</p>
							</div>

							<div class="aiw-field">
								<label>Included Post Types</label>
								<?php foreach ( $available_types as $pt => $label ) : ?>
									<label style="display:block; margin-bottom:4px; font-weight: normal;">
										<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[included_post_types][]" value="<?php echo esc_attr( $pt ); ?>" <?php checked( in_array( $pt, (array) $options['included_post_types'], true ) ); ?> />
										<?php echo esc_html( $label ); ?>
									</label>
								<?php endforeach; ?>
								<p class="aiw-help">Only published items from these types are included.</p>
							</div>

							<div class="aiw-field">
								<label for="max_items">Max items per section</label>
								<input type="number" min="5" max="100" id="max_items" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[max_items]" value="<?php echo esc_attr( $options['max_items'] ); ?>" class="small-text" />
							</div>

							<div class="aiw-field">
								<label for="description">Site description for LLMs (blockquote)</label>
								<input type="text" id="description" class="regular-text" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[description]" value="<?php echo esc_attr( $options['description'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'description' ) ); ?>" />
								<p class="aiw-help">Leave empty to use your site tagline.</p>
							</div>

							<div class="aiw-field">
								<label for="preamble">Preamble / Important notes</label>
								<textarea id="preamble" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[preamble]" rows="4" class="large-text"><?php echo esc_textarea( $options['preamble'] ); ?></textarea>
							</div>

							<div class="aiw-field">
								<label for="custom_sections">Custom sections (Markdown)</label>
								<textarea id="custom_sections" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[custom_sections]" rows="5" class="large-text code"><?php echo esc_textarea( $options['custom_sections'] ); ?></textarea>
								<p class="aiw-help">Add extra ## Headings and - [links] here. Will be appended to the generated file.</p>
							</div>

							<?php submit_button(); ?>
						</form>
					</div>

					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">
								<span class="dashicons dashicons-visibility"></span>
								Live Preview
							</h3>
						</div>

						<p>
							<button type="button" class="button button-primary clst-regenerate-btn" data-mode="standard">Regenerate Cache</button>
							<button type="button" class="button clst-copy-btn" data-target="clst-preview-standard">Copy</button>
							<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" class="button">View Live</a>
						</p>
						<pre id="clst-preview-standard" class="clst-preview" data-mode="standard"><?php echo esc_html( CLST_Llms_Generator::get_llms_txt( 'standard' ) ); ?></pre>
					</div>

				<?php elseif ( 'markdown' === $tab ) : ?>
					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">
								<span class="dashicons dashicons-editor-code"></span>
								Markdown &amp; Endpoints
							</h3>
						</div>

						<form method="post" action="options.php">
							<?php settings_fields( 'clustova_llms_txt_settings' ); ?>

							<div class="aiw-field">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[enable_md_endpoints]" value="1" <?php checked( $options['enable_md_endpoints'] ); ?> />
									Enable .md endpoints
								</label>
								<p class="aiw-help">Serve clean Markdown at /post-slug.md (recommended)</p>
							</div>

							<div class="aiw-field">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[use_md_links]" value="1" <?php checked( $options['use_md_links'] ); ?> />
									Link to .md versions in llms.txt
								</label>
								<p class="aiw-help">Use /slug.md instead of /slug/ in the generated file lists</p>
							</div>

							<div class="aiw-field">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CLST_OPTION_NAME ); ?>[respect_seo_plugins]" value="1" <?php checked( $options['respect_seo_plugins'] ); ?> />
									Try to use SEO plugin descriptions
								</label>
								<p class="aiw-help">Yoast, Rank Math, SEOPress, etc. (when active)</p>
							</div>

							<?php submit_button(); ?>
						</form>
					</div>

					<p class="aiw-help" style="margin-top: 12px;">
						After changing these, test a post URL with .md appended. Use the metabox on individual posts to fine-tune inclusion and notes.
					</p>

				<?php elseif ( 'export' === $tab ) : ?>
					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">
								<span class="dashicons dashicons-download"></span>
								Export Site Content as Markdown ZIP
							</h3>
						</div>

						<p class="aiw-card-desc">Downloads a ZIP containing one .md file per published post (with YAML frontmatter).</p>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="clst_export_markdown" />
							<?php wp_nonce_field( 'clst_export', 'clst_export_nonce' ); ?>

							<div class="aiw-field">
								<label>Post Types to Export</label>
								<?php foreach ( $available_types as $pt => $label ) : ?>
									<label style="display:block; margin-bottom: 3px; font-weight: normal;">
										<input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $pt ); ?>" checked />
										<?php echo esc_html( $label ); ?>
									</label>
								<?php endforeach; ?>
							</div>

							<p style="margin-top:12px;">
								<button type="submit" class="button button-primary">Generate &amp; Download ZIP</button>
							</p>
						</form>

						<p class="aiw-help">Large sites: use WP-CLI or limit post types. Max ~300-500 items recommended for browser export.</p>
					</div>

				<?php else : // advanced ?>
					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">
								<span class="dashicons dashicons-admin-tools"></span>
								Advanced Actions
							</h3>
						</div>

						<form method="post" style="margin-bottom: 16px;">
							<?php wp_nonce_field( 'clst_settings_action', 'clst_nonce' ); ?>
							<input type="hidden" name="clst_action" value="regenerate" />
							<?php submit_button( 'Force Regenerate llms.txt Cache', 'secondary', 'submit', false ); ?>
						</form>

						<form method="post">
							<?php wp_nonce_field( 'clst_settings_action', 'clst_nonce' ); ?>
							<input type="hidden" name="clst_action" value="flush_rewrites" />
							<?php submit_button( 'Flush Rewrite Rules', 'secondary', 'submit', false ); ?>
						</form>

						<p class="aiw-help" style="margin-top: 12px;">Use these if /llms.txt returns 404 after changing permalinks or activating the plugin.</p>
					</div>

					<div class="aiw-card">
						<div class="aiw-card-header">
							<h3 class="aiw-card-title">Current llms-full.txt Preview</h3>
						</div>
						<pre class="clst-preview" style="max-height: 300px;"><?php echo esc_html( CLST_Llms_Generator::get_llms_txt( 'full' ) ); ?></pre>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Add metabox to supported post types.
	 */
	public function add_meta_boxes() {
		$options = CLST_Llms_Generator::get_options();
		$types   = (array) $options['included_post_types'];

		foreach ( $types as $type ) {
			add_meta_box(
				'clst_llm_box',
				esc_html__( 'Clustova LLM / Markdown', 'clustova-llms-txt-markdown-generator' ),
				array( $this, 'render_metabox' ),
				$type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the per-post metabox.
	 *
	 * @param WP_Post $post Current post.
	 */
	public function render_metabox( $post ) {
		wp_nonce_field( 'clst_metabox', 'clst_metabox_nonce' );

		$include = get_post_meta( $post->ID, '_clst_include_in_llms', true );
		$notes   = get_post_meta( $post->ID, '_clst_llm_notes', true );

		if ( '' === $include ) {
			$include = '1'; // Default include.
		}
		?>
		<p>
			<label>
				<input type="checkbox" name="clst_include_in_llms" value="1" <?php checked( '1' === $include || '' === $include ); ?> />
				<?php esc_html_e( 'Include in llms.txt / Markdown exports', 'clustova-llms-txt-markdown-generator' ); ?>
			</label>
		</p>
		<p>
			<label for="clst_llm_notes"><?php esc_html_e( 'Custom LLM notes / summary (used in llms.txt and frontmatter)', 'clustova-llms-txt-markdown-generator' ); ?></label><br />
			<textarea id="clst_llm_notes" name="clst_llm_notes" rows="4" class="widefat"><?php echo esc_textarea( $notes ); ?></textarea>
		</p>
		<p class="description"><?php esc_html_e( 'Leave notes empty to auto-generate from excerpt or content.', 'clustova-llms-txt-markdown-generator' ); ?></p>
		<?php
	}

	/**
	 * Save metabox data (with full nonce + cap + unslash + sanitize).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_metabox( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		$clst_metabox_nonce = isset( $_POST['clst_metabox_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['clst_metabox_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $clst_metabox_nonce, 'clst_metabox' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$include = isset( $_POST['clst_include_in_llms'] ) ? '1' : '0';
		update_post_meta( $post_id, '_clst_include_in_llms', $include );

		if ( isset( $_POST['clst_llm_notes'] ) ) {
			$notes = sanitize_textarea_field( wp_unslash( $_POST['clst_llm_notes'] ) );
			update_post_meta( $post_id, '_clst_llm_notes', $notes );
		}
	}

	/**
	 * Add custom column header.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_llm_columns( $columns ) {
		$columns['clst_llm'] = esc_html__( 'LLM / MD', 'clustova-llms-txt-markdown-generator' );
		return $columns;
	}

	/**
	 * Render custom column content.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_llm_column( $column, $post_id ) {
		if ( 'clst_llm' !== $column ) {
			return;
		}
		$include = get_post_meta( $post_id, '_clst_include_in_llms', true );
		$icon    = ( '0' === $include ) ? '✗' : '✓';
		echo '<span title="' . esc_attr( ( '0' === $include ? 'Excluded' : 'Included' ) ) . '">' . esc_html( $icon ) . '</span> ';

		// Quick download link (admin only).
		$download_url = rest_url( 'clustova/v1/markdown/' . $post_id );
		echo '<a href="' . esc_url( $download_url ) . '" target="_blank" style="text-decoration:none;">⬇</a>';
	}

	/**
	 * Add bulk actions (placeholder for future).
	 *
	 * @param array $actions Existing actions.
	 * @return array
	 */
	public function add_bulk_actions( $actions ) {
		$actions['clst_regenerate_selected'] = esc_html__( 'Regenerate LLM cache (selected)', 'clustova-llms-txt-markdown-generator' );
		return $actions;
	}

	// ==================== REST handlers (static for easy registration) ====================

	/**
	 * Permission callback for admin REST.
	 *
	 * @return bool
	 */
	public static function rest_can_manage() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$wp_rest_nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ) : '';
		$nonce_is_valid = wp_verify_nonce( $wp_rest_nonce, 'wp_rest' );

		return false !== $nonce_is_valid;
	}

	/**
	 * GET /clustova/v1/llms/preview
	 */
	public static function rest_preview_llms( $request ) {
		$mode = $request->get_param( 'mode' ) ?: 'standard';
		return array(
			'content' => CLST_Llms_Generator::get_llms_txt( $mode ),
			'mode'    => $mode,
		);
	}

	/**
	 * POST /clustova/v1/llms/regenerate
	 */
	public static function rest_regenerate() {
		CLST_Llms_Generator::bust_cache();
		return array( 'success' => true, 'message' => 'Cache cleared and regenerated.' );
	}

	/**
	 * GET /clustova/v1/markdown/{id}
	 */
	public static function rest_get_markdown( $request ) {
		$id  = (int) $request->get_param( 'id' );
		$md  = CLST_Markdown_Converter::get_markdown( $id );
		$post = get_post( $id );

		if ( ! $md || ! $post ) {
			return new WP_Error( 'not_found', 'No Markdown available', array( 'status' => 404 ) );
		}

		$filename = sanitize_file_name( $post->post_name ) . '.md';

		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $md;
		exit;
	}

	/**
	 * POST /clustova/v1/export - streams a Markdown ZIP.
	 */
	public static function rest_export_zip( $request ) {
		$post_types = $request->get_param( 'post_types' );
		if ( ! is_array( $post_types ) ) {
			$post_types = array( 'post', 'page' );
		}
		$args = CLST_Exporter::build_query_args_from_types( $post_types );

		// This will set headers and exit.
		CLST_Exporter::stream_zip_download( $args );
		// Never reached.
	}

	/**
	 * Handle the admin-post.php form export (nonce + cap checked).
	 */
	public function handle_export_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'clustova-llms-txt-markdown-generator' ) );
		}
		check_admin_referer( 'clst_export', 'clst_export_nonce' );

		$post_types = isset( $_POST['post_types'] )
			? array_map( 'sanitize_key', (array) wp_unslash( $_POST['post_types'] ) )
			: array( 'post', 'page' );
		$args = CLST_Exporter::build_query_args_from_types( $post_types );

		CLST_Exporter::stream_zip_download( $args );
		exit;
	}
}
