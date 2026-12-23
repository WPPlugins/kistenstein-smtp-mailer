<?php
/**
 * Plugin Name:       Kistenstein SMTP Mailer
 * Description:       Reliable email delivery via any SMTP server, Microsoft 365 or Google, with provider templates, importer and a detailed email log.
 * Version:           3.3.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Stefan Bühler
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kistenstein-smtp-mailer
 */

defined( 'ABSPATH' ) || exit;

// The predecessor builds use the same function names. Never load both.
if ( defined( 'SBSM_VERSION' ) || function_exists( 'sbsm_settings' ) ) {
	return;
}

define( 'SBSM_VERSION', '3.3.1' );
define( 'SBSM_FILE', __FILE__ );
define( 'SBSM_DIR', __DIR__ );

require SBSM_DIR . '/includes/settings.php';
require SBSM_DIR . '/includes/importers.php';
require SBSM_DIR . '/includes/transport.php';
require SBSM_DIR . '/includes/api-mailers.php';
require SBSM_DIR . '/includes/oauth.php';
require SBSM_DIR . '/includes/api-services.php';
require SBSM_DIR . '/includes/alerts.php';
require SBSM_DIR . '/includes/log.php';
require SBSM_DIR . '/includes/connections.php';
require SBSM_DIR . '/includes/files.php';
require SBSM_DIR . '/includes/queue.php';
require SBSM_DIR . '/includes/actions.php';
require SBSM_DIR . '/includes/tracking.php';
require SBSM_DIR . '/includes/reports.php';
require SBSM_DIR . '/includes/core-emails.php';
require SBSM_DIR . '/includes/network.php';
require SBSM_DIR . '/includes/autodiscover.php';
require SBSM_DIR . '/includes/events.php';
require SBSM_DIR . '/includes/health.php';
require SBSM_DIR . '/includes/abilities.php';
if ( is_admin() ) {
	require SBSM_DIR . '/includes/preflight.php';
	require SBSM_DIR . '/includes/domain-check.php';
	require SBSM_DIR . '/includes/admin.php';
	require SBSM_DIR . '/includes/admin-pro.php';
	require SBSM_DIR . '/includes/views.php';
	require SBSM_DIR . '/includes/views-connect.php';
	require SBSM_DIR . '/includes/views-pro.php';
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require SBSM_DIR . '/includes/cli.php';
}

// Before sbsm_log_install() runs on "init", so the previous state is visible.
add_action( 'plugins_loaded', 'sbsm_upgrade' );
/** Existing installations keep their behaviour when a default changes. */
function sbsm_upgrade() {
	$seen = get_option( 'sbsm_version', false );
	if ( SBSM_VERSION === $seen ) {
		return;
	}
	if ( false === $seen ) {
		$stored = get_option( 'sbsm', false );
		// Versions before 3.2.0 recorded visitor details unless switched off.
		if ( false !== $stored || false !== get_option( 'sbsm_db_version', false ) ) {
			$stored = is_array( $stored ) ? $stored : array();
			if ( ! isset( $stored['log_client'] ) ) {
				$stored['log_client'] = true;
				update_option( 'sbsm', $stored );
			}
		}
	}
	update_option( 'sbsm_version', SBSM_VERSION );
}

register_activation_hook( __FILE__, 'sbsm_activate' );
function sbsm_activate() {
	// A new installation starts with the current defaults.
	if ( false === get_option( 'sbsm', false ) && false === get_option( 'sbsm_db_version', false ) ) {
		update_option( 'sbsm_version', SBSM_VERSION );
	}
	sbsm_log_install();

	// On first activation take over the settings of an existing mail plugin.
	if ( false !== get_option( 'sbsm', false ) ) {
		return;
	}
	foreach ( sbsm_available_importers() as $id => $importer ) {
		if ( ! $importer['active'] ) {
			continue;
		}
		$result = sbsm_import( $id );
		set_transient(
			'sbsm_import_notice',
			is_wp_error( $result ) ? $result->get_error_message() : 'ok:' . $importer['name'],
			HOUR_IN_SECONDS
		);
		break;
	}
}

register_deactivation_hook( __FILE__, 'sbsm_deactivate' );
function sbsm_deactivate() {
	foreach ( array( 'sbsm_cleanup', 'sbsm_queue_run', 'sbsm_weekly' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
}
