<?php

/*
Plugin Name: Acf fields
Description: Container module for acf fields.
Version: 1.0
Author: Janne Aalto

ModuleID: acf_field
ModuleCategory: container
ModuleClassName: blcAcfMetaManager
*/

//Note : If it ever becomes necessary to check metadata on objects other than posts, it will
//be fairly easy to extract a more general metadata container class from blcAcfMeta.

/**
 * blcAcfMeta - A link container class for post metadata (AKA custom fields).
 *
 * Due to the way metadata works, this container differs significantly from other containers :
 *    - container_field is equal to meta name, and container_id holds the ID of the post.
 *  - There is one synch. record per post that determines the synch. state of all metadata fields of that post.
 *    - Unlinking simply deletes the meta entry in question without involving the parser.
 *  - The list of parse-able $fields is not fixed. Instead, it's initialized based on the
 *    custom field list defined in Settings -> Link Checker.
 *  - The $wrapped_object is an array (and isn't really used for anything).
 *    - update_wrapped_object() does nothing.
 *
 * @package Broken Link Checker
 * @access public
 */
class blcAcfMeta extends blcContainer {

	var $meta_type = 'post';

	/**
	 * Retrieve all metadata fields of the post associated with this container.
	 * The results are cached in the internal $wrapped_object variable.
	 *
	 * @param bool $ensure_consistency
	 *
	 * @return object The wrapped object.
	 */
	function get_wrapped_object( $ensure_consistency = false ) {
		if ( is_null( $this->wrapped_object ) || $ensure_consistency ) {
			$this->wrapped_object = get_metadata( $this->meta_type, $this->container_id );
		}

		return $this->wrapped_object;
	}

	function update_wrapped_object() {
		trigger_error( 'Function blcAcfMeta::update_wrapped_object() does nothing and should not be used.', E_USER_WARNING );
	}

	/**
	 * Resolve the configured format for a field name or nested field path.
	 *
	 * Containers loaded through the manager's get_containers() carry concrete
	 * metadata field names/paths, while containers loaded directly for an
	 * existing link instance carry the configured field-key map.
	 *
	 * @param string $field_name Field name or path.
	 * @return string|null
	 */
	private function get_field_format( $field_name ) {
		if ( isset( $this->fields[ $field_name ] ) ) {
			return $this->fields[ $field_name ];
		}

		list( $meta_key ) = blcAcfMetaFieldHelper::split_field_name( $field_name );
		$reference        = get_metadata( $this->meta_type, $this->container_id, '_' . $meta_key, true );

		if ( is_string( $reference ) ) {
			$key = blcAcfMetaFieldHelper::normalize_field_reference( $reference );
			if ( isset( $this->fields[ $key ] ) ) {
				return $this->fields[ $key ];
			}
		}

		$parent_meta_key = blcAcfMetaFieldHelper::get_parent_field_name( $meta_key );
		if ( '' !== $parent_meta_key ) {
			$parent_reference = get_metadata( $this->meta_type, $this->container_id, '_' . $parent_meta_key, true );

			if ( is_string( $parent_reference ) ) {
				$key = blcAcfMetaFieldHelper::normalize_field_reference( $parent_reference );
				if ( isset( $this->fields[ $key ] ) ) {
					return $this->fields[ $key ];
				}
			}
		}

		return null;
	}

	/**
	 * Get the value of the specified metadata field of the object wrapped by this container.
	 *
	 * @access protected
	 *
	 * @param string $field Field name. If omitted, the value of the default field will be returned.
	 *
	 * @return mixed
	 */
	function get_field( $field = '' ) {
		list( $meta_key, $segments ) = blcAcfMetaFieldHelper::split_field_name( $field );

		if ( ! empty( $segments ) ) {
			$value = get_metadata( $this->meta_type, $this->container_id, $meta_key, true );

			return blcAcfMetaFieldHelper::get_leaf( $value, $segments );
		}

		$format               = $this->get_field_format( $meta_key );
		$get_only_first_field = ( 'acf_field' !== $format );

		return get_metadata( $this->meta_type, $this->container_id, $meta_key, $get_only_first_field );
	}

