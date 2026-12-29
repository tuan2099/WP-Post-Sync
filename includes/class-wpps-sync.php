<?php
/**
 * Part of WP Post Sync.
 *
 * @package   WP_Post_Sync
 * @author    Agilesoft <https://agilesoft.vn/>
 * @copyright 2026 Agilesoft (https://agilesoft.vn/)
 * @license   GPL-2.0-or-later
 */

/**

 * Core sync engine: hub -> destinations (one-way push).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Sync {

	private static $instance = null;
	private $settings;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings = get_option( WPPS_OPTION_KEY, array() );

		// Fire on publish / update. transition_post_status catches new publishes and edits.
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 20, 3 );
		// Handle trashing -> optionally remove remote copies.
		add_action( 'trashed_post', array( $this, 'on_trashed' ) );

		// Async handler so the editor doesn't block on network calls.
		add_action( 'wpps_do_sync', array( $this, 'run_sync' ), 10, 1 );

		// Manual re-sync from the post list / meta box.
		add_action( 'admin_post_wpps_manual_sync', array( $this, 'handle_manual_sync' ) );

		// Bulk action "Đồng bộ (WP Post Sync)" on post list tables.
		add_action( 'admin_init', array( $this, 'register_bulk_actions' ) );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Bulk sync                                                           */
	/* ------------------------------------------------------------------ */

	public function register_bulk_actions() {
		$post_types = ! empty( $this->settings['post_types'] ) ? $this->settings['post_types'] : array( 'post' );
		foreach ( (array) $post_types as $pt ) {
			add_filter( 'bulk_actions-edit-' . $pt, array( $this, 'add_bulk_action' ) );
			add_filter( 'handle_bulk_actions-edit-' . $pt, array( $this, 'handle_bulk_action' ), 10, 3 );
		}
	}

	public function add_bulk_action( $actions ) {
		$actions['wpps_sync'] = 'Đồng bộ (WP Post Sync)';
		return $actions;
	}

	/**
	 * Handle the bulk action. WordPress already verified the list-table nonce.
	 */
	public function handle_bulk_action( $redirect, $doaction, $post_ids ) {
		if ( 'wpps_sync' !== $doaction ) {
			return $redirect;
		}
		if ( ! WPPS_License::is_active() ) {
			return add_query_arg( 'wpps_bulk_err', 'license', $redirect );
		}
		$done = 0;
		foreach ( (array) $post_ids as $pid ) {
			$pid = (int) $pid;
			if ( ! current_user_can( 'edit_post', $pid ) ) {
				continue;
			}
			if ( 'publish' !== get_post_status( $pid ) ) {
				continue; // only sync published posts
			}
			$this->run_sync( $pid );
			$done++;
		}
		return add_query_arg( 'wpps_bulk_done', $done, $redirect );
	}

	public function bulk_notice() {
		if ( isset( $_GET['wpps_bulk_err'] ) && 'license' === $_GET['wpps_bulk_err'] ) {
			echo '<div class="notice notice-error is-dismissible"><p>WP Post Sync: license chưa kích hoạt — không thể đồng bộ.</p></div>';
			return;
		}
		if ( isset( $_GET['wpps_bulk_done'] ) ) {
			$n = (int) $_GET['wpps_bulk_done'];
			printf(
				'<div class="notice notice-success is-dismissible"><p>WP Post Sync: đã đồng bộ %d bài. Xem chi tiết ở Settings → WP Post Sync → Nhật ký.</p></div>',
				$n
			);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Triggers                                                            */
	/* ------------------------------------------------------------------ */

	public function on_transition( $new_status, $old_status, $post ) {
		// Manual mode (default): never auto-push; user must click "Đồng bộ ngay".
		$mode = ! empty( $this->settings['sync_mode'] ) ? $this->settings['sync_mode'] : 'manual';
		if ( 'auto' !== $mode ) {
			return;
		}
		if ( 'publish' !== $new_status ) {
			return;
		}
		if ( ! WPPS_License::is_active() ) {
			return;
		}
		if ( ! $this->is_syncable( $post ) ) {
			return;
		}
		// Schedule async; dedupe within the same request.
		if ( ! wp_next_scheduled( 'wpps_do_sync', array( $post->ID ) ) ) {
			wp_schedule_single_event( time() + 1, 'wpps_do_sync', array( $post->ID ) );
		}
		// Make sure cron fires promptly.
		spawn_cron();
	}

	public function on_trashed( $post_id ) {
		$remote = get_post_meta( $post_id, WPPS_META_REMOTE, true );
		if ( empty( $remote ) || ! is_array( $remote ) ) {
			return;
		}
		foreach ( $this->enabled_destinations() as $dest ) {
			if ( empty( $remote[ $dest['id'] ] ) ) {
				continue;
			}
			$client    = $this->client_for( $dest );
			$rest_base = $this->rest_base_for( get_post_type( $post_id ) );
			$res       = $client->delete_post( $rest_base, $remote[ $dest['id'] ], false );
			if ( is_wp_error( $res ) ) {
				WPPS_Logger::log( 'Xóa bản copy thất bại trên ' . $dest['label'] . ': ' . $res->get_error_message(), 'error' );
			} else {
				WPPS_Logger::log( 'Đã chuyển bản copy vào thùng rác trên ' . $dest['label'], 'info' );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Filtering                                                           */
	/* ------------------------------------------------------------------ */

	private function is_syncable( $post ) {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		$post_types = ! empty( $this->settings['post_types'] ) ? $this->settings['post_types'] : array( 'post' );
		if ( ! in_array( $post->post_type, $post_types, true ) ) {
			return false;
		}

		// Per-post opt-out.
		if ( get_post_meta( $post->ID, '_wpps_exclude', true ) ) {
			return false;
		}

		// Category filter (only applies when post type supports 'category').
		$filter = ! empty( $this->settings['category_filter'] ) ? array_map( 'intval', $this->settings['category_filter'] ) : array();
		if ( ! empty( $filter ) && is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$cats = wp_get_post_categories( $post->ID );
			if ( ! array_intersect( $filter, $cats ) ) {
				return false;
			}
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* The actual push                                                     */
	/* ------------------------------------------------------------------ */

	public function run_sync( $post_id ) {
		if ( ! WPPS_License::is_active() ) {
			WPPS_Logger::log( 'Bỏ qua đồng bộ: license chưa kích hoạt hoặc đã hết hạn.', 'error', array( 'post' => $post_id ) );
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		$remote_map = get_post_meta( $post_id, WPPS_META_REMOTE, true );
		if ( ! is_array( $remote_map ) ) {
			$remote_map = array();
		}

		$rest_base = $this->rest_base_for( $post->post_type );

		// Per-post target selection: if set, only push to those destinations.
		$targets = get_post_meta( $post_id, '_wpps_targets', true );
		// Empty / unset => all enabled destinations.
		$targets = ( is_array( $targets ) && $targets ) ? array_map( 'strval', $targets ) : null;

		$pushed_any = false;
		foreach ( $this->enabled_destinations() as $dest ) {
			if ( null !== $targets && ! in_array( (string) $dest['id'], $targets, true ) ) {
				continue; // this destination not selected for this post
			}
			$pushed_any = true;
			$client = $this->client_for( $dest );

			$payload = $this->build_payload( $post, $client, $dest );
			if ( is_wp_error( $payload ) ) {
				WPPS_Logger::log( 'Bỏ qua ' . $dest['label'] . ': ' . $payload->get_error_message(), 'error', array( 'post' => $post_id ) );
				continue;
			}

			$existing = isset( $remote_map[ $dest['id'] ] ) ? (int) $remote_map[ $dest['id'] ] : 0;

			if ( $existing ) {
				$result = $client->update_post( $rest_base, $existing, $payload );
				// If remote was deleted, recreate.
				if ( is_wp_error( $result ) && false !== strpos( $result->get_error_code(), 'wpps_http_404' ) ) {
					$result   = $client->create_post( $rest_base, $payload );
					$existing = 0;
				}
			} else {
				$result = $client->create_post( $rest_base, $payload );
			}

			if ( is_wp_error( $result ) ) {
				WPPS_Logger::log( 'Push thất bại tới ' . $dest['label'] . ': ' . $result->get_error_message(), 'error', array( 'post' => $post_id ) );
				continue;
			}

			$remote_map[ $dest['id'] ] = (int) $result['id'];
			WPPS_Logger::log(
				sprintf( '"%s" đã đồng bộ tới %s (remote #%d)', get_the_title( $post_id ), $dest['label'], $result['id'] ),
				'success',
				array( 'post' => $post_id )
			);
		}

		if ( ! $pushed_any ) {
			WPPS_Logger::log( 'Không có site đích nào được chọn cho bài này.', 'error', array( 'post' => $post_id ) );
			return;
		}

		update_post_meta( $post_id, WPPS_META_REMOTE, $remote_map );
		update_post_meta( $post_id, '_wpps_last_sync', current_time( 'mysql' ) );
	}

	/**
	 * Build the REST payload for a destination, resolving terms + media.
	 */
	private function build_payload( $post, $client, $dest ) {
		// Content format: 'blocks' keeps raw Gutenberg markup (default);
		// 'html' renders blocks to plain HTML so destinations without the hub's
		// block plugins don't crash the editor.
		$format  = ! empty( $this->settings['content_format'] ) ? $this->settings['content_format'] : 'blocks';
		$content = $post->post_content;
		if ( 'html' === $format ) {
			$content = do_blocks( $content );                     // render blocks -> HTML
			$content = preg_replace( '/<!--\s*\/?wp:.*?-->/s', '', $content ); // strip any leftover block comments
		}

		$payload = array(
			'title'   => $post->post_title,
			'content' => $content,
			'excerpt' => $post->post_excerpt,
			'slug'    => $post->post_name,
			'status'  => ! empty( $this->settings['default_status'] ) ? $this->settings['default_status'] : 'publish',
			'date'    => get_the_date( 'c', $post ),
		);

		// Terms.
		if ( ! empty( $this->settings['sync_terms'] ) ) {
			if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
				$ids = $this->map_terms( $post->ID, 'category', 'categories', $client );
				if ( ! empty( $ids ) ) {
					$payload['categories'] = $ids;
				}
			}
			if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
				$ids = $this->map_terms( $post->ID, 'post_tag', 'tags', $client );
				if ( ! empty( $ids ) ) {
					$payload['tags'] = $ids;
				}
			}
		}

		// Featured image + inline images.
		if ( ! empty( $this->settings['sync_media'] ) ) {
			$thumb_id = get_post_thumbnail_id( $post->ID );
			if ( $thumb_id ) {
				$remote_thumb = $this->push_attachment( $thumb_id, $client, $dest );
				if ( ! is_wp_error( $remote_thumb ) && $remote_thumb ) {
					$payload['featured_media'] = $remote_thumb;
				}
			}
			$payload['content'] = $this->rewrite_inline_images( $payload['content'], $client, $dest );
		}

		return $payload;
	}

	private function map_terms( $post_id, $taxonomy, $rest_base, $client ) {
		$terms = wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );
		$ids   = array();
		foreach ( $terms as $name ) {
			$remote = $client->ensure_term( $rest_base, $name );
			if ( ! is_wp_error( $remote ) ) {
				$ids[] = $remote;
			}
		}
		return $ids;
	}

	/* ------------------------------------------------------------------ */
	/* Media                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Push a local attachment to a destination once, caching the mapping.
	 * Returns remote attachment id or WP_Error.
	 */
	private function push_attachment( $attachment_id, $client, $dest ) {
		$map_key = '_wpps_media_' . $dest['id'];
		$cached  = get_post_meta( $attachment_id, $map_key, true );
		if ( $cached ) {
			return (int) $cached;
		}

		$path = get_attached_file( $attachment_id );
		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error( 'wpps_no_file', 'Không tìm thấy file đính kèm #' . $attachment_id );
		}

		$filename = wp_basename( $path );
		$mime     = get_post_mime_type( $attachment_id );

		$remote_id = $client->upload_media( $path, $filename, $mime ? $mime : 'application/octet-stream' );
		if ( is_wp_error( $remote_id ) ) {
			return $remote_id;
		}

		// Carry alt text / caption across.
		$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		$att = get_post( $attachment_id );
		$client->update_post(
			'media',
			$remote_id,
			array(
				'alt_text' => $alt,
				'caption'  => $att ? $att->post_excerpt : '',
				'title'    => $att ? $att->post_title : $filename,
			)
		);

		update_post_meta( $attachment_id, $map_key, $remote_id );
		return (int) $remote_id;
	}

	/**
	 * Replace local image URLs inside content with their uploaded remote URLs.
	 */
	private function rewrite_inline_images( $content, $client, $dest ) {
		if ( ! preg_match_all( '/<img[^>]+>/i', $content, $imgs ) ) {
			return $content;
		}
		$upload = wp_get_upload_dir();
		$base   = $upload['baseurl'];

		foreach ( $imgs[0] as $img ) {
			if ( ! preg_match( '/src=["\']([^"\']+)["\']/i', $img, $m ) ) {
				continue;
			}
			$src = $m[1];
			if ( 0 !== strpos( $src, $base ) ) {
				continue; // not a local media file
			}
			$attachment_id = attachment_url_to_postid( $src );
			if ( ! $attachment_id ) {
				continue;
			}
			$remote_id = $this->push_attachment( $attachment_id, $client, $dest );
			if ( is_wp_error( $remote_id ) ) {
				continue;
			}
			$remote_url = $client->get_post( 'media', $remote_id );
			if ( is_wp_error( $remote_url ) || empty( $remote_url['source_url'] ) ) {
				continue;
			}
			$content = str_replace( $src, $remote_url['source_url'], $content );
		}
		return $content;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	private function enabled_destinations() {
		$out = array();
		foreach ( (array) ( $this->settings['destinations'] ?? array() ) as $dest ) {
			if ( ! empty( $dest['enabled'] ) && ! empty( $dest['url'] ) ) {
				$out[] = $dest;
			}
		}
		return $out;
	}

	private function client_for( $dest ) {
		$password = WPPS_Security::decrypt( $dest['app_password'] );
		return new WPPS_Rest_Client( $dest['url'], $dest['user'], $password );
	}

	/**
	 * Resolve the REST base for a post type (default WP uses plural slugs:
	 * post -> posts, page -> pages; CPTs expose rest_base).
	 */
	private function rest_base_for( $post_type ) {
		$obj = get_post_type_object( $post_type );
		if ( $obj && ! empty( $obj->rest_base ) ) {
			return $obj->rest_base;
		}
		if ( 'post' === $post_type ) {
			return 'posts';
		}
		if ( 'page' === $post_type ) {
			return 'pages';
		}
		return $post_type;
	}

	/* ------------------------------------------------------------------ */
	/* Manual re-sync                                                      */
	/* ------------------------------------------------------------------ */

	public function handle_manual_sync() {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		check_admin_referer( 'wpps_manual_' . $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'Không đủ quyền.' );
		}
		$this->run_sync( $post_id );
		wp_safe_redirect( add_query_arg( 'wpps_synced', '1', get_edit_post_link( $post_id, 'raw' ) ) );
		exit;
	}
}
