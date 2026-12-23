<?php
/**
 * Writing actions of connections, routing, log, tools and WordPress emails.
 * Every handler checks the permission and a nonce first.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_sbsm_connection_add', 'sbsm_handle_connection_add' );
function sbsm_handle_connection_add() {
	sbsm_guard( 'sbsm_connection_add' );
	$id = sbsm_add_connection( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_back( 'sbsm-connect', array( 'connection' => $id ) );
}

add_action( 'admin_post_sbsm_connection_delete', 'sbsm_handle_connection_delete' );
function sbsm_handle_connection_delete() {
	$id = sanitize_key( wp_unslash( $_POST['connection'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_guard( 'sbsm_connection_delete_' . $id );
	sbsm_delete_connection( $id );
	sbsm_flash( 'success', __( 'Connection deleted.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-connect' );
}

add_action( 'admin_post_sbsm_routing', 'sbsm_handle_routing' );
function sbsm_handle_routing() {
	sbsm_guard( 'sbsm_routing' );
	// Cleaned field by field in sbsm_sanitize_rules() before anything is used.
	$rules  = sbsm_sanitize_rules( (array) wp_unslash( $_POST['rules'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$backup = sanitize_key( wp_unslash( $_POST['backup_connection'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	update_option( 'sbsm_routing', $rules );
	sbsm_save( array( 'backup_connection' => array_key_exists( $backup, sbsm_connection_names() ) ? $backup : '' ) );
	sbsm_flash( 'success', __( 'Settings saved.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-routing' );
}

add_action( 'admin_post_sbsm_emails', 'sbsm_handle_emails' );
function sbsm_handle_emails() {
	sbsm_guard( 'sbsm_emails' );
	$enabled = array_map( 'sanitize_key', (array) wp_unslash( $_POST['enabled'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	sbsm_save( array( 'disabled_emails' => array_values( array_diff( array_keys( sbsm_core_emails() ), $enabled ) ) ) );
	sbsm_flash( 'success', __( 'Settings saved.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-emails' );
}

add_action( 'admin_post_sbsm_resend', 'sbsm_handle_resend' );
function sbsm_handle_resend() {
	$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_guard( 'sbsm_resend_' . $id );
	$forward = ! empty( $_POST['forward'] ); // phpcs:ignore WordPress.Security.NonceVerification
	$to      = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( $forward && ! is_email( $to ) ) {
		sbsm_flash( 'error', __( 'Please enter a valid recipient address.', 'kistenstein-smtp-mailer' ) );
	} else {
		$result = sbsm_resend( sbsm_log_entry( $id ), $forward ? $to : '' );
		if ( is_wp_error( $result ) ) {
			sbsm_flash( 'error', $result->get_error_message() );
		} else {
			sbsm_flash( 'success', __( 'Message sent.', 'kistenstein-smtp-mailer' ) );
		}
	}
	sbsm_back( 'sbsm-log', array( 'mail' => $id ) );
}

add_action( 'admin_post_sbsm_bulk', 'sbsm_handle_bulk' );
function sbsm_handle_bulk() {
	sbsm_guard( 'sbsm_bulk' );
	$ids    = array_filter( array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$action = sanitize_key( wp_unslash( $_POST['bulk'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! $ids ) {
		sbsm_flash( 'warning', __( 'No entries selected.', 'kistenstein-smtp-mailer' ) );
	} elseif ( 'delete' === $action ) {
		sbsm_delete_entries( $ids );
		/* translators: %d: number of entries */
		sbsm_flash( 'success', sprintf( __( '%d entries deleted.', 'kistenstein-smtp-mailer' ), count( $ids ) ) );
	} elseif ( 'resend' === $action ) {
		$sent  = 0;
		$limit = array_slice( $ids, 0, 25 );
		foreach ( $limit as $id ) {
			$sent += true === sbsm_resend( sbsm_log_entry( $id ) ) ? 1 : 0;
		}
		/* translators: 1: number sent, 2: number selected */
		sbsm_flash( $sent === count( $ids ) ? 'success' : 'warning', sprintf( __( '%1$d of %2$d messages sent again.', 'kistenstein-smtp-mailer' ), $sent, count( $ids ) ) );
	}
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : sbsm_url( 'sbsm-log' ) );
	exit;
}

