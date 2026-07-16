<?php
/**
 * Class A11y_Admin
 *
 * Handles the admin menu, options page, and admin assets.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_Admin {

	/**
	 * Holds the admin page hook suffix.
	 *
	 * @var string
	 */
	private $page_hook;

	/**
	 * Constructor. Registers hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Registers the top-level admin menu page.
	 */
	public function register_menu_page() {
		$this->page_hook = add_menu_page(
			__( 'Accessibility Checker', 'smart-a11y-checker' ),
			__( 'Accessibility Checker', 'smart-a11y-checker' ),
			'manage_options',
			'smart-accessibility-checker',
			array( $this, 'render_admin_page' ),
			'dashicons-universal-access-alt',
			80 // Position after Settings
		);
	}

	/**
	 * Enqueues assets only on the accessibility checker admin page.
	 *
	 * @param string $hook_suffix The current admin page hook.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->page_hook ) {
			return;
		}

		// Enqueue styling.
		wp_enqueue_style(
			'sac-admin-scan-css',
			plugins_url( 'assets/admin/scan.css', SAC_PLUGIN_FILE ),
			array(),
			SAC_VERSION
		);

		wp_enqueue_style(
			'sac-admin-fix-review-css',
			plugins_url( 'assets/admin/fix-review.css', SAC_PLUGIN_FILE ),
			array( 'sac-admin-scan-css' ),
			SAC_VERSION
		);

		// Enqueue JS script.
		wp_enqueue_script(
			'sac-admin-scan-js',
			plugins_url( 'assets/admin/scan.js', SAC_PLUGIN_FILE ),
			array(),
			SAC_VERSION,
			true
		);

		// Pass data to Javascript.
		wp_localize_script(
			'sac-admin-scan-js',
			'sacData',
			array(
				'rest_url'           => esc_url_raw( rest_url( 'a11y-checker/v1/' ) ),
				'nonce'              => wp_create_nonce( 'wp_rest' ),
				'axe_script_url'     => plugins_url( 'assets/vendor/axe.min.js', SAC_PLUGIN_FILE ),
				'scannable_endpoint' => esc_url_raw( rest_url( 'a11y-checker/v1/scannable-content' ) ),
				'results_endpoint'   => esc_url_raw( rest_url( 'a11y-checker/v1/results' ) ),
				'apply_fix_endpoint' => esc_url_raw( rest_url( 'a11y-checker/v1/apply-fix' ) ),
			)
		);
	}

	/**
	 * Renders the admin settings and scanning interface.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'smart-a11y-checker' ) );
		}

		// Include the HTML template.
		$template_path = SAC_PLUGIN_DIR . 'templates/admin-scan-page.php';
		if ( file_exists( $template_path ) ) {
			include $template_path;
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Template file not found.', 'smart-a11y-checker' ) . '</p></div>';
		}
	}
}
