<?php

use IndieAuth\Token\User as Token_User;
use IndieAuth\Tokens;
use IndieAuth\Authorize as Indieauth_Authorize;

class Test_Authorize extends WP_UnitTestCase {

	protected static $author_id;
	protected static $subscriber_id;


	protected static $test_token = array(
		'token_type' => 'Bearer',
		'scope'      => 'create update media',
		'me'         => 'http://example.org',
		'issued_by'  => 'http://example.org/wp-json/indieauth/1.0/token',
		'client_id'  => 'https://quill.p3k.io/',
		'iat'  => 1532569712,
	);

	public function set_up() {
		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server;
		do_action( 'rest_api_init', $wp_rest_server );
		parent::set_up();
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_POST['access_token'], $_REQUEST['micropub'] );
		// The plugin's own instance also answers determine_current_user, so clear the token it kept.
		foreach ( $GLOBALS['wp_filter']['indieauth_response']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Indieauth_Authorize ) {
					$callback['function'][0]->response = array();
					$callback['function'][0]->scopes   = array();
				}
			}
		}
		parent::tear_down();
	}

	public static function wpSetUpBeforeClass( $factory ) {
		static::$author_id = $factory->user->create(
			array(
				'role' => 'author',
			)
		);
		static::$subscriber_id = $factory->user->create(
			array(
				'role' => 'subscriber',
			)
		);
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$author_id );
		self::delete_user( self::$subscriber_id );
	}

	// Sets a test token
	public function set_token() {
		$tokens    = new Tokens( 'access' );
		$tokens->set_user( self::$author_id );
		return $tokens->set( static::$test_token );
	}

	/*
	 * Do not name this method `test_authorize`. A method with the same name as the class
	 * (case-insensitive) is treated as a PHP4-style constructor on PHP < 8.0, which
	 * bypasses the PHPUnit TestCase constructor and breaks the whole test class.
	 */
	// A token issued before tokens became posts still logs the user in, and is moved.
	public function test_authorize_with_access_token_from_user_meta() {
		$legacy = new Token_User( '_indieauth_token_', self::$author_id );
		$token  = $legacy->set( array( 'issued_by' => rest_url( 'indieauth/1.0/token' ) ) + static::$test_token );

		$_REQUEST['micropub']  = 'endpoint';
		$_POST['access_token'] = $token;
		$authorize             = new Indieauth_Authorize();

		$this->assertEquals( self::$author_id, $authorize->determine_current_user( false ) );
		$this->assertSame( array(), $legacy->get_all() );
		$this->assertCount( 1, ( new Tokens( 'access', self::$author_id ) )->get_all() );
	}

	// The last use is stored, but not on every request.
	public function test_last_access_is_stored_once_per_hour() {
		$token  = self::set_token();
		$tokens = new Tokens( 'access', self::$author_id );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.1';
		$authorize              = new Indieauth_Authorize();
		$authorize->verify_access_token( $token );
		$first = $tokens->get( $token );

		$this->assertEqualsWithDelta( time(), $first['last_accessed'], 5 );
		$this->assertSame( '203.0.113.1', $first['last_ip'] );

		// A second use shortly after is not written.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.2';
		$this->assertSame( '203.0.113.2', $authorize->verify_access_token( $token )['last_ip'] );
		$this->assertSame( '203.0.113.1', $tokens->get( $token )['last_ip'] );

		// After more than an hour it is.
		$tokens->update( $token, array( 'last_accessed' => time() - 2 * HOUR_IN_SECONDS ) + $first );
		$authorize->verify_access_token( $token );
		$stored = $tokens->get( $token );

		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertEqualsWithDelta( time(), $stored['last_accessed'], 5 );
		$this->assertSame( '203.0.113.2', $stored['last_ip'] );
	}

	public function test_authorize_with_access_token() {
		$token = self::set_token();
		$_REQUEST['micropub']       = 'endpoint';
		$_POST['access_token'] = $token;
		$authorize = new Indieauth_Authorize();
		$user_id = $authorize->determine_current_user( false );
		$this->assertEquals( $user_id, self::$author_id );
	}

	public function test_authorize_bearer() {
		$token = self::set_token();
		$_REQUEST['micropub']       = 'endpoint';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$user_id = apply_filters( 'determine_current_user', false );
		$this->assertEquals( $user_id, self::$author_id );
		wp_set_current_user( $user_id );
		$this->assertNull( $authorize->rest_authentication_errors() );
	}

	public function test_authorize_bearer_other_non_matching_provider() {
		$token = self::set_token();
		$self_author_id = self::$author_id;
		add_filter( 'determine_current_user', function( $user_id ) use ( $self_author_id ) {
			if ( 'Bearer other-valid-token' === $_SERVER['HTTP_AUTHORIZATION'] ) {
				return $self_author_id + 1;
			}
			return $user_id;
		} );
		$_REQUEST['micropub']       = 'endpoint';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$user_id = apply_filters( 'determine_current_user', false );
		$this->assertEquals( $user_id, self::$author_id );
		wp_set_current_user( $user_id );
		$this->assertNull( $authorize->rest_authentication_errors() );
	}

	public function test_authorize_bearer_other_provider() {
		$self_author_id = self::$author_id;
		add_filter( 'determine_current_user', function( $user_id ) use ( $self_author_id ) {
			if ( 'Bearer other-valid-token' === $_SERVER['HTTP_AUTHORIZATION'] ) {
				return $self_author_id;
			}
			return $user_id;
		} );
		$_REQUEST['micropub']       = 'endpoint';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer other-valid-token';
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$user_id = apply_filters( 'determine_current_user', false );
		$this->assertEquals( $user_id, self::$author_id );
		wp_set_current_user( $user_id );
		$this->assertNull( $authorize->rest_authentication_errors() );
	}

	public function test_authorize_bearer_no_valid_token_other_provider() {
		$self_author_id = self::$author_id;
		add_filter( 'determine_current_user', function( $user_id ) use ( $self_author_id ) {
			if ( 'Bearer other-valid-token' === $_SERVER['HTTP_AUTHORIZATION'] ) {
				return $self_author_id;
			}
			return $user_id;
		} );
		$_REQUEST['micropub']       = 'endpoint';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer other-invalid-token';
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$user_id = apply_filters( 'determine_current_user', false );
		$this->assertFalse( $user_id );
		wp_set_current_user( $user_id );
		// A token that is not ours may belong to another plugin, so it must not fail authentication by itself.
		$this->assertNull( $authorize->rest_authentication_errors() );
		$this->assertTrue( is_oauth_error( $authorize->deferred_error ) );
	}

	/**
	 * Registers the routes for the unknown token tests: a public one, one requiring
	 * authentication, and two that answer with their own error.
	 */
	private function register_test_routes() {
		register_rest_route(
			'indieauth-test/1.0',
			'/public',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return array( 'ok' => true );
				},
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'indieauth-test/1.0',
			'/protected',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return array( 'ok' => true );
				},
				'permission_callback' => function () {
					return is_user_logged_in();
				},
			)
		);
		register_rest_route(
			'indieauth-test/1.0',
			'/custom-error',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return array( 'ok' => true );
				},
				'permission_callback' => function () {
					return new WP_Error( 'other_plugin_error', 'Custom', array( 'status' => 403 ) );
				},
			)
		);
		register_rest_route(
			'indieauth-test/1.0',
			'/custom-unauthorized',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return array( 'ok' => true );
				},
				'permission_callback' => function () {
					return new WP_Error( 'invalid_api_key', 'Custom', array( 'status' => 401 ) );
				},
			)
		);
	}

	/**
	 * Authenticates the current request with an unknown Bearer token.
	 *
	 * @return Indieauth_Authorize
	 */
	private function authorize_with_unknown_token() {
		$this->register_test_routes();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ema-health-check';
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$user_id = apply_filters( 'determine_current_user', false );
		$this->assertFalse( $user_id );
		wp_set_current_user( 0 );
		return $authorize;
	}

	public function test_unknown_token_does_not_break_public_route() {
		$this->authorize_with_unknown_token();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/public' ) );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( array( 'ok' => true ), $response->get_data() );
	}

	public function test_unknown_token_on_protected_route_returns_invalid_token() {
		$this->authorize_with_unknown_token();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/protected' ) );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'invalid_token', $response->get_data()['code'] );
	}

	public function test_unknown_token_keeps_other_plugins_error() {
		$this->authorize_with_unknown_token();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/custom-error' ) );
		$this->assertEquals( 403, $response->get_status() );
		$this->assertEquals( 'other_plugin_error', $response->get_data()['code'] );
	}

	// A route's own 401 is about its own credentials, not ours.
	public function test_unknown_token_keeps_other_plugins_unauthorized_error() {
		$this->authorize_with_unknown_token();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/custom-unauthorized' ) );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'invalid_api_key', $response->get_data()['code'] );
	}

	public function test_unknown_token_does_not_replace_error_for_authenticated_user() {
		$this->register_test_routes();
		$self_author_id = self::$author_id;
		add_filter( 'determine_current_user', function( $user_id ) use ( $self_author_id ) {
			if ( 'Bearer other-valid-token' === $_SERVER['HTTP_AUTHORIZATION'] ) {
				return $self_author_id;
			}
			return $user_id;
		} );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer other-valid-token';
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		wp_set_current_user( apply_filters( 'determine_current_user', false ) );
		$this->assertTrue( is_user_logged_in() );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/protected' ) );
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_valid_token_on_protected_route() {
		$this->register_test_routes();
		$token = self::set_token();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		wp_set_current_user( apply_filters( 'determine_current_user', false ) );
		$this->assertNull( $authorize->deferred_error );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/protected' ) );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Forgets the current user, as at the start of a request, and fails instead of
	 * exhausting memory if determining the user starts over (#388).
	 */
	private function start_request_without_current_user() {
		wp_set_current_user( 0 );
		$GLOBALS['current_user'] = null;
		$depth                   = 0;
		add_filter(
			'determine_current_user',
			function ( $user_id ) use ( &$depth ) {
				if ( ++$depth > 10 ) {
					throw new RuntimeException( 'determine_current_user recursed.' );
				}
				return $user_id;
			},
			1
		);
	}

	// A token lookup must not ask who the current user is, as that asks for the token again (#388).
	public function test_valid_token_does_not_recurse_while_determining_the_user() {
		$token = self::set_token();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$this->start_request_without_current_user();
		$this->assertSame( self::$author_id, wp_get_current_user()->ID );

		// A request through the REST server succeeds and is made by the token's user.
		$this->start_request_without_current_user();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( self::$author_id, $response->get_data()['id'] );
	}
	public function test_unknown_token_does_not_recurse_while_determining_the_user() {
		$this->register_test_routes();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat( 'ab', 32 );
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$this->start_request_without_current_user();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/indieauth-test/1.0/protected' ) );
		$this->assertEquals( 401, $response->get_status() );
	}

	// A token that is still in user meta is found with a user query, which asks for the current user too (#388).
	public function test_legacy_token_does_not_recurse_while_determining_the_user() {
		$this->markTestSkipped( 'Known gap, not fixed here: looking up a user-meta token still recurses without a current user (#388).' );
		$legacy = new Token_User( '_indieauth_token_', self::$author_id );
		$token  = $legacy->set( array( 'issued_by' => rest_url( 'indieauth/1.0/token' ) ) + static::$test_token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$authorize = new Indieauth_Authorize();
		$authorize->load();
		$this->start_request_without_current_user();
		$this->assertSame( self::$author_id, wp_get_current_user()->ID );
	}

	// Tests map_meta_cap for standard permissions
	public function test_publish_posts_with_scopes() {				
		add_filter( 'indieauth_scopes', 
				function ( $scopes ) {
					return array( 'create', 'update', 'media' );
				},
				10 
			);
		$this->assertTrue( user_can( static::$author_id, 'publish_posts' ) );
	}

	// Tests map_meta_cap for delete posts
	public function test_delete_posts_without_scope() {				
		add_filter( 'indieauth_response', 
				function ( $token ) {
					return static::$test_token;
				},
				10 
			);
		add_filter( 'indieauth_scopes', 
				function ( $scopes ) {
					return array( 'media' );
				},
				10 
			);
		$this->assertFalse( user_can( static::$author_id, 'delete_posts' ) );
	}

	// Tests map_meta_cap for delete posts
	public function test_delete_posts_with_scope() {				
		add_filter( 'indieauth_response', 
				function ( $token ) {
					return static::$test_token;
				},
				10 
			);
		add_filter( 'indieauth_scopes', 
				function ( $scopes ) {
					return array( 'delete' );
				},
				10 
			);
		$this->assertTrue( user_can( static::$author_id, 'delete_posts' ) );
	}

	// Tests map_meta_cap for delete posts for a user without this permission
	public function test_delete_posts_with_scope_but_no_permission() {				
		add_filter( 'indieauth_response', 
				function ( $token ) {
					return static::$test_token;
				},
				10 
			);
		add_filter( 'indieauth_scopes', 
				function ( $scopes ) {
					return array( 'delete' );
				},
				10 
			);
		$this->assertFalse( user_can( static::$subscriber_id, 'delete_posts' ) );
	}

	// A profile token cannot create an application password, which needs no capability on your own user.
	public function test_profile_scope_cannot_create_app_password() {
		add_filter(
			'indieauth_response',
			function () {
				return static::$test_token;
			}
		);
		add_filter(
			'indieauth_scopes',
			function () {
				return array( 'profile' );
			}
		);
		$this->assertFalse( user_can( static::$author_id, 'create_app_password', static::$author_id ) );
		$this->assertFalse( user_can( static::$author_id, 'edit_user', static::$author_id ) );
	}

	// A token only gets the capabilities of its scopes, not every other capability of the user.
	public function test_create_scope_cannot_manage_options() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter(
			'indieauth_response',
			function () {
				return static::$test_token;
			}
		);
		add_filter(
			'indieauth_scopes',
			function () {
				return array( 'create', 'update', 'media' );
			}
		);
		$this->assertFalse( user_can( $admin_id, 'manage_options' ) );
		$this->assertFalse( user_can( $admin_id, 'activate_plugins' ) );
		$this->assertTrue( user_can( $admin_id, 'publish_posts' ) );
	}

	// Plugins can allow extra capabilities for tokens.
	public function test_allowed_caps_filter() {
		add_filter(
			'indieauth_response',
			function () {
				return static::$test_token;
			}
		);
		add_filter(
			'indieauth_scopes',
			function () {
				return array( 'profile' );
			}
		);
		$this->assertFalse( user_can( static::$author_id, 'upload_files' ) );
		add_filter(
			'indieauth_allowed_caps',
			function ( $allowed ) {
				$allowed[] = 'upload_files';
				return $allowed;
			}
		);
		$this->assertTrue( user_can( static::$author_id, 'upload_files' ) );
	}

	// The Site Health test uses the same lookup as the plugin, without an instance.
	public function test_get_authorization_header_static_http_authorization() {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc';
		$this->assertSame( 'Bearer abc', Indieauth_Authorize::get_authorization_header() );
	}

	public function test_get_authorization_header_static_redirect() {
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer abc';
		$this->assertSame( 'Bearer abc', Indieauth_Authorize::get_authorization_header() );
	}

	// getallheaders() does not exist in every SAPI, the lookup must not fail then.
	public function test_get_authorization_header_none() {
		$this->assertNull( Indieauth_Authorize::get_authorization_header() );
	}
}
