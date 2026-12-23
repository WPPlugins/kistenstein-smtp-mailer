<?php
/**
 * Menu, notices, assets and all actions that change data.
 * Everything is restricted to administrators.
 */

defined( 'ABSPATH' ) || exit;

/** Pages of the user interface: slug => title. */
function sbsm_pages() {
	return array(
		'sbsm'          => __( 'Dashboard', 'kistenstein-smtp-mailer' ),
		'sbsm-log'      => __( 'Email log', 'kistenstein-smtp-mailer' ),
		'sbsm-reports'  => __( 'Reports', 'kistenstein-smtp-mailer' ),
		'sbsm-connect'  => __( 'Connections', 'kistenstein-smtp-mailer' ),
		'sbsm-routing'  => __( 'Backup and routing', 'kistenstein-smtp-mailer' ),
		'sbsm-emails'   => __( 'WordPress emails', 'kistenstein-smtp-mailer' ),
		'sbsm-test'     => __( 'Test and tools', 'kistenstein-smtp-mailer' ),
		'sbsm-settings' => __( 'Settings', 'kistenstein-smtp-mailer' ),
		'sbsm-wizard'   => __( 'Setup assistant', 'kistenstein-smtp-mailer' ),
	);
}

/** Capability needed to open a page. */
function sbsm_page_capability( $page ) {
	return in_array( $page, array( 'sbsm', 'sbsm-log', 'sbsm-reports' ), true ) ? 'sbsm_view_log' : 'manage_options';
}

function sbsm_url( $page = 'sbsm', array $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
}

add_action( 'admin_menu', 'sbsm_menu' );
function sbsm_menu() {
	global $wpdb;
	$failed = 0;
	if ( current_user_can( 'sbsm_view_log' ) ) {
		$table  = sbsm_log_table();
		$failed = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) ) // phpcs:ignore WordPress.DB
		);
	}
	// Counter: failed messages of the last seven days.
	$badge = $failed ? ' <span class="awaiting-mod">' . (int) $failed . '</span>' : '';

	add_menu_page( 'Kistenstein SMTP Mailer', 'Kistenstein Mail' . $badge, 'sbsm_view_log', 'sbsm', 'sbsm_render', 'dashicons-email-alt', 82 );
	foreach ( sbsm_pages() as $slug => $title ) {
		add_submenu_page( 'sbsm', 'Kistenstein SMTP Mailer: ' . $title, $title, sbsm_page_capability( $slug ), $slug, 'sbsm_render' );
	}
}

add_action( 'admin_enqueue_scripts', 'sbsm_assets' );
function sbsm_assets() {
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! array_key_exists( $page, sbsm_pages() ) ) {
		return;
	}
	wp_enqueue_style( 'sbsm-admin', plugins_url( 'assets/admin.css', SBSM_FILE ), array(), SBSM_VERSION );
	wp_enqueue_script( 'sbsm-admin', plugins_url( 'assets/admin.js', SBSM_FILE ), array(), SBSM_VERSION, true );
	if ( current_user_can( 'manage_options' ) ) {
		wp_localize_script(
			'sbsm-admin',
			'sbsmAdmin',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'sbsm_discover' ),
				'searching' => __( 'Searching for the server settings…', 'kistenstein-smtp-mailer' ),
				'error'     => __( 'The search failed. Enter the server by hand or choose a template.', 'kistenstein-smtp-mailer' ),
			)
		);
	}
}

add_filter( 'plugin_action_links_' . plugin_basename( SBSM_FILE ), 'sbsm_action_links' );
function sbsm_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( sbsm_url( 'sbsm-connect' ) ) . '">' . esc_html__( 'Settings', 'kistenstein-smtp-mailer' ) . '</a>' );
	return $links;
}

