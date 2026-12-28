<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Plugin Name: ACF Block links
 * Description: Parses ACF blocks for custom URLs.
 * Version: 1.0
 * Author: Andrey @ WPMU DEV
 *
 * ModuleID: acf_block
 * ModuleCategory: parser
 * ModuleClassName: BLC_ACF_Block_Parser
 * ModuleContext: on-demand
 * ModuleLazyInit: true
 * ModuleAlwaysActive: true
 * ModuleHidden: true
 *
 * @package Broken Link Checker
 */

/**
 * Parser for ACF blocks.
 *
 * WordPress serializes each ACF block as a block comment with JSON
 * attributes, for example:
 *
 *   <!-- wp:acf/my-block {"data":{"field_1":"value","field_2":"https://example.com"}} /-->
 *
 * Only custom URLs entered by the user are checked.
 *
 * @package Broken Link Checker
 * @access public
 */
class BLC_ACF_Block_Parser extends blcParser {

	/**
	 * This parser is invoked for any field of acf blocks.
	 * No extra format is needed because the container-type matching is sufficient.
	 *
	 * @var string[]
	 */
	public $supported_formats = array( 'html', 'plaintext' );

	/**
	 * Regex that matches an ACF block comment.
	 *
	 * Capture groups:
	 *   1 – block name, e.g., 'my-block'
	 *   2 – JSON attribute string
	 *   3 – closing delimiter: '/-->' (self-closing) or '-->' (container opener)
	 */
	const BLOCK_PATTERN = '/<!--\s+wp:acf\/([a-zA-Z0-9_-]+)\s+(\{.+?\})\s*(\/-->|(?<!\/)-->)/';

	// -------------------------------------------------------------------------
	// blcParser interface
	// -------------------------------------------------------------------------

	/**
	 * Extract ACF field URLs from serialised block markup.
	 *
	 * @param string $content           Content containing ACF blocks.
	 * @param string $base_url          Base URL for resolving relative URLs.
	 * @param string $default_link_text Fallback link text.
	 * @return blcLinkInstance[]
	 */
	public function parse( $content, $base_url = '', $default_link_text = '' ) {
		$instances = array();

		if ( false === strpos( $content, 'wp:acf/' ) || ! preg_match_all( self::BLOCK_PATTERN, $content, $matches, PREG_SET_ORDER ) ) {
			return $instances;
		}

		foreach ( $matches as $match ) {
			$json_attrs = $match[2];

			// Decode the JSON attributes.
			$attrs = json_decode( $json_attrs, true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				continue; // Skip invalid JSON.
			}

			if ( ! isset( $attrs['data'] ) || ! is_array( $attrs['data'] ) ) {
				continue; // Skip blocks with no data attribute.
			}

			// Iterate over the attributes to find URLs.
			foreach ( $attrs['data'] as $key => $value ) {
				if (
					is_string( $value ) &&
					filter_var( $value, FILTER_VALIDATE_URL )
				) {
					$instance = new blcLinkInstance(
						array(
							'raw_url'   => $value,
							'link_text' => $key,
						)
					);

					$instance->set_parser( $this );

					$link_obj = new blcLink( $value ); // Creates or loads the link.
					$instance->set_link( $link_obj );

					$instances[] = $instance;
				}
			}
		}

		return $instances;
	}

	/**
	 * Change all links that have a certain URL to a new URL.
	 *
	 * @param string $content Look for links in this string.
	 * @param string $new_url Change the links to this URL.
	 * @param string $old_url The URL to look for.
	 * @param string $old_raw_url The raw, not-normalized URL of the links to look for. Optional.
	 * @param string $new_text New link text. Optional.
	 *
	 * @return array|WP_Error If successful, the return value will be an associative array with two
	 * keys : 'content' - the modified content, and 'raw_url' - the new raw, non-normalized URL used
	 * for the modified links. In most cases, the returned raw_url will be equal to the new_url.
	 */
	public function edit( $content, $new_url, $old_url, $old_raw_url, $new_text = null ) {
		if ( empty( $content ) ) {
			return array(
				'content' => '',
				'raw_url' => $new_url,
			);
		}

		if ( empty( $old_url ) ) {
			// If the old URL is empty, we cannot perform a replacement,
			// so return the original content.
			return array(
				'content' => $content,
				'raw_url' => $new_url,
			);
		}

		if ( empty( $old_raw_url ) ) {
			$old_raw_url = $old_url;
		}

		$updated = $this->replace_block_urls( $content, $old_raw_url, $new_url );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return array(
			'content' => $updated,
			'raw_url' => $new_url,
		);
	}

	/**
	 * Helper function to replace links in a matched ACF block.
	 *
	 * @param array  $matches      The regex matches from the ACF block pattern.
	 * @param string $old_raw_url  The raw, not-normalized old URL.
	 * @param string $new_url      The new URL to replace with.
	 *
	 * @return string The modified ACF block comment.
	 */
	private function replace_links(
		$matches,
		$old_raw_url,
		$new_url
	) {
		$json_attrs = $matches[2];

		// Keep nested objects (including empty objects) distinct from arrays.
		$attrs = json_decode( $json_attrs );
		if ( ! isset( $attrs->data ) || ( ! is_object( $attrs->data ) && ! is_array( $attrs->data ) ) ) {
			return $matches[0];
		}

		$changed = false;
		foreach ( $attrs->data as &$value ) {
			if ( is_string( $value ) && $value === $old_raw_url && $value !== $new_url ) {
				$value   = $new_url;
				$changed = true;
			}
		}
		unset( $value );

		if ( ! $changed ) {
			return $matches[0];
		}

		if ( function_exists( 'serialize_block_attributes' ) ) {
			$json = serialize_block_attributes( (array) $attrs );
		} else {
			// WordPress 5.2 lacks the block attribute serializer.
			$json = wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT );
			$json = str_replace( '--', '\u002d\u002d', $json );
		}

		return $json ? str_replace( $json_attrs, $json, $matches[0] ) : $matches[0];
	}

	/**
	 * Remove all links that have a certain URL, leaving anchor text intact.
	 *
	 * @param string $content Look for links in this string.
	 * @param string $url The URL to look for.
	 * @param string $raw_url The raw, non-normalized version of the URL to look for. Optional.
	 * @return string|WP_Error Updated content or an error if replacement failed.
	 */
	public function unlink( $content, $url, $raw_url ) {
		return $this->replace_block_urls( $content, $raw_url ?: $url, '' );
	}

	/**
	 * Replace matching URLs atomically across all ACF blocks in the field.
	 *
	 * @param string $content     Original field content.
	 * @param string $old_raw_url URL as stored in the block.
	 * @param string $new_url     Replacement URL, or an empty string to unlink.
	 * @return string|WP_Error
	 */
	private function replace_block_urls( $content, $old_raw_url, $new_url ) {
		$updated = preg_replace_callback(
			self::BLOCK_PATTERN,
			function ( $matches ) use ( $old_raw_url, $new_url ) {
				return $this->replace_links( $matches, $old_raw_url, $new_url );
			},
			$content
		);

		// A PCRE failure returns null. Stop the container before it saves an empty field.
		if ( null === $updated ) {
			return new WP_Error(
				'blc_acf_block_replacement_failed',
				__( 'Could not process the ACF blocks. The link was not changed.', 'broken-link-checker' )
			);
		}

		return $updated;
	}
}
