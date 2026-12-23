<?php
/**
 * Configures PHPMailer, handles the sender address and the test email.
 */

defined( 'ABSPATH' ) || exit;

/** Switch for the test email. */
function sbsm_test_mode( $set = null ) {
	static $test = false;
	if ( null !== $set ) {
		$test = (bool) $set;
	}
	return $test;
}

/**
 * While another mail plugin is active, this plugin only logs. The test email
 * is the exception, so the connection can be checked before switching.
 */
function sbsm_is_passive() {
	return (bool) sbsm_active_conflicts();
}

function sbsm_handles_transport() {
	return sbsm_test_mode() || ! sbsm_is_passive();
}

/**
 * Dialogue with the mail server during the test email. At debug level 2
 * PHPMailer hides the credentials itself.
 *
 * @param string|null $line New line, or null to read.
 * @return string[]
 */
function sbsm_transcript( $line = null ) {
	static $lines = array();
	if ( null !== $line && count( $lines ) < 200 ) {
		$lines[] = $line;
	}
	return $lines;
}

function sbsm_scrub( $text ) {
	$user = sbsm_settings()['user'];
	foreach ( sbsm_all_secrets() as $secret ) {
		$text = str_replace( array( $secret, base64_encode( $secret ), base64_encode( "\0" . $user . "\0" . $secret ) ), '[removed]', $text );
	}
	return $text;
}

add_action( 'phpmailer_init', 'sbsm_configure', 1000 );
function sbsm_configure( $phpmailer ) {
	if ( ! sbsm_handles_transport() || ! sbsm_is_configured() ) {
		return;
	}
	$s = sbsm_settings();

	if ( 'default' === $s['mailer'] ) {
		return;
	}

	if ( sbsm_is_api_mailer( $s['mailer'] ) ) {
		if ( $phpmailer instanceof SBSM_PHPMailer_Marker ) {
			$phpmailer->Mailer = 'sbsmapi';
		}
		return;
	}

	$phpmailer->isSMTP();
	$phpmailer->Host        = $s['host'];
	$phpmailer->Port        = (int) $s['port'];
	$phpmailer->SMTPSecure  = 'none' === $s['encryption'] ? '' : $s['encryption'];
	$phpmailer->SMTPAutoTLS = 'tls' === $s['encryption'] ? true : (bool) $s['autotls'];
	$phpmailer->SMTPAuth    = (bool) $s['auth'];
	$phpmailer->Username    = $s['auth'] ? $s['user'] : '';
	$phpmailer->Password    = $s['auth'] ? sbsm_password() : '';
	$phpmailer->Timeout     = 30;

	if ( $s['return_path'] ) {
		$phpmailer->Sender = $phpmailer->From;
	}

	if ( sbsm_test_mode() ) {
		$phpmailer->SMTPDebug   = 2;
		$phpmailer->Debugoutput = function ( $line ) {
			sbsm_transcript( trim( (string) $line ) );
		};
	} elseif ( $s['log_debug'] ) {
		// Kept in memory and stored only if the message fails.
		sbsm_debug_lines( false );
		$phpmailer->SMTPDebug   = 2;
		$phpmailer->Debugoutput = function ( $line ) {
			sbsm_debug_lines( trim( (string) $line ) );
		};
	}
}

/**
 * Last lines of the dialogue with the server. The message content is skipped.
 *
 * @param string|false|null $line New line, false to reset, null to read.
 * @return string[]
 */
function sbsm_debug_lines( $line = null ) {
	static $lines = array();
	static $data  = false;
	if ( false === $line ) {
		$lines = array();
		$data  = false;
	} elseif ( null !== $line ) {
		if ( $data && 0 !== strpos( $line, 'SERVER -> CLIENT' ) ) {
			return $lines;
		}
		$data    = 1 === preg_match( '/^SERVER -> CLIENT: 354/', $line );
		$lines[] = substr( $line, 0, 300 );
		$lines   = array_slice( $lines, -40 );
	}
	return $lines;
}

