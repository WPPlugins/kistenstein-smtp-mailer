<?php
/**
 * Warning in the admin bar and the tests under Tools > Site Health.
 */

defined( 'ABSPATH' ) || exit;

/** Failed messages within a period, cached for the admin bar. */
function sbsm_failed_since( $seconds ) {
	global $wpdb;
	$table = sbsm_log_table();
	return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
		$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - $seconds ) ) // phpcs:ignore WordPress.DB
	);
}

/* ═══ ADMIN BAR ══════════════════════════════════════════════════════════════ */

/** Appears only if there is something to look at. */
add_action( 'admin_bar_menu', 'sbsm_admin_bar', 90 );
function sbsm_admin_bar( $bar ) {
	if ( ! sbsm_settings()['admin_bar'] || ! current_user_can( 'sbsm_view_log' ) ) {
		return;
	}
	$failed = get_transient( 'sbsm_recent_failures' );
	if ( false === $failed ) {
		$failed = sbsm_failed_since( DAY_IN_SECONDS );
		set_transient( 'sbsm_recent_failures', $failed, 5 * MINUTE_IN_SECONDS );
	}
	$unset = ! sbsm_is_passive() && ! sbsm_is_configured();
	if ( ! $failed && ! $unset ) {
		return;
	}
	/* translators: %d: number of failed emails */
	$title = $unset ? __( 'Email: not set up', 'kistenstein-smtp-mailer' ) : sprintf( __( 'Email: %d failed', 'kistenstein-smtp-mailer' ), $failed );
	$bar->add_node(
		array(
			'id'    => 'sbsm',
			'title' => '<span style="display:inline-block;padding:0 8px;border-radius:9px;background:#d63638;color:#fff;line-height:18px">' . esc_html( $title ) . '</span>',
			'href'  => admin_url( $unset && current_user_can( 'manage_options' ) ? 'admin.php?page=sbsm-connect' : 'admin.php?page=sbsm-log&status=failed' ),
		)
	);
	$links = array( 'failed' => array( __( 'Show failed emails', 'kistenstein-smtp-mailer' ), 'admin.php?page=sbsm-log&status=failed' ) );
	if ( current_user_can( 'manage_options' ) ) {
		$links['events']   = array( __( 'Error log', 'kistenstein-smtp-mailer' ), 'admin.php?page=sbsm-test&view=events' );
		$links['settings'] = array( __( 'Settings', 'kistenstein-smtp-mailer' ), 'admin.php?page=sbsm-settings' );
	}
	foreach ( $links as $id => $link ) {
		$bar->add_node( array( 'parent' => 'sbsm', 'id' => 'sbsm-' . $id, 'title' => esc_html( $link[0] ), 'href' => admin_url( $link[1] ) ) );
	}
}

/* ═══ SITE HEALTH ════════════════════════════════════════════════════════════ */

add_filter( 'site_status_tests', 'sbsm_health_tests' );
function sbsm_health_tests( $tests ) {
	$own = array(
		'sbsm_connection' => __( 'Email connection', 'kistenstein-smtp-mailer' ),
		'sbsm_failures'   => __( 'Failed emails', 'kistenstein-smtp-mailer' ),
		'sbsm_tables'     => __( 'Database tables of the email log', 'kistenstein-smtp-mailer' ),
		'sbsm_domain'     => __( 'DNS records of the sender domain', 'kistenstein-smtp-mailer' ),
	);
	foreach ( $own as $id => $label ) {
		$tests['direct'][ $id ] = array( 'label' => $label, 'test' => $id . '_test' );
	}
	return $tests;
}

/**
 * @param string $status good, recommended or critical.
 */
function sbsm_health_result( $id, $status, $label, $description, $page ) {
	return array(
		'test'        => $id,
		'status'      => $status,
		'label'       => $label,
		'badge'       => array( 'label' => 'Kistenstein SMTP Mailer', 'color' => 'blue' ),
		'description' => '<p>' . esc_html( $description ) . '</p>',
		'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html__( 'Open Kistenstein SMTP Mailer', 'kistenstein-smtp-mailer' ) . '</a></p>',
	);
}

function sbsm_connection_test() {
	if ( sbsm_is_passive() ) {
		/* translators: %s: names of other mail plugins */
		return sbsm_health_result( 'sbsm_connection', 'recommended', __( 'Another mail plugin handles the delivery', 'kistenstein-smtp-mailer' ), sprintf( __( '%s is still active and handles the delivery. Once your test email arrives, deactivate it under Plugins.', 'kistenstein-smtp-mailer' ), implode( ', ', sbsm_active_conflicts() ) ), 'sbsm' );
	}
	if ( ! sbsm_is_configured() ) {
		return sbsm_health_result( 'sbsm_connection', 'critical', __( 'The email connection is not set up', 'kistenstein-smtp-mailer' ), __( 'The connection settings are incomplete. Emails leave the server without an authenticated connection.', 'kistenstein-smtp-mailer' ), 'sbsm-connect' );
	}
	if ( 'default' === sbsm_settings()['mailer'] ) {
		return sbsm_health_result( 'sbsm_connection', 'recommended', __( 'Emails are sent without an authenticated connection', 'kistenstein-smtp-mailer' ), __( 'Choose a mail server or an email service, so your messages are less likely to end up as spam.', 'kistenstein-smtp-mailer' ), 'sbsm-connect' );
	}
	return sbsm_health_result( 'sbsm_connection', 'good', __( 'The email connection is set up', 'kistenstein-smtp-mailer' ), sbsm_connection_summary(), 'sbsm-test' );
}

