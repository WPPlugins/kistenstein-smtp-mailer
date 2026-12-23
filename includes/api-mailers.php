<?php
/**
 * Sending over HTTPS: sign-in connections (oauth.php) and the services in
 * api-services.php. PHPMailer builds the message.
 */

defined( 'ABSPATH' ) || exit;

/** Marks the PHPMailer objects that can send through an API. */
interface SBSM_PHPMailer_Marker {}

/** Puts an API capable PHPMailer in place before wp_mail() creates its own. */
add_filter( 'wp_mail', 'sbsm_prepare_api_mailer', PHP_INT_MAX - 10 );
function sbsm_prepare_api_mailer( $atts ) {
	global $phpmailer;
	// Needed for API connections and for the automatic switch to the backup.
	$needed = sbsm_is_api_mailer( sbsm_settings()['mailer'] ) || '' !== sbsm_backup_candidate();
	if ( ! $needed || ! sbsm_handles_transport() || $phpmailer instanceof SBSM_PHPMailer_Marker ) {
		return $atts;
	}
	if ( ! class_exists( 'SBSM_PHPMailer' ) ) {
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		if ( file_exists( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
		}
		require_once SBSM_DIR . '/includes/class-sbsm-api-mailer.php';
	}
	$phpmailer = new SBSM_PHPMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$phpmailer::$validator = static function ( $email ) {
		return (bool) is_email( $email );
	};
	return $atts;
}

/** Last answer of the provider API, picked up by the log. */
function sbsm_api_response( $set = null ) {
	static $response = '';
	if ( null !== $set ) {
		$response = $set;
	}
	return $response;
}

/**
 * @return array{code:int,body:array,raw:string}|WP_Error
 */
function sbsm_http_post( $url, array $args ) {
	$result = wp_remote_post( $url, array_merge( array( 'timeout' => 30 ), $args ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$raw  = (string) wp_remote_retrieve_body( $result );
	$body = json_decode( $raw, true );
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $result ),
		'body' => is_array( $body ) ? $body : array(),
		'raw'  => $raw,
	);
}

function sbsm_api_error_text( array $response ) {
	$b    = $response['body'];
	$text = $b['error']['message'] ?? $b['error_description'] ?? $b['error'] ?? $b['message'] ?? wp_html_excerpt( $response['raw'], 300 );
	return 'HTTP ' . $response['code'] . ': ' . ( is_string( $text ) ? $text : wp_json_encode( $text ) );
}

function sbsm_api_accepted( $code, $id ) {
	/* translators: %d: HTTP status code */
	sbsm_api_response( sprintf( __( 'Accepted by the provider (HTTP %d)', 'kistenstein-smtp-mailer' ), $code ) . ( $id ? ' ' . $id : '' ) );
}

/**
 * Hands the message to the selected provider.
 *
 * @param object $phpmailer PHPMailer after preSend().
 * @param string $header    Message headers without Bcc.
 * @param string $body      Message body.
 * @return true|WP_Error
 */
function sbsm_api_send( $phpmailer, $header, $body ) {
	sbsm_api_response( '' );
	$mailer = sbsm_settings()['mailer'];
	$mime   = rtrim( $header, "\r\n" ) . "\r\n\r\n" . $body;

	if ( array_key_exists( $mailer, sbsm_api_services() ) ) {
		list( $url, $args, $codes ) = sbsm_api_request( $mailer, sbsm_api_message( $phpmailer ), $mime );
		$response                   = sbsm_http_post( $url, $args );
	} else {
		$token = sbsm_access_token( $mailer );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		if ( 'zoho' === $mailer ) {
			$response = sbsm_zoho_send( $token, sbsm_api_message( $phpmailer ) );
			$codes    = array( 200, 201 );
		} elseif ( 'google' === $mailer || 'microsoft' === $mailer || 'outlook' === $mailer ) {
			// Google and Microsoft read the blind copies from the message itself.
			if ( $phpmailer->getBccAddresses() ) {
				$mime = $phpmailer->addrAppend( 'Bcc', $phpmailer->getBccAddresses() ) . $mime;
			}
			$headers = array( 'Authorization' => 'Bearer ' . $token );
			if ( 'google' === $mailer ) {
				$url                     = 'https://gmail.googleapis.com/upload/gmail/v1/users/me/messages/send?uploadType=media';
				$headers['Content-Type'] = 'message/rfc822';
				$codes                   = array( 200 );
			} else {
				$user                    = 'outlook' === $mailer ? 'me' : 'users/' . rawurlencode( $phpmailer->From ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				$url                     = 'https://graph.microsoft.com/v1.0/' . $user . '/sendMail';
				$headers['Content-Type'] = 'text/plain';
				$mime                    = base64_encode( $mime );
				$codes                   = array( 202 );
			}
			$response = sbsm_http_post( $url, array( 'headers' => $headers, 'body' => $mime ) );
		} else {
			return new WP_Error( 'sbsm_api', __( 'Unknown error', 'kistenstein-smtp-mailer' ) );
		}
	}

	if ( is_wp_error( $response ) ) {
		return $response;
	}
	if ( ! in_array( $response['code'], $codes, true ) ) {
		if ( 401 === $response['code'] && ! array_key_exists( $mailer, sbsm_api_services() ) ) {
			delete_transient( sbsm_token_cache_key( $mailer ) );
		}
		return new WP_Error( 'sbsm_api', sbsm_api_error_text( $response ) );
	}
	$refused = sbsm_api_soft_error( $mailer, $response );
	if ( '' !== $refused ) {
		return new WP_Error( 'sbsm_api', $refused );
	}
	sbsm_api_accepted( $response['code'], sbsm_api_message_id( $response['body'] ) );
	return true;
}
