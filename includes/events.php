<?php
/**
 * Error log: problems with sending, signing in, checks and notifications.
 * Kept short in one option; addresses are masked and secrets removed.
 */

defined( 'ABSPATH' ) || exit;

/** @return array[] Newest first, each with "time", "type", "connection" and "message". */
function sbsm_events() {
	$list = get_option( 'sbsm_events' );
	return is_array( $list ) ? $list : array();
}

function sbsm_event_types() {
	return array(
		'send'   => __( 'Sending', 'kistenstein-smtp-mailer' ),
		'signin' => __( 'Sign-in', 'kistenstein-smtp-mailer' ),
		'check'  => __( 'Connection check', 'kistenstein-smtp-mailer' ),
		'alert'  => __( 'Failure notifications', 'kistenstein-smtp-mailer' ),
	);
}

function sbsm_event( $type, $message ) {
	$list = sbsm_events();
	array_unshift(
		$list,
		array(
			'time'       => time(),
			'type'       => $type,
			'connection' => sbsm_current_connection_name(),
			'message'    => wp_html_excerpt( sbsm_mask_addresses( sbsm_scrub( wp_strip_all_tags( (string) $message ) ) ), 500, '…' ),
		)
	);
	update_option( 'sbsm_events', array_slice( $list, 0, 100 ), false );
}

// Before the connection is reset, so the entry names the right one.
add_action( 'wp_mail_failed', 'sbsm_event_failed_mail', 5 );
function sbsm_event_failed_mail( $error ) {
	sbsm_event( 'send', $error->get_error_message() );
	delete_transient( 'sbsm_recent_failures' );
}