add_action( 'admin_notices', 'sbsm_notices' );
function sbsm_notices() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$screen  = get_current_screen();
	$on_page = $screen && false !== strpos( $screen->id, 'sbsm' );

	$import = get_transient( 'sbsm_import_notice' );
	if ( $import ) {
		delete_transient( 'sbsm_import_notice' );
		if ( 0 === strpos( $import, 'ok:' ) ) {
			/* translators: %s: name of the other mail plugin */
			sbsm_notice( 'success', sprintf( __( 'Kistenstein SMTP Mailer imported the settings of %s.', 'kistenstein-smtp-mailer' ), substr( $import, 3 ) ) );
		} else {
			sbsm_notice( 'warning', $import );
		}
	}

	$flash = get_transient( 'sbsm_flash_' . get_current_user_id() );
	if ( $flash && $on_page ) {
		delete_transient( 'sbsm_flash_' . get_current_user_id() );
		sbsm_notice( $flash[0], $flash[1] );
	}

	// On our own pages the header shows the state.
	if ( ! $on_page && ! sbsm_is_configured() && ! sbsm_is_passive() ) {
		sbsm_notice( 'error', __( 'Kistenstein SMTP Mailer is not set up completely. Emails leave the server without an authenticated connection.', 'kistenstein-smtp-mailer' ) );
	}
}

function sbsm_notice( $type, $text ) {
	printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
}

function sbsm_flash( $type, $text ) {
	set_transient( 'sbsm_flash_' . get_current_user_id(), array( $type, $text ), 60 );
}

/** Checks permission and nonce for all writing actions. */
function sbsm_guard( $nonce ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'kistenstein-smtp-mailer' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( $nonce );
}

function sbsm_back( $page, array $args = array() ) {
	wp_safe_redirect( sbsm_url( $page, $args ) );
	exit;
}

/*
 * Form values, unslashed and cleaned where they are read. Every handler that
 * uses these calls sbsm_guard() (permission and nonce) first.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by sbsm_guard().
function sbsm_post_text( $key ) {
	return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
}

function sbsm_post_key( $key ) {
	return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
}

function sbsm_post_flag( $key ) {
	return ! empty( $_POST[ $key ] );
}

/** Comma separated addresses; invalid ones are dropped. */
function sbsm_post_emails( $key ) {
	return implode( ', ', array_filter( array_map( 'sanitize_email', explode( ',', sbsm_post_text( $key ) ) ) ) );
}

