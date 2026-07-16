<?php
/**
 * Plugin Name:       Smart Accessibility Checker
 * Plugin URI:        https://example.com/smart-accessibility-checker
 * Description:       A developer and editor tool to run on-demand accessibility scans using axe-core and display visual pins for WCAG violations directly on the front-end.
 * Version:           1.0.0
 * Author:            Antigravity Pair Program
 * Text Domain:       smart-a11y-checker
 * Domain Path:       /languages
 * Requires PHP:      7.4
 * Requires WP:       5.8
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define plugin-wide constants.
define( 'SAC_VERSION', '1.0.0' );
define( 'SAC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SAC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SAC_PLUGIN_FILE', __FILE__ );

// Load classes.
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-storage.php';
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-fix-suggester.php';
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-fix-applier.php';
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-rest.php';
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-admin.php';
require_once SAC_PLUGIN_DIR . 'includes/class-a11y-frontend.php';

/**
 * Initialize the plugin classes.
 */
function sac_initialize_plugin() {
	// Initialize storage, rest, admin, and frontend components.
	new A11y_REST();
	new A11y_Admin();
	new A11y_Frontend();
}
add_action( 'plugins_loaded', 'sac_initialize_plugin' );

/**
 * Register uninstall hook for cleanup.
 */
register_uninstall_hook( __FILE__, 'sac_uninstall_plugin' );

/**
 * Cleanup database on uninstall.
 */
function sac_uninstall_plugin() {
	if ( class_exists( 'A11y_Storage' ) ) {
		A11y_Storage::cleanup_all_meta();
	}
}
