<?php
/**
 * Checks a connection after saving, without sending a message: SMTP login,
 * access token of the sign-in connections or a read request to the service.
 */

defined( 'ABSPATH' ) || exit;

/**
 * @param string $state   good, warn (not conclusive) or bad.
 * @param string $message Text for the administrator.
 * @param string $field   Setting that is probably wrong.
 */
function sbsm_check_result( $state, $message, $field = '' ) {
	return compact( 'state', 'message', 'field' );
}

/** Checks the current connection. */
function sbsm_check_connection() {
	$s      = sbsm_settings();
	$mailer = $s['mailer'];
	if ( in_array( $mailer, array( 'google', 'outlook', 'zoho' ), true ) && '' === sbsm_secret( sbsm_oauth_providers()[ $mailer ]['prefix'] . '_refresh_token' ) ) {
		return sbsm_check_result( 'warn', __( 'Sign in to complete the connection.', 'kistenstein-smtp-mailer' ) );
	}
	if ( ! sbsm_is_configured() ) {
		return sbsm_check_result( 'bad', __( 'The connection settings are incomplete.', 'kistenstein-smtp-mailer' ) );
	}
	if ( 'default' === $mailer ) {
		return sbsm_check_result( 'warn', __( 'This connection offers no check without sending. Send a test email to be sure.', 'kistenstein-smtp-mailer' ) );
	}
	if ( 'smtp' === $mailer ) {
		$result = sbsm_check_smtp();
	} elseif ( array_key_exists( $mailer, sbsm_api_services() ) ) {
		$result = sbsm_check_api( $mailer );
	} else {
		$result = sbsm_check_token( $mailer );
	}
	$result['message'] = sbsm_scrub( $result['message'] );
	return $result;
}

function sbsm_check_good() {
	return sbsm_check_result( 'good', __( 'Connection checked successfully.', 'kistenstein-smtp-mailer' ) );
}

/** Connects and logs in, then closes without sending. */
function sbsm_check_smtp() {
	require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
	require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
	require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer properties.
	$s    = sbsm_settings();
	$mail = new PHPMailer\PHPMailer\PHPMailer( true );
	$mail->isSMTP();
	$mail->Host        = $s['host'];
	$mail->Port        = (int) $s['port'];
	$mail->SMTPSecure  = 'none' === $s['encryption'] ? '' : $s['encryption'];
	$mail->SMTPAutoTLS = 'tls' === $s['encryption'] ? true : (bool) $s['autotls'];
	$mail->SMTPAuth    = (bool) $s['auth'];
	$mail->Username    = $s['auth'] ? $s['user'] : '';
	$mail->Password    = $s['auth'] ? sbsm_password() : '';
	$mail->Timeout     = 15;
	$replies           = array();
	$mail->SMTPDebug   = 2;
	$mail->Debugoutput = function ( $line ) use ( &$replies ) {
		if ( preg_match( '/SERVER -> CLIENT: ([45]\d\d.*)/', $line, $m ) ) {
			$replies[] = trim( $m[1] );
		}
	};
	// phpcs:enable

	try {
		$connected = $mail->smtpConnect();
		$mail->smtpClose();
		return $connected ? sbsm_check_good() : sbsm_check_result( 'bad', __( 'The server could not be reached.', 'kistenstein-smtp-mailer' ), 'host' );
	} catch ( \Exception $e ) {
		$detail = wp_strip_all_tags( $e->getMessage() ) . ( $replies ? ' ' . end( $replies ) : '' );
		if ( false !== stripos( $detail, 'authenticate' ) ) {
			/* translators: %s: answer of the mail server */
			return sbsm_check_result( 'bad', sprintf( __( 'The login was refused: %s', 'kistenstein-smtp-mailer' ), $detail ), 'pass' );
		}
		/* translators: %s: error message */
		return sbsm_check_result( 'bad', sprintf( __( 'No connection to the server. Check server name, port and encryption: %s', 'kistenstein-smtp-mailer' ), $detail ), 'host' );
	}
}

/** Microsoft, Google, Outlook and Zoho: a fresh access token proves the data. */
function sbsm_check_token( $mailer ) {
	delete_transient( sbsm_token_cache_key( $mailer ) );
	$token = sbsm_access_token( $mailer );
	if ( is_wp_error( $token ) ) {
		/* translators: %s: answer of the service */
		return sbsm_check_result( 'bad', sprintf( __( 'The login was refused: %s', 'kistenstein-smtp-mailer' ), $token->get_error_message() ), 'microsoft' === $mailer ? 'ms_client_secret' : '' );
	}
	return sbsm_check_good();
}

/**
 * Read request that needs the key but changes nothing.
 *
 * @return array|null URL and request arguments, null if the service offers none.
 */
