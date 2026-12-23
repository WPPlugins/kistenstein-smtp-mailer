<?php
/**
 * Pausing, background sending and rate limits.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_queue_table() {
	global $wpdb;
	return $wpdb->prefix . 'sbsm_queue';
}

function sbsm_queue_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		'CREATE TABLE ' . sbsm_queue_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		log_id bigint(20) unsigned NOT NULL DEFAULT 0,
		due datetime NOT NULL,
		attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
		payload longtext NOT NULL,
		PRIMARY KEY  (id),
		KEY due (due)
		) {$wpdb->get_charset_collate()};"
	);
}

/** Time windows of the rate limits in seconds. */
function sbsm_limit_windows() {
	return array(
		'limit_minute' => MINUTE_IN_SECONDS,
		'limit_hour'   => HOUR_IN_SECONDS,
		'limit_day'    => DAY_IN_SECONDS,
		'limit_week'   => WEEK_IN_SECONDS,
		'limit_month'  => 30 * DAY_IN_SECONDS,
	);
}

/** Number of messages that may be sent now without breaking a limit. */
function sbsm_send_allowance() {
	global $wpdb;
	$s       = sbsm_settings();
	$table   = sbsm_log_table();
	$allowed = PHP_INT_MAX;
	foreach ( sbsm_limit_windows() as $key => $seconds ) {
		if ( (int) $s[ $key ] < 1 ) {
			continue;
		}
		$sent    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'sent' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - $seconds ) ) ); // phpcs:ignore WordPress.DB
		$allowed = min( $allowed, max( 0, (int) $s[ $key ] - $sent ) );
	}
	return $allowed;
}

/** Log row ID of the queued message that is being sent right now. */
function sbsm_queue_current( $set = null ) {
	static $id = 0;
	if ( null !== $set ) {
		$id = (int) $set;
	}
	return $id;
}

/** Holds back messages while sending is paused, queued or limited. */
add_filter( 'pre_wp_mail', 'sbsm_gate', 20, 2 );
function sbsm_gate( $result, $atts ) {
	if ( null !== $result || sbsm_test_mode() || ! sbsm_handles_transport() ) {
		return $result;
	}
	$s       = sbsm_settings();
	$queued  = sbsm_queue_current();
	$paused  = ! empty( $s['pause_sending'] );
	$limited = ! $queued && sbsm_send_allowance() < 1;
	if ( ! $paused && ( $queued || ( ! $s['queue_enabled'] && ! $limited ) ) ) {
		return $result;
	}

	$stack = &sbsm_log_stack();
	$key   = count( $stack ) - 1;
	$log   = $key >= 0 ? (int) $stack[ $key ] : 0;
	if ( $paused ) {
		sbsm_log_update( $log, array( 'status' => 'blocked', 'response' => __( 'Sending is paused in the settings.', 'kistenstein-smtp-mailer' ) ) );
	} else {
		global $wpdb;
		list( $folder, $complete ) = sbsm_files_store( $atts['attachments'] ?? array() );
		if ( ! $complete ) {
			// A file that cannot be kept would be missing later: send now.
			sbsm_files_delete( $folder );
			return $result;
		}
		$payload         = array(
			'to'      => $atts['to'] ?? '',
			'subject' => $atts['subject'] ?? '',
			'message' => $atts['message'] ?? '',
			'headers' => $atts['headers'] ?? array(),
			'folder'  => $folder,
		);
		$stored          = $wpdb->insert( // phpcs:ignore WordPress.DB
			sbsm_queue_table(),
			array( 'log_id' => $log, 'due' => gmdate( 'Y-m-d H:i:s' ), 'payload' => wp_json_encode( $payload ) )
		);
		if ( ! $stored ) {
			sbsm_files_delete( $folder );
			return $result; // Better send now than lose the message.
		}
		sbsm_log_update( $log, array( 'status' => 'queued', 'response' => $limited ? __( 'Waiting because a sending limit is reached.', 'kistenstein-smtp-mailer' ) : __( 'Waiting in the queue.', 'kistenstein-smtp-mailer' ) ) );
		sbsm_queue_schedule();
	}
	// The entry is complete; keep sbsm_log_intercepted() from changing it.
	if ( $key >= 0 ) {
		$stack[ $key ] = 0;
	}
	sbsm_use_connection( '' );
	return true;
}

add_filter(
	'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- the queue is processed every minute.
	function ( $schedules ) {
		$schedules['sbsm_minute'] = array( 'interval' => MINUTE_IN_SECONDS, 'display' => __( 'Every minute', 'kistenstein-smtp-mailer' ) );
		return $schedules;
	}
);

function sbsm_queue_schedule() {
	if ( ! wp_next_scheduled( 'sbsm_queue_run' ) ) {
		wp_schedule_event( time() + 5, 'sbsm_minute', 'sbsm_queue_run' );
	}
}

function sbsm_queue_count() {
	global $wpdb;
	$table = sbsm_queue_table();
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
}

/**
 * Sends waiting messages within the limits.
 *
 * @return int Number of processed messages.
 */
add_action( 'sbsm_queue_run', 'sbsm_queue_process' );
function sbsm_queue_process() {
	global $wpdb;
	if ( sbsm_settings()['pause_sending'] || get_transient( 'sbsm_queue_lock' ) ) {
		return 0;
	}
	set_transient( 'sbsm_queue_lock', 1, 5 * MINUTE_IN_SECONDS );
	$table = sbsm_queue_table();
	$start = time();
	$done  = 0;
	while ( time() - $start < 45 && sbsm_send_allowance() > 0 ) {
		$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE due <= %s ORDER BY id LIMIT 1", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB
		if ( ! $item ) {
			break;
		}
		// Remove first, so a crash cannot send the same message again and again.
		$wpdb->delete( $table, array( 'id' => $item->id ) ); // phpcs:ignore WordPress.DB
		$p = json_decode( $item->payload, true );
		sbsm_queue_current( (int) $item->log_id );
		$ok = sbsm_files_send(
			$p['folder'],
			function () use ( $p ) {
				return wp_mail( $p['to'], $p['subject'], $p['message'], $p['headers'] );
			}
		);
		sbsm_queue_current( 0 );
		if ( ! $ok && (int) $item->attempts < 2 ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$table,
				array( 'log_id' => $item->log_id, 'attempts' => (int) $item->attempts + 1, 'due' => gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS * ( (int) $item->attempts + 1 ) ), 'payload' => $item->payload )
			);
		} else {
			sbsm_files_delete( $p['folder'] );
		}
		++$done;
	}
	delete_transient( 'sbsm_queue_lock' );
	if ( 0 === sbsm_queue_count() ) {
		wp_clear_scheduled_hook( 'sbsm_queue_run' );
	}
	return $done;
}

/** Removes all waiting messages. */
function sbsm_queue_clear() {
	global $wpdb;
	$table = sbsm_queue_table();
	foreach ( $wpdb->get_results( "SELECT * FROM {$table}" ) as $item ) { // phpcs:ignore WordPress.DB
		$p = json_decode( $item->payload, true );
		sbsm_files_delete( $p['folder'] ?? '' );
		sbsm_log_update( (int) $item->log_id, array( 'status' => 'blocked', 'response' => __( 'Removed from the queue.', 'kistenstein-smtp-mailer' ) ) );
	}
	$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB
	wp_clear_scheduled_hook( 'sbsm_queue_run' );
}
