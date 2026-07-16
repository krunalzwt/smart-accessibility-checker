<?php
/**
 * Class A11y_Fix_Applier
 *
 * Applies a single approved fix value to the post_content for a given violation.
 * Uses targeted string/regex mutations rather than full DOM parsing to preserve
 * Gutenberg block comment delimiters and other special markup.
 *
 * Each public apply method:
 *   1. Receives the current html_snippet and the approved value.
 *   2. Produces a mutated snippet.
 *   3. Calls str_replace_once() on post_content to swap old for new.
 *   4. Saves via wp_update_post() (creates a WP revision automatically).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_Fix_Applier {

	/**
	 * Main entry point. Validates inputs, locates the snippet in post_content,
	 * delegates to a rule-specific mutator, then saves.
	 *
	 * @param int    $post_id        The post ID.
	 * @param string $rule_id        The axe-core rule ID.
	 * @param string $selector       The CSS selector (used for matching only, not mutation).
	 * @param string $html_snippet   The original HTML snippet from the stored violation.
	 * @param string $approved_value The admin-reviewed value to apply.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public static function apply_fix( $post_id, $rule_id, $selector, $html_snippet, $approved_value ) {
		// Validate post.
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'invalid_post', __( 'Post not found.', 'smart-a11y-checker' ) );
		}

		$post_content = $post->post_content;

		// Locate the actual snippet in post_content (tolerating single/double quote and space differences).
		$actual_snippet = null;
		if ( false !== strpos( $post_content, $html_snippet ) ) {
			$actual_snippet = $html_snippet;
		} else {
			$regex = self::get_snippet_regex( $html_snippet );
			if ( preg_match( $regex, $post_content, $matches ) ) {
				$actual_snippet = $matches[0];
			}
		}

		// Fallback: try matching with normalized content.
		if ( ! $actual_snippet ) {
			$normalized_content = preg_replace( '/\s+/', ' ', $post_content );
			$normalized_snippet = preg_replace( '/\s+/', ' ', trim( $html_snippet ) );

			if ( false !== strpos( $normalized_content, $normalized_snippet ) ) {
				$post_content = $normalized_content;
				$actual_snippet = $normalized_snippet;
			}
		}

		if ( ! $actual_snippet ) {
			return new WP_Error(
				'snippet_not_found',
				__( 'The element to fix was not found in the current post content. Please re-scan this page before applying fixes.', 'smart-a11y-checker' )
			);
		}

		// Dispatch to rule-specific mutator.
		$mutated_snippet = self::mutate_snippet( $rule_id, $actual_snippet, $approved_value );

		if ( is_wp_error( $mutated_snippet ) ) {
			return $mutated_snippet;
		}

		if ( $mutated_snippet === $html_snippet ) {
			return new WP_Error( 'no_change', __( 'The fix produced no change in the HTML. The element may already be correct.', 'smart-a11y-checker' ) );
		}

		// Replace exactly the first occurrence (safe for Gutenberg: block delimiters are separate lines above/below).
		$new_content = self::str_replace_once( $html_snippet, $mutated_snippet, $post_content );

		// Save via wp_update_post — automatically creates a WP revision.
		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $new_content,
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Dispatches to the rule-specific mutation method.
	 *
	 * @param string $rule_id        The rule ID.
	 * @param string $html_snippet   Original HTML snippet.
	 * @param string $approved_value Admin-reviewed value.
	 * @return string|WP_Error Mutated snippet, or WP_Error.
	 */
	private static function mutate_snippet( $rule_id, $html_snippet, $approved_value ) {
		switch ( $rule_id ) {
			case 'image-alt':
				return self::apply_image_alt( $html_snippet, $approved_value );
			case 'link-name':
				return self::apply_link_name( $html_snippet, $approved_value );
			case 'button-name':
				return self::apply_button_name( $html_snippet, $approved_value );
			case 'label':
			case 'form-field-multiple-labels':
				return self::apply_label( $html_snippet, $approved_value );
			case 'heading-order':
				return self::apply_heading_order( $html_snippet, $approved_value );
			case 'duplicate-id':
				return self::apply_duplicate_id( $html_snippet, $approved_value );
			case 'aria-command-name':
				return self::apply_button_name( $html_snippet, $approved_value );
			case 'tabindex':
				return self::apply_tabindex( $html_snippet, $approved_value );
			default:
				return new WP_Error(
					'rule_not_supported',
					/* translators: %s is the rule ID */
					sprintf( __( 'Apply logic is not implemented for rule "%s".', 'smart-a11y-checker' ), $rule_id )
				);
		}
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: image-alt — set alt="value" on <img>
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Adds or replaces the alt attribute on an <img> tag.
	 *
	 * @param string $snippet        Original HTML snippet.
	 * @param string $approved_value Alt text to apply.
	 * @return string Mutated snippet.
	 */
	private static function apply_image_alt( $snippet, $approved_value ) {
		$escaped = esc_attr( $approved_value );

		// If alt= already exists (empty), replace it.
		if ( preg_match( '/\balt=["\'][^"\']*["\']/', $snippet ) ) {
			return preg_replace( '/\balt=["\'][^"\']*["\']/', 'alt="' . $escaped . '"', $snippet, 1 );
		}

		// If alt= doesn't exist, insert it before the closing > or />.
		return preg_replace( '/(\s*\/?>)$/', ' alt="' . $escaped . '"$1', $snippet, 1 );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: link-name — replace link text or add aria-label
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Sets accessible text for a link. If the link wraps only an image/icon (no text),
	 * adds aria-label. Otherwise replaces the inner text.
	 *
	 * @param string $snippet        Original HTML snippet.
	 * @param string $approved_value Accessible name to apply.
	 * @return string Mutated snippet.
	 */
	private static function apply_link_name( $snippet, $approved_value ) {
		$escaped = esc_attr( $approved_value );

		// Check if link has text content (between tags, ignoring child tags).
		// If inner content is just an <img> or <svg>, add aria-label.
		if ( preg_match( '/<a\b[^>]*>(.*?)<\/a>/is', $snippet, $m ) ) {
			$inner = trim( strip_tags( $m[1] ) );
			if ( empty( $inner ) ) {
				// No text — add aria-label to the <a> tag.
				return preg_replace( '/(<a\b)([^>]*>)/i', '$1 aria-label="' . $escaped . '"$2', $snippet, 1 );
			}
		}

		// Has text — replace inner text, preserving child tags (img, svg, span, etc.).
		// Simple approach: prepend accessible text as a visually hidden span before closing </a>.
		return preg_replace(
			'/(.*?)(<\/a>)/is',
			'$1<span class="screen-reader-text">' . esc_html( $approved_value ) . '</span>$2',
			$snippet,
			1
		);
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: button-name — set accessible name on <button>
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Sets accessible text for a button. Adds aria-label if empty, or adds type="button".
	 *
	 * @param string $snippet        Original HTML snippet.
	 * @param string $approved_value Accessible name or 'button' (for type attribute).
	 * @return string Mutated snippet.
	 */
	private static function apply_button_name( $snippet, $approved_value ) {
		$escaped = esc_attr( $approved_value );

		// Special case: suggestion source was structural_template → adding type="button".
		if ( 'button' === $approved_value && ! preg_match( '/\btype=["\']/', $snippet ) ) {
			return preg_replace( '/(<button\b)/i', '$1 type="button"', $snippet, 1 );
		}

		// Otherwise add aria-label.
		if ( preg_match( '/\baria-label=["\'][^"\']*["\']/', $snippet ) ) {
			// Replace existing.
			return preg_replace( '/\baria-label=["\'][^"\']*["\']/', 'aria-label="' . $escaped . '"', $snippet, 1 );
		}

		return preg_replace( '/(<button\b)/i', '$1 aria-label="' . $escaped . '"', $snippet, 1 );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: label — insert/correct <label for="..."> for an input
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Inserts a <label> before the input if one is missing, or corrects existing association.
	 *
	 * @param string $snippet        Original HTML snippet (should contain an <input>).
	 * @param string $approved_value Label text.
	 * @return string Mutated snippet.
	 */
	private static function apply_label( $snippet, $approved_value ) {
		$escaped_label = esc_html( $approved_value );

		// Get or generate an id for the input.
		if ( preg_match( '/\bid=["\']([^"\']+)["\']/', $snippet, $m ) ) {
			$input_id = $m[1];
		} else {
			// Generate a stable id from the name attribute or a hash.
			if ( preg_match( '/\bname=["\']([^"\']+)["\']/', $snippet, $mn ) ) {
				$input_id = sanitize_html_class( $mn[1] ) . '-field';
			} else {
				$input_id = 'field-' . substr( md5( $snippet ), 0, 8 );
			}
			// Add id to the input.
			$snippet = preg_replace( '/(<input\b)/i', '$1 id="' . esc_attr( $input_id ) . '"', $snippet, 1 );
		}

		$label_html = '<label for="' . esc_attr( $input_id ) . '">' . $escaped_label . '</label>';

		// Prepend label before the input.
		return $label_html . "\n" . $snippet;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: heading-order — change heading level tag
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Replaces the heading level in opening and closing heading tags.
	 *
	 * @param string $snippet        Original HTML snippet (e.g., <h4>Title</h4>).
	 * @param string $approved_value New heading tag (e.g., 'h3').
	 * @return string Mutated snippet.
	 */
	private static function apply_heading_order( $snippet, $approved_value ) {
		$new_tag = strtolower( preg_replace( '/[^h1-6]/', '', $approved_value ) );
		if ( ! preg_match( '/^h[1-6]$/', $new_tag ) ) {
			return new WP_Error( 'invalid_heading', __( 'Invalid heading tag level specified.', 'smart-a11y-checker' ) );
		}

		// Replace opening tag (preserving attributes).
		$snippet = preg_replace( '/(<)(h[1-6])(\b[^>]*>)/i', '$1' . $new_tag . '$3', $snippet, 1 );
		// Replace closing tag.
		$snippet = preg_replace( '/(<\/)(h[1-6])(>)/i', '$1' . $new_tag . '$3', $snippet, 1 );

		return $snippet;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Rule: duplicate-id — rename a duplicate id attribute
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Replaces the duplicate id attribute value with the approved (unique) value.
	 *
	 * @param string $snippet        Original HTML snippet.
	 * @param string $approved_value New unique id value.
	 * @return string Mutated snippet.
	 */
	private static function apply_duplicate_id( $snippet, $approved_value ) {
		$escaped = esc_attr( $approved_value );
		return preg_replace( '/\bid=["\'][^"\']+["\']/', 'id="' . $escaped . '"', $snippet, 1 );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Utility
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Replaces only the first occurrence of $search with $replace in $subject.
	 * Safe for Gutenberg content: block comment delimiters on other lines are untouched.
	 *
	 * @param string $search  String to search for.
	 * @param string $replace Replacement string.
	 * @param string $subject String to search in.
	 * @return string
	 */
	private static function str_replace_once( $search, $replace, $subject ) {
		$pos = strpos( $subject, $search );
		if ( false === $pos ) {
			return $subject;
		}
		return substr_replace( $subject, $replace, $pos, strlen( $search ) );
	}

	/**
	 * Converts an HTML snippet with potential quote/whitespace variations into a regex pattern.
	 *
	 * @param string $snippet Raw snippet.
	 * @return string Regex pattern.
	 */
	private static function get_snippet_regex( $snippet ) {
		// Escape special regex characters.
		$escaped = preg_quote( $snippet, '/' );
		// Replace single/double quotes with quote character class.
		$escaped = preg_replace( '/\\\\\'|\\\\"/', '[\'"]', $escaped );
		// Replace spaces with \s+ to tolerate whitespace changes.
		$escaped = preg_replace( '/\s+/', '\s+', $escaped );
		return '/' . $escaped . '/i';
	}

	/**
	 * Sets the tabindex attribute to the approved value (e.g. '0' or '-1'), or removes it if 'remove' is specified.
	 *
	 * @param string $snippet        Original HTML snippet.
	 * @param string $approved_value Tabindex value.
	 * @return string Mutated snippet.
	 */
	private static function apply_tabindex( $snippet, $approved_value ) {
		$lower_val = strtolower( trim( $approved_value ) );
		if ( 'remove' === $lower_val || '' === $lower_val ) {
			// Remove the tabindex attribute.
			return preg_replace( '/\s*tabindex=["\'][^"\']*["\']/', '', $snippet, 1 );
		}

		$escaped = esc_attr( $approved_value );
		if ( preg_match( '/\btabindex=["\'][^"\']*["\']/', $snippet ) ) {
			// Replace existing.
			return preg_replace( '/\btabindex=["\'][^"\']*["\']/', 'tabindex="' . $escaped . '"', $snippet, 1 );
		}

		// Insert before closing > or />.
		return preg_replace( '/(\s*\/?>)$/', ' tabindex="' . $escaped . '"$1', $snippet, 1 );
	}
}
