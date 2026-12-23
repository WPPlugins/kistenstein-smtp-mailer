<?php
/**
 * Sign-in connections: Google, Outlook.com / Microsoft 365 and Zoho Mail.
 * Every site uses its own app registration, no third party service is involved.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_zoho_regions() {
	return array(
		'eu'     => 'Europe (zoho.eu)',
		'com'    => 'USA (zoho.com)',
		'in'     => 'India (zoho.in)',
		'com.au' => 'Australia (zoho.com.au)',
		'jp'     => 'Japan (zoho.jp)',
	);
}

function sbsm_zoho_domain() {
	$region = sbsm_settings()['z_region'];
	return array_key_exists( $region, sbsm_zoho_regions() ) ? $region : 'eu';
}

/** Providers with sign-in; "prefix" marks their settings fields. */
function sbsm_oauth_providers() {
	$zoho = sbsm_zoho_domain();
	return array(
		'google'  => array(
			'name'   => 'Google',
			'prefix' => 'g',
			'auth'   => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token'  => 'https://oauth2.googleapis.com/token',
			'scope'  => 'openid email https://www.googleapis.com/auth/gmail.send',
			'extra'  => array( 'access_type' => 'offline', 'prompt' => 'consent' ),
		),
		'outlook' => array(
			'name'   => 'Microsoft',
			'prefix' => 'o',
			'auth'   => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
			'token'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
			'scope'  => 'offline_access openid email https://graph.microsoft.com/Mail.Send',
			'extra'  => array( 'prompt' => 'select_account' ),
		),
		'zoho'    => array(
			'name'   => 'Zoho',
			'prefix' => 'z',
			'auth'   => 'https://accounts.zoho.' . $zoho . '/oauth/v2/auth',
			'token'  => 'https://accounts.zoho.' . $zoho . '/oauth/v2/token',
			'scope'  => 'ZohoMail.messages.CREATE,ZohoMail.accounts.READ',
			'extra'  => array( 'access_type' => 'offline', 'prompt' => 'consent' ),
		),
	);
}

/** Address without query string, which Microsoft requires. */
function sbsm_oauth_redirect_uri( $provider ) {
	return rest_url( 'kistenstein-smtp-mailer/v1/oauth/' . $provider );
}

/** Starts a sign-in: remembers a single-use state and returns the provider URL. */
function sbsm_oauth_start( $provider ) {
	$p     = sbsm_oauth_providers()[ $provider ];
	$state = wp_generate_password( 40, false );
	set_transient( 'sbsm_state_' . hash( 'sha256', $state ), array( 'provider' => $provider, 'user' => get_current_user_id(), 'connection' => sbsm_use_connection() ), 10 * MINUTE_IN_SECONDS );
	return add_query_arg(
		array_map(
			'rawurlencode',
			array_merge(
				array(
					'client_id'     => sbsm_settings()[ $p['prefix'] . '_client_id' ],
					'redirect_uri'  => sbsm_oauth_redirect_uri( $provider ),
					'response_type' => 'code',
					'scope'         => $p['scope'],
					'state'         => $state,
				),
				$p['extra']
			)
		),
		$p['auth']
	);
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'kistenstein-smtp-mailer/v1',
			'/oauth/(?P<provider>google|outlook|zoho)',
			array(
				'methods'             => 'GET',
				'callback'            => 'sbsm_oauth_callback',
				// The browser arrives from the provider without a REST nonce. The single-use
				// state, issued to an administrator minutes earlier, authorises the request.
				'permission_callback' => '__return_true',
			)
		);
	}
);

