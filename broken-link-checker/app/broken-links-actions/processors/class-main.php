<?php
/**
 * The main Processor file that Link calls. Acts like a Controller and it will share jobs to sub processors based on several conditions.
 *
 * @link    https://wordpress.org/plugins/broken-link-checker/
 * @since   2.1.0
 *
 * @author  WPMUDEV (https://wpmudev.com)
 * @package WPMUDEV_BLC\App\Broken_Links_Actions
 *
 * @copyright (c) 2022, Incsub (http://incsub.com)
 */

namespace WPMUDEV_BLC\App\Broken_Links_Actions\Processors;

use WPMUDEV_BLC\App\Broken_Links_Actions\Link;
use WPMUDEV_BLC\App\Broken_Links_Actions\Processors\Replace_Link;
use WPMUDEV_BLC\App\Broken_Links_Actions\Processors\Unlink_Link;
use WPMUDEV_BLC\App\Broken_Links_Actions\Processors\Nofollow_Link;
use WPMUDEV_BLC\App\Broken_Links_Actions\Processors\Content_Processors\Abstract_Content_Processor;
use WPMUDEV_BLC\Core\Utils\Abstracts\Base;
use WPMUDEV_BLC\Core\Utils\Utilities;

/**
 * Class Main
 *
 * @package WPMUDEV_BLC\App\Broken_Links_Actions\Processors
 */
class Main extends Base {
	/**
	 * The object that will execute the specified action (replace|unlink|nofollow)
	 *
	 * @var Link_Processor|null
	 */
	protected $processor = null;

	/**
	 * Link object.
	 *
	 * @var Link
	 */
	protected Link $link;

	/**
	 * A Store array to store data in order to avoid repetitive queries.
	 *
	 * @var array
	 */
	protected $temp_store = array();

	/**
	 * Main constructor. Accepts a Link object to be able to execute the action on the given link.
	 *
	 * @param Link $link The Link object that contains all information about the link and the action to be executed.
	 * @throws \InvalidArgumentException If the provided Link object is null or not an instance of Link.
	 */
	public function __construct( $link ) {
		if ( null === $link ) {
			throw new \InvalidArgumentException( 'Link cannot be null.' );
		}

		if ( ! ( $link instanceof Link ) ) {
			throw new \InvalidArgumentException( 'Expected an instance of Link.' );
		}

		$this->link = $link;
	}

	/**
	 * Returns the Link object.
	 *
	 * @return Link
	 */
	public function get_link_object() {
		return $this->link;
	}

	/**
	 * Replaces url in post's content, meta and comments.
	 * Returns false if link not replaced anywhere, else true.
	 *
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function execute_url_in_post( int $post_id = 0 ) {
		if ( empty( $post_id ) ) {
			return false;
		}

		$result = $this->init_processor( $post_id );

		if ( is_wp_error( $result ) ) {
			Utilities::log( 'BLC_LINK_ACTION_ERROR: ' . $result->get_error_message() );
			return false;
		}

		//Execute link in post content.
		$completed_in_posts = $this->execute_in_post_content( $post_id );

		//Execute link in post metas.
		$completed_in_meta = $this->execute_in_post_meta_values( $post_id );

		//Execute link in post comments.
		$completed_in_comments = $this->execute_in_post_comments( $post_id );

		// Execute link reusable blocks.
		$completed_in_reusable_blocks = $this->execute_in_post_reusable_blocks( $post_id );

		return $completed_in_posts || $completed_in_meta || $completed_in_comments || $completed_in_reusable_blocks;
	}

	/**
	 * Initializes the processor object based on the link action type and sets the post ID if applicable.
	 *
	 * @param int $post_id The post ID to set in the processor object if it has a post_id property.
	 * @return true|\WP_Error True on success or
	 *  a WP_Error if there was an issue determining the processor.
	 */
	public function init_processor( int $post_id ) {
		$this->processor = $this->determine_processor();

		if ( is_wp_error( $this->processor ) ) {
			return $this->processor;
		}

		if (
			$this->processor &&
			property_exists( $this->processor, 'post_id' )
		) {
			$this->processor->post_id = $post_id;
		}

		return true;
	}

