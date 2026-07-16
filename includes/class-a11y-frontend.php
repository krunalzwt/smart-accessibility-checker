<?php
/**
 * Class A11y_Frontend
 *
 * Enqueues assets for the accessibility checker front-end toggle and overlay.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_Frontend {

	/**
	 * Constructor. Registers hooks.
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
	}

	/**
	 * Enqueues frontend scripts and styles if the current page has scan results.
	 */
	public function enqueue_frontend_assets() {
		// Only show for users who can manage options (administrators).
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Only enqueue on singular pages.
		if ( ! is_singular() ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		// Retrieve stored results.
		$results = get_post_meta( $post_id, '_a11y_scan_results', true );
		if ( empty( $results ) ) {
			return;
		}

		// Enqueue overlay styles.
		wp_enqueue_style(
			'sac-frontend-overlay-css',
			plugins_url( 'assets/frontend/overlay.css', SAC_PLUGIN_FILE ),
			array(),
			SAC_VERSION
		);

		// Enqueue overlay JS.
		wp_enqueue_script(
			'sac-frontend-overlay-js',
			plugins_url( 'assets/frontend/overlay.js', SAC_PLUGIN_FILE ),
			array(),
			SAC_VERSION,
			true
		);

		wp_localize_script(
			'sac-frontend-overlay-js',
			'sacFrontendData',
			array(
				'post_id'    => $post_id,
				'rest_url'   => esc_url_raw( rest_url( 'a11y-checker/v1/results/' ) ),
				'violations' => wp_json_encode( $results ),
			)
		);
	}
}