	/**
	 * Update the value of the specified metadata field of the object wrapped by this container.
	 *
	 * @access protected
	 *
	 * @param string $field Meta name or nested field path.
	 * @param string $new_value New meta value.
	 * @param string $old_value old meta value.
	 *
	 * @return bool|WP_Error True on success, an error object if something went wrong.
	 */
	function update_field( $field, $new_value, $old_value = '' ) {
		list( $meta_key, $segments ) = blcAcfMetaFieldHelper::split_field_name( $field );

		if ( ! empty( $segments ) ) {
			$value = get_metadata( $this->meta_type, $this->container_id, $meta_key, true );

			// Rows can be moved, added or removed after the last scan. Only write when the
			// path still holds the old value, as update_metadata() does with $prev_value.
			$is_moved = '' !== $old_value && blcAcfMetaFieldHelper::get_leaf( $value, $segments ) !== $old_value;

			if ( $is_moved || ! is_array( $value ) || ! blcAcfMetaFieldHelper::set_leaf( $value, $segments, $new_value ) ) {
				return new WP_Error(
					'metadata_update_failed',
					sprintf(
						/* translators: %1$s: field name, %2$s: meta type, %3$d: object id. */
						__( "Failed to update the nested meta field '%1\$s' on %2\$s [%3\$d]", 'broken-link-checker' ),
						$field,
						$this->meta_type,
						$this->container_id
					)
				);
			}

			$rez = update_metadata( $this->meta_type, $this->container_id, $meta_key, wp_slash( $value ) );
		} else {
			// update_metadata() unslashes the new value, but not $prev_value.
			$rez = update_metadata( $this->meta_type, $this->container_id, $field, wp_slash( $new_value ), $old_value );
		}

		if ( $rez ) {
			return true;
		} else {
			return new WP_Error( 'metadata_update_failed', sprintf( __( "Failed to update the meta field '%1\$s' on %2\$s [%3\$d]", 'broken-link-checker' ), $field, $this->meta_type, $this->container_id ) );
		}
	}

	/**
	 * "Unlink"-ing a custom fields removes all metadata fields that contain the specified URL.
	 *
	 * @param string $field_name
	 * @param blcParser $parser
	 * @param string $url
	 * @param string $raw_url
	 *
	 * @return bool|WP_Error True on success, or an error object if something went wrong.
	 */
	function unlink( $field_name, $parser, $url, $raw_url = '' ) {
		$format = $this->get_field_format( $field_name );

		if ( 'acf_field' !== $format ) {
			return parent::unlink( $field_name, $parser, $url, $raw_url );
		}

		if ( empty( $raw_url ) ) {
			$raw_url = $url;
		}

		list( , $segments ) = blcAcfMetaFieldHelper::split_field_name( $field_name );

		if ( ! empty( $segments ) ) {
			return $this->update_field( $field_name, '', $raw_url );
		}

		// Passing the old value leaves the row alone if it no longer holds this link.
		$rez = update_metadata( $this->meta_type, $this->container_id, $field_name, '', $raw_url );
		if ( $rez ) {
			return true;
		} else {
			return new WP_Error( 'metadata_delete_failed', sprintf( __( "Failed to delete the meta field '%1\$s' on %2\$s [%3\$d]", 'broken-link-checker' ), $field_name, $this->meta_type, $this->container_id ) );
		}
	}

	/**
	 * Change a meta field containing the specified URL to a new URL.
	 *
	 * @param string $field_name Meta name
	 * @param blcParser $parser
	 * @param string $new_url New URL.
	 * @param string $old_url
	 * @param string $old_raw_url Old meta value.
	 * @param null $new_text
	 *
	 * @return string|WP_Error The new value of raw_url on success, or an error object if something went wrong.
	 */
	function edit_link( $field_name, $parser, $new_url, $old_url = '', $old_raw_url = '', $new_text = null ) {
		//        error_log(print_r('edit_link', true));

		/*
		FB::log(sprintf(
			'Editing %s[%d]:%s - %s to %s',
			$this->container_type,
			$this->container_id,
			$field_name,
			$old_url,
			$new_url
		));
		*/

		$format = $this->get_field_format( $field_name );

		if ( 'acf_field' !== $format ) {
			return parent::edit_link( $field_name, $parser, $new_url, $old_url, $old_raw_url, $new_text );
		}

		if ( empty( $old_raw_url ) ) {
			$old_raw_url = $old_url;
		}

		//Get the current values of the field that needs to be edited.
		//The default metadata parser ignores them, but we're still going
		//to set this argument to a valid value in case someone writes a
		//custom meta parser that needs it.
		$old_value = $this->get_field( $field_name );

		//Get the new field value (a string).
		$edit_result = $parser->edit( $old_value, $new_url, $old_url, $old_raw_url );
		if ( is_wp_error( $edit_result ) ) {
			return $edit_result;
		}

		//Update the field with the new value returned by the parser.
		//$old_raw_url identifies the value to change, so a row or nested path that no
		//longer holds it (for example after rows were reordered) is not overwritten.
		$update_result = $this->update_field( $field_name, $edit_result['content'], $old_raw_url );
		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}

