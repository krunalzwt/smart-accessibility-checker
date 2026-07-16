<?php
/**
 * Class A11y_REST
 *
 * Registers WP REST API endpoints for the Smart Accessibility Checker.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_REST {

	/**
	 * Namespace for the REST routes.
	 */
	const NAMESPACE = 'a11y-checker/v1';

	/**
	 * Constructor. Registers hooks.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers REST API routes.
	 */
	public function register_routes() {
		// POST /results - Save scan results for a page.
		register_rest_route(
			self::NAMESPACE,
			'/results',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_results' ),
				'permission_callback' => array( $this, 'check_write_permission' ),
				'args'                => array(
					'post_id'    => array(
						'required'          => true,
						'validate_callback' => array( $this, 'validate_post_id' ),
						'sanitize_callback' => 'absint',
					),
					'violations' => array(
						'required'          => true,
						'validate_callback' => array( $this, 'validate_violations' ),
					),
				),
			)
		);

		// GET /results/{post_id} - Retrieve stored results for front-end.
		register_rest_route(
			self::NAMESPACE,
			'/results/(?P<post_id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_results' ),
				'permission_callback' => array( $this, 'check_read_permission' ),
				'args'                => array(
					'post_id' => array(
						'validate_callback' => array( $this, 'validate_post_id' ),
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// GET /scannable-content - Retrieve pages and post types scannable.
		register_rest_route(
			self::NAMESPACE,
			'/scannable-content',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_scannable_content' ),
				'permission_callback' => array( $this, 'check_write_permission' ), // Scanning UI is admin-only.
				'args'                => array(
					'post_types' => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		// POST /apply-fix - Apply an approved fix value to post_content.
		register_rest_route(
			self::NAMESPACE,
			'/apply-fix',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'apply_fix' ),
				'permission_callback' => array( $this, 'check_write_permission' ),
				'args'                => array(
					'post_id'        => array(
						'required'          => true,
						'validate_callback' => array( $this, 'validate_post_id' ),
						'sanitize_callback' => 'absint',
					),
					'rule_id'        => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
					'selector'       => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'html_snippet'   => array(
						'required'          => true,
						'sanitize_callback' => 'wp_unslash',
					),
					'approved_value' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for write operations.
	 */
	public function check_write_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for reading results.
	 * Returns true by default, allowing public toggle loading on the front-end.
	 */
	public function check_read_permission() {
		return true;
	}

	/**
	 * Validates if the post ID is a valid, existing post.
	 */
	public function validate_post_id( $value ) {
		$post_id = absint( $value );
		return $post_id > 0 && (bool) get_post( $post_id );
	}

	/**
	 * Validates the structure of the violations array.
	 */
	public function validate_violations( $value ) {
		return is_array( $value );
	}

	/**
	 * Callback for POST /results. Saves scan findings.
	 */
	public function save_results( WP_REST_Request $request ) {
		$post_id    = $request->get_param( 'post_id' );
		$violations = $request->get_param( 'violations' );

		// Process and sanitize violations array before saving
		$sanitized_violations = array();
		foreach ( $violations as $violation ) {
			if ( ! is_array( $violation ) ) {
				continue;
			}

			// Parse WCAG tags array
			$wcag_tags = isset( $violation['wcag_tags'] ) && is_array( $violation['wcag_tags'] )
				? array_map( 'sanitize_key', $violation['wcag_tags'] )
				: array();

			// Sanitize html_snippet safely
			$html_snippet = isset( $violation['html_snippet'] ) ? wp_kses_post( $violation['html_snippet'] ) : '';

			$sanitized_violations[] = array(
				'rule_id'      => isset( $violation['rule_id'] ) ? sanitize_key( $violation['rule_id'] ) : '',
				'impact'       => isset( $violation['impact'] ) ? sanitize_key( $violation['impact'] ) : 'minor',
				'wcag_tags'    => $wcag_tags,
				'help_text'    => isset( $violation['help_text'] ) ? sanitize_text_field( $violation['help_text'] ) : '',
				'help_url'     => isset( $violation['help_url'] ) ? esc_url_raw( $violation['help_url'] ) : '',
				'selector'     => isset( $violation['selector'] ) ? sanitize_text_field( $violation['selector'] ) : '',
				'html_snippet' => $html_snippet,
			);
		}

		// Enrich violations with fix_* suggestion fields (server-side, before save).
		$sanitized_violations = A11y_Fix_Suggester::enrich_violations( $post_id, $sanitized_violations );

		$success = A11y_Storage::save_results( $post_id, $sanitized_violations );

		if ( ! $success ) {
			return new WP_Error(
				'sac_save_failed',
				__( 'Failed to save scan results.', 'smart-a11y-checker' ),
				array( 'status' => 500 )
			);
		}

		$summary = A11y_Storage::get_summary( $post_id );

		return new WP_REST_Response(
			array(
				'success' => true,
				'summary' => $summary,
			),
			200
		);
	}

	/**
	 * Callback for POST /apply-fix. Applies an approved fix value to post_content.
	 */
	public function apply_fix( WP_REST_Request $request ) {
		$post_id        = $request->get_param( 'post_id' );
		$rule_id        = $request->get_param( 'rule_id' );
		$selector       = $request->get_param( 'selector' );
		$html_snippet   = $request->get_param( 'html_snippet' );
		$approved_value = $request->get_param( 'approved_value' );

		// Validate inputs.
		if ( empty( $rule_id ) || empty( $html_snippet ) || empty( $approved_value ) ) {
			return new WP_Error(
				'sac_invalid_input',
				__( 'Missing required fields: rule_id, html_snippet, or approved_value.', 'smart-a11y-checker' ),
				array( 'status' => 400 )
			);
		}

		// Attempt to apply the fix.
		$result = A11y_Fix_Applier::apply_fix( $post_id, $rule_id, $selector, $html_snippet, $approved_value );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => 400 )
			);
		}

		// Update the violation's fix_status in postmeta.
		A11y_Storage::update_violation_status( $post_id, $rule_id, $selector, 'pending_rescan_confirmation' );

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Fix applied successfully. Re-scan this page to confirm.', 'smart-a11y-checker' ),
			),
			200
		);
	}

	/**
	 * Callback for GET /results/{post_id}. Retrieves stored results.
	 */
	public function get_results( WP_REST_Request $request ) {
		$post_id = $request->get_param( 'post_id' );
		$data    = A11y_Storage::get_results( $post_id );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Callback for GET /scannable-content. Retrieves pages/posts list.
	 */
	public function get_scannable_content( WP_REST_Request $request ) {
		$post_types_param = $request->get_param( 'post_types' );
		if ( ! empty( $post_types_param ) ) {
			$post_types = array_map( 'sanitize_key', explode( ',', $post_types_param ) );
		} else {
			// Query all public post types that are show_in_rest or scannable.
			// By default, query post and page.
			$post_types = array( 'post', 'page' );
		}

		$args = array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);

		$posts = get_posts( $args );
		$items = array();

		foreach ( $posts as $post ) {
			$p_id = $post->ID;
			$items[] = array(
				'id'        => $p_id,
				'title'     => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'type'      => $post->post_type,
				'url'       => get_permalink( $post ),
				'last_scan' => A11y_Storage::get_timestamp( $p_id ),
			);
		}

		return new WP_REST_Response(
			array(
				'items' => $items,
			),
			200
		);
	}
}
