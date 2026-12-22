<div class="notices">
	<?php
	$redirect_scheme = \IndieAuth\get_redirect_uri_scheme( $redirect_uri );
	$redirect_notice = '';
	if ( $redirect_scheme && ! in_array( $redirect_scheme, array( 'http', 'https' ), true ) ) {
		// A custom scheme has no domain to compare, so the mismatch notice would be misleading.
		$redirect_notice = 'custom-scheme';
	} elseif (
		\IndieAuth\is_loopback_url( $redirect_uri )
		&& wp_parse_url( $client_id, PHP_URL_HOST ) !== wp_parse_url( $redirect_uri, PHP_URL_HOST )
		&& \IndieAuth\Rest\Authorization_Controller::is_published_redirect_uri( $client_id, $redirect_uri )
	) {
		// A published loopback redirect, RFC 8252 section 7.3, returns to a program on this computer.
		$redirect_notice = 'loopback';
	} elseif (
		wp_parse_url( $client_id, PHP_URL_HOST ) !== wp_parse_url( $redirect_uri, PHP_URL_HOST )
		// A redirect the client itself publishes is what the specification asks for, so it is not a mismatch.
		&& ! \IndieAuth\Rest\Authorization_Controller::is_published_redirect_uri( $client_id, $redirect_uri )
	) {
		$redirect_notice = 'mismatch';
	}
	/**
	 * Filter the notice shown about the redirect URL on the consent screen.
	 *
	 * @param string $redirect_notice The notice name, such as 'custom-scheme' or 'mismatch', or an empty string for no notice.
	 *                                Any other value shows no notice.
	 * @param string $redirect_uri    The redirect URI.
	 * @param string $client_id       The client identifier URL.
	 */
	$redirect_notice = (string) apply_filters( 'indieauth_redirect_notice', $redirect_notice, $redirect_uri, $client_id );
	if ( 'custom-scheme' === $redirect_notice ) {
		?>
	<p class="notice notice-warning redirect custom-scheme">
		<strong> 📱
		<?php
			printf(
				/* translators: %s: URL scheme, such as com.example.app */
				esc_html__( 'This app will return you to an application on your device using the %s: scheme. Only continue if you started this sign-in from that application.', 'indieauth' ),
				'<code>' . esc_html( $redirect_scheme ) . '</code>'
			);
		?>
		</strong>
	</p>
		<?php
	} elseif ( 'loopback' === $redirect_notice ) {
		?>
	<p class="notice notice-warning redirect loopback">
		<strong> 💻
		<?php
			esc_html_e( 'This app will return you to a program running on this computer. Only continue if you started this sign-in from that program.', 'indieauth' );
		?>
		</strong>
	</p>
		<?php
	} elseif ( 'mismatch' === $redirect_notice ) {
		?>
	<p class="notice notice-error redirect">
		<strong> ⚠️  <?php esc_html_e( 'The redirect URL this app is using does not match the domain of the client ID.', 'indieauth' ); ?> </strong>
	</p>
		<?php
	}
	if ( is_null( $code_challenge ) && 'S256' !== $code_challenge_method ) {
		?>
	<p class="pkce notice notice-error">
		<strong> 🛡️ 
		<?php
			echo wp_kses(
				/* translators: PKCE specification link */
				sprintf( __( 'This app is not using %s for security which is now required for IndieAuth', 'indieauth' ), '<a href="https://indieweb.org/PKCE">PKCE</a>' ),
				array(
					'a' => array(
						'href' => array(),
					),
				)
			);
		?>
			 
		</strong>
	</p>
	<?php } ?>
</div>