		//Return the new "raw" URL.
		return $edit_result['raw_url'];
	}

	/**
	 * Get the default link text to use for links found in a specific container field.
	 *
	 * @param string $field
	 *
	 * @return string
	 */
	function default_link_text( $field = '' ) {
		//	    error_log(print_r('default_link_text', true));

		//Just use the field name. There's no way to know how the links inside custom fields are
		//used, so no way to know the "real" link text. Displaying the field name at least gives
		//the user a clue where to look if they want to find/modify the field.
		return $field;
	}

	function ui_get_source( $container_field = '', $context = 'display' ) {
		//        error_log(print_r('ui_get_source', true));

		if ( ! post_type_exists( get_post_type( $this->container_id ) ) ) {
			//Error: Invalid post type. The user probably removed a CPT without removing the actual posts.
			$post_html = '';

			$post = get_post( $this->container_id );
			if ( $post ) {
				$post_html .= sprintf( '<span class="row-title">%s</span><br>', esc_html( get_the_title( $post ) ) );
			}
			$post_html .= sprintf( 'Invalid post type "%s"', htmlentities( $this->container_type ) );

			return $post_html;
		}

		$post_html = sprintf( '<a class="row-title" href="%s" title="%s">%s</a>', esc_url( $this->get_edit_url() ), esc_attr( __( 'Edit this post' ) ), esc_html( get_the_title( $this->container_id ) ) );

		return $post_html;
	}

	function ui_get_action_links( $container_field ) {
		//	    error_log(print_r('ui_get_action_links', true));

		$actions = array();
		if ( ! post_type_exists( get_post_type( $this->container_id ) ) ) {
			return $actions;
		}

		if ( current_user_can( 'edit_post', $this->container_id ) ) {
			$actions['edit'] = '<span class="edit"><a href="' . $this->get_edit_url() . '" title="' . esc_attr( __( 'Edit this item' ) ) . '">' . __( 'Edit' ) . '</a>';

			//Note: core's get_delete_post_link() has no special-case handling for
			//Site Editor post types (unlike get_edit_post_link()), so calling it for
			//them throws an ArgumentCountError. They're deleted via the Site Editor,
			//not this legacy link, so we simply omit the action for them.
			if ( $this->current_user_can_delete()
				&& ! $this->is_site_editor_post_type( get_post_type( $this->container_id ) )
			) {
				if ( $this->can_be_trashed() ) {
					$actions['trash'] = sprintf( "<span><a class='submitdelete' title='%s' href='%s'>%s</a>", esc_attr( __( 'Move this item to the Trash' ) ), get_delete_post_link( $this->container_id, '', false ), __( 'Trash' ) );
				} else {
					$actions['delete'] = sprintf( "<span><a class='submitdelete' title='%s' href='%s'>%s</a>", esc_attr( __( 'Delete this item permanently' ) ), get_delete_post_link( $this->container_id, '', true ), __( 'Delete' ) );
				}
			}
		}
		$actions['view'] = '<span class="view"><a href="' . esc_url( get_permalink( $this->container_id ) ) . '" title="' . esc_attr( sprintf( __( 'View "%s"', 'broken-link-checker' ), get_the_title( $this->container_id ) ) ) . '" rel="permalink">' . __( 'View' ) . '</a>';

		return $actions;
	}

	/**
	 * Get edit URL for this container. Returns the URL of the Dashboard page where the item
	 * associated with this container can be edited.
	 *
	 * @access protected
	 *
	 * @return string
	 */
	function get_edit_url() {
		//	    error_log(print_r('get_edit_url', true));

		/*
		The below is a near-exact copy of the get_post_edit_link() function.
		Unfortunately we can't just call that function because it has a hardcoded
		caps-check which fails when called from the email notification script
		executed by Cron.
		*/
		$post = get_post( $this->container_id );
		if ( ! $post ) {
			return '';
		}

		$context = 'display';

		//WP 3.0
		if ( 'display' === $context ) {
			$action = '&amp;action=edit';
		} else {
			$action = '&action=edit';
		}

		$post_type_object = get_post_type_object( $post->post_type );
		if ( ! $post_type_object ) {
			return '';
		}

		$link = '';
		if ( $post_type_object->_edit_link ) {
			if ( 'wp_template' === $post->post_type || 'wp_template_part' === $post->post_type ) {
				$slug = urlencode( get_stylesheet() . '//' . $post->post_name );
				$link = admin_url( sprintf( $post_type_object->_edit_link, $post->post_type, $slug ) );
			} elseif ( 'wp_navigation' === $post->post_type ) {
				$link = admin_url( sprintf( $post_type_object->_edit_link, (string) $post->ID ) );
			} else {
				$link = admin_url( sprintf( $post_type_object->_edit_link . $action, $post->ID ) );
			}
		}

		return apply_filters( 'get_edit_post_link', $link, $post->ID, $context );
	}

	/**
	 * Get the base URL of the container. For custom fields, the base URL is the permalink of
	 * the post that the field is attached to.
	 *
	 * @return string
	 */
	function base_url() {
		return get_permalink( $this->container_id );
	}

	/**
	 * Delete or trash the post corresponding to this container. If trash is enabled,
	 * will always move the post to the trash instead of deleting.
	 *
	 * @return bool|WP_error
	 */
	function delete_wrapped_object() {
		//        error_log(print_r('delete_wrapped_object', true));

		if ( EMPTY_TRASH_DAYS ) {
			return $this->trash_wrapped_object();
		} else {
			if ( wp_delete_post( $this->container_id ) ) {
				return true;
			} else {
				return new WP_Error( 'delete_failed', sprintf( __( 'Failed to delete post "%1$s" (%2$d)', 'broken-link-checker' ), esc_html( get_the_title( $this->container_id ) ), $this->container_id ) );
			}
		}
	}

	/**
	 * Move the post corresponding to this custom field to the Trash.
	 *
	 * @return bool|WP_Error
	 */
	function trash_wrapped_object() {
		//        error_log(print_r('trash_wrapped_object', true));

		if ( ! EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'trash_disabled', sprintf( __( 'Can\'t move post "%1$s" (%2$d) to the trash because the trash feature is disabled', 'broken-link-checker' ), esc_html( get_the_title( $this->container_id ) ), $this->container_id ) );
		}

		$post = &get_post( $this->container_id );
		if ( 'trash' === $post->post_status ) {
			//Prevent conflicts between post and custom field containers trying to trash the same post.
			return true;
		}

		if ( wp_trash_post( $this->container_id ) ) {
			return true;
		} else {
			return new WP_Error( 'trash_failed', sprintf( __( 'Failed to move post "%1$s" (%2$d) to the trash', 'broken-link-checker' ), esc_html( get_the_title( $this->container_id ) ), $this->container_id ) );
		}
	}

	function current_user_can_delete() {
		$post             = get_post( $this->container_id );
		$post_type_object = get_post_type_object( $post->post_type );

		return current_user_can( $post_type_object->cap->delete_post, $this->container_id );
	}

	/**
	 * Check if the current user can edit the post this ACF field belongs to.
	 *
	 * @return bool
	 */
	function current_user_can_edit() {
		return current_user_can( 'edit_post', $this->container_id );
	}

	function can_be_trashed() {
		return defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS;
	}
}