/** An https address, empty if the input is not one. */
function sbsm_post_url( $key ) {
	$url = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? esc_url_raw( trim( wp_unslash( $_POST[ $key ] ) ), array( 'https' ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw() is the sanitiser.
	// An entry without a scheme is completed with https; anything else is refused.
	return 0 === stripos( $url, 'https://' ) ? $url : '';
}

/**
 * Passwords and keys may contain any character, so only slashes and null bytes
 * are removed. They are stored encrypted and never printed.
 */
function sbsm_post_secret( $key ) {
	return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? str_replace( "\0", '', (string) wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}
// phpcs:enable

add_action( 'admin_post_sbsm_connect', 'sbsm_handle_connect' );
function sbsm_handle_connect() {
	sbsm_guard( 'sbsm_connect' );
	$connection = sbsm_use_connection( sbsm_post_key( 'connection' ) );
	$s          = sbsm_settings();
	if ( '' !== $connection ) {
		$list = sbsm_connections();
		$name = sbsm_post_text( 'connection_name' );
		if ( $name ) {
			$list[ $connection ]['name'] = $name;
			update_option( 'sbsm_connections', $list );
		}
	}

	$mailer          = sbsm_post_key( 'mailer' );
	$s['mailer']     = array_key_exists( $mailer, sbsm_mailers() ) ? $mailer : 'smtp';
	$s['api_domain'] = sbsm_post_text( 'api_domain' );
	$s['api_region'] = isset( $_POST['api_region'][ $s['mailer'] ] ) ? sanitize_key( wp_unslash( $_POST['api_region'][ $s['mailer'] ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	$s['provider']   = sbsm_post_key( 'provider' );
	$s['host']       = sbsm_post_text( 'host' );
	$port            = (int) sbsm_post_text( 'port' );
	$s['port']       = min( 65535, max( 1, $port ? $port : 587 ) );
	$encryption      = sbsm_post_key( 'encryption' );
	$s['encryption'] = in_array( $encryption, array( 'tls', 'ssl', 'none' ), true ) ? $encryption : 'tls';
	$region          = sbsm_post_text( 'z_region' );
	$s['z_region']   = array_key_exists( $region, sbsm_zoho_regions() ) ? $region : 'eu';
	foreach ( array( 'user', 'ms_tenant', 'ms_client_id', 'g_client_id', 'o_client_id', 'z_client_id' ) as $field ) {
		$s[ $field ] = sbsm_post_text( $field );
	}
	$s['from_email'] = sanitize_email( sbsm_post_text( 'from_email' ) );
	$s['from_name']  = sbsm_post_text( 'from_name' );
	foreach ( array( 'autotls', 'auth', 'force_email', 'force_name', 'return_path' ) as $flag ) {
		$s[ $flag ] = sbsm_post_flag( $flag );
	}
	// Empty keeps the stored value.
	foreach ( array( 'pass', 'ms_client_secret', 'g_client_secret', 'o_client_secret', 'z_client_secret', 'api_key', 'api_secret' ) as $field ) {
		$value = sbsm_post_secret( $field );
		if ( '' !== $value ) {
			$s[ $field ] = sbsm_encrypt( $value );
		}
	}

	// Only the fields of the form, so other settings stay untouched.
	sbsm_save( array_intersect_key( $s, array_flip( sbsm_connection_fields() ) ) );
	if ( '' === $connection ) {
		delete_option( 'sbsm_test_ok' );
	}

	$signin    = sbsm_post_key( 'signin' );
	$providers = sbsm_oauth_providers();
	if ( isset( $providers[ $signin ] ) && '' !== $s[ $providers[ $signin ]['prefix'] . '_client_id' ] ) {
		wp_redirect( sbsm_oauth_start( $signin ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- sign-in page of the provider.
		exit;
	}

	// Login or key are checked right away, without sending a message.
	$check = sbsm_check_connection();
	set_transient( 'sbsm_check_' . get_current_user_id(), $check, 5 * MINUTE_IN_SECONDS );
	if ( 'bad' === $check['state'] ) {
		sbsm_event( 'check', $check['message'] );
	}
	$args = $connection ? array( 'connection' => $connection ) : array();
	// The assistant shows its progress itself and waits if the check failed.
	if ( sbsm_post_flag( 'wizard' ) ) {
		if ( 'bad' === $check['state'] ) {
			sbsm_back( 'sbsm-connect', array_merge( $args, array( 'wizard' => 1 ) ) );
		}
		sbsm_back( 'sbsm-wizard', array( 'step' => 'features' ) );
	}
	if ( 'good' === $check['state'] ) {
		sbsm_flash( 'success', __( 'Connection saved. Send a test email now.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-connect', $args );
}

add_action( 'admin_post_sbsm_disconnect', 'sbsm_handle_disconnect' );
function sbsm_handle_disconnect() {
	sbsm_guard( 'sbsm_disconnect' );
	$provider  = sanitize_key( wp_unslash( $_POST['provider'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$connection = sbsm_use_connection( sanitize_key( wp_unslash( $_POST['connection'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$providers  = sbsm_oauth_providers();
	if ( isset( $providers[ $provider ] ) ) {
		$prefix = $providers[ $provider ]['prefix'];
		sbsm_save( array( $prefix . '_refresh_token' => '', $prefix . '_email' => '' ) );
		sbsm_flash( 'success', __( 'Account disconnected.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-connect', $connection ? array( 'connection' => $connection ) : array() );
}

add_action( 'admin_post_sbsm_settings', 'sbsm_handle_settings' );
function sbsm_handle_settings() {
	sbsm_guard( 'sbsm_settings' );
	$s = array();
	foreach ( array( 'log_body', 'log_client', 'anonymize_ip', 'log_attachments', 'log_debug', 'track_opens', 'track_clicks', 'weekly_report', 'queue_enabled', 'pause_sending', 'delete_on_uninstall', 'admin_bar', 'abilities', 'autodiscovery' ) as $flag ) {
		$s[ $flag ] = sbsm_post_flag( $flag );
	}
	foreach ( array_merge( array( 'retention_days' ), array_keys( sbsm_limit_windows() ) ) as $number ) {
		$s[ $number ] = max( 0, (int) sbsm_post_text( $number ) );
	}
	$s['weekly_report_to'] = sbsm_post_emails( 'weekly_report_to' );
	$roles                 = isset( $_POST['log_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['log_roles'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	$s['log_roles']        = array_values( array_intersect( array_keys( wp_roles()->roles ), $roles ) );
	sbsm_save( $s );
	update_option( 'sbsm_consent_asked', 1, false );
	if ( ! $s['pause_sending'] && sbsm_queue_count() ) {
		sbsm_queue_schedule();
	}
	sbsm_flash( 'success', __( 'Settings saved.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-settings' );
}

add_action( 'admin_post_sbsm_features', 'sbsm_handle_features' );
function sbsm_handle_features() {
	sbsm_guard( 'sbsm_features' );
	$s = array();
	foreach ( array( 'log_body', 'log_attachments', 'track_opens', 'track_clicks', 'weekly_report' ) as $flag ) {
		$s[ $flag ] = sbsm_post_flag( $flag );
	}
	$s['alert_email'] = sbsm_post_emails( 'alert_email' );
	sbsm_save( $s );
	sbsm_back( 'sbsm-test', array( 'wizard' => 1 ) );
}

/** Answer to the question of the setup assistant. */
add_action( 'admin_post_sbsm_consent', 'sbsm_handle_consent' );
function sbsm_handle_consent() {
	sbsm_guard( 'sbsm_consent' );
	sbsm_save( array( 'autodiscovery' => '1' === sbsm_post_text( 'autodiscovery' ) ) );
	update_option( 'sbsm_consent_asked', 1, false );
	sbsm_back( 'sbsm-wizard' );
}

add_action( 'admin_post_sbsm_alerts', 'sbsm_handle_alerts' );
function sbsm_handle_alerts() {
	sbsm_guard( 'sbsm_alerts' );
	$s = sbsm_settings();

	$s['alert_email']       = sbsm_post_emails( 'alert_email' );
	$s['alert_twilio_sid']  = sbsm_post_text( 'alert_twilio_sid' );
	$s['alert_twilio_from'] = sbsm_post_text( 'alert_twilio_from' );
	$s['alert_twilio_to']   = sbsm_post_text( 'alert_twilio_to' );
	$interval               = (int) sbsm_post_text( 'alert_interval' );
	$s['alert_interval']    = $interval > 0 ? $interval : 15;
	// Webhook addresses are secrets: empty keeps the value, the checkbox removes it.
	foreach ( array( 'alert_slack', 'alert_teams', 'alert_discord', 'alert_webhook', 'alert_twilio_token' ) as $field ) {
		if ( ! empty( $_POST['remove'][ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$s[ $field ] = '';
			continue;
		}
		if ( ! sbsm_post_flag( $field ) ) {
			continue;
		}
		$value = 'alert_twilio_token' === $field ? sbsm_post_secret( $field ) : sbsm_post_url( $field );
		if ( '' === $value ) {
			sbsm_flash( 'error', __( 'Webhook addresses must start with https://', 'kistenstein-smtp-mailer' ) );
			sbsm_back( 'sbsm-settings' );
		}
		$s[ $field ] = sbsm_encrypt( $value );
	}
	sbsm_save( $s );

	if ( sbsm_post_flag( 'test_alert' ) ) {
		$results = sbsm_alert_send(
			array(
				'subject' => __( 'Test notification', 'kistenstein-smtp-mailer' ),
				'to'      => 'test@example.com',
				'error'   => __( 'This is only a test.', 'kistenstein-smtp-mailer' ),
			)
		);
		if ( ! $results ) {
			sbsm_flash( 'warning', __( 'No notification channel is set up yet.', 'kistenstein-smtp-mailer' ) );
		} else {
			$parts = array();
			foreach ( $results as $channel => $error ) {
				$parts[] = $channel . ': ' . ( '' === $error ? 'OK' : $error );
			}
			sbsm_flash( array_filter( $results ) ? 'error' : 'success', implode( ' · ', $parts ) );
		}
	} else {
		sbsm_flash( 'success', __( 'Settings saved.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-settings' );
}

add_action( 'admin_post_sbsm_test', 'sbsm_handle_test' );
function sbsm_handle_test() {
	sbsm_guard( 'sbsm_test' );
	$to = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification

	if ( ! is_email( $to ) ) {
		sbsm_flash( 'error', __( 'Please enter a valid recipient address.', 'kistenstein-smtp-mailer' ) );
		sbsm_back( 'sbsm-test' );
	}

	$connection = sbsm_use_connection( sanitize_key( wp_unslash( $_POST['connection'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$html       = ! empty( $_POST['html'] ); // phpcs:ignore WordPress.Security.NonceVerification
	$result     = sbsm_send_test( $to, $html );

	$result['to']         = $to;
	$result['html']       = $html;
	$result['connection'] = $connection;
	if ( ! $result['ok'] ) {
		// The check names the setting that is probably wrong.
		sbsm_use_connection( $connection );
		$result['check'] = sbsm_check_connection();
		sbsm_use_connection( '' );
	}
	if ( $result['ok'] && '' === $connection ) {
		update_option( 'sbsm_test_ok', time(), false );
	}
	set_transient( 'sbsm_test_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
	sbsm_back( 'sbsm-test' );
}

add_action( 'admin_post_sbsm_events_clear', 'sbsm_handle_events_clear' );
function sbsm_handle_events_clear() {
	sbsm_guard( 'sbsm_events_clear' );
	delete_option( 'sbsm_events' );
	sbsm_flash( 'success', __( 'Error log cleared.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-test', array( 'view' => 'events' ) );
}

add_action( 'admin_post_sbsm_import', 'sbsm_handle_import' );
function sbsm_handle_import() {
	sbsm_guard( 'sbsm_import' );
	$source = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_use_connection( sanitize_key( wp_unslash( $_POST['connection'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$result = sbsm_import( $source );
	if ( is_wp_error( $result ) ) {
		sbsm_flash( 'warning', $result->get_error_message() );
	} else {
		delete_option( 'sbsm_test_ok' );
		sbsm_flash( 'success', __( 'Settings imported. Send a test email now.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-connect' );
}

add_action( 'admin_post_sbsm_columns', 'sbsm_handle_columns' );
function sbsm_handle_columns() {
	// A personal view setting, so viewing the log is enough.
	if ( ! current_user_can( 'sbsm_view_log' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'kistenstein-smtp-mailer' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'sbsm_columns' );
	$chosen = array_map( 'sanitize_key', (array) wp_unslash( $_POST['columns'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$chosen = array_values( array_intersect( array_keys( sbsm_columns() ), $chosen ) );
	update_user_meta( get_current_user_id(), 'sbsm_columns', $chosen );
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : sbsm_url( 'sbsm-log' ) );
	exit;
}

add_action( 'admin_post_sbsm_delete', 'sbsm_handle_delete' );
function sbsm_handle_delete() {
	$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
	sbsm_guard( 'sbsm_delete_' . $id );
	sbsm_delete_entries( array( $id ) );
	sbsm_flash( 'success', __( 'Entry deleted.', 'kistenstein-smtp-mailer' ) );
	sbsm_back( 'sbsm-log' );
}

add_action( 'admin_post_sbsm_clear', 'sbsm_handle_clear' );
function sbsm_handle_clear() {
	sbsm_guard( 'sbsm_clear' );
	if ( ! empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		global $wpdb;
		$table = sbsm_log_table();
		sbsm_queue_clear();
		foreach ( $wpdb->get_col( "SELECT files FROM {$table} WHERE files <> ''" ) as $folder ) { // phpcs:ignore WordPress.DB
			sbsm_files_delete( $folder );
		}
		$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB
		sbsm_flash( 'success', __( 'Log cleared.', 'kistenstein-smtp-mailer' ) );
	}
	sbsm_back( 'sbsm-settings' );
}