	/**
	 * Runs only on post's content.
	 *
	 * @param int $post_id
	 * @param string $content
	 *
	 * @return bool
	 */
	public function execute_in_post_content( int $post_id = 0, string $content = '' ) {
		if ( empty( $post_id ) ) {
			return false;
		}

		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		$new_content = '';

		if ( empty( $content ) ) {
			if ( empty( $this->temp_store['posts'][ $post_id ]['content'] ) ) {
				$this->temp_store['posts'][ $post_id ]['content'] = get_post_field( 'post_content', $post_id );
			}

			$content = $this->temp_store['posts'][ $post_id ]['content'];
		}

		$link = $this->get_link_object();

		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			$new_content = $this->execute_post_blocks(
				$content,
				$link->get_link(),
				$link->get_new_link()
			);
		} else {
			$new_content = $processor->execute(
				$content,
				$link->get_link(),
				$link->get_new_link()
			);
		}

		$new_content = apply_filters( 'wpmudev_blc_link_action_post_content', $new_content, $post_id, $this->link );

		if ( $content !== $new_content ) {
			// At first, we are creating a new post revision.
			wp_save_post_revision( $post_id );

			// Then update post with new content.
			kses_remove_filters();

			$result = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => $new_content,
				)
			);
			kses_init_filters();

			return $result;
		}

		return false;
	}

	/**
	 * Runs the links action in post blocks.
	 *
	 * @param string $content
	 * @param string $link
	 * @param string $new_link
	 * @return string
	 */
	public function execute_post_blocks( string $content = '', string $link = '', string $new_link = '' ) {
		// No point running if content is empty or if there is no link to modify.
		if ( empty( $content ) || empty( $link ) ) {
			return $content;
		}

		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return $content;
		}

		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			$blocks        = parse_blocks( $content );
			$parsed_blocks = array();

			if ( ! empty( $blocks ) ) {
				foreach ( $blocks as $block ) {
					$parsed_blocks[] = $processor->parse_block( $block, $link, $new_link );
				}
			}
		}

		return ! empty( $parsed_blocks ) ? serialize_blocks( $parsed_blocks ) : $content;
	}

	/**
	 * Executes in all post meta values by post id.
	 *
	 * ACF stores each sub-field in its own row, so every ACF row that holds the link is
	 * updated. For any other meta, only the first changed row is updated, as before.
	 *
	 * @param int $post_id
	 *
	 * @return bool True when at least one meta value was updated.
	 */
	public function execute_in_post_meta_values( int $post_id = 0 ) {
		if ( empty( $post_id ) ) {
			return false;
		}

		$updated       = false;
		$other_updated = false;

		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		$link = $this->get_link_object();

		$old_link = $link->get_link();
		$new_link = $link->get_new_link();

		// The `wpmudev_blc_process_extensive` filter is returned in `Utilities::process_extensive()`.
		if ( Utilities::process_extensive() ) {
			global $wpdb;

			$query = $wpdb->prepare(
				"SELECT meta_key, meta_value as content FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_value LIKE %s",
				$post_id,
				'%' . $wpdb->esc_like( $old_link ) . '%'
			);
			$metas = $wpdb->get_results( $query );

			if ( ! empty( $metas ) ) {
				foreach ( $metas as $meta ) {
					$is_acf = $this->is_acf_meta_key( $post_id, $meta->meta_key );

					if ( ! $is_acf && $other_updated ) {
						continue;
					}

					// The query returns the raw stored value. Decode it the way get_post_meta() would,
					// so the processor never edits serialized text directly: doing so leaves stale
					// string lengths behind, and the value can no longer be decoded.
					$content = $this->decode_meta_value( $meta->content );

					if ( is_wp_error( $content ) ) {
						// Undecodable, or holds objects. Leave the stored value untouched.
						continue;
					}

					$new_content = $this->execute_in_meta_value( $content, $processor, $old_link, $new_link, $is_acf );
					$new_content = apply_filters( 'wpmudev_blc_link_action_post_meta_content', $new_content, $post_id, $meta->meta_key, $this->link );

					if ( $new_content !== $content ) {
						$updated       = $this->save_post_meta_value( $post_id, $meta->meta_key, $new_content, $is_acf ) || $updated;
						$other_updated = $other_updated || ! $is_acf;
					}
				}
			}
		} else {
			$supported_meta_keys = apply_filters(
				'wpmudev_blc_edit_link_post_meta_keys',
				array()
			);

			$acf_meta_keys = $this->get_acf_meta_keys_with_link( $post_id, $old_link );
			$meta_keys     = array_values( array_unique( array_merge( $supported_meta_keys, $acf_meta_keys ) ) );

			if ( empty( $meta_keys ) ) {
				return false;
			}

			foreach ( $meta_keys as $meta_key ) {
				$is_acf = in_array( $meta_key, $acf_meta_keys, true );

				if ( ! $is_acf && $other_updated ) {
					continue;
				}

				if ( $is_acf ) {
					$raw_content = $this->get_raw_post_meta_value( $post_id, $meta_key );
					if ( null === $raw_content ) {
						continue;
					}

					$content = $this->decode_meta_value( $raw_content );
					if ( is_wp_error( $content ) ) {
						continue;
					}
				} else {
					$content = get_post_meta( $post_id, $meta_key, true );
				}

				if ( $is_acf ) {
					$new_content = $this->execute_in_meta_value( $content, $processor, $old_link, $new_link, true );
				} elseif ( is_string( $content ) ) {
					$new_content = $processor->execute( $content, $old_link, $new_link );
				} else {
					// If content is not a string, we cannot process it, so we return it as is.
					$new_content = $content;
				}

				$new_content = apply_filters( 'wpmudev_blc_link_action_post_meta_content', $new_content, $post_id, $meta_key, $this->link );

				if ( $new_content !== $content ) {
					$updated       = $this->save_post_meta_value( $post_id, $meta_key, $new_content, $is_acf ) || $updated;
					$other_updated = $other_updated || ! $is_acf;
				}
			}
		}

		return $updated;
	}

	/**
	 * Saves a processed post meta value.
	 *
	 * Core's update_post_meta() expects slashed data and strips one level of backslashes. ACF values
	 * come straight from the database, so they are slashed here. Other values are passed on
	 * unchanged, because page builder integrations may already return slashed content.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $value    Processed value.
	 * @param bool   $is_acf   Whether the value belongs to an ACF field.
	 * @return bool Whether the value was saved.
	 */
	protected function save_post_meta_value( int $post_id, string $meta_key, $value, bool $is_acf ) {
		return (bool) update_post_meta( $post_id, $meta_key, $is_acf ? wp_slash( $value ) : $value );
	}

	/**
	 * Raw database value for the first post metadata row with a given key.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Metadata key.
	 * @return string|null
	 */
	protected function get_raw_post_meta_value( int $post_id, string $meta_key ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Raw metadata lookup for a single post during an explicit link action.
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id ASC LIMIT 1",
				$post_id,
				$meta_key
			)
		);
	}

	/**
	 * Whether a post metadata key is an ACF field value row.
	 *
	 * ACF stores the field key reference in the sibling `_metakey` row. This lets
	 * cloud actions find ACF metadata without loading the ACF plugin or requiring
	 * the local-only field list.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Metadata key.
	 * @return bool
	 */
	protected function is_acf_meta_key( int $post_id, string $meta_key ) {
		if ( $post_id <= 0 || '' === $meta_key || '_' === $meta_key[0] ) {
			return false;
		}

		$reference = get_post_meta( $post_id, '_' . $meta_key, true );

		return is_string( $reference ) && 0 === strpos( $reference, 'field_' );
	}

	/**
	 * Find ACF metadata keys on a post whose stored value mentions the link.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $old_link Link being actioned.
	 * @return string[]
	 */
	protected function get_acf_meta_keys_with_link( int $post_id, string $old_link ) {
		global $wpdb;

		if ( $post_id <= 0 || '' === $old_link ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds candidate ACF metadata rows for one post during an explicit link action.
		$candidate_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_value LIKE %s",
				$post_id,
				'%' . $wpdb->esc_like( $old_link ) . '%'
			)
		);

		$acf_keys = array();
		foreach ( $candidate_keys as $meta_key ) {
			if ( $this->is_acf_meta_key( $post_id, $meta_key ) ) {
				$acf_keys[] = $meta_key;
			}
		}

		return $acf_keys;
	}

	/**
	 * Decodes a raw post meta value as stored in the database.
	 *
	 * Mirrors what get_post_meta() returns, except that object creation is switched off.
	 * Meta values are editable from the post's Custom Fields box, so they must never be
	 * turned into live objects here.
	 *
	 * @param string $raw The raw `meta_value` column.
	 * @return mixed|\WP_Error The decoded value, or a WP_Error when the value cannot be
	 *                         decoded or contains an object.
	 */
	protected function decode_meta_value( string $raw ) {
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}

		$raw = trim( $raw );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decoding is deliberate: a malformed value must not break the link action, and `allowed_classes` is false so no object is ever created.
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) );

		if ( false === $value && 'b:0;' !== $raw ) {
			return new \WP_Error( 'blc-meta-decode-error', esc_html__( 'Meta value could not be decoded.', 'broken-link-checker' ) );
		}

		if ( $this->contains_object( $value ) ) {
			return new \WP_Error( 'blc-meta-decode-error', esc_html__( 'Meta value contains an object.', 'broken-link-checker' ) );
		}

		return $value;
	}

	/**
	 * Runs the processor on every string within a decoded meta value that holds the link.
	 *
	 * Strings that do not hold the link are skipped so the processor cannot reformat them.
	 * ACF metadata can also store the link as a scalar URL leaf (for example a Link
	 * field's `url` value); those leaves are replaced or cleared when the HTML processor
	 * does not find an anchor to rewrite.
	 *
	 * @param mixed          $value     The decoded meta value.
	 * @param Link_Processor $processor The processor for the current action.
	 * @param string         $old_link  The link being actioned.
	 * @param string         $new_link  The replacement link (empty for unlink).
	 * @param bool           $is_acf    Whether the value belongs to an ACF field.
	 * @return mixed The processed value.
	 */
	protected function execute_in_meta_value( $value, $processor, $old_link, $new_link, $is_acf = false ) {
		if ( is_string( $value ) ) {
			if ( '' === $value || false === stripos( $value, $old_link ) ) {
				return $value;
			}

			$processed = $processor->execute( $value, $old_link, $new_link );
			if ( $processed !== $value ) {
				return $processed;
			}

			if ( $is_acf && $this->is_exact_acf_url_value( $value, $old_link ) ) {
				$type = $this->get_link_object()->get_type();

				if ( 'replace' === $type ) {
					return $new_link;
				}

				if ( 'unlink' === $type ) {
					return '';
				}
			}

			return $value;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->execute_in_meta_value( $item, $processor, $old_link, $new_link, $is_acf );
			}
		}

		return $value;
	}

	/**
	 * Whether a string leaf is the exact ACF URL being actioned.
	 *
	 * @param string $value    Leaf value.
	 * @param string $old_link Link being actioned.
	 * @return bool
	 */
	protected function is_exact_acf_url_value( string $value, string $old_link ) {
		$value = untrailingslashit( trim( $value, '\'" ' ) );
		$link  = untrailingslashit( trim( $old_link, '\'" ' ) );

		return '' !== $link && 0 === strcasecmp( $value, $link );
	}

	/**
	 * Recursively checks whether a decoded value contains any PHP object.
	 *
	 * Incomplete classes, created when unserialize() runs with `allowed_classes => false`,
	 * are objects too.
	 *
	 * @param mixed $value The decoded value to inspect.
	 * @return bool True when an object is found at any depth.
	 */
	protected function contains_object( $value ) {
		if ( is_object( $value ) ) {
			return true;
		}

		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			if ( $this->contains_object( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Executes link action in post's comments.
	 * TODO: Revisit comments links because WP wraps urls with `<a>` tags when comment is displayed. The means that because of that links will be found as broken but not replaced.
	 *
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function execute_in_post_comments( int $post_id = 0 ) {
		$post_comments = get_comments( array( 'post_id' => $post_id ) );

		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		if ( ! empty( $post_comments ) ) {
			$link     = $this->get_link_object();
			$old_link = $link->get_link();
			$new_link = $link->get_new_link();

			foreach ( $post_comments as $post_comment ) {
				// Make WordPress auto-link urls in comment content so the processor can find the broken link wrapped in <a> tag and replace it. Otherwise, the processor will not find the link because of the HTML tags.
				$content = make_clickable( $post_comment->comment_content );

				// When unlinking in comments, we need to make sure that the replacement does not contain URL schema because of the auto-linking of urls in comments.
				add_filter( 'wpmudev_blc_unlink_replacements', array( $this, 'encode_comment_urls' ), 10, 1 );

				$new_content = $processor->execute( $content, $old_link, $new_link );

				remove_filter( 'wpmudev_blc_unlink_replacements', array( $this, 'encode_comment_urls' ), 10, 1 );

				if ( $new_content !== $content ) {
					$update = wp_update_comment(
						array(
							'comment_ID'      => intval( $post_comment->comment_ID ),
							'comment_content' => $new_content,
						)
					);

					return $update && ! is_wp_error( $update );
				}
			}
		}

		return false;
	}

	/**
	 * Runs the link action on the Reusable Blocks of the given $post_id.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	public function execute_in_post_reusable_blocks( int $post_id = 0 ) {
		if ( ! function_exists( 'register_block_type' ) || apply_filters( 'wpmudev_blc_link_actions_exclude_reusable_blocks', false ) ) {
			return false;
		}

		if ( empty( $post_id ) ) {
			return false;
		}

		$result = false;

		if ( empty( $this->temp_store['posts'][ $post_id ]['content'] ) ) {
			$this->temp_store['posts'][ $post_id ]['content'] = get_post_field( 'post_content', $post_id );
		}

		$content         = $this->temp_store['posts'][ $post_id ]['content'];
		$reusable_blocks = $this->get_reusable_blocks_from_content( $content );

		if ( ! empty( $reusable_blocks ) ) {
			$processor = $this->get_processor();
			if ( is_wp_error( $processor ) ) {
				return false;
			}

			$processor->load( [ 'is_recurring_block' => true ] );

			foreach ( $reusable_blocks as $block_post_id ) {
				if ( $this->execute_in_post_content( $block_post_id ) ) {
					$result = true;
				}
			}

			$processor->clear();
		}

		return $result;
	}

	public function get_reusable_blocks_from_content( string $content = '' ) {
		if ( empty( $content ) ) {
			return array();
		}

		static $reusable_blocks = null;

		if ( is_null( $reusable_blocks ) ) {
			$reusable_blocks = get_posts(
				array(
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'post_type'      => 'wp_block',
				)
			);
		}

		if ( ! empty( $reusable_blocks ) ) {
			foreach ( $reusable_blocks as $block_key => $block_id ) {
				$block_name = '<!-- wp:block {"ref":' . $block_id . '} /-->';

				if ( strpos( $content, $block_name ) === false ) {
					unset( $reusable_blocks[ $block_key ] );
				}
			}
		}

		return $reusable_blocks;
	}

	public function get_site_blocks() {

	}

	/**
	 * Executes in users meta table by user id.
	 *
	 * @param int $user_id
	 *
	 * @return bool
	 */
	public function execute_in_user_author_meta( int $user_id = 0 ) {
		if ( empty( $user_id ) ) {
			return false;
		}

		/*
		 * TODO: Use an global process_extensive flag and use `get_user_meta()` only with $user_id (no key).
		 */
		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		$link = $this->get_link_object();

		$content     = get_user_meta( $user_id, 'description', true );
		$new_content = $processor->execute(
			$content,
			$link->get_link(),
			$link->get_new_link()
		);

		return update_user_meta( $user_id, 'description', $new_content );
	}

	/**
	 * Executes link action in comments by comment id.
	 * TODO: Revisit comments links because WP wraps urls with `<a>` tags when comment is displayed. The means that because of that links will be found as broken but not replaced.
	 *
	 * @param int $id comment id
	 *
	 * @return bool
	 */
	public function execute_in_comment( int $id = 0, string $content = null ) {
		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		if ( empty( $content ) ) {
			$comment = get_comment( $id );

			if ( $comment instanceof WP_Comment || $comment instanceof \WP_Comment ) {
				$content = $comment->comment_content;
			}
		}

		// Make WordPress auto-link urls in comment content so the processor can find the broken link wrapped in <a> tag and replace it. Otherwise, the processor will not find the link because of the HTML tags.
		$content = make_clickable( $content );

		// When unlinking in comments, we need to make sure that the replacement does not contain URL schema because of the auto-linking of urls in comments.
		add_filter( 'wpmudev_blc_unlink_replacements', array( $this, 'encode_comment_urls' ), 10, 1 );

		$link        = $this->get_link_object();
		$new_content = $processor->execute(
			$content,
			$link->get_link(),
			$link->get_new_link()
		);

		remove_filter( 'wpmudev_blc_unlink_replacements', array( $this, 'encode_comment_urls' ), 10, 1 );

		if ( $new_content !== $content ) {
			$update = wp_update_comment(
				array(
					'comment_ID'      => intval( $id ),
					'comment_content' => $new_content,
				)
			);

			return $update && ! is_wp_error( $update );
		}

		return false;
	}

	/**
	 * Encodes url schema in the replacement string when unlinking in comments to avoid having the old link show up
	 * in the new content because of the HTML tags and the auto-linking of urls in comments.
	 *
	 * @param array $replacements List of replacements to be made in the content,
	 * where key is the string to be replaced, and value is the replacement string.
	 *
	 * @return array
	 */
	public function encode_comment_urls( array $replacements = array() ) {
		// When unlinking in comments, we need to make sure that the replacement does not contain URL schema because of the auto-linking of urls in comments.
		return array_map(
			function ( $replacement ) {
				return str_replace( array( ':', '/' ), array( '&#58;', '&#47;' ), $replacement );
			},
			$replacements
		);
	}

	/**
	 * Executes in postmeta by meta_id.
	 *
	 * @param int|null $meta_id
	 * @param string|null $content
	 *
	 * @return bool
	 */
	public function execute_in_postmeta( int $meta_id = null, string $content = null ) {
		return $this->execute_in_meta_table( 'post', $meta_id, $content );
	}

	/**
	 * Executes the action in usermeta table by meta_id.
	 *
	 * @param int|null $meta_id
	 * @param string|null $content
	 *
	 * @return false
	 */
	public function execute_in_usermeta( int $meta_id = null, string $content = null ) {
		return $this->execute_in_meta_table( 'user', $meta_id, $content );
	}

	/**
	 * Executes link action in a metadata row by meta id.
	 *
	 * @param string|null $type    Metadata type (`user` or `post`).
	 * @param int|null    $meta_id Metadata row id.
	 * @param string|null $content Optional raw metadata value.
	 * @return int|bool Meta id on update, false otherwise.
	 */
	public function execute_in_meta_table( string $type = null, int $meta_id = null, string $content = null ) {
		global $wpdb;

		if ( empty( $meta_id ) || ! in_array( $type, array( 'user', 'post' ), true ) ) {
			return false;
		}

		$table     = 'user' === $type ? $wpdb->usermeta : $wpdb->postmeta;
		$id_column = 'user' === $type ? 'umeta_id' : 'meta_id';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the raw row for one metadata id so serialized data and objects are not instantiated by WordPress.
		$meta = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$id_column} = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$meta_id
			),
			ARRAY_A
		);

		if ( empty( $meta ) ) {
			return false;
		}

		if ( empty( $content ) ) {
			$content = $meta['meta_value'] ?? null;
		}

		if ( empty( $content ) && '0' !== $content ) {
			return false;
		}

		$value = $this->decode_meta_value( (string) $content );
		if ( is_wp_error( $value ) ) {
			return false;
		}

		$processor = $this->get_processor();
		if ( is_wp_error( $processor ) ) {
			return false;
		}

		$link   = $this->get_link_object();
		$is_acf = false;

		if ( 'post' === $type && ! empty( $meta['post_id'] ) ) {
			$is_acf = $this->is_acf_meta_key( intval( $meta['post_id'] ), (string) $meta['meta_key'] );
		}

		$new_value = $this->execute_in_meta_value(
			$value,
			$processor,
			$link->get_link(),
			$link->get_new_link(),
			$is_acf
		);

		if ( $new_value === $value ) {
			return false;
		}

		return update_metadata_by_mid( $type, $meta_id, $new_value );
	}

	/**
	 * Returns the processor object that will execute the specified action (replace|unlink|nofollow).
	 *
	 * @param bool $reset Whether to reset the processor data before returning it. Default is false.
	 * @return Link_Processor|null
	 */
	public function get_processor( $reset = false ) {
		if ( $this->processor instanceof Link_Processor && $reset ) {
			// Clear previous processor data if there is any.
			$this->processor->load();
		}

		return $this->processor;
	}

	/**
	 * Determines the processor to execute based on the Link type.
	 *
	 * @return Link_Processor|\WP_Error
	 */
	public function determine_processor() {
		if ( empty( $this->get_link_object() ) ) {
			return new \WP_Error(
				'blc-link-execution-error',
				esc_html__(
					'Missing link',
					'broken-link-checker'
				)
			);
		}

		$type = $this->get_link_object()->get_type();

		if ( empty( $this->actions_map()[ $type ] ) ) {
			return new \WP_Error(
				'blc-link-execution-error',
				esc_html__(
					'Unmapped action',
					'broken-link-checker'
				)
			);
		}

		return $this->actions_map()[ $type ];
	}


	/**
	 * Map with allowed actions and classes that handle link actions.
	 *
	 * @return array
	 */
	public function actions_map() {
		return apply_filters(
			'wpmudev_blc_link_actions_map',
			array(
				'replace'  => Replace_Link::instance(),
				'unlink'   => Unlink_Link::instance(),
				'nofollow' => Nofollow_Link::instance(),
			),
			$this
		);
	}
}
