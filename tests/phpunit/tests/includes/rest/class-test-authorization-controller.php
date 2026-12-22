<?php

use IndieAuth\Client_Taxonomy;
use IndieAuth\Rest\Authorization_Controller;
use IndieAuth\Token\User as Token_User;

// The consent templates use these functions of wp-login.php, which cannot be loaded in a test.
if ( ! function_exists( 'login_header' ) ) {
	function login_header() {}
}
if ( ! function_exists( 'login_footer' ) ) {
	function login_footer() {}
}

class Test_Authorization_Controller extends WP_UnitTestCase {

	protected static $author_id;

	protected static $test_auth_code = array(
		 'client_id' => 'https://app.example.com',
		 'redirect_uri' => 'https://app.example.com/redirect',
	);

	public static function wpSetUpBeforeClass( $factory ) {
		static::$author_id = $factory->user->create(
			array(
				'role' => 'author',
			)
		);
		static::$test_auth_code['me'] = get_author_posts_url( static::$author_id );
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$author_id );
	}

	public function tear_down() {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Submit the consent form as the author and return the stored authorization code.
	 *
	 * The redirect is captured through the wp_redirect filter, which also stops
	 * the header from being sent.
	 *
	 * @param array $scope Scopes that were checked in the form.
	 * @return array Stored code data.
	 */
	protected function submit_consent_and_get_code( $scope = array( 'create' ) ) {
		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			return false;
		};
		add_filter( 'wp_redirect', $capture );

		// The nonce depends on the session token, so it is created after the cookie is set.
		$_POST = array(
			'_wpnonce'              => wp_create_nonce( 'indieauth_authorize' ),
			'client_id'             => 'https://app.example.com/',
			'redirect_uri'          => 'https://app.example.com/redirect',
			'scope'                 => $scope,
			'state'                 => 'abc123',
			'response_type'         => 'code',
			'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
			'code_challenge_method' => 'S256',
		);

		$controller = new Authorization_Controller();
		$controller->confirmed();

		remove_filter( 'wp_redirect', $capture );

		$this->assertNotNull( $location, 'confirmed() did not redirect' );
		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertArrayHasKey( 'code', $query );

		return $this->get_auth_code( $query['code'] );
	}

	// The consent form stores the session login time with the code.
	public function test_confirmed_stores_auth_time() {
		wp_set_current_user( self::$author_id );

		$manager = WP_Session_Tokens::get_instance( self::$author_id );
		$session = $manager->create( time() + DAY_IN_SECONDS );
		$data    = $manager->get( $session );

		$data['login'] = 1700000000;
		$manager->update( $session, $data );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( self::$author_id, time() + DAY_IN_SECONDS, 'logged_in', $session );

		$code = $this->submit_consent_and_get_code();

		$this->assertSame( 'create', $code['scope'] );
		$this->assertSame( 1700000000, $code['auth_time'] );
	}

	// Without a session login time, auth_time is left out of the code.
	public function test_confirmed_omits_auth_time_without_session() {
		wp_set_current_user( self::$author_id );

		$code = $this->submit_consent_and_get_code();

		$this->assertSame( 'create', $code['scope'] );
		$this->assertArrayNotHasKey( 'auth_time', $code );
	}

	// The hook gets what is stored with the code, so a logger can follow it by its uuid.
	public function test_confirmed_fires_authorization_approved() {
		wp_set_current_user( self::$author_id );

		$calls = array();
		add_action(
			'indieauth_authorization_approved',
			function ( $token, $user_id ) use ( &$calls ) {
				$calls[] = compact( 'token', 'user_id' );
			},
			10,
			2
		);

		$code = $this->submit_consent_and_get_code();

		$this->assertCount( 1, $calls );
		$this->assertSame( self::$author_id, $calls[0]['user_id'] );
		$this->assertSame( 'https://app.example.com/', $calls[0]['token']['client_id'] );
		$this->assertSame( 'create', $calls[0]['token']['scope'] );
		$this->assertSame( $code['uuid'], $calls[0]['token']['uuid'] );
	}

	// A scope the user cannot use is not stored with the code, even if the form sends it.
	public function test_confirmed_drops_scopes_the_user_cannot_use() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$code = $this->submit_consent_and_get_code( array( 'profile', 'create', 'media' ) );

		$this->assertSame( 'profile', $code['scope'] );
	}

	// The consent screen does not offer a scope the user cannot use.
	public function test_authorization_form_hides_scopes_the_user_cannot_use() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		Client_Taxonomy::add_client( 'https://app.example.com/', 'Example App' );

		$_GET = array(
			'client_id'     => 'https://app.example.com/',
			'redirect_to'   => 'https://app.example.com/redirect',
			'scope'         => 'create media',
			'state'         => 'abc123',
			'response_type' => 'code',
		);

		ob_start();
		( new Authorization_Controller() )->authorize();
		$output = ob_get_clean();

		$_GET = array();

		$this->assertStringContainsString( 'value="create"', $output );
		$this->assertStringNotContainsString( 'value="media"', $output );
	}

	// The consent form hands the user and the client to plugins that add their own fields.
	public function test_authorization_form_action_gets_the_user_and_client() {
		wp_set_current_user( self::$author_id );

		$calls = array();
		add_action(
			'indieauth_authorization_form',
			function ( $user_id, $client_id ) use ( &$calls ) {
				$calls[] = array( $user_id, $client_id );
			},
			10,
			2
		);

		// A client that is known already, so nothing is fetched.
		IndieAuth\Clients::add_client( 'https://app.example.com/', 'Example App' );

		$_GET = array(
			'client_id'             => 'https://app.example.com/',
			'redirect_to'           => 'https://app.example.com/redirect',
			'scope'                 => 'create',
			'state'                 => 'abc123',
			'response_type'         => 'code',
			'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
			'code_challenge_method' => 'S256',
		);

		ob_start();
		( new Authorization_Controller() )->authorize();
		$output = ob_get_clean();

		$_GET = array();

		$this->assertSame( array( array( self::$author_id, 'https://app.example.com/' ) ), $calls );
		$this->assertStringContainsString( get_userdata( self::$author_id )->display_name, $output );
	}

	// Form Encoded Request
	public function create_form( $method, $params = array(), $headers = array() ) {
		$request = new WP_REST_Request( $method, '/indieauth/1.0/auth' );
		$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		if ( ! empty( $params ) ) {
			$request->set_body_params( $params );
		}

		if ( ! empty( $headers ) ) {
			$request->set_headers( $headers );
		}
		return rest_get_server()->dispatch( $request );
	}

	// Sets a test auth code
	public function set_auth_code() {
		$tokens = new Token_User( '_indieauth_code_' );
		$tokens->set_user( self::$author_id );
		return $tokens->set( static::$test_auth_code, 600 );
	}

	// Gets a test access token
	public function get_auth_code( $code ) {
		$tokens    = new Token_User( '_indieauth_code_' );
		return $tokens->get( $code );
	}


	// Authorization Request via GET.
	public function create_get( $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/indieauth/1.0/auth' );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Data provider for legacy response_type values.
	 *
	 * @return array[] The response_type to send, or null to omit the parameter.
	 */
	public function legacy_response_type_provider() {
		return array(
			'omitted response_type (pre IndieAuth 1.1)' => array( null ),
			'removed response_type=id flow'             => array( 'id' ),
		);
	}

	/**
	 * Legacy response_type requests must still work but send deprecation signals.
	 *
	 * @dataProvider legacy_response_type_provider
	 * @expectedIncorrectUsage IndieAuth\Rest\Authorization_Controller::get
	 *
	 * @param string|null $response_type The response_type to send, or null to omit it.
	 */
	public function test_legacy_response_type_sends_deprecation_signals( $response_type ) {
		$params = array(
			'client_id'             => 'https://app.example.com',
			'redirect_uri'          => 'https://app.example.com/redirect',
			'state'                 => '12345',
			'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
			'code_challenge_method' => 'S256',
		);
		if ( null !== $response_type ) {
			$params['response_type'] = $response_type;
		}

		$response = $this->create_get( $params );

		$this->assertEquals( 302, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'Deprecation', $headers );
		$this->assertArrayHasKey( 'Link', $headers );
		$this->assertStringContainsString( 'rel="deprecation"', $headers['Link'] );
	}

	/**
	 * An invalid legacy request still gets the headers, but logs nothing.
	 *
	 * The endpoint is public, so the _doing_it_wrong() notice may only fire
	 * once the request passed validation.
	 */
	public function test_invalid_legacy_request_does_not_log() {
		$none = function () {
			return array();
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $none );

		// A cross-origin redirect_uri the client never published.
		$response = $this->create_get(
			array(
				'response_type'         => 'id',
				'client_id'             => 'https://app.example.com',
				'redirect_uri'          => 'https://evil.example.net/cb',
				'state'                 => '12345',
				'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
				'code_challenge_method' => 'S256',
			)
		);
		remove_filter( 'pre_indieauth_client_redirect_uris', $none );

		$this->assertEquals( 400, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$this->assertArrayHasKey( 'Deprecation', $response->get_headers() );
	}

	// A spec-conforming request must not carry deprecation signals.
	public function test_response_type_code_sends_no_deprecation_signals() {
		$response = $this->create_get(
			array(
				'response_type'         => 'code',
				'client_id'             => 'https://app.example.com',
				'redirect_uri'          => 'https://app.example.com/redirect',
				'state'                 => '12345',
				'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
				'code_challenge_method' => 'S256',
			)
		);
		$this->assertEquals( 302, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$this->assertArrayNotHasKey( 'Deprecation', $response->get_headers() );
	}

	/**
	 * A redirect_uri on a different host than the client_id must be rejected
	 * when the client does not publish it as one of its redirect URLs.
	 */
	public function test_rejects_cross_host_redirect_uri_not_published_by_client() {
		$response = $this->create_get(
			array(
				'response_type'         => 'code',
				'client_id'             => 'https://app.example.com',
				'redirect_uri'          => 'https://evil.example.net/redirect',
				'state'                 => '12345',
				'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
				'code_challenge_method' => 'S256',
			)
		);
		$this->assertEquals( 400, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_request', $data['error'], wp_json_encode( $data ) );
	}

	/**
	 * A redirect_uri on a different host than the client_id must be accepted
	 * when the client publishes it as one of its redirect URLs.
	 */
	public function test_allows_cross_host_redirect_uri_published_by_client() {
		$published_uris = function () {
			return array( 'https://other.example.net/redirect' );
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$response = $this->create_get(
			array(
				'response_type'         => 'code',
				'client_id'             => 'https://app.example.com',
				'redirect_uri'          => 'https://other.example.net/redirect',
				'state'                 => '12345',
				'code_challenge'        => 'OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo',
				'code_challenge_method' => 'S256',
			)
		);
		remove_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$this->assertEquals( 302, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
	}

	/**
	 * A native app on loopback may use any port.
	 *
	 * It listens on an ephemeral port it cannot know in advance and cannot
	 * publish metadata at localhost, so the port is not part of its identity.
	 * RFC 8252 section 7.3.
	 */
	public function test_verify_redirect_uri_allows_any_loopback_port() {
		$controller = new Authorization_Controller();

		$this->assertTrue( $controller::verify_redirect_uri( 'http://127.0.0.1:8080/', 'http://127.0.0.1:53821/callback' ) );
		$this->assertTrue( $controller::verify_redirect_uri( 'http://localhost:8080/', 'http://localhost:53821/callback' ) );
		$this->assertTrue( $controller::verify_redirect_uri( 'http://[::1]:8080/', 'http://[::1]:53821/cb' ) );

		// A loopback client still may not redirect off the loopback interface.
		$this->assertFalse( $controller::verify_redirect_uri( 'http://127.0.0.1:8080/', 'https://evil.example.net/cb' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'http://127.0.0.1:53821/cb' ) );
	}

	// Verifies the same scheme/host/port comparison directly.
	public function test_verify_redirect_uri_same_origin() {
		$controller = new Authorization_Controller();
		$this->assertTrue( $controller::verify_redirect_uri( 'https://app.example.com', 'https://app.example.com/callback' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'http://app.example.com/callback' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'https://app.example.com:8443/callback' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'https://evil.example.net/callback' ) );
	}

	/**
	 * A native app's custom scheme redirect must match one the client published.
	 *
	 * The scheme is compared without case, RFC 3986 section 3.1; the rest of
	 * the URI has to match exactly. RFC 8252 section 7.1.
	 */
	public function test_verify_redirect_uri_custom_scheme() {
		$published_uris = function () {
			return array( 'Com.Example.App:/callback', 'myapp://oauth/cb' );
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$controller = new Authorization_Controller();

		$this->assertTrue( $controller::verify_redirect_uri( 'https://app.example.com', 'com.example.app:/callback' ) );
		$this->assertTrue( $controller::verify_redirect_uri( 'https://app.example.com', 'COM.EXAMPLE.APP:/callback' ) );
		$this->assertTrue( $controller::verify_redirect_uri( 'https://app.example.com', 'myapp://oauth/cb' ) );

		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'com.example.app:/Callback' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'myapp://oauth/cb?x=1' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'otherapp:/callback' ) );

		remove_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
	}

	// A custom scheme on a loopback host is not a loopback redirect, RFC 8252 section 7.3 covers http only.
	public function test_verify_redirect_uri_custom_scheme_is_not_loopback() {
		$none = function () {
			return array();
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $none );
		$controller = new Authorization_Controller();

		$this->assertFalse( $controller::verify_redirect_uri( 'http://127.0.0.1:8080/', 'myapp://localhost/cb' ) );

		remove_filter( 'pre_indieauth_client_redirect_uris', $none );
	}

	/**
	 * A redirect URI that wp_parse_url() cannot parse is rejected, even if published.
	 *
	 * The code is added to the redirect URI after the user approves, which
	 * needs a parsed URI. "myapp:///cb" used to pass and then fail in confirmed().
	 */
	public function test_verify_redirect_uri_rejects_unparseable_uri() {
		$published_uris = function () {
			return array( 'myapp:///cb', 'myapp:80/cb' );
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$controller = new Authorization_Controller();

		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'myapp:///cb' ) );
		$this->assertFalse( $controller::verify_redirect_uri( 'https://app.example.com', 'myapp:80/cb' ) );

		remove_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
	}

	// A blocked scheme is rejected even when the client publishes it and the filter approves it.
	public function test_verify_redirect_uri_blocked_scheme_cannot_be_approved() {
		$published_uris = function () {
			return array( 'javascript:alert(1)' );
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		add_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$controller = new Authorization_Controller();

		$valid = $controller::verify_redirect_uri( 'https://app.example.com', 'javascript:alert(1)' );

		remove_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		remove_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$this->assertFalse( $valid );
	}

	// Check For an Invalid Grant Type.
	public function test_invalid_grant_type() {
		$code = $this->set_auth_code();
		$response = $this->create_form( 'POST', 
				array(
					'grant_type' => 'foo',
					'code' => 'foo',
					'client_id' => 'https://app.example.com',
					'redirect_uri' => 'https://app.example.com/redirect',
				)
		);
		$this->assertEquals( 400, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertEquals( 'unsupported_grant_type', $data['error'], wp_json_encode( $data ) );
	}

	// Sets an Auth Code and Redeems it at the Auth Endpoint
	public function test_auth_code_redemption() {
		$code = $this->set_auth_code();
		$response = $this->create_form( 'POST', 
				array(
					'grant_type' => 'authorization_code',
					'code' => $code,
					'client_id' => 'https://app.example.com',
					'redirect_uri' => 'https://app.example.com/redirect',
				)
		);
		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'access_token', $data );
		$this->assertEquals( 
			array( 
				'me' => get_author_posts_url( static::$author_id ),
			), 
			$data, 
			'Response: ' . wp_json_encode( $data ) 
		);
	}

	// FedCM codes are issued without a redirect, so redemption works without redirect_uri.
	public function test_fedcm_auth_code_redemption_without_redirect_uri() {
		$tokens = new Token_User( '_indieauth_code_' );
		$tokens->set_user( self::$author_id );
		$code = $tokens->set(
			array(
				'client_id' => 'https://app.example.com/',
				'scope'     => 'profile',
				'me'        => get_author_posts_url( static::$author_id ),
				'user'      => static::$author_id,
				'fedcm'     => true,
			),
			600
		);

		$response = $this->create_form(
			'POST',
			array(
				'grant_type' => 'authorization_code',
				'code'       => $code,
				'client_id'  => 'https://app.example.com/',
			)
		);
		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'access_token', $data );
		$this->assertEquals( get_author_posts_url( static::$author_id ), $data['me'] );
	}

	// Tests to Make Sure the Auth Endpoint Does Not Return a Token
	public function test_auth_code_redemption_with_scope() {
		static::$test_auth_code['scope'] = 'create update';
		$code = $this->set_auth_code();
		$response = $this->create_form( 'POST', 
				array(
					'grant_type' => 'authorization_code',
					'code' => $code,
					'client_id' => 'https://app.example.com',
					'redirect_uri' => 'https://app.example.com/redirect',
				)
		);
		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'access_token', $data );
		$this->assertEquals( 
			array( 
				'me' => get_author_posts_url( static::$author_id ),
			), 
			$data, 
			'Response: ' . wp_json_encode( $data ) 
		);
		// Reset Just in Case.
		unset( static::$test_auth_code['scope'] );
	}

	// Tests to Make Sure the Auth Endpoint Returns a Profile
	public function test_auth_code_redemption_with_profile() {
		static::$test_auth_code['scope'] = 'profile';
		$code = $this->set_auth_code();
		$response = $this->create_form( 'POST', 
				array(
					'grant_type' => 'authorization_code',
					'code' => $code,
					'client_id' => 'https://app.example.com',
					'redirect_uri' => 'https://app.example.com/redirect',
				)
		);
		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'access_token', $data );
		$this->assertEquals( 
			array( 
				'me' => get_author_posts_url( static::$author_id ),
				'profile' => indieauth_get_user( static::$author_id )
			), 
			$data, 
			'Response: ' . wp_json_encode( $data ) 
		);
		// Reset Just in Case.
		unset( static::$test_auth_code['scope'] );
	}


	// Tests to Make Sure the Auth Endpoint Returns a Profile with Email
	public function test_auth_code_redemption_with_email() {
		static::$test_auth_code['scope'] = 'profile email';
		$code = $this->set_auth_code();
		$response = $this->create_form( 'POST', 
				array(
					'grant_type' => 'authorization_code',
					'code' => $code,
					'client_id' => 'https://app.example.com',
					'redirect_uri' => 'https://app.example.com/redirect',
				)
		);
		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'access_token', $data );
		$this->assertEquals( 
			array( 
				'me' => get_author_posts_url( static::$author_id ),
				'profile' => indieauth_get_user( static::$author_id, true )
			), 
			$data, 
			'Response: ' . wp_json_encode( $data ) 
		);
		// Reset Just in Case.
		unset( static::$test_auth_code['scope'] );
	}

	public function test_pkce_verifier_true() {
	 	$code_challenge = "OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo";   
	 	$code_verifier  = "a6128783714cfda1d388e2e98b6ae8221ac31aca31959e59512c59f5";
		$this->assertTrue( pkce_verifier( $code_challenge, $code_verifier, 'S256' ) );
	}

	public function test_pkce_verifier_false() {
	 	$code_challenge = "OfYAxt8zU2dAPDWQxTAUIteRzMsoj9QBdMIVEDOErUo";   
	 	$code_verifier  = "a612878371009ghja1d388e2e98b6ae8221ac31aca31959e59512c59f5";
		$this->assertFalse( pkce_verifier( $code_challenge, $code_verifier, 'S256' ) );
	}
	/**
	 * An equivalent client_id must not burn the code at this endpoint either.
	 *
	 * The token endpoint compares these as URLs. This endpoint destroys the code
	 * on a mismatch, so comparing as raw strings would mean a trailing slash
	 * costs the user a restart of the whole flow.
	 */
	public function test_auth_code_redemption_tolerates_equivalent_client_id() {
		$code     = $this->set_auth_code();
		$response = $this->create_form(
			'POST',
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'client_id'    => 'https://app.example.com/',
				'redirect_uri' => 'https://app.example.com/redirect',
			)
		);

		$this->assertEquals( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
	}

	/**
	 * This endpoint must destroy a code on a binding failure too.
	 *
	 * It accepts the same codes as the token endpoint. If only that one
	 * revoked, an attacker could simply probe client_id and redirect_uri here
	 * instead, without ever spending the code.
	 */
	public function test_auth_code_destroyed_on_binding_failure() {
		$code     = $this->set_auth_code();
		$response = $this->create_form(
			'POST',
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'client_id'    => 'https://evil.example.com',
				'redirect_uri' => 'https://app.example.com/redirect',
			)
		);

		$this->assertEquals( 400, $response->get_status(), 'Response: ' . wp_json_encode( $response ) );
		$data = $response->get_data();
		$this->assertEquals( 'invalid_grant', $data['error'], wp_json_encode( $data ) );
		$this->assertFalse( $this->get_auth_code( $code ) );
	}


	/**
	 * Render the consent screen and return the HTML.
	 *
	 * @param string   $client_id    The client identifier URL.
	 * @param string   $redirect_uri The redirect URI.
	 * @param string   $scope        The requested scope, "create" for the authorize form and "profile" for the authenticate form.
	 * @param string[] $published    Redirect URLs the client publishes.
	 * @return string The rendered HTML.
	 */
	protected function render_consent( $client_id, $redirect_uri, $scope = 'create', $published = array() ) {
		wp_set_current_user( self::$author_id );
		Client_Taxonomy::add_client( $client_id, 'Example App' );
		$published_uris = function () use ( $published ) {
			return $published;
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		$_GET = array(
			'client_id'     => $client_id,
			'redirect_to'   => $redirect_uri,
			'scope'         => $scope,
			'state'         => 'abc123',
			'response_type' => 'code',
		);
		ob_start();
		( new Authorization_Controller() )->authorize();
		$output = ob_get_clean();
		$_GET   = array();
		remove_filter( 'pre_indieauth_client_redirect_uris', $published_uris );
		return $output;
	}
	// A cross-host redirect the client publishes is not reported as a mismatch.
	public function test_no_redirect_warning_for_published_cross_host_redirect() {
		foreach ( array( 'create', 'profile' ) as $scope ) {
			$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/redirect', $scope, array( 'https://other.example.net/redirect' ) );
			$this->assertStringContainsString( 'name="redirect_uri"', $output, $scope );
			$this->assertStringNotContainsString( 'notice notice-error redirect', $output, $scope );
		}
	}
	// A cross-host redirect that only a filter approved keeps the warning.
	public function test_redirect_warning_for_cross_host_redirect_approved_by_filter() {
		add_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		foreach ( array( 'create', 'profile' ) as $scope ) {
			$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/redirect', $scope );
			$this->assertStringContainsString( 'notice notice-error redirect', $output, $scope );
		}
		remove_filter( 'indieauth_verify_redirect_uri', '__return_true' );
	}
	// A plugin can remove the redirect notice.
	public function test_redirect_notice_filter_can_remove_notice() {
		$none = '__return_empty_string';
		add_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/cb' );
		$this->assertStringContainsString( 'notice notice-error redirect', $output, 'Without the filter the notice shows.' );
		add_filter( 'indieauth_redirect_notice', $none );
		$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/cb' );
		remove_filter( 'indieauth_redirect_notice', $none );
		remove_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$this->assertStringNotContainsString( 'notice notice-error redirect', $output );
	}
	// A plugin can pick another notice and receives the redirect and client.
	public function test_redirect_notice_filter_can_change_notice_and_gets_arguments() {
		$args   = array();
		$change = function ( $notice, $redirect_uri, $client_id ) use ( &$args ) {
			$args = array( $notice, $redirect_uri, $client_id );
			return 'mismatch';
		};
		add_filter( 'indieauth_redirect_notice', $change, 10, 3 );
		$output = $this->render_consent( 'https://app.example.com/', 'https://app.example.com/cb' );
		remove_filter( 'indieauth_redirect_notice', $change, 10 );
		$this->assertSame( array( '', 'https://app.example.com/cb', 'https://app.example.com/' ), $args );
		$this->assertStringContainsString( 'notice notice-error redirect', $output );
	}
	// An unknown notice name shows no notice.
	public function test_redirect_notice_filter_unknown_value_shows_no_notice() {
		$unknown = function () {
			return 'unknown';
		};
		add_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		add_filter( 'indieauth_redirect_notice', $unknown );
		$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/cb' );
		remove_filter( 'indieauth_redirect_notice', $unknown );
		remove_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$this->assertStringNotContainsString( 'notice notice-error redirect', $output );
	}
	// The filter sees the default notice name.
	public function test_redirect_notice_filter_default_values() {
		$seen    = array();
		$capture = function ( $notice ) use ( &$seen ) {
			$seen[] = $notice;
			return $notice;
		};
		add_filter( 'indieauth_redirect_notice', $capture );
		$this->render_consent( 'https://app.example.com/', 'com.example.app:/cb', 'create', array( 'com.example.app:/cb' ) );
		$this->render_consent( 'http://localhost:8080/', 'http://127.0.0.1:53821/cb' );
		remove_filter( 'indieauth_redirect_notice', $capture );
		$this->assertSame( array( 'custom-scheme', 'mismatch' ), $seen );
	}
	// A redirect on the client's own host has no warning.
	public function test_no_redirect_warning_for_same_origin_redirect() {
		$output = $this->render_consent( 'https://app.example.com/', 'https://app.example.com/redirect' );
		$this->assertStringNotContainsString( 'notice notice-error redirect', $output );
	}
	// A loopback redirect on another host name than a loopback client is still flagged.
	public function test_redirect_warning_for_loopback_host_mismatch() {
		$output = $this->render_consent( 'http://localhost:8080/', 'http://127.0.0.1:53821/cb' );
		$this->assertStringContainsString( 'notice notice-error redirect', $output );
	}
	// A published custom scheme redirect still gets the custom scheme notice.
	public function test_custom_scheme_notice_for_published_redirect() {
		$output = $this->render_consent( 'https://app.example.com/', 'com.example.app:/cb', 'create', array( 'com.example.app:/cb' ) );
		$this->assertStringContainsString( 'custom-scheme', $output );
		$this->assertStringNotContainsString( 'notice notice-error redirect', $output );
	}
	public function test_is_published_redirect_uri() {
		$published = function () {
			return array( 'https://other.example.net/cb', 'com.example.app:/cb', array( 'https://x.example/' ), 5 );
		};
		add_filter( 'pre_indieauth_client_redirect_uris', $published );
		$client = 'https://app.example.com/';
		$this->assertTrue( Authorization_Controller::is_published_redirect_uri( $client, 'https://other.example.net/cb' ) );
		$this->assertTrue( Authorization_Controller::is_published_redirect_uri( $client, 'COM.EXAMPLE.APP:/cb' ) );
		$this->assertFalse( Authorization_Controller::is_published_redirect_uri( $client, 'https://other.example.net/other' ) );
		$this->assertFalse( Authorization_Controller::is_published_redirect_uri( $client, 'https://other.example.net/cb/' ) );
		$this->assertFalse( Authorization_Controller::is_published_redirect_uri( $client, 'https://x.example/' ) );
		remove_filter( 'pre_indieauth_client_redirect_uris', $published );
	}
	// A published loopback redirect gets the soft notice, not the mismatch error.
	public function test_loopback_notice_for_published_loopback_redirect() {
		foreach ( array( 'create', 'profile' ) as $scope ) {
			$output = $this->render_consent( 'https://app.example.com/', 'http://127.0.0.1:53682/callback', $scope, array( 'http://127.0.0.1:53682/callback' ) );
			$this->assertStringContainsString( 'notice notice-warning redirect loopback', $output, $scope );
			$this->assertStringContainsString( 'program running on this computer', $output, $scope );
			$this->assertStringNotContainsString( 'notice notice-error redirect', $output, $scope );
		}
	}
	// A loopback redirect that is not published (filter approved) keeps the error.
	public function test_loopback_redirect_not_published_keeps_error() {
		add_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$output = $this->render_consent( 'https://app.example.com/', 'http://127.0.0.1:53682/callback' );
		remove_filter( 'indieauth_verify_redirect_uri', '__return_true' );
		$this->assertStringContainsString( 'notice notice-error redirect', $output );
		$this->assertStringNotContainsString( 'redirect loopback', $output );
	}
	// A published non-loopback redirect on another host gets no loopback notice.
	public function test_no_loopback_notice_for_published_remote_redirect() {
		$output = $this->render_consent( 'https://app.example.com/', 'https://other.example.net/cb', 'create', array( 'https://other.example.net/cb' ) );
		$this->assertStringNotContainsString( 'redirect loopback', $output );
	}
	// A published IPv6 loopback redirect gets the soft notice.
	public function test_loopback_notice_for_published_ipv6_loopback_redirect() {
		$output = $this->render_consent( 'https://app.example.com/', 'http://[::1]:53682/callback', 'create', array( 'http://[::1]:53682/callback' ) );
		$this->assertStringContainsString( 'notice notice-warning redirect loopback', $output );
	}
}