function sbsm_oauth_callback( $request ) {
	$provider = (string) $request['provider'];
	$key      = 'sbsm_state_' . hash( 'sha256', (string) $request->get_param( 'state' ) );
	$state    = get_transient( $key );
	delete_transient( $key );
	if ( ! $state || $state['provider'] !== $provider || ! user_can( (int) $state['user'], 'manage_options' ) ) {
		return new WP_Error( 'sbsm_state', __( 'The sign-in expired. Please try again.', 'kistenstein-smtp-mailer' ), array( 'status' => 403 ) );
	}
	sbsm_use_connection( (string) ( $state['connection'] ?? '' ) );
	$code   = (string) $request->get_param( 'code' );
	$result = '' === $code
		? new WP_Error( 'sbsm_oauth', __( 'The provider did not grant access.', 'kistenstein-smtp-mailer' ) )
		: sbsm_oauth_exchange( $provider, $code );
	set_transient(
		'sbsm_flash_' . (int) $state['user'],
		is_wp_error( $result )
			? array( 'error', sbsm_scrub( $result->get_error_message() ) )
			: array( 'success', __( 'Account connected. Send a test email now.', 'kistenstein-smtp-mailer' ) ),
		MINUTE_IN_SECONDS
	);
	$response = new WP_REST_Response( null, 302 );
	$response->header( 'Location', admin_url( 'admin.php?page=sbsm-connect' . ( sbsm_use_connection() ? '&connection=' . sbsm_use_connection() : '' ) ) );
	return $response;
}

function sbsm_token_request( $provider, array $params ) {
	$p = sbsm_oauth_providers()[ $provider ];
	return sbsm_http_post(
		$p['token'],
		array(
			'body' => array_merge(
				array(
					'client_id'     => sbsm_settings()[ $p['prefix'] . '_client_id' ],
					'client_secret' => sbsm_secret( $p['prefix'] . '_client_secret' ),
				),
				$params
			),
		)
	);
}

/** Address of the account from the ID token received directly from the provider. */
function sbsm_id_token_email( $token ) {
	$parts  = explode( '.', (string) $token );
	$claims = isset( $parts[1] ) ? json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : array();
	return sanitize_email( $claims['email'] ?? $claims['preferred_username'] ?? '' );
}

/**
 * Exchanges the code from the sign-in for a refresh token.
 *
 * @return true|WP_Error
 */