/**
 * Helpers for mapping selected ACF field keys to scalar metadata leaves.
 *
 * ACF Flexible Content and Repeater values are nested arrays stored in one
 * metadata row. Their leaves are addressed as `meta_key[index][subfield]...`
 * so the existing scalar parsers and link instances can operate on each leaf
 * without flattening or rewriting the stored layout.
 */
class blcAcfMetaFieldHelper {

	/**
	 * Normalize the field-key reference stored in a `_metaname` row.
	 *
	 * @param string $reference Raw reference value.
	 * @return string
	 */
	public static function normalize_field_reference( $reference ) {
		$parts = explode( '|', str_replace( '_field', '|field', (string) $reference ) );

		return $parts[ count( $parts ) - 1 ];
	}

	/**
	 * Whether a raw `_metaname` reference is an ACF field key.
	 *
	 * ACF stores the key of every field in the sibling `_metaname` row, so
	 * metadata can be recognized as an ACF field without the ACF plugin or a
	 * manually configured field-key list.
	 *
	 * @param string $reference Raw field reference value.
	 * @return bool
	 */
	public static function is_acf_field_reference( $reference ) {
		return is_string( $reference ) && 1 === preg_match( '/^field_[a-zA-Z0-9_]+$/', $reference );
	}

	/**
	 * Split a path-qualified field name into its metadata key and path segments.
	 *
	 * @param string $field_name Field name, optionally with `[key]` segments.
	 * @return array{0:string,1:string[]}
	 */
	public static function split_field_name( $field_name ) {
		if ( ! is_string( $field_name ) || false === strpos( $field_name, '[' ) ) {
			return array( $field_name, array() );
		}

		if ( ! preg_match( '/^([^\[]+)((?:\[[^\]]*\])+)$/', $field_name, $matches ) ) {
			return array( $field_name, array() );
		}

		preg_match_all( '/\[([^\]]*)\]/', $matches[2], $segments );

		return array( $matches[1], $segments[1] );
	}

	/**
	 * Return the parent field name from a flattened Flexible Content row key.
	 *
	 * ACF 6 flattened rows use `parent_field_ROWINDEX_subfield` metadata keys.
	 *
	 * @param string $field_name Field name or path.
	 * @return string Parent field name, or an empty string when not a row key.
	 */
	public static function get_parent_field_name( $field_name ) {
		list( $meta_key ) = self::split_field_name( $field_name );

		if ( is_string( $meta_key ) && preg_match( '/^(.+?)_\d+_.+$/', $meta_key, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Collect string leaves from a nested metadata value.
	 *
	 * ACF layout selector and field-reference keys are metadata, not content.
	 *
	 * @param mixed  $value  Metadata value.
	 * @param string $path   Current path.
	 * @param array  $leaves Collected path => string leaves.
	 * @return void
	 */
	private static function collect_string_leaves( $value, $path, array &$leaves ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && ( 'acf_fc_layout' === $key || 0 === strpos( $key, '_' ) ) ) {
					continue;
				}

				self::collect_string_leaves( $item, $path . '[' . $key . ']', $leaves );
			}

			return;
		}

		if ( is_string( $value ) ) {
			$leaves[ $path ] = $value;
		}
	}