/** Default sender WordPress uses when nothing else is set. */
function sbsm_is_default_from( $email ) {
	$hosts = array( wp_parse_url( network_home_url(), PHP_URL_HOST ) );
	if ( ! empty( $_SERVER['SERVER_NAME'] ) ) {
		$hosts[] = sanitize_text_field( wp_unslash( $_SERVER['SERVER_NAME'] ) );
	}
	foreach ( $hosts as $host ) {
		$host = preg_replace( '/^www\./', '', strtolower( (string) $host ) );
		if ( strtolower( (string) $email ) === 'wordpress@' . $host ) {
			return true;
		}
	}
	return 'wordpress@' === $email;
}

add_filter( 'wp_mail_from', 'sbsm_from_email', PHP_INT_MAX );
function sbsm_from_email( $email ) {
	$s = sbsm_settings();
	if ( ! sbsm_handles_transport() ) {
		return $email;
	}
	// Sign-in connections only accept the connected account (or its aliases) as sender.
	$signed_in = in_array( $s['mailer'], array( 'google', 'outlook', 'zoho' ), true );
	$from      = $s['from_email'];
	if ( $signed_in && '' === $from ) {
		$from = $s[ sbsm_oauth_providers()[ $s['mailer'] ]['prefix'] . '_email' ];
	}
	if ( '' === $from ) {
		return $email;
	}
	return ( $s['force_email'] || $signed_in || 'microsoft' === $s['mailer'] || sbsm_is_default_from( $email ) ) ? $from : $email;
}

add_filter( 'wp_mail_from_name', 'sbsm_from_name', PHP_INT_MAX );
function sbsm_from_name( $name ) {
	$s = sbsm_settings();
	if ( ! sbsm_handles_transport() || '' === $s['from_name'] ) {
		return $name;
	}
	return ( $s['force_name'] || 'WordPress' === $name ) ? $s['from_name'] : $name;
}

/** Body of the test email, as HTML or plain text. */
function sbsm_test_body( $html ) {
	$headline = __( 'This message was sent by Kistenstein SMTP Mailer.', 'kistenstein-smtp-mailer' );
	$date     = wp_date( get_option( 'date_format' ) . ' H:i:s' );
	if ( ! $html ) {
		return $headline . "\n" . home_url() . "\n" . $date;
	}
	return '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#f0f0f1;font-family:sans-serif;color:#1d2327">'
		. '<table role="presentation" style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:10px;border-collapse:separate;width:100%"><tr><td style="padding:24px 28px;border-top:5px solid #2457d6">'
		. '<h1 style="margin:0 0 12px;font-size:20px">' . esc_html__( 'Your email delivery works', 'kistenstein-smtp-mailer' ) . '</h1>'
		. '<p style="margin:0 0 8px">' . esc_html( $headline ) . '</p>'
		. '<p style="margin:0;color:#646970;font-size:13px">' . esc_html( home_url() ) . '<br>' . esc_html( $date ) . '</p>'
		. '</td></tr></table></body></html>';
}

/**
 * Sends the test email with the settings of this plugin.
 *
 * @param string $to   Recipient.
 * @param bool   $html HTML or plain text.
 * @return array{ok:bool,error:string,transcript:string}
 */
function sbsm_send_test( $to, $html = true ) {
	global $phpmailer;
	$error   = '';
	$capture = function ( $e ) use ( &$error ) {
		$error = wp_strip_all_tags( $e->get_error_message() );
	};
	add_action( 'wp_mail_failed', $capture );
	sbsm_test_mode( true );

	if ( ! sbsm_is_configured() ) {
		$ok    = false;
		$error = __( 'The connection settings are incomplete.', 'kistenstein-smtp-mailer' );
	} else {
		$ok = wp_mail(
			$to,
			/* translators: %s: site name */
			sprintf( __( 'Test email from %s', 'kistenstein-smtp-mailer' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			sbsm_test_body( $html ),
			$html ? array( 'Content-Type: text/html; charset=UTF-8' ) : array()
		);
	}

	sbsm_test_mode( false );
	remove_action( 'wp_mail_failed', $capture );
	if ( $phpmailer ) {
		$phpmailer->SMTPDebug = 0;
	}
	sbsm_use_connection( '' );

	return array(
		'ok'         => (bool) $ok,
		'error'      => sbsm_scrub( $error ),
		'transcript' => sbsm_scrub( implode( "\n", sbsm_transcript() ) ),
	);
}
