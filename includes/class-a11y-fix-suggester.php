<?php
/**
 * Class A11y_Fix_Suggester
 *
 * Generates deterministic, rule-based fix suggestions for accessibility violations.
 * Priority order: media library → sibling markup → site config → structural → icon lookup → URL slug → filename.
 * No AI/LLM calls are used. All sources are purely data already present in WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class A11y_Fix_Suggester {

	/**
	 * Fixable rule IDs mapped to their suggestion source methods (in priority order).
	 */
	const RULE_SOURCE_MAP = array(
		'image-alt'                  => array( 'media_library', 'sibling_markup', 'filename' ),
		'label'                      => array( 'sibling_markup', 'structural_template' ),
		'form-field-multiple-labels' => array( 'sibling_markup' ),
		'html-has-lang'              => array( 'site_config' ),
		'html-lang-valid'            => array( 'site_config' ),
		'button-name'                => array( 'icon_lookup', 'structural_template' ),
		'aria-command-name'          => array( 'icon_lookup', 'structural_template' ),
		'link-name'                  => array( 'icon_lookup', 'url_slug' ),
		'duplicate-id'               => array( 'structural_template' ),
		'heading-order'              => array( 'structural_template' ),
		'tabindex'                   => array( 'structural_template' ),
	);

	/**
	 * Icon class → accessible label lookup table (Priority 5).
	 * Covers common Font Awesome, Dashicons, and generic icon patterns.
	 */
	const ICON_LOOKUP = array(
		// Font Awesome
		'fa-search'        => 'Search',
		'fa-close'         => 'Close',
		'fa-times'         => 'Close',
		'fa-bars'          => 'Menu',
		'fa-home'          => 'Home',
		'fa-user'          => 'User profile',
		'fa-envelope'      => 'Contact',
		'fa-phone'         => 'Phone',
		'fa-cart'          => 'Shopping cart',
		'fa-shopping-cart' => 'Shopping cart',
		'fa-trash'         => 'Delete',
		'fa-edit'          => 'Edit',
		'fa-pencil'        => 'Edit',
		'fa-share'         => 'Share',
		'fa-download'      => 'Download',
		'fa-upload'        => 'Upload',
		'fa-print'         => 'Print',
		'fa-play'          => 'Play',
		'fa-pause'         => 'Pause',
		'fa-stop'          => 'Stop',
		'fa-chevron-left'  => 'Previous',
		'fa-chevron-right' => 'Next',
		'fa-arrow-left'    => 'Back',
		'fa-arrow-right'   => 'Next',
		// Dashicons
		'dashicons-search'         => 'Search',
		'dashicons-menu'           => 'Menu',
		'dashicons-admin-home'     => 'Home',
		'dashicons-admin-users'    => 'Users',
		'dashicons-email'          => 'Email',
		'dashicons-phone'          => 'Phone',
		'dashicons-cart'           => 'Cart',
		'dashicons-trash'          => 'Delete',
		'dashicons-edit'           => 'Edit',
		'dashicons-share'          => 'Share',
		'dashicons-download'       => 'Download',
		'dashicons-upload'         => 'Upload',
		'dashicons-print'          => 'Print',
		'dashicons-controls-play'  => 'Play',
		'dashicons-controls-pause' => 'Pause',
		'dashicons-arrow-left'     => 'Previous',
		'dashicons-arrow-right'    => 'Next',
		// Generic patterns
		'icon-search'   => 'Search',
		'icon-close'    => 'Close',
		'icon-menu'     => 'Menu',
		'icon-home'     => 'Home',
		'icon-user'     => 'User profile',
		'icon-cart'     => 'Cart',
		'icon-delete'   => 'Delete',
		'icon-edit'     => 'Edit',
		'icon-share'    => 'Share',
		'icon-download' => 'Download',
		'icon-print'    => 'Print',
		'icon-play'     => 'Play',
		'icon-pause'    => 'Pause',
		'icon-prev'     => 'Previous',
		'icon-next'     => 'Next',
		'icon-back'     => 'Back',
		'icon-forward'  => 'Forward',
	);

	/**
	 * Main entry point. Takes an array of violations and enriches each with fix_* fields.
	 *
	 * @param int   $post_id    The post ID.
	 * @param array $violations Array of violation objects from axe-core.
	 * @return array Enriched violations array.
	 */
	public static function enrich_violations( $post_id, array $violations ) {
		$post_content = get_post_field( 'post_content', $post_id );

		foreach ( $violations as &$violation ) {
			// Initialize fix fields with defaults.
			$violation['fix_scope']      = 'no_suggestion_available';
			$violation['fix_suggestion'] = null;
			$violation['fix_source']     = null;
			$violation['fix_confidence'] = null;
			$violation['fix_status']     = 'unfixed';

			$rule_id = isset( $violation['rule_id'] ) ? $violation['rule_id'] : '';

			// Only process rules that have suggestion sources.
			if ( ! isset( self::RULE_SOURCE_MAP[ $rule_id ] ) ) {
				continue;
			}

			// Step 1: check fix_scope — can this element be found in post_content?
			$scope = self::check_fix_scope( $post_content, $violation );
			$violation['fix_scope'] = $scope;

			if ( 'content_sourced' !== $scope ) {
				continue;
			}

			// Step 2: walk priority list for this rule.
			$sources = self::RULE_SOURCE_MAP[ $rule_id ];
			foreach ( $sources as $source ) {
				$result = self::try_source( $source, $post_id, $violation, $post_content );
				if ( null !== $result ) {
					$violation['fix_suggestion'] = $result['value'];
					$violation['fix_source']     = $result['source'];
					$violation['fix_confidence'] = $result['confidence'];
					break;
				}
			}
		}
		unset( $violation );

		return $violations;
	}

	/**
	 * Checks whether the violation's html_snippet can be found in post_content.
	 *
	 * @param string $post_content Raw post_content.
	 * @param array  $violation    The violation object.
	 * @return string 'content_sourced' | 'not_editable' | 'no_suggestion_available'
	 */
	private static function check_fix_scope( $post_content, array $violation ) {
		if ( empty( $post_content ) ) {
			return 'not_editable';
		}

		$html_snippet = isset( $violation['html_snippet'] ) ? trim( $violation['html_snippet'] ) : '';

		if ( empty( $html_snippet ) ) {
			return 'no_suggestion_available';
		}

		// Try direct match.
		if ( false !== strpos( $post_content, $html_snippet ) ) {
			return 'content_sourced';
		}

		// Try normalized comparison to ignore quotes, extra spaces, and case differences.
		$normalized_content = self::normalize_for_comparison( $post_content );
		$normalized_snippet = self::normalize_for_comparison( $html_snippet );

		if ( false !== strpos( $normalized_content, $normalized_snippet ) ) {
			return 'content_sourced';
		}

		return 'not_editable';
	}

	/**
	 * Normalizes quotes, whitespace, and case of a string to make HTML matching robust.
	 *
	 * @param string $string Raw HTML string.
	 * @return string Normalized string.
	 */
	private static function normalize_for_comparison( $string ) {
		// Collapse multiple spaces/newlines.
		$string = preg_replace( '/\s+/', ' ', $string );
		// Normalize single quotes to double quotes.
		$string = str_replace( "'", '"', $string );
		// Remove spaces around equal signs in attributes (e.g. src = "..." -> src="...").
		$string = preg_replace( '/\s*=\s*/', '=', $string );
		// Convert to lowercase for case-insensitive matching.
		return strtolower( trim( $string ) );
	}

	/**
	 * Dispatches to the correct suggestion source method.
	 *
	 * @param string $source       Source key from RULE_SOURCE_MAP.
	 * @param int    $post_id      The post ID.
	 * @param array  $violation    The violation object.
	 * @param string $post_content Raw post_content.
	 * @return array|null Array with 'value', 'source', 'confidence' keys, or null if source produces nothing.
	 */
	private static function try_source( $source, $post_id, array $violation, $post_content ) {
		switch ( $source ) {
			case 'media_library':
				return self::suggest_from_media_library( $violation );
			case 'sibling_markup':
				return self::suggest_from_sibling_markup( $violation );
			case 'site_config':
				return self::suggest_from_site_config( $violation );
			case 'structural_template':
				return self::suggest_from_structural_template( $violation );
			case 'icon_lookup':
				return self::suggest_from_icon_lookup( $violation );
			case 'url_slug':
				return self::suggest_from_url_slug( $violation );
			case 'filename':
				return self::suggest_from_filename( $violation );
		}
		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 1: WP Media Library alt/title metadata
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Looks up the WP Media Library alt text for the image in the violation snippet.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_media_library( array $violation ) {
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';

		// Extract src from <img> tag.
		if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/', $snippet, $matches ) ) {
			return null;
		}

		$src_url = $matches[1];

		// Find attachment ID from URL.
		$attachment_id = attachment_url_to_postid( $src_url );

		if ( ! $attachment_id ) {
			// Try without query string.
			$clean_src = strtok( $src_url, '?' );
			$attachment_id = attachment_url_to_postid( $clean_src );
		}

		if ( ! $attachment_id ) {
			return null;
		}

		// Read the stored alt text.
		$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( ! empty( $alt ) ) {
			return array(
				'value'      => trim( $alt ),
				'source'     => 'media_library_alt',
				'confidence' => 'high',
			);
		}

		// Fallback: title of attachment.
		$title = get_the_title( $attachment_id );
		if ( ! empty( $title ) ) {
			return array(
				'value'      => trim( $title ),
				'source'     => 'media_library_title',
				'confidence' => 'high',
			);
		}

		// Fallback: caption.
		$post = get_post( $attachment_id );
		if ( $post && ! empty( $post->post_excerpt ) ) {
			return array(
				'value'      => trim( $post->post_excerpt ),
				'source'     => 'media_library_caption',
				'confidence' => 'high',
			);
		}

		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 2: Sibling/associated markup (figcaption, title attr, label text)
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Extracts a suggestion from sibling/associated markup in the snippet.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_sibling_markup( array $violation ) {
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';
		$rule_id = isset( $violation['rule_id'] ) ? $violation['rule_id'] : '';

		if ( 'image-alt' === $rule_id || 'label' === $rule_id ) {
			// Look for title attribute on the img/input.
			if ( preg_match( '/\btitle=["\']([^"\']+)["\']/', $snippet, $m ) && ! empty( $m[1] ) ) {
				return array(
					'value'      => trim( $m[1] ),
					'source'     => 'title_attribute',
					'confidence' => 'high',
				);
			}
		}

		if ( 'label' === $rule_id || 'form-field-multiple-labels' === $rule_id ) {
			// Look for placeholder attribute on the input as a label fallback.
			if ( preg_match( '/\bplaceholder=["\']([^"\']+)["\']/', $snippet, $m ) && ! empty( $m[1] ) ) {
				return array(
					'value'      => trim( $m[1] ),
					'source'     => 'placeholder_text',
					'confidence' => 'high',
				);
			}
		}

		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 3: WordPress site configuration
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Derives a suggestion from WordPress site configuration.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_site_config( array $violation ) {
		$rule_id = isset( $violation['rule_id'] ) ? $violation['rule_id'] : '';

		if ( 'html-has-lang' === $rule_id || 'html-lang-valid' === $rule_id ) {
			// Map WP locale to BCP-47 format (e.g. en_US → en-US, fr_FR → fr-FR).
			$locale    = get_locale();
			$lang_code = str_replace( '_', '-', $locale );

			return array(
				'value'      => $lang_code,
				'source'     => 'site_locale',
				'confidence' => 'high',
			);
		}

		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 4: Structural / mechanical templates
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Generates mechanically correct suggestions for structural violations.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_structural_template( array $violation ) {
		$rule_id = isset( $violation['rule_id'] ) ? $violation['rule_id'] : '';
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';

		if ( 'button-name' === $rule_id || 'aria-command-name' === $rule_id ) {
			// Add type="button" suggestion.
			return array(
				'value'      => 'button',
				'source'     => 'structural_template',
				'confidence' => 'high',
			);
		}

		if ( 'tabindex' === $rule_id ) {
			// Suggest standard focusable tabindex (0) to replace positive values.
			return array(
				'value'      => '0',
				'source'     => 'structural_template',
				'confidence' => 'high',
			);
		}

		if ( 'heading-order' === $rule_id ) {
			// Suggest the correct heading level (one level down from parent h-tag).
			// Extract current heading level from snippet.
			if ( preg_match( '/<h([1-6])/i', $snippet, $m ) ) {
				$current_level = (int) $m[1];
				// Suggest one level up (lower number = higher importance).
				$suggested_level = max( 1, $current_level - 1 );
				return array(
					'value'      => "h{$suggested_level}",
					'source'     => 'structural_template',
					'confidence' => 'medium',
				);
			}
		}

		if ( 'duplicate-id' === $rule_id ) {
			// Extract the duplicate id value and suggest a suffixed replacement.
			if ( preg_match( '/\bid=["\']([^"\']+)["\']/', $snippet, $m ) ) {
				return array(
					'value'      => $m[1] . '-2',
					'source'     => 'structural_template',
					'confidence' => 'medium',
				);
			}
		}

		if ( 'label' === $rule_id ) {
			// Suggest input name/id as a basis for a label.
			if ( preg_match( '/\bname=["\']([^"\']+)["\']/', $snippet, $m ) ) {
				$label = ucwords( str_replace( array( '-', '_' ), ' ', $m[1] ) );
				return array(
					'value'      => $label,
					'source'     => 'structural_template',
					'confidence' => 'medium',
				);
			}
		}

		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 5: Icon class lookup table
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Looks up a label from the icon class map.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_icon_lookup( array $violation ) {
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';

		// Extract class attributes from the snippet.
		if ( ! preg_match( '/\bclass=["\']([^"\']+)["\']/', $snippet, $m ) ) {
			return null;
		}

		$classes = preg_split( '/\s+/', trim( $m[1] ) );
		foreach ( $classes as $class ) {
			if ( isset( self::ICON_LOOKUP[ $class ] ) ) {
				return array(
					'value'      => self::ICON_LOOKUP[ $class ],
					'source'     => 'icon_class_lookup',
					'confidence' => 'medium',
				);
			}
		}

		return null;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 6: URL / slug parsing for link text
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Humanizes the URL slug as a label for empty links.
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_url_slug( array $violation ) {
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';

		if ( ! preg_match( '/\bhref=["\']([^"\']+)["\']/', $snippet, $m ) ) {
			return null;
		}

		$href = $m[1];

		// Skip anchor-only or empty hrefs.
		if ( empty( $href ) || '#' === $href || '#' === substr( $href, 0, 1 ) ) {
			return null;
		}

		// Parse the path.
		$path = parse_url( $href, PHP_URL_PATH );
		if ( empty( $path ) ) {
			return null;
		}

		// Get the last non-empty path segment.
		$parts = array_filter( explode( '/', $path ) );
		if ( empty( $parts ) ) {
			return null;
		}

		$slug = end( $parts );

		// Strip file extension if present.
		$slug = preg_replace( '/\.[a-zA-Z0-9]+$/', '', $slug );

		// Humanize: replace hyphens/underscores with spaces, title case.
		$label = ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );

		if ( empty( trim( $label ) ) ) {
			return null;
		}

		return array(
			'value'      => $label,
			'source'     => 'url_slug',
			'confidence' => 'medium',
		);
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Priority 7: Image filename parsing (lowest confidence, fallback only)
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Derives a draft alt text from the image filename (last resort).
	 *
	 * @param array $violation The violation object.
	 * @return array|null
	 */
	private static function suggest_from_filename( array $violation ) {
		$snippet = isset( $violation['html_snippet'] ) ? $violation['html_snippet'] : '';

		if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/', $snippet, $m ) ) {
			return null;
		}

		$src = $m[1];

		// Get the filename portion.
		$path     = parse_url( $src, PHP_URL_PATH );
		$filename = pathinfo( $path, PATHINFO_FILENAME );

		if ( empty( $filename ) ) {
			return null;
		}

		// Strip common junk tokens: numbers, final, v2, img, copy, dsc, p, etc.
		$junk_patterns = array(
			'/\b(final|v\d+|img|copy|dsc|photo|image|pic|picture|tmp|temp|new|old|web|sm|lg|md|xl|2x|3x|\d{4,})\b/i',
			'/[\-_]+/',  // Replace separators with space.
			'/\s{2,}/',  // Collapse multiple spaces.
		);

		$label = $filename;
		$label = preg_replace( $junk_patterns[0], ' ', $label );
		$label = preg_replace( $junk_patterns[1], ' ', $label );
		$label = preg_replace( $junk_patterns[2], ' ', $label );
		$label = trim( $label );
		$label = ucfirst( strtolower( $label ) );

		if ( empty( $label ) || strlen( $label ) < 3 ) {
			return null;
		}

		return array(
			'value'      => $label,
			'source'     => 'filename_parsed',
			'confidence' => 'low',
		);
	}
}