function sbsm_failures_test() {
	$failed = sbsm_failed_since( WEEK_IN_SECONDS );
	/* translators: %d: number of failed emails */
	$label = $failed ? sprintf( __( 'Emails failed in the last seven days: %d', 'kistenstein-smtp-mailer' ), $failed ) : __( 'No failed emails in the last seven days', 'kistenstein-smtp-mailer' );
	return sbsm_health_result( 'sbsm_failures', $failed ? 'recommended' : 'good', $label, __( 'The email log shows every message and the answer of the server.', 'kistenstein-smtp-mailer' ), 'sbsm-log' );
}

function sbsm_tables_test() {
	global $wpdb;
	$missing = array();
	foreach ( array( sbsm_log_table(), sbsm_queue_table(), sbsm_files_table() ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB
			$missing[] = $table;
		}
	}
	if ( $missing ) {
		/* translators: %s: names of database tables */
		return sbsm_health_result( 'sbsm_tables', 'critical', __( 'Database tables of the email log are missing', 'kistenstein-smtp-mailer' ), sprintf( __( 'Missing: %s. Deactivate and activate the plugin to create them.', 'kistenstein-smtp-mailer' ), implode( ', ', $missing ) ), 'sbsm' );
	}
	return sbsm_health_result( 'sbsm_tables', 'good', __( 'The database tables of the email log exist', 'kistenstein-smtp-mailer' ), __( 'Messages can be recorded.', 'kistenstein-smtp-mailer' ), 'sbsm-log' );
}

/** SPF and DMARC only; the full check on the tools page also searches DKIM keys. */
function sbsm_domain_test() {
	require_once SBSM_DIR . '/includes/domain-check.php';
	$from   = (string) sbsm_settings()['from_email'];
	$domain = $from ? substr( strrchr( $from, '@' ), 1 ) : '';
	if ( ! $domain ) {
		return sbsm_health_result( 'sbsm_domain', 'recommended', __( 'No sender address is set', 'kistenstein-smtp-mailer' ), __( 'Set a sender address to check the DNS records of its domain.', 'kistenstein-smtp-mailer' ), 'sbsm-connect' );
	}
	$missing = array();
	if ( ! preg_grep( '/^v=spf1(\s|$)/i', sbsm_txt_records( $domain ) ) ) {
		$missing[] = 'SPF';
	}
	if ( ! preg_grep( '/^v=DMARC1/i', sbsm_txt_records( '_dmarc.' . $domain ) ) ) {
		$missing[] = 'DMARC';
	}
	if ( $missing ) {
		/* translators: 1: domain, 2: names of DNS records */
		return sbsm_health_result( 'sbsm_domain', 'recommended', __( 'DNS records of the sender domain are missing', 'kistenstein-smtp-mailer' ), sprintf( __( '%1$s has no record for: %2$s', 'kistenstein-smtp-mailer' ), $domain, implode( ', ', $missing ) ), 'sbsm-test' );
	}
	/* translators: %s: domain */
	return sbsm_health_result( 'sbsm_domain', 'good', __( 'The sender domain has SPF and DMARC records', 'kistenstein-smtp-mailer' ), sprintf( __( 'Checked domain: %s', 'kistenstein-smtp-mailer' ), $domain ), 'sbsm-test' );
}

/** Details for support requests. Never contains secrets or addresses. */
add_filter( 'debug_information', 'sbsm_health_info' );
function sbsm_health_info( $info ) {
	$s      = sbsm_settings();
	$fields = array(
		__( 'Version', 'kistenstein-smtp-mailer' )                  => SBSM_VERSION,
		__( 'Connection', 'kistenstein-smtp-mailer' )               => sbsm_connection_summary(),
		__( 'Additional connections', 'kistenstein-smtp-mailer' )   => count( sbsm_connections() ),
		__( 'Routing rules', 'kistenstein-smtp-mailer' )            => count( sbsm_routing_rules() ),
		__( 'Queue', 'kistenstein-smtp-mailer' )                    => sbsm_queue_count(),
		__( 'Paused', 'kistenstein-smtp-mailer' )                   => $s['pause_sending'] ? __( 'Yes', 'kistenstein-smtp-mailer' ) : __( 'No', 'kistenstein-smtp-mailer' ),
		__( 'Other active mail plugins', 'kistenstein-smtp-mailer' ) => implode( ', ', sbsm_active_conflicts() ),
	);
	$info['kistenstein-smtp-mailer'] = array( 'label' => 'Kistenstein SMTP Mailer', 'fields' => array() );
	$i                          = 0;
	foreach ( $fields as $label => $value ) {
		$info['kistenstein-smtp-mailer']['fields'][ 'sbsm_' . $i++ ] = array( 'label' => $label, 'value' => (string) $value );
	}
	return $info;
}