	/**
	 * Safely decode a raw metadata value without creating objects.
	 *
	 * @param mixed $value Raw metadata value.
	 * @return mixed|null Decoded value, or null when malformed or object-bearing.
	 */
	private static function decode_meta_value( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}

		$trimmed = trim( $value );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Metadata traversal must not instantiate objects.
		$decoded = @unserialize( $trimmed, array( 'allowed_classes' => false ) );

		if ( false === $decoded && 'b:0;' !== $trimmed ) {
			return null;
		}

		return self::contains_object( $decoded ) ? null : $decoded;
	}

	/**
	 * Recursively check whether a decoded value contains an object.
	 *
	 * @param mixed $value Decoded value.
	 * @return bool
	 */
	private static function contains_object( $value ) {
		if ( is_object( $value ) ) {
			return true;
		}

		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			if ( self::contains_object( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the parser format for a string leaf of an ACF field.
	 *
	 * Auto-detected fields have no configured format: a URL becomes `acf_field`
	 * and a string containing an HTML link or media tag becomes `html`.
	 *
	 * @param mixed  $leaf   Metadata leaf.
	 * @param string $format `html`, `acf_field`, or `auto`.
	 * @return string|null Parser format, or null when the leaf has no links.
	 */
	private static function resolve_leaf_format( $leaf, $format ) {
		if ( ! is_string( $leaf ) || '' === $leaf ) {
			return null;
		}

		if ( 'html' === $format ) {
			return 'html';
		}

		if ( false !== filter_var( $leaf, FILTER_VALIDATE_URL ) ) {
			return 'acf_field';
		}

		if ( 'acf_field' !== $format && preg_match( '/<[a-z][^>]*\s(?:href|src)\s*=/i', $leaf ) ) {
			return 'html';
		}

		return null;
	}

	/**
	 * Add parseable field names for one ACF metadata field.
	 *
	 * @param string $field_name Metadata key.
	 * @param mixed  $value      Decoded first metadata row value.
	 * @param string $format     `html`, `acf_field`, or `auto`.
	 * @param array  $fields     Field map being built.
	 * @return void
	 */
	private static function add_parseable_fields( $field_name, $value, $format, array &$fields ) {
		if ( is_array( $value ) ) {
			$leaves = array();
			self::collect_string_leaves( $value, $field_name, $leaves );

			foreach ( $leaves as $path => $leaf ) {
				$leaf_format = self::resolve_leaf_format( $leaf, $format );
				if ( null !== $leaf_format ) {
					$fields[ $path ] = $leaf_format;
				}
			}

			return;
		}

		$leaf_format = self::resolve_leaf_format( $value, $format );
		if ( null !== $leaf_format ) {
			$fields[ $field_name ] = $leaf_format;
		}
	}

	/**
	 * Whether metadata contains rows belonging to a flattened Flexible Content field.
	 *
	 * @param array  $meta Metadata for the post.
	 * @param string $name Parent metadata key.
	 * @return bool
	 */
	private static function has_layout_child_rows( array $meta, $name ) {
		foreach ( array_keys( $meta ) as $meta_key ) {
			if ( is_string( $meta_key ) && preg_match( '/^' . preg_quote( $name, '/' ) . '_\d+_./', $meta_key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the parseable field map for a post's metadata.
	 *
	 * @param array $meta            All metadata for the post.
	 * @param array $selected_fields Selected field key => format.
	 * @return array Field name/path => format.
	 */
	public static function build_fields( array $meta, array $selected_fields ) {
		$fields  = array();
		$layouts = array();

		// Flexible Content stores the active layout names separately from row values.
		foreach ( $meta as $name => $values ) {
			if ( ! isset( $meta[ '_' . $name ][0], $values[0] ) || ! is_string( $meta[ '_' . $name ][0] ) ) {
				continue;
			}

			$key = self::normalize_field_reference( $meta[ '_' . $name ][0] );
			if ( ! isset( $selected_fields[ $key ] ) && ! self::is_acf_field_reference( $meta[ '_' . $name ][0] ) ) {
				continue;
			}

			$rows = self::decode_meta_value( $values[0] );
			if ( ! is_array( $rows ) || ! isset( $rows[0] ) ) {
				continue;
			}

			foreach ( $rows as $index => $layout ) {
				if ( ! is_int( $index ) || ! is_string( $layout ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $layout ) ) {
					continue 2;
				}
			}

			// Layout-name lists share the shape of multi-value fields; only
			// flattened rows confirm this is a Flexible Content parent.
			if ( ! self::has_layout_child_rows( $meta, $name ) ) {
				continue;
			}

			$layouts[ $name ] = $rows;
		}

		foreach ( $meta as $meta_key => $values ) {
			if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_' ) ) {
				continue;
			}

			if ( ! is_array( $values ) || ! isset( $values[0] ) || ! is_string( $values[0] ) ) {
				continue;
			}

			$field_key = self::normalize_field_reference( $values[0] );
			$field_name = substr( $meta_key, 1 );
			if ( isset( $layouts[ $field_name ] ) ) {
				continue;
			}

			// An explicit subfield setting takes precedence over its parent.
			$format = isset( $selected_fields[ $field_key ] ) ? $selected_fields[ $field_key ] : null;
			if ( null === $format ) {
				if ( ! self::is_acf_field_reference( $values[0] ) ) {
					continue;
				}

				$layout_parent = '';
				$layout_index  = '';
				foreach ( $layouts as $parent => $rows ) {
					if ( preg_match( '/^' . preg_quote( $parent, '/' ) . '_([0-9]+)_./', $field_name, $matches ) ) {
						$layout_parent = $parent;
						$layout_index  = $matches[1];
						break;
					}
				}

				if ( '' !== $layout_parent ) {
					// Rows left over from a layout that is no longer active are skipped.
					if ( ! isset( $layouts[ $layout_parent ][ $layout_index ] ) ) {
						continue;
					}

					$parent_reference = $meta[ '_' . $layout_parent ][0];
					$parent_key       = self::normalize_field_reference( $parent_reference );
					$format           = isset( $selected_fields[ $parent_key ] ) ? $selected_fields[ $parent_key ] : ( self::is_acf_field_reference( $parent_reference ) ? 'auto' : null );
					if ( null === $format ) {
						continue;
					}
				} else {
					$format = 'auto';
				}
			}

			if ( ! isset( $meta[ $field_name ] ) || ! is_array( $meta[ $field_name ] ) || ! array_key_exists( 0, $meta[ $field_name ] ) ) {
				continue;
			}

			$value = self::decode_meta_value( $meta[ $field_name ][0] );
			if ( null === $value ) {
				continue;
			}

			self::add_parseable_fields(
				$field_name,
				$value,
				$format,
				$fields
			);
		}

		return $fields;
	}

	/**
	 * Whether metadata contains an ACF field or a selected field key.
	 *
	 * @param array $meta            All metadata for the post.
	 * @param array $selected_fields Selected field key => format.
	 * @return bool
	 */
	public static function has_selected_reference( array $meta, array $selected_fields ) {
		foreach ( $meta as $meta_key => $values ) {
			if ( ! is_string( $meta_key ) || 0 !== strpos( $meta_key, '_' ) ) {
				continue;
			}

			if ( ! is_array( $values ) || ! isset( $values[0] ) || ! is_string( $values[0] ) ) {
				continue;
			}

			$field_key = self::normalize_field_reference( $values[0] );
			if ( isset( $selected_fields[ $field_key ] ) || self::is_acf_field_reference( $values[0] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Read a leaf from a nested array.
	 *
	 * @param mixed    $value    Metadata value.
	 * @param string[] $segments Path segments.
	 * @return mixed|null Leaf value, or null when the path is missing.
	 */
	public static function get_leaf( $value, array $segments ) {
		foreach ( $segments as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return null;
			}

			$value = $value[ $segment ];
		}

		return $value;
	}

	/**
	 * Set a leaf in a nested array.
	 *
	 * @param mixed    $value     Metadata value, modified in place.
	 * @param string[] $segments  Path segments.
	 * @param mixed    $new_value New leaf value.
	 * @return bool True when the path exists and was updated.
	 */
	public static function set_leaf( &$value, array $segments, $new_value ) {
		$cursor = &$value;
		$last   = count( $segments ) - 1;

		foreach ( $segments as $index => $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return false;
			}

			if ( $index === $last ) {
				$cursor[ $segment ] = $new_value;
				return true;
			}

			$cursor = &$cursor[ $segment ];
		}

		return false;
	}
}

class blcAcfMetaManager extends blcContainerManager {

	var $container_class_name = 'blcAcfMeta';

	protected $selected_fields = array();

	function init() {
		parent::init();

		//Figure out which custom fields we're interested in.
		if ( is_array( $this->plugin_conf->options['acf_fields'] ) ) {
			$prefix_formats = array(
				'html'      => 'html',
				'acf_field' => 'acf_field',
			);
			foreach ( $this->plugin_conf->options['acf_fields'] as $meta_name ) {
				//The user can add an optional "format:" prefix to specify the format of the custom field.
				$parts = explode( ':', $meta_name, 2 );
				if ( ( count( $parts ) == 2 ) && in_array( $parts[0], $prefix_formats ) ) {
					$this->selected_fields[ $parts[1] ] = $prefix_formats[ $parts[0] ];
				} else {
					$this->selected_fields[ $meta_name ] = 'acf_field';
				}
			}
		}

		//Intercept 2.9+ style metadata modification actions
		add_action( 'acf/save_post', array( $this, 'acf_save' ), 20, 1 );

		//When a post is deleted, also delete the custom field container associated with it.
		add_action( 'delete_post', array( $this, 'post_deleted' ) );
		add_action( 'trash_post', array( $this, 'post_deleted' ) );

		//Re-parse custom fields when a post is restored from trash
		add_action( 'untrashed_post', array( $this, 'post_untrashed' ) );

	}

	/**
	 * Get a list of parseable fields.
	 *
	 * @return array
	 */
	function get_parseable_fields() {
		return $this->selected_fields;
	}

	/**
	 * Instantiate multiple containers of the container type managed by this class.
	 *
	 * @param array $containers Array of assoc. arrays containing container data.
	 * @param string $purpose An optional code indicating how the retrieved containers will be used.
	 * @param bool $load_wrapped_objects Preload wrapped objects regardless of purpose.
	 *
	 * @return array of blcAcfMeta indexed by "container_type|container_id"
	 */
	function get_containers( $containers, $purpose = '', $load_wrapped_objects = false ) {

		/*
		When links from custom fields are displayed in Tools -> Broken Links,
		each one also shows the title of the post that the custom field(s)
		belong to. Thus it makes sense to pre-cache the posts beforehand - it's
		faster to load them all at once than to make a separate query for each
		one later.

		So make a list of involved post IDs and load them.

		Calling get_posts() will automatically populate the post cache, so we
		don't need to actually store the results anywhere in the container object().
		*/

		$preload = $load_wrapped_objects || in_array( $purpose, array( BLC_FOR_DISPLAY ) );
		if ( $preload ) {
			$post_ids = array();
			foreach ( $containers as $container ) {
				$post_ids[] = $container['container_id'];
			}

			$args = array( 'include' => implode( ',', $post_ids ) );
			get_posts( $args );
		}

		return $this->make_containers( $containers );
	}

	/**
	 * Resolve row paths for both batch scans and individual link actions.
	 *
	 * @param array $container Container data from the synchronization record.
	 * @return blcAcfMeta
	 */
	function get_container( $container ) {
		$object         = parent::get_container( $container );
		$meta           = get_metadata( 'post', $object->container_id );
		$object->fields = blcAcfMetaFieldHelper::build_fields( $meta, $this->selected_fields );

		return $object;
	}

	/**
	 * Create or update synchronization records for all containers managed by this class.
	 *
	 * @param bool $forced If true, assume that all synch. records are gone and will need to be recreated from scratch.
	 *
	 * @return void
	 */
	function resynch( $forced = false ) {
		//	    error_log(print_r('resynch', true));

		global $wpdb;
		/** @var wpdb $wpdb */
		global $blclog;

		//Only check custom fields on selected post types. By default, that's "post" and "page".
		$post_types = array( 'post', 'page' );
		if ( class_exists( 'blcPostTypeOverlord' ) ) {
			$overlord   = blcPostTypeOverlord::getInstance();
			$post_types = array_merge( $post_types, $overlord->enabled_post_types );
			$post_types = array_unique( $post_types );
		}

		$escaped_post_types = "'" . implode( "', '", array_map( 'esc_sql', $post_types ) ) . "'";

		if ( $forced ) {
			//Create new synchronization records for all posts.
			$blclog->log( '...... Creating synch records for all custom fields on ' . $escaped_post_types );
			$start = microtime( true );
			$q     = "INSERT INTO {$wpdb->prefix}blc_synch(container_id, container_type, synched)
				  SELECT id, '{$this->container_type}', 0
				  FROM {$wpdb->posts}
				  WHERE
				  	{$wpdb->posts}.post_status = 'publish'
	 				AND {$wpdb->posts}.post_type IN ({$escaped_post_types})";
			$wpdb->query( $q ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blclog->log( sprintf( '...... %d rows inserted in %.3f seconds', $wpdb->rows_affected, microtime( true ) - $start ) );
		} else {
			//Delete synch records corresponding to posts that no longer exist.
			$blclog->log( '...... Deleting custom field synch records corresponding to deleted posts' );
			$start = microtime( true );
			$q     = "DELETE synch.*
				  FROM
					 {$wpdb->prefix}blc_synch AS synch LEFT JOIN {$wpdb->posts} AS posts
					 ON posts.ID = synch.container_id
				  WHERE
					 synch.container_type = '{$this->container_type}' AND posts.ID IS NULL";
			$wpdb->query( $q ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blclog->log( sprintf( '...... %d rows deleted in %.3f seconds', $wpdb->rows_affected, microtime( true ) - $start ) );

			//Remove the 'synched' flag from all posts that have been updated
			//since the last time they were parsed/synchronized.
			$blclog->log( '...... Marking custom fields on changed posts as unsynched' );
			$start = microtime( true );
			$q     = "UPDATE
					{$wpdb->prefix}blc_synch AS synch
					JOIN {$wpdb->posts} AS posts ON (synch.container_id = posts.ID and synch.container_type='{$this->container_type}')
				  SET
					synched = 0
				  WHERE
					synch.last_synch < posts.post_modified";
			$wpdb->query( $q ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blclog->log( sprintf( '...... %d rows updated in %.3f seconds', $wpdb->rows_affected, microtime( true ) - $start ) );

			//Create synch. records for posts that don't have them.
			$blclog->log( '...... Creating custom field synch records for new ' . $escaped_post_types );
			$start = microtime( true );
			$q     = "INSERT INTO {$wpdb->prefix}blc_synch(container_id, container_type, synched)
				  SELECT id, '{$this->container_type}', 0
				  FROM
				    {$wpdb->posts} AS posts LEFT JOIN {$wpdb->prefix}blc_synch AS synch
					ON (synch.container_id = posts.ID and synch.container_type='{$this->container_type}')
				  WHERE
				  	posts.post_status = 'publish'
	 				AND posts.post_type IN ({$escaped_post_types})
					AND synch.container_id IS NULL";
			$wpdb->query( $q ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$blclog->log( sprintf( '...... %d rows inserted in %.3f seconds', $wpdb->rows_affected, microtime( true ) - $start ) );
		}
	}

	/**
	 * Queue the ACF fields of every post for parsing.
	 *
	 * resynch() only picks up new and modified posts. When the set of detected
	 * fields changes, posts that were already parsed have to be parsed again too.
	 *
	 * @return void
	 */
	function activated() {
		global $wpdb;
		/** @var wpdb $wpdb */

		$this->resynch();
		$wpdb->update(
			$wpdb->prefix . 'blc_synch',
			array( 'synched' => 0 ),
			array( 'container_type' => $this->container_type )
		);
		blc_got_unsynched_items();
	}

	/**
	 * Mark custom fields as unsynched when they're modified or deleted.
	 *
	 * @param $post_id
	 *
	 * @return void
	 *
	 */
	function acf_save( $post_id ) {
		global $wpdb;
		/** @var wpdb $wpdb */

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! is_int( $post_id ) ) {
			return;
		}

		$meta = get_metadata( 'post', $post_id );

		if ( ! blcAcfMetaFieldHelper::has_selected_reference( $meta, $this->selected_fields ) ) {
			return;
		}

		$container = blcContainerHelper::get_container( array( $this->container_type, intval( $post_id ) ) );
		if ( $container ) {
			$container->mark_as_unsynched();
		}

	}

	/**
	 * Delete custom field synch. records when the post that they belong to is deleted.
	 *
	 * @param int $post_id
	 *
	 * @return void
	 */
	function post_deleted( $post_id ) {
		//Get the associated container object

		$container = blcContainerHelper::get_container( array( $this->container_type, intval( $post_id ) ) );

		if ( null != $container ) {
			//Delete it
			$container->delete();
			//Clean up any dangling links
			blc_cleanup_links();
		}
	}

	/**
	 * When a post is restored, mark all of its custom fields as unparsed.
	 * Called via the 'untrashed_post' action.
	 *
	 * @param int $post_id
	 *
	 * @return void
	 */
	function post_untrashed( $post_id ) {
		//Get the associated container object
		$container = blcContainerHelper::get_container( array( $this->container_type, intval( $post_id ) ) );
		$container->mark_as_unsynched();
	}

	/**
	 * Get the message to display after $n posts have been deleted.
	 *
	 * @uses blcAnyPostContainerManager::ui_bulk_delete_message()
	 *
	 * @param int $n Number of deleted posts.
	 *
	 * @return string A delete confirmation message, e.g. "5 posts were moved to the trash"
	 */
	function ui_bulk_delete_message( $n ) {
		return blcAnyPostContainerManager::ui_bulk_delete_message( $n );
	}

	/**
	 * Get the message to display after $n posts have been trashed.
	 *
	 * @param int $n Number of deleted posts.
	 *
	 * @return string A confirmation message, e.g. "5 posts were moved to trash"
	 */
	function ui_bulk_trash_message( $n ) {
		return blcAnyPostContainerManager::ui_bulk_trash_message( $n );
	}
}
