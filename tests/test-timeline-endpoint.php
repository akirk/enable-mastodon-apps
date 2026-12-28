<?php
/**
 * Class TimelineEndpoint_Test
 *
 * @package Enable_Mastodon_Apps
 */

namespace Enable_Mastodon_Apps;

/**
 * Testcases for the timeline endpoint.
 *
 * @package
 */
class TimelineEndpoint_Test extends Mastodon_API_TestCase {
	/**
	 * The local timeline keeps our replies on remote posts but excludes remote authors.
	 */
	public function test_local_timeline_excludes_remote_posts_and_comments() {
		$remote_post = self::factory()->post->create(
			array(
				'post_author' => 0,
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$remote_comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $remote_post,
				'user_id'         => 0,
			)
		);
		$own_comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $remote_post,
				'user_id'         => $this->administrator,
			)
		);
		$remote_comment_post = (int) Comment_CPT::comment_id_to_post_id( $remote_comment );
		$own_comment_post = (int) Comment_CPT::comment_id_to_post_id( $own_comment );
		$queries = array();
		$capture = function ( $posts, $query ) use ( &$queries ) {
			if ( 'publish' === $query->get( 'post_status' ) && in_array( 0, (array) $query->get( 'author__not_in' ), true ) ) {
				$queries[] = $query;
			}
			return $posts;
		};
		add_filter( 'posts_results', $capture, 10, 2 );
		try {
			$request = new \WP_REST_Request( 'GET', '/enable-mastodon-apps/api/v1/timelines/public' );
			$request->set_param( 'local', true );
			$request->set_param( 'limit', 80 );
			$handler = new Handler\Timeline();
			$handler->api_public_timeline( null, $request );
		} finally {
			remove_filter( 'posts_results', $capture, 10 );
			remove_filter( 'mastodon_api_timelines', array( $handler, 'api_timelines' ), 10 );
			remove_filter( 'mastodon_api_tag_timeline', array( $handler, 'api_tag_timeline' ), 10 );
			remove_filter( 'mastodon_api_public_timeline', array( $handler, 'api_public_timeline' ), 10 );
		}
		$this->assertNotEmpty( $queries );
		$query = end( $queries );
		$ids = wp_list_pluck( $query->posts, 'ID' );
		$this->assertContains( $this->post, $ids );
		$this->assertContains( $own_comment_post, $ids );
		$this->assertNotContains( $remote_post, $ids );
		$this->assertNotContains( $remote_comment_post, $ids );
	}

	/**
	 * The selected cache is exclusive, including for previously registered apps.
	 *
	 * @dataProvider cached_timeline_sources
	 * @param string|null $source The saved site setting.
	 * @param string|null $expected_type The expected cached post type, or none for local posts.
	 * @param bool        $reader_enabled Whether the ActivityPub Reader is enabled.
	 */
	public function test_home_timeline_uses_one_cached_source( $source, $expected_type, $reader_enabled ) {
		$registered_types = array();
		foreach ( array( 'friend_post_cache', 'ap_post' ) as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				register_post_type(
					$post_type,
					array(
						'public'     => true,
						'taxonomies' => array( 'post_format' ),
					)
				);
				$registered_types[] = $post_type;
			}
		}
		$cache_ids = array();
		foreach ( array( 'friend_post_cache', 'ap_post' ) as $post_type ) {
			$cache_ids[ $post_type ] = self::factory()->post->create(
				array(
					'post_type'   => $post_type,
					'post_status' => 'publish',
					'post_author' => $this->administrator,
				)
			);
			set_post_format( $cache_ids[ $post_type ], 'status' );
		}
		if ( null === $source ) {
			delete_option( 'mastodon_api_cached_post_source' );
		} else {
			update_option( 'mastodon_api_cached_post_source', $source );
		}
		update_option( 'activitypub_reader_ui', $reader_enabled ? '1' : '0' );
		$this->app->set_view_post_types( array( 'post', 'friend_post_cache', 'ap_post' ) );
		$queries = array();
		$capture = function ( $posts, $query ) use ( &$queries ) {
			if ( 80 === $query->get( 'posts_per_page' ) ) {
				$queries[] = wp_list_pluck( $posts, 'ID' );
			}
			return $posts;
		};
		add_filter( 'posts_results', $capture, 10, 2 );
		try {
			$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
			$request->set_param( 'limit', 80 );
			$this->dispatch_authenticated( $request );
			$available_sources = Mastodon_API::get_cached_post_sources();
		} finally {
			remove_filter( 'posts_results', $capture, 10 );
			foreach ( $registered_types as $post_type ) {
				unregister_post_type( $post_type );
			}
		}
		$this->assertCount( 1, $queries );
		$this->assertSame( null === $expected_type ? array() : array( $cache_ids[ $expected_type ] ), array_values( array_intersect( $queries[0], array_values( $cache_ids ) ) ) );
		$this->assertContains( $this->post, $queries[0] );
		$this->assertSame( $reader_enabled ? array( 'friends', 'activitypub', 'local' ) : array( 'friends', 'local' ), array_keys( $available_sources ) );
	}

	public static function cached_timeline_sources() {
		return array(
			'default prefers Friends' => array( null, 'friend_post_cache', true ),
			'explicit Friends'        => array( 'friends', 'friend_post_cache', true ),
			'explicit ActivityPub'    => array( 'activitypub', 'ap_post', true ),
			'local posts only'        => array( 'local', null, true ),
			'disabled Reader'         => array( 'activitypub', null, false ),
		);
	}

	public function test_register_routes() {
		global $wp_rest_server;
		$routes = $wp_rest_server->get_routes();
		$this->assertArrayHasKey( '/' . Mastodon_API::PREFIX . '/api/v1/timelines/(home)', $routes );
	}

	public function test_timelines_home() {
		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $this->friend_post ) );

		$this->assertArrayHasKey( 'media_attachments', $data[0] );
		$this->assertEquals( $this->friend_attachment_id, $data[0]['media_attachments'][0]['id'] );
		$this->assertStringContainsString( 'ima%20ge.png', $data[0]['media_attachments'][0]['preview_url'] );

		$this->assertArrayHasKey( 1, $data );
		$this->assertArrayHasKey( 'id', $data[1] );
		$this->assertIsString( $data[1]['id'] );
		$this->assertEquals( $data[1]['id'], strval( $this->post ) );
	}

	public function test_timelines_segmentation() {
		$first_post = get_post( $this->post );
		$second_post = get_post( $this->friend_post );

		$third_post_id = wp_insert_post(
			array(
				'post_author'  => $this->friend,
				'post_content' => '',
				'post_title'   => 'Third title',
				'post_status'  => 'publish',
				'post_type'    => 'post',
				'post_date'    => '2023-01-05 00:00:00',
			)
		);
		set_post_format( $third_post_id, 'status' );
		$third_post = get_post( $third_post_id );

		// We now have three posts from oldest to newest: post, friend_post, third_post.

		$this->assertLessThan( $second_post->ID, $first_post->ID );
		$this->assertLessThan( $second_post->post_date, $first_post->post_date );
		$this->assertLessThan( $third_post->post_date, $second_post->post_date );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $third_post->ID, $response->get_links()['prev'][0]['href'] );
		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $first_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertCount( 3, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );
		$this->assertEquals( $data[1]['id'], strval( $second_post->ID ) );
		$this->assertEquals( $data[2]['id'], strval( $first_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'min_id', $first_post->ID );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $second_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $third_post->ID, $response->get_links()['prev'][0]['href'] );
		$this->assertCount( 2, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );
		$this->assertEquals( $data[1]['id'], strval( $second_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'max_id', $second_post->ID );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $first_post->ID, $response->get_links()['next'][0]['href'] );

		$this->assertCount( 1, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $first_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'min_id', $first_post->ID );
		$request->set_param( 'max_id', $third_post->ID );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $second_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $second_post->ID, $response->get_links()['prev'][0]['href'] );
		$this->assertCount( 1, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $second_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'limit', 1 );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $third_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $third_post->ID, $response->get_links()['prev'][0]['href'] );
		$this->assertCount( 1, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'limit', 2 );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertCount( 2, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );
		$this->assertEquals( $data[1]['id'], strval( $second_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'limit', 3 );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $first_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $third_post->ID, $response->get_links()['prev'][0]['href'] );

		$this->assertCount( 3, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );
		$this->assertEquals( $data[1]['id'], strval( $second_post->ID ) );
		$this->assertEquals( $data[2]['id'], strval( $first_post->ID ) );

		$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
		$request->set_param( 'limit', 5 );
		$response = $this->dispatch_authenticated( $request );
		$data = json_decode( wp_json_encode( $response->get_data() ), true );

		$this->assertArrayHasKey( 'next', $response->get_links() );
		$this->assertStringContainsString( 'max_id=' . $first_post->ID, $response->get_links()['next'][0]['href'] );
		$this->assertArrayHasKey( 'prev', $response->get_links() );
		$this->assertStringContainsString( 'min_id=' . $third_post->ID, $response->get_links()['prev'][0]['href'] );

		$this->assertCount( 3, $data );
		$this->assertArrayHasKey( 0, $data );
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertIsString( $data[0]['id'] );
		$this->assertEquals( $data[0]['id'], strval( $third_post->ID ) );
		$this->assertEquals( $data[1]['id'], strval( $second_post->ID ) );
		$this->assertEquals( $data[2]['id'], strval( $first_post->ID ) );

		$pages = array( $third_post->ID, $second_post->ID, $first_post->ID );
		$response = false;
		do {
			$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
			$request->set_param( 'limit', 1 );
			if ( $response && isset( $response->get_links()['next'] ) ) {
				parse_str( wp_parse_url( $response->get_links()['next'][0]['href'], PHP_URL_QUERY ), $query );
				foreach ( $query as $key => $value ) {
					$request->set_param( $key, $value );
				}
			}
			$response = $this->dispatch_authenticated( $request );
			$data = json_decode( wp_json_encode( $response->get_data() ), true );

			if ( empty( $pages ) ) {
				$this->assertCount( 0, $data );
			} else {
				$current_page = array_shift( $pages );

				$this->assertCount( 1, $data, 'Page: ' . $current_page );
				$this->assertArrayHasKey( 0, $data, 'Page: ' . $current_page );
				$this->assertArrayHasKey( 'id', $data[0], 'Page: ' . $current_page );
				$this->assertIsString( $data[0]['id'], 'Page: ' . $current_page );
				$this->assertEquals( $data[0]['id'], strval( $current_page ), 'Page: ' . $current_page );
			}
		} while ( isset( $response->get_links()['next'] ) );

		$pages = array( $third_post->ID, $second_post->ID, $first_post->ID );
		$response = false;
		do {
			$request = $this->api_request( 'GET', '/api/v1/timelines/home' );
			$request->set_param( 'limit', 1 );
			if ( $response && isset( $response->get_links()['prev'] ) ) {
				parse_str( wp_parse_url( $response->get_links()['prev'][0]['href'], PHP_URL_QUERY ), $query );
				foreach ( $query as $key => $value ) {
					$request->set_param( $key, $value );
				}
			} else {
				$request->set_param( 'max_id', $second_post->ID );
			}
			$response = $this->dispatch_authenticated( $request );
			$data = json_decode( wp_json_encode( $response->get_data() ), true );

			if ( empty( $pages ) ) {
				$this->assertCount( 0, $data );
			} else {
				$current_page = array_pop( $pages );

				$this->assertCount( 1, $data, 'Page: ' . $current_page );
				$this->assertArrayHasKey( 0, $data, 'Page: ' . $current_page );
				$this->assertArrayHasKey( 'id', $data[0], 'Page: ' . $current_page );
				$this->assertIsString( $data[0]['id'], 'Page: ' . $current_page );
				$this->assertEquals( $data[0]['id'], strval( $current_page ), 'Page: ' . $current_page );
			}
		} while ( isset( $response->get_links()['prev'] ) );
	}
}
