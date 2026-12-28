<?php
/**
 * Timeline handler.
 *
 * This contains the default Account handlers.
 *
 * @package Enable_Mastodon_Apps
 */

namespace Enable_Mastodon_Apps\Handler;

use WP_REST_Request;
use Enable_Mastodon_Apps\Handler\Handler;
use Enable_Mastodon_Apps\Entity\Timeline as Timeline_Entity;

/**
 * This is the class that implements the default handler for all Timeline endpoints.
 *
 * @since 0.7.0
 *
 * @package Enable_Mastodon_Apps
 */
class Timeline extends Handler {
	public function __construct() {
		$this->register_hooks();
	}

	public function register_hooks() {
		add_filter( 'mastodon_api_timelines', array( $this, 'api_timelines' ), 10, 2 );
		add_filter( 'mastodon_api_tag_timeline', array( $this, 'api_tag_timeline' ), 10, 2 );
		add_filter( 'mastodon_api_public_timeline', array( $this, 'api_public_timeline' ), 10, 2 );
	}

	/**
	 * Handle timeline requests.
	 *
	 * @param WP_REST_Response|null $statuses The statuses data.
	 * @param WP_REST_Request       $request  The request object.
	 *
	 * @return WP_REST_Response The statuses as a REST response.
	 */
	public function api_timelines( $statuses, $request ) {
		$args = $this->get_posts_query_args( array(), $request );
		/**
		 * Filter the query arguments for the timeline.
		 *
		 * @param array           $args    The query arguments.
		 * @param WP_REST_Request $request The request object.
		 *
		 * @return array The modified query arguments.
		 */
		$args = apply_filters( 'mastodon_api_timelines_args', $args, $request );

		if ( empty( $args ) ) {
			return array();
		}

		// Integrations add their caches and enforce access before EMA chooses a source.
		$source = \Enable_Mastodon_Apps\Mastodon_API::get_cached_post_source();
		$cache_types = array(
			'friends'     => 'friend_post_cache',
			'activitypub' => 'ap_post',
		);
		$excluded_types = array_diff( $cache_types, array( $cache_types[ $source ] ?? '' ) );
		$args['post_type'] = array_values( array_diff( (array) ( $args['post_type'] ?? array() ), $excluded_types ) );
		if ( empty( $args['post_type'] ) ) {
			return new \WP_REST_Response( array() );
		}

		return $this->get_posts( $args, $request->get_param( 'min_id' ), $request->get_param( 'max_id' ), true );
	}

	/**
	 * Handle tag timeline requests.
	 *
	 * @param WP_REST_Response|null $statuses The statuses data.
	 * @param WP_REST_Request       $request  The request object.
	 *
	 * @return WP_REST_Response The statuses as a REST response.
	 */
	public function api_tag_timeline( $statuses, $request ) {
		$args        = $this->get_posts_query_args( array(), $request );
		$args['tag'] = $request->get_param( 'hashtag' );

		$ppp_param = $request->get_param( 'limit' );
		if ( null !== $ppp_param ) {
			$args['posts_per_page'] = $ppp_param;
		}

		/**
		 * Filter the query arguments for the timeline.
		 *
		 * @param array           $args    The query arguments.
		 * @param WP_REST_Request $request The request object.
		 *
		 * @return array The modified query arguments.
		 */
		$args = apply_filters( 'mastodon_api_timelines_args', $args, $request );

		return $this->get_posts( $args, $request->get_param( 'min_id' ), $request->get_param( 'max_id' ) );
	}

	/**
	 * Handle public timeline requests.
	 *
	 * @param WP_REST_Response|null $statuses The statuses data.
	 * @param WP_REST_Request       $request  The request object.
	 *
	 * @return WP_REST_Response The statuses as a REST response.
	 */
	public function api_public_timeline( $statuses, $request ) {
		$args = $this->get_posts_query_args( array(), $request );
		if ( empty( $args ) ) {
			return array();
		}

		// Only get the published posts for the public timeline.
		$args['post_status'] = 'publish';

		/**
		 * Filter the query arguments for the timeline.
		 *
		 * @param array           $args    The query arguments.
		 * @param WP_REST_Request $request The request object.
		 *
		 * @return array The modified query arguments.
		 */
		$args = apply_filters( 'mastodon_api_timelines_args', $args, $request );

		if ( rest_sanitize_boolean( $request->get_param( 'local' ) ) ) {
			// Cached remote posts and received comments have no local WordPress author.
			// Keep locally authored replies even when their parent post is remote.
			$args['author__not_in'] = array_unique( array_merge( (array) ( $args['author__not_in'] ?? array() ), array( 0 ) ) );
		}

		return $this->get_posts( $args, $request->get_param( 'min_id' ), $request->get_param( 'max_id' ) );
	}
}
