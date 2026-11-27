<?php
/**
 * Plugin Name:       Clustova LLMs.txt - Markdown Generator
 * Description:       Generate llms.txt, llms-full.txt, and Markdown exports from WordPress content for AI discovery and reuse.
 * Version:           1.0.24
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            phpdocs
 * Author URI:        https://clustova.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       clustova-llms-txt-markdown-generator
 * Domain Path:       /languages
 *
 * @package           Clustova_LLMs_Txt_Markdown_Generator
 * @since             1.0.0
 * @author            Clustova
 * @license           GPL-2.0-or-later
 *
 * This plugin generates and serves llms.txt and llms-full.txt files per the
 * specification at https://llmstxt.org/, along with optional .md versions of content.
 */

/**
 * Main plugin bootstrap file.
 *
 * The directory name and this main file MUST match the plugin slug
 * (derived from the Plugin Name, lowercase with hyphens).
 * Text Domain must exactly match the slug.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CLST_VERSION', '1.0.24' );
define( 'CLST_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CLST_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CLST_OPTION_NAME', 'clustova_llms_txt_options' );
define( 'CLST_TEXT_DOMAIN', 'clustova-llms-txt-markdown-generator' );

require_once CLST_PLUGIN_DIR . 'includes/class-plugin.php';
require_once CLST_PLUGIN_DIR . 'includes/class-llms-generator.php';
require_once CLST_PLUGIN_DIR . 'includes/class-markdown-converter.php';
require_once CLST_PLUGIN_DIR . 'includes/class-rewrites.php';
require_once CLST_PLUGIN_DIR . 'includes/class-exporter.php';

/**
 * Initialize the plugin.
 */
function CLST_init() {
	$plugin = new CLST_Plugin();
	$plugin->run();
}
add_action( 'plugins_loaded', 'CLST_init' );

/**
 * Activation hook.
 */
function CLST_activate() {
	// Set default options if none exist.
	$defaults = CLST_Llms_Generator::get_default_options();
	if ( false === get_option( CLST_OPTION_NAME ) ) {
		update_option( CLST_OPTION_NAME, $defaults );
	}

	// Add rewrite rules for llms.txt and .md endpoints.
	CLST_Rewrites::add_rewrite_rules();
	flush_rewrite_rules( true ); // hard flush to update .htaccess
}
register_activation_hook( __FILE__, 'CLST_activate' );

/**
 * Deactivation hook.
 */
function CLST_deactivate() {
	// Clean rewrite rules.
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'CLST_deactivate' );

// Load WP-CLI commands early when available.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once CLST_PLUGIN_DIR . 'includes/class-cli.php';
}