add_action( 'admin_post_sbsm_export', 'sbsm_handle_export' );
function sbsm_handle_export() {
	sbsm_guard( 'sbsm_export' );
	$format = 'xlsx' === sanitize_key( wp_unslash( $_GET['format'] ?? '' ) ) ? 'xlsx' : 'csv'; // phpcs:ignore WordPress.Security.NonceVerification
	$rows   = sbsm_export_rows( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- cleaned by sbsm_log_where().
	$name   = 'email-log-' . wp_date( 'Y-m-d' ) . '.' . $format;
	if ( 'xlsx' === $format ) {
		sbsm_download_headers( $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		echo sbsm_xlsx( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	} else {
		sbsm_download_headers( $name, 'text/csv; charset=UTF-8' );
		echo sbsm_csv( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	}
	exit;
}

add_action( 'admin_post_sbsm_eml', 'sbsm_handle_eml' );
function sbsm_handle_eml() {
	$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_guard( 'sbsm_eml_' . $id );
	$r = sbsm_log_entry( $id );
	if ( ! $r ) {
		wp_die( esc_html__( 'Entry not found.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_download_headers( 'email-' . $id . '.eml', 'message/rfc822' );
	echo sbsm_eml( $r ); // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	exit;
}

add_action( 'admin_post_sbsm_attachment', 'sbsm_handle_attachment' );
function sbsm_handle_attachment() {
	$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_guard( 'sbsm_attachment_' . $id );
	$r     = sbsm_log_entry( $id );
	$files = $r ? sbsm_files_list( $r->files ) : array();
	// The name only selects among the files of this entry, it never builds a path.
	$name = sanitize_text_field( wp_unslash( $_GET['file'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$content = isset( $files[ $name ] ) ? sbsm_files_content( $files[ $name ]['id'] ) : false;
	if ( false === $content ) {
		wp_die( esc_html__( 'File not found.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_download_headers( $name, 'application/octet-stream' );
	header( 'Content-Length: ' . strlen( $content ) );
	echo $content; // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	exit;
}

add_action( 'admin_post_sbsm_queue', 'sbsm_handle_queue' );
function sbsm_handle_queue() {
	sbsm_guard( 'sbsm_queue' );
	if ( 'clear' === sanitize_key( wp_unslash( $_POST['do'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		sbsm_queue_clear();
		sbsm_flash( 'success', __( 'Queue cleared.', 'kistenstein-smtp-mailer' ) );
	} else {
		$done = sbsm_queue_process();
		/* translators: 1: number processed, 2: number waiting */
		sbsm_flash( 'success', sprintf( __( '%1$d processed, %2$d still waiting.', 'kistenstein-smtp-mailer' ), $done, sbsm_queue_count() ) );
	}
	sbsm_back( 'sbsm-test' );
}

add_action( 'admin_post_sbsm_settings_export', 'sbsm_handle_settings_export' );
function sbsm_handle_settings_export() {
	sbsm_guard( 'sbsm_settings_export' );
	sbsm_download_headers( 'kistenstein-smtp-mailer-settings-' . wp_date( 'Y-m-d' ) . '.json', 'application/json; charset=UTF-8' );
	echo wp_json_encode( sbsm_settings_export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	exit;
}

add_action( 'admin_post_sbsm_settings_import', 'sbsm_handle_settings_import' );
function sbsm_handle_settings_import() {
	sbsm_guard( 'sbsm_settings_import' );
	$tmp  = isset( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- checked with is_uploaded_file().
	$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! $tmp || ! is_uploaded_file( $tmp ) || $size > 200000 ) {
		sbsm_flash( 'error', __( 'Please choose a settings file.', 'kistenstein-smtp-mailer' ) );
	} else {
		$result = sbsm_settings_import( file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( is_wp_error( $result ) ) {
			sbsm_flash( 'error', $result->get_error_message() );
		} else {
			sbsm_flash( 'success', __( 'Settings imported. Passwords and keys are not part of the file; check the connection.', 'kistenstein-smtp-mailer' ) );
		}
	}
	sbsm_back( 'sbsm-test' );
}

add_action( 'admin_post_sbsm_report_export', 'sbsm_handle_report_export' );
function sbsm_handle_report_export() {
	sbsm_guard( 'sbsm_report_export' );
	$days = min( 365, max( 1, absint( $_GET['days'] ?? 30 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$rows = array( array( 'subject', 'total', 'sent', 'failed', 'opened', 'clicked' ) );
	foreach ( sbsm_report_groups( 'subject', time() - $days * DAY_IN_SECONDS, time() + 60, 5000 ) as $g ) {
		$rows[] = array_map( 'sbsm_safe_cell', array( $g->label, $g->total, $g->sent, $g->failed, $g->opened, $g->clicked ) );
	}
	sbsm_download_headers( 'email-report-' . wp_date( 'Y-m-d' ) . '.csv', 'text/csv; charset=UTF-8' );
	echo sbsm_csv( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput -- file download.
	exit;
}

add_action( 'admin_post_sbsm_weekly_test', 'sbsm_handle_weekly_test' );
function sbsm_handle_weekly_test() {
	sbsm_guard( 'sbsm_weekly_test' );
	$ok = wp_mail(
		wp_get_current_user()->user_email,
		__( 'Preview of the weekly email summary', 'kistenstein-smtp-mailer' ),
		sbsm_weekly_html(),
		array( 'Content-Type: text/html; charset=UTF-8' )
	);
	if ( $ok ) {
		sbsm_flash( 'success', __( 'Preview sent to your address.', 'kistenstein-smtp-mailer' ) );
	} else {
		sbsm_flash( 'error', __( 'Sending failed.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-settings' );
}
