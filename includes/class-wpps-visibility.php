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

 * Hide "destination-only" posts from the HUB front-end while still keeping them
 * published (so they sync to destinations) and editable in wp-admin.
 *
 * A post is destination-only when it has meta `_wpps_hub_hidden` = 1.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Visibility {

	const META = '_wpps_hub_hidden';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Exclude from every front-end query (home, archives, search, feeds, REST reads).
		add_action( 'pre_get_posts', array( $this, 'exclude_from_queries' ) );
		// 404 the single view for visitors who can't edit the post.
		add_action( 'template_redirect', array( $this, 'block_single_view' ) );
	}

	/**
	 * Does this post mean "only on destinations"?
	 */
	public static function is_hidden( $post_id ) {
		return (bool) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * Add a NOT EXISTS / != meta clause so hidden posts drop out of listings.
	 */
	public function exclude_from_queries( $query ) {
		if ( is_admin() ) {
			return; // keep them visible/manageable in wp-admin
		}
		// Logged-in users who can edit may still preview via direct link (handled below),
		// but we keep listings clean for everyone on the front-end.
		$meta_query = (array) $query->get( 'meta_query' );

		$meta_query[] = array(
			'relation' => 'OR',
			array(
				'key'     => self::META,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => self::META,
				'value'   => '1',
				'compare' => '!=',
			),
		);

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Return 404 when a hidden post is opened directly on the hub,
	 * unless the current user can edit it (so you can still preview).
	 */
	public function block_single_view() {
		if ( ! is_singular() ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id || ! self::is_hidden( $post_id ) ) {
			return;
		}
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return; // let editors preview it
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();

		$template = get_404_template();
		if ( $template ) {
			include $template;
		}
		exit;
	}

	/**
	 * Save handler, called from the shared meta box.
	 */
	public static function save( $post_id, $hidden ) {
		if ( $hidden ) {
			update_post_meta( $post_id, self::META, 1 );
		} else {
			delete_post_meta( $post_id, self::META );
		}
	}
}
