<?php
/**
 * Class A11y_Storage
 *
 * Handles reading, writing, and deleting accessibility scan results stored in postmeta.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_Storage {

	/**
	 * Meta key for full scan results.
	 */
	const META_RESULTS = '_a11y_scan_results';

	/**
	 * Meta key for scan timestamp.
	 */
	const META_TIMESTAMP = '_a11y_scan_timestamp';

	/**
	 * Meta key for severity summary.
	 */
	const META_SUMMARY = '_a11y_scan_summary';

	/**
	 * Saves accessibility violations for a specific post.
	 *
	 * @param int   $post_id    The post ID to save results for.
	 * @param array $violations Array of violations with keys: rule_id, impact, wcag_tags, help_text, help_url, selector, html_snippet.
	 * @return bool True on success, false on failure.
	 */
	public static function save_results( $post_id, array $violations ) {
		if ( ! get_post( $post_id ) ) {
			return false;
		}

		// Initialize severity counts.
		$severity_counts = array(
			'critical' => 0,
			'serious'  => 0,
			'moderate' => 0,
			'minor'    => 0,
		);

		// Sanitize and calculate summary.
		$sanitized_violations = array();
		foreach ( $violations as $violation ) {
			// Extract impact and ensure it matches expected values or map to minor.
			$impact = isset( $violation['impact'] ) ? sanitize_key( $violation['impact'] ) : 'minor';
			if ( array_key_exists( $impact, $severity_counts ) ) {
				$severity_counts[ $impact ]++;
			} else {
				// Fallback count as minor if it's an unrecognized impact.
				$severity_counts['minor']++;
			}

			// Sanitize arrays.
			$wcag_tags = isset( $violation['wcag_tags'] ) && is_array( $violation['wcag_tags'] )
				? array_map( 'sanitize_key', $violation['wcag_tags'] )
				: array();

			// Sanitize HTML snippet safely using wp_kses_post or esc_html depending on requirements.
			// html_snippet contains raw HTML for developer display, so we use wp_kses_post.
			$html_snippet = isset( $violation['html_snippet'] ) ? wp_kses_post( $violation['html_snippet'] ) : '';

			$sanitized_violations[] = array(
				'rule_id'        => isset( $violation['rule_id'] ) ? sanitize_key( $violation['rule_id'] ) : '',
				'impact'         => $impact,
				'wcag_tags'      => $wcag_tags,
				'help_text'      => isset( $violation['help_text'] ) ? sanitize_text_field( $violation['help_text'] ) : '',
				'help_url'       => isset( $violation['help_url'] ) ? esc_url_raw( $violation['help_url'] ) : '',
				'selector'       => isset( $violation['selector'] ) ? sanitize_text_field( $violation['selector'] ) : '',
				'html_snippet'   => $html_snippet,
				'fix_scope'      => isset( $violation['fix_scope'] ) ? sanitize_key( $violation['fix_scope'] ) : 'no_suggestion_available',
				'fix_suggestion' => isset( $violation['fix_suggestion'] ) ? sanitize_text_field( $violation['fix_suggestion'] ) : null,
				'fix_source'     => isset( $violation['fix_source'] ) ? sanitize_key( $violation['fix_source'] ) : null,
				'fix_confidence' => isset( $violation['fix_confidence'] ) ? sanitize_key( $violation['fix_confidence'] ) : null,
				'fix_status'     => isset( $violation['fix_status'] ) ? sanitize_key( $violation['fix_status'] ) : 'unfixed',
			);
		}

		// Update post meta fields.
		update_post_meta( $post_id, self::META_RESULTS, $sanitized_violations );
		update_post_meta( $post_id, self::META_TIMESTAMP, current_time( 'mysql' ) );
		update_post_meta( $post_id, self::META_SUMMARY, $severity_counts );

		// update_post_meta returns true if value was updated, false if value is the same.
		// To ensure we report success accurately, we can return true if no errors occurred.
		return true;
	}

	/**
	 * Retrieves full scan results for a specific post.
	 *
	 * @param int $post_id The post ID.
	 * @return array
	 */
	public static function get_results( $post_id ) {
		$violations = get_post_meta( $post_id, self::META_RESULTS, true );
		$timestamp  = get_post_meta( $post_id, self::META_TIMESTAMP, true );
		$summary    = get_post_meta( $post_id, self::META_SUMMARY, true );

		// Handle legacy JSON encoded data if any exists.
		if ( is_string( $violations ) && ! empty( $violations ) ) {
			$decoded = json_decode( $violations, true );
			if ( is_array( $decoded ) ) {
				$violations = $decoded;
			}
		}
		if ( is_string( $summary ) && ! empty( $summary ) ) {
			$decoded = json_decode( $summary, true );
			if ( is_array( $decoded ) ) {
				$summary = $decoded;
			}
		}

		// Ensure violations is an array
		if ( ! is_array( $violations ) ) {
			$violations = array();
		}

		return array(
			'violations' => $violations,
			'timestamp'  => ! empty( $timestamp ) ? $timestamp : null,
			'summary'    => is_array( $summary ) ? $summary : null,
		);
	}

	/**
	 * Retrieves only the summary counts for a specific post.
	 *
	 * @param int $post_id The post ID.
	 * @return array|null
	 */
	public static function get_summary( $post_id ) {
		$summary = get_post_meta( $post_id, self::META_SUMMARY, true );
		if ( is_string( $summary ) && ! empty( $summary ) ) {
			$decoded = json_decode( $summary, true );
			if ( is_array( $decoded ) ) {
				$summary = $decoded;
			}
		}
		return is_array( $summary ) ? $summary : null;
	}

	/**
	 * Retrieves only the scan timestamp for a specific post.
	 *
	 * @param int $post_id The post ID.
	 * @return string|null
	 */
	public static function get_timestamp( $post_id ) {
		$timestamp = get_post_meta( $post_id, self::META_TIMESTAMP, true );
		return ! empty( $timestamp ) ? $timestamp : null;
	}

	/**
	 * Updates the fix_status of a specific violation identified by rule_id + selector.
	 *
	 * @param int    $post_id    The post ID.
	 * @param string $rule_id    The axe-core rule ID (e.g. 'image-alt').
	 * @param string $selector   The CSS selector for the violation element.
	 * @param string $new_status One of: 'unfixed', 'applied', 'pending_rescan_confirmation'.
	 * @return bool True if a matching violation was found and updated, false otherwise.
	 */
	public static function update_violation_status( $post_id, $rule_id, $selector, $new_status ) {
		$violations = get_post_meta( $post_id, self::META_RESULTS, true );

		if ( is_string( $violations ) && ! empty( $violations ) ) {
			$decoded = json_decode( $violations, true );
			if ( is_array( $decoded ) ) {
				$violations = $decoded;
			}
		}

		if ( ! is_array( $violations ) ) {
			return false;
		}

		$allowed_statuses = array( 'unfixed', 'applied', 'pending_rescan_confirmation' );
		if ( ! in_array( $new_status, $allowed_statuses, true ) ) {
			return false;
		}

		$updated = false;
		foreach ( $violations as &$violation ) {
			if (
				isset( $violation['rule_id'], $violation['selector'] ) &&
				$violation['rule_id'] === sanitize_key( $rule_id ) &&
				$violation['selector'] === sanitize_text_field( $selector )
			) {
				$violation['fix_status'] = $new_status;
				$updated = true;
				break;
			}
		}
		unset( $violation );

		if ( $updated ) {
			update_post_meta( $post_id, self::META_RESULTS, $violations );
		}

		return $updated;
	}

	/**
	 * Deletes accessibility results for a specific post.
	 *
	 * @param int $post_id The post ID.
	 */
	public static function delete_results( $post_id ) {
		delete_post_meta( $post_id, self::META_RESULTS );
		delete_post_meta( $post_id, self::META_TIMESTAMP );
		delete_post_meta( $post_id, self::META_SUMMARY );
	}

	/**
	 * Deletes all accessibility scan postmeta keys across all posts (for uninstall).
	 */
	public static function cleanup_all_meta() {
		global $wpdb;

		// Use safe delete query to remove the 3 meta keys from wp_postmeta.
		$keys_to_delete = array( self::META_RESULTS, self::META_TIMESTAMP, self::META_SUMMARY );
		foreach ( $keys_to_delete as $key ) {
			$wpdb->delete(
				$wpdb->postmeta,
				array( 'meta_key' => $key ),
				array( '%s' )
			);
		}
	}
}