function sbsm_oauth_exchange( $provider, $code ) {
	$prefix   = sbsm_oauth_providers()[ $provider ]['prefix'];
	$response = sbsm_token_request(
		$provider,
		array(
			'code'         => $code,
			'redirect_uri' => sbsm_oauth_redirect_uri( $provider ),
			'grant_type'   => 'authorization_code',
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	if ( empty( $response['body']['refresh_token'] ) ) {
		return new WP_Error( 'sbsm_oauth', sbsm_api_error_text( $response ) );
	}
	$s                              = sbsm_settings();
	$s[ $prefix . '_refresh_token' ] = sbsm_encrypt( $response['body']['refresh_token'] );
	$s[ $prefix . '_email' ]         = sbsm_id_token_email( $response['body']['id_token'] ?? '' );

	if ( 'zoho' === $provider ) {
		// Zoho needs the account ID for sending.
		$accounts = wp_remote_get(
			'https://mail.zoho.' . sbsm_zoho_domain() . '/api/accounts',
			array( 'timeout' => 30, 'headers' => array( 'Authorization' => 'Zoho-oauthtoken ' . ( $response['body']['access_token'] ?? '' ) ) )
		);
		$data     = is_wp_error( $accounts ) ? array() : json_decode( wp_remote_retrieve_body( $accounts ), true );
		if ( empty( $data['data'][0]['accountId'] ) ) {
			return new WP_Error( 'sbsm_oauth', __( 'The Zoho account could not be read.', 'kistenstein-smtp-mailer' ) );
		}
		$s['z_account_id'] = sanitize_text_field( $data['data'][0]['accountId'] );
		$s['z_email']      = sanitize_email( $data['data'][0]['primaryEmailAddress'] ?? '' );
	}
	sbsm_save( $s );
	return true;
}

/** Cached access token, stored encrypted. */
function sbsm_cached_token( $key, $set = null, $ttl = 0 ) {
	if ( null !== $set ) {
		set_transient( $key, sbsm_encrypt( $set ), max( 60, $ttl - 120 ) );
		return $set;
	}
	$stored = get_transient( $key );
	return $stored ? (string) sbsm_decrypt( $stored ) : '';
}

function sbsm_token_cache_key( $mailer ) {
	$s = sbsm_settings();
	if ( 'microsoft' === $mailer ) {
		$identity = $s['ms_tenant'] . $s['ms_client_id'] . $s['ms_client_secret'];
	} else {
		$prefix   = sbsm_oauth_providers()[ $mailer ]['prefix'];
		$identity = $s[ $prefix . '_client_id' ] . $s[ $prefix . '_email' ];
	}
	return 'sbsm_token_' . $mailer . '_' . substr( md5( $identity ), 0, 10 );
}

/**
 * Access token for the mailer.
 *
 * @return string|WP_Error
 */
function sbsm_access_token( $mailer ) {
	$cache = sbsm_token_cache_key( $mailer );
	$token = sbsm_cached_token( $cache );
	if ( $token ) {
		return $token;
	}
	$s = sbsm_settings();
	if ( 'microsoft' === $mailer ) {
		// Application permission, no user sign-in.
		$response = sbsm_http_post(
			'https://login.microsoftonline.com/' . rawurlencode( $s['ms_tenant'] ) . '/oauth2/v2.0/token',
			array(
				'body' => array(
					'client_id'     => $s['ms_client_id'],
					'client_secret' => sbsm_secret( 'ms_client_secret' ),
					'scope'         => 'https://graph.microsoft.com/.default',
					'grant_type'    => 'client_credentials',
				),
			)
		);
	} else {
		$prefix   = sbsm_oauth_providers()[ $mailer ]['prefix'];
		$response = sbsm_token_request(
			$mailer,
			array(
				'refresh_token' => sbsm_secret( $prefix . '_refresh_token' ),
				'grant_type'    => 'refresh_token',
			)
		);
	}
	if ( is_wp_error( $response ) ) {
		sbsm_event( 'signin', $response->get_error_message() );
		return $response;
	}
	if ( empty( $response['body']['access_token'] ) ) {
		sbsm_event( 'signin', sbsm_api_error_text( $response ) );
		return new WP_Error( 'sbsm_oauth', sbsm_api_error_text( $response ) );
	}
	// Microsoft replaces the refresh token regularly.
	if ( 'microsoft' !== $mailer && ! empty( $response['body']['refresh_token'] ) ) {
		sbsm_save( array( $prefix . '_refresh_token' => sbsm_encrypt( $response['body']['refresh_token'] ) ) );
	}
	return sbsm_cached_token( $cache, $response['body']['access_token'], (int) ( $response['body']['expires_in'] ?? 3600 ) );
}

/**
 * Zoho takes a structured message; attachments are uploaded first.
 *
 * @param string $token Access token.
 * @param array  $msg   Message from sbsm_api_message().
 * @return array|WP_Error Response of the send request.
 */
function sbsm_zoho_send( $token, array $msg ) {
	$base  = 'https://mail.zoho.' . sbsm_zoho_domain() . '/api/accounts/' . rawurlencode( sbsm_settings()['z_account_id'] ) . '/messages';
	$auth  = 'Zoho-oauthtoken ' . $token;
	$files = array();
	foreach ( $msg['attachments'] as $a ) {
		$upload = sbsm_http_post(
			$base . '/attachments?isInline=false&fileName=' . rawurlencode( $a['name'] ),
			array(
				'headers' => array( 'Authorization' => $auth, 'Content-Type' => 'application/octet-stream' ),
				'body'    => base64_decode( $a['content'] ),
			)
		);
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}
		$d = $upload['body']['data'] ?? array();
		$d = isset( $d[0] ) ? $d[0] : $d;
		if ( empty( $d['storeName'] ) ) {
			return new WP_Error( 'sbsm_zoho', sbsm_api_error_text( $upload ) );
		}
		$files[] = array(
			'storeName'      => $d['storeName'],
			'attachmentName' => $d['attachmentName'] ?? $a['name'],
			'attachmentPath' => $d['attachmentPath'] ?? '',
		);
	}
	$emails = function ( array $list ) {
		return implode( ',', array_column( $list, 'email' ) );
	};
	return sbsm_http_post(
		$base,
		array(
			'headers' => array( 'Authorization' => $auth, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				sbsm_filled(
					array(
						'fromAddress' => sbsm_address( array( 'email' => $msg['from'], 'name' => $msg['from_name'] ) ),
						'toAddress'   => $emails( $msg['to'] ),
						'ccAddress'   => $emails( $msg['cc'] ),
						'bccAddress'  => $emails( $msg['bcc'] ),
						'subject'     => $msg['subject'],
						'content'     => '' !== $msg['html'] ? $msg['html'] : $msg['text'],
						'mailFormat'  => '' !== $msg['html'] ? 'html' : 'plaintext',
						'attachments' => $files,
					)
				)
			),
		)
	);
}