function sbsm_check_request( $service ) {
	$s      = sbsm_settings();
	$key    = sbsm_secret( 'api_key' );
	$secret = sbsm_secret( 'api_secret' );
	$region = $s['api_region'];
	$get    = function ( $url, array $headers ) {
		return array( $url, array( 'method' => 'GET', 'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ) ) );
	};
	$bearer = array( 'Authorization' => 'Bearer ' . $key );

	switch ( $service ) {
		case 'sendgrid':
			return $get( 'eu' === $region ? 'https://api.eu.sendgrid.com/v3/scopes' : 'https://api.sendgrid.com/v3/scopes', $bearer );
		case 'brevo':
			return $get( 'https://api.brevo.com/v3/account', array( 'api-key' => $key ) );
		case 'postmark':
			return $get( 'https://api.postmarkapp.com/server', array( 'X-Postmark-Server-Token' => $key ) );
		case 'resend':
			return $get( 'https://api.resend.com/domains', $bearer );
		case 'mailersend':
			return $get( 'https://api.mailersend.com/v1/domains', $bearer );
		case 'mailgun':
			return $get( ( 'eu' === $region ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net' ) . '/v3/domains/' . rawurlencode( $s['api_domain'] ), array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . $key ) ) );
		case 'mailjet':
			return $get( 'https://api.mailjet.com/v3/REST/apikey', array( 'Authorization' => 'Basic ' . base64_encode( $key . ':' . $secret ) ) );
		case 'mandrill':
			return array( 'https://mandrillapp.com/api/1.0/users/ping2', array( 'method' => 'POST', 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( 'key' => $key ) ) ) );
		case 'smtp2go':
			return array( 'https://api.smtp2go.com/v3/stats/email_summary', array( 'method' => 'POST', 'headers' => array( 'Content-Type' => 'application/json', 'X-Smtp2go-Api-Key' => $key ), 'body' => '{}' ) );
		case 'sparkpost':
			return $get( ( 'eu' === $region ? 'https://api.eu.sparkpost.com' : 'https://api.sparkpost.com' ) . '/api/v1/account', array( 'Authorization' => $key ) );
		case 'smtpcom':
			return $get( 'https://api.smtp.com/v4/channels/' . rawurlencode( $s['api_domain'] ), $bearer );
		case 'elastic':
			return $get( 'https://api.elasticemail.com/v4/domains', array( 'X-ElasticEmail-ApiKey' => $key ) );
		case 'ses':
			$region = $region ? $region : 'eu-central-1';
			$host   = 'email.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- API endpoint of Amazon SES, no assets are loaded from it.
			return $get( 'https://' . $host . '/v2/email/account', sbsm_aws_headers( $key, $secret, $region, $host, '/v2/email/account', '', 'GET' ) );
	}
	return null;
}

/** Interprets the answer to a check request. */
function sbsm_check_answer( $service, $code, $raw ) {
	if ( $code >= 200 && $code < 300 ) {
		return sbsm_check_good();
	}
	$excerpt = 'HTTP ' . $code . ' ' . wp_html_excerpt( $raw, 200 );
	if ( 'mailgun' === $service && 404 === $code ) {
		/* translators: %s: answer of the service */
		return sbsm_check_result( 'bad', sprintf( __( 'The service does not know this sending domain: %s', 'kistenstein-smtp-mailer' ), $excerpt ), 'api_domain' );
	}
	// Keys that may only send are refused by read requests although they work.
	$limited = 403 === $code || false !== stripos( $raw, 'restricted_api_key' ) || ( 'mailgun' === $service && 401 === $code );
	if ( 'ses' === $service && 403 === $code && preg_match( '/UnrecognizedClient|InvalidSignature|SignatureDoesNotMatch|security token/i', $raw ) ) {
		$limited = false;
		$code    = 401;
	}
	if ( ! $limited && ( 401 === $code || false !== stripos( $raw, 'Invalid_Key' ) || ( 400 === $code && false !== stripos( $raw, 'api key' ) ) ) ) {
		/* translators: %s: answer of the service */
		return sbsm_check_result( 'bad', sprintf( __( 'The login was refused: %s', 'kistenstein-smtp-mailer' ), $excerpt ), 'api_key' );
	}
	/* translators: %s: answer of the service */
	return sbsm_check_result( 'warn', sprintf( __( 'The service did not confirm the key. It is wrong or may only send. Send a test email to be sure: %s', 'kistenstein-smtp-mailer' ), $excerpt ) );
}

function sbsm_check_api( $service ) {
	$request = sbsm_check_request( $service );
	if ( ! $request ) {
		return sbsm_check_result( 'warn', __( 'This connection offers no check without sending. Send a test email to be sure.', 'kistenstein-smtp-mailer' ) );
	}
	$response = wp_remote_request( $request[0], array_merge( array( 'timeout' => 15, 'redirection' => 0 ), $request[1] ) );
	if ( is_wp_error( $response ) ) {
		/* translators: %s: error message */
		return sbsm_check_result( 'bad', sprintf( __( 'The service could not be reached: %s', 'kistenstein-smtp-mailer' ), $response->get_error_message() ) );
	}
	return sbsm_check_answer( $service, (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
}
