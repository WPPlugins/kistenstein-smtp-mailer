<?php
/**
 * WP-CLI commands: wp ksm ...
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage Kistenstein SMTP Mailer.
 */
class SBSM_CLI {

	/**
	 * Shows the state of the connection and the queue.
	 */
	public function status() {
		WP_CLI::line( sbsm_connection_summary() );
		WP_CLI::line( 'configured: ' . ( sbsm_is_configured() ? 'yes' : 'no' ) );
		WP_CLI::line( 'paused: ' . ( sbsm_settings()['pause_sending'] ? 'yes' : 'no' ) );
		WP_CLI::line( 'queued: ' . sbsm_queue_count() );
		WP_CLI::line( 'additional connections: ' . count( sbsm_connections() ) );
		$conflicts = sbsm_active_conflicts();
		if ( $conflicts ) {
			WP_CLI::warning( 'Other mail plugins are active: ' . implode( ', ', $conflicts ) );
		}
	}

	/**
	 * Sends a test email.
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Recipient address.
	 *
	 * [--connection=<id>]
	 * : Connection to test.
	 *
	 * [--plain]
	 * : Send plain text instead of HTML.
	 */
	public function test( $args, $assoc ) {
		if ( ! is_email( $args[0] ) ) {
			WP_CLI::error( 'Invalid email address.' );
		}
		sbsm_use_connection( (string) ( $assoc['connection'] ?? '' ) );
		$result = sbsm_send_test( $args[0], empty( $assoc['plain'] ) );
		if ( ! $result['ok'] ) {
			WP_CLI::error( $result['error'] );
		}
		WP_CLI::success( 'Accepted for delivery.' );
	}

	/**
	 * Lists the latest log entries.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : sent, failed, queued, blocked or intercepted.
	 *
	 * [--limit=<number>]
	 * : Number of entries, 20 by default.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 */
	public function log( $args, $assoc ) {
		global $wpdb;
		list( $where, $params, $f ) = sbsm_log_where( $assoc );
		if ( $f['status'] ) {
			$where   .= ' AND status = %s';
			$params[] = $f['status'];
		}
		$params[] = max( 1, (int) ( $assoc['limit'] ?? 20 ) );
		$table    = sbsm_log_table();
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, status, to_addr, subject, source_name, error FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", $params ), ARRAY_A ); // phpcs:ignore WordPress.DB
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'created_at', 'status', 'to_addr', 'subject', 'source_name', 'error' ) );
	}

	/**
	 * Sends a logged message again.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Log entry.
	 *
	 * [--to=<email>]
	 * : Forward to another address.
	 */
	public function resend( $args, $assoc ) {
		$result = sbsm_resend( sbsm_log_entry( (int) $args[0] ), sanitize_email( $assoc['to'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( 'Sent.' );
	}

	/**
	 * Imports the settings of another mail plugin.
	 *
	 * ## OPTIONS
	 *
	 * [<source>]
	 * : Source ID. Without it the available sources are listed.
	 */
	public function import( $args ) {
		if ( empty( $args[0] ) ) {
			foreach ( sbsm_available_importers() as $id => $importer ) {
				WP_CLI::line( $id . ' (' . $importer['name'] . ( $importer['active'] ? ', active' : '' ) . ')' );
			}
			return;
		}
		$result = sbsm_import( $args[0] );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( 'Imported.' );
	}

	/**
	 * Processes the queue now.
	 */
	public function queue() {
		WP_CLI::success( sbsm_queue_process() . ' processed, ' . sbsm_queue_count() . ' waiting.' );
	}

	/**
	 * Pauses sending.
	 */
	public function pause() {
		sbsm_save( array( 'pause_sending' => true ) );
		WP_CLI::success( 'Sending paused.' );
	}

	/**
	 * Resumes sending.
	 */
	public function resume() {
		sbsm_save( array( 'pause_sending' => false ) );
		WP_CLI::success( 'Sending resumed.' );
	}
}

WP_CLI::add_command( 'ksm', 'SBSM_CLI' );
