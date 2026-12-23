<?php
/**
 * Notifications when an email fails: email, Slack, Microsoft Teams, Discord,
 * webhook and SMS (Twilio). At most one notification per interval.
 */

defined( 'ABSPATH' ) || exit;

/** True if at least one channel is set up. */
function sbsm_alerts_enabled() {
	$s = sbsm_settings();
	return '' !== $s['alert_email'] || '' !== $s['alert_slack'] || '' !== $s['alert_teams'] || '' !== $s['alert_discord'] || '' !== $s['alert_webhook']
		|| ( '' !== $s['alert_twilio_sid'] && '' !== $s['alert_twilio_token'] && '' !== $s['alert_twilio_to'] );
}

/** Remembers a failure; notifications go out after the page has been built. */
function sbsm_alert_queue( array $failure ) {
	static $queued = false;
	if ( ! sbsm_alerts_enabled() ) {
		return;
	}
	$state            = get_option( 'sbsm_alert_state', array( 'last' => 0, 'suppressed' => 0 ) );
	$interval         = max( 1, (int) sbsm_settings()['alert_interval'] ) * MINUTE_IN_SECONDS;
	if ( $queued || time() - (int) $state['last'] < $interval ) {
		$state['suppressed'] = (int) $state['suppressed'] + 1;
		update_option( 'sbsm_alert_state', $state, false );
		return;
	}
	$queued                = true;
	$failure['suppressed'] = (int) $state['suppressed'];
	update_option( 'sbsm_alert_state', array( 'last' => time(), 'suppressed' => 0 ), false );
	add_action(
		'shutdown',
		function () use ( $failure ) {
			sbsm_alert_send( $failure );
		}
	);
}

/** Shortens addresses, so notifications carry as little personal data as possible. */
function sbsm_mask_addresses( $list ) {
	return preg_replace( '/([A-Z0-9._%+-])[A-Z0-9._%+-]*@/i', '$1***@', (string) $list );
}

/**
 * Sends a notification over all configured channels.
 *
 * @return array<string,string> Channel => empty string on success, otherwise the error.
 */
function sbsm_alert_send( array $failure ) {
	$s    = sbsm_settings();
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	/* translators: %s: site name */
	$title = sprintf( __( 'Email delivery failed on %s', 'kistenstein-smtp-mailer' ), $site );
	$lines = array(
		__( 'Message', 'kistenstein-smtp-mailer' ) . ': ' . $failure['subject'],
		__( 'Recipient', 'kistenstein-smtp-mailer' ) . ': ' . sbsm_mask_addresses( $failure['to'] ),
		__( 'Error', 'kistenstein-smtp-mailer' ) . ': ' . wp_html_excerpt( $failure['error'], 300, '…' ),
	);
	if ( ! empty( $failure['suppressed'] ) ) {
		/* translators: %d: number of failures without own notification */
		$lines[] = sprintf( __( 'Further failures since the last notification: %d', 'kistenstein-smtp-mailer' ), $failure['suppressed'] );
	}
	$lines[] = admin_url( 'admin.php?page=sbsm-log&status=failed' );
	$text    = $title . "\n" . implode( "\n", $lines );
	$results = array();

	$post = function ( $url, array $args ) {
		// The "safe" variant refuses addresses inside the own network.
		$r = wp_safe_remote_post( $url, array_merge( array( 'timeout' => 8, 'redirection' => 0 ), $args ) );
		if ( is_wp_error( $r ) ) {
			return sbsm_scrub( $r->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		return $code >= 200 && $code < 300 ? '' : 'HTTP ' . $code;
	};
	$json = function ( $url, array $body ) use ( $post ) {
		return $post( $url, array( 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( $body ) ) );
	};

	if ( '' !== $s['alert_slack'] ) {
		$results['Slack'] = $json( sbsm_secret( 'alert_slack' ), array( 'text' => $text ) );
	}
	if ( '' !== $s['alert_discord'] ) {
		$results['Discord'] = $json( sbsm_secret( 'alert_discord' ), array( 'content' => substr( $text, 0, 1900 ), 'allowed_mentions' => array( 'parse' => array() ) ) );
	}
	if ( '' !== $s['alert_teams'] ) {
		$blocks = array( array( 'type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'wrap' => true ) );
		foreach ( $lines as $line ) {
			$blocks[] = array( 'type' => 'TextBlock', 'text' => $line, 'wrap' => true );
		}
		$results['Microsoft Teams'] = $json(
			sbsm_secret( 'alert_teams' ),
			array(
				'type'        => 'message',
				'attachments' => array(
					array(
						'contentType' => 'application/vnd.microsoft.card.adaptive',
						'content'     => array(
							'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
							'type'    => 'AdaptiveCard',
							'version' => '1.4',
							'body'    => $blocks,
						),
					),
				),
			)
		);
	}
	if ( '' !== $s['alert_webhook'] ) {
		$results['Webhook'] = $json(
			sbsm_secret( 'alert_webhook' ),
			array(
				'event'   => 'email_failed',
				'site'    => home_url(),
				'subject' => $failure['subject'],
				'to'      => sbsm_mask_addresses( $failure['to'] ),
				'error'   => $failure['error'],
				'time'    => gmdate( 'c' ),
			)
		);
	}
	if ( '' !== $s['alert_twilio_sid'] && '' !== $s['alert_twilio_token'] && '' !== $s['alert_twilio_to'] ) {
		$results['SMS'] = $post(
			'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $s['alert_twilio_sid'] ) . '/Messages.json',
			array(
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $s['alert_twilio_sid'] . ':' . sbsm_secret( 'alert_twilio_token' ) ) ),
				'body'    => array(
					'From' => $s['alert_twilio_from'],
					'To'   => $s['alert_twilio_to'],
					'Body' => substr( $title . ' – ' . $failure['error'], 0, 300 ),
				),
			)
		);
	}
	if ( '' !== $s['alert_email'] ) {
		// Not through wp_mail(): the configured connection may be the problem.
		try {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			$mail          = new PHPMailer\PHPMailer\PHPMailer( true );
			$mail->CharSet = 'UTF-8';
			$mail->isMail();
			$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$mail->setFrom( $s['from_email'] ? $s['from_email'] : 'wordpress@' . $host, $site, false );
			foreach ( explode( ',', $s['alert_email'] ) as $address ) {
				if ( is_email( trim( $address ) ) ) {
					$mail->addAddress( trim( $address ) );
				}
			}
			$mail->Subject = $title;
			$mail->Body    = $text;
			$mail->send();
			$results[ __( 'Email', 'kistenstein-smtp-mailer' ) ] = '';
		} catch ( \Throwable $e ) {
			$results[ __( 'Email', 'kistenstein-smtp-mailer' ) ] = sbsm_scrub( $e->getMessage() );
		}
	}
	foreach ( array_filter( $results ) as $channel => $error ) {
		sbsm_event( 'alert', $channel . ': ' . $error );
	}
	return $results;
}
