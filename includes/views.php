<?php
/**
 * Output: page frame, dashboard, email log and message details.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_statuses() {
	return array(
		'sent'        => __( 'Sent', 'kistenstein-smtp-mailer' ),
		'failed'      => __( 'Failed', 'kistenstein-smtp-mailer' ),
		'queued'      => __( 'Queued', 'kistenstein-smtp-mailer' ),
		'blocked'     => __( 'Not sent', 'kistenstein-smtp-mailer' ),
		'intercepted' => __( 'Intercepted', 'kistenstein-smtp-mailer' ),
		'unknown'     => __( 'Unknown', 'kistenstein-smtp-mailer' ),
	);
}

function sbsm_badge( $status ) {
	$labels = sbsm_statuses();
	$status = isset( $labels[ $status ] ) ? $status : 'unknown';
	return sprintf( '<span class="sbsm-badge is-%s">%s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ) );
}

function sbsm_source_label( $type, $name ) {
	$types = array(
		'Theme'   => __( 'Theme', 'kistenstein-smtp-mailer' ),
		'Other'   => __( 'Other', 'kistenstein-smtp-mailer' ),
		'Unknown' => __( 'Unknown', 'kistenstein-smtp-mailer' ),
	);
	if ( 'Unknown' === $name ) {
		return $types['Unknown'];
	}
	return $type === $name ? $name : ( $types[ $type ] ?? $type ) . ': ' . $name;
}

function sbsm_context_label( $context ) {
	$labels = array(
		'Admin'    => __( 'Admin area', 'kistenstein-smtp-mailer' ),
		'Frontend' => __( 'Website', 'kistenstein-smtp-mailer' ),
	);
	return $labels[ $context ] ?? $context;
}

function sbsm_datetime( $gmt, $seconds = false ) {
	return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ( $seconds ? ' H:i:s' : ' H:i' ) );
}

function sbsm_time( $gmt ) {
	$ts = strtotime( $gmt . ' UTC' );
	if ( time() - $ts < DAY_IN_SECONDS ) {
		/* translators: %s: time span such as "5 minutes" */
		$ago = sprintf( __( '%s ago', 'kistenstein-smtp-mailer' ), human_time_diff( $ts, time() ) );
		return sprintf( '<span title="%s">%s</span>', esc_attr( sbsm_datetime( $gmt ) ), esc_html( $ago ) );
	}
	return '<span>' . esc_html( sbsm_datetime( $gmt ) ) . '</span>';
}

/** Frame shared by all pages. */
function sbsm_render() {
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'sbsm'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! current_user_can( sbsm_page_capability( $page ) ) ) {
		return;
	}
	$conflicts = sbsm_active_conflicts();

	if ( $conflicts ) {
		$state = array(
			'warn',
			__( 'Logging only', 'kistenstein-smtp-mailer' ),
			/* translators: %s: names of other mail plugins */
			sprintf( __( '%s is still active and handles the delivery. Once your test email arrives, deactivate it under Plugins.', 'kistenstein-smtp-mailer' ), implode( ', ', $conflicts ) ),
		);
	} elseif ( ! sbsm_is_configured() ) {
		$state = array( 'bad', __( 'Not set up', 'kistenstein-smtp-mailer' ), __( 'The connection settings are incomplete. Emails leave the server without an authenticated connection.', 'kistenstein-smtp-mailer' ) );
	} else {
		$state = array( 'good', __( 'Active', 'kistenstein-smtp-mailer' ), '' );
	}

	echo '<div class="wrap sbsm">';
	echo '<header class="sbsm-head"><span class="sbsm-logo dashicons dashicons-email-alt" aria-hidden="true"></span>';
	echo '<div><h1>Kistenstein SMTP Mailer</h1><p>' . esc_html( sbsm_connection_summary() ) . '</p></div>';
	echo '<span class="sbsm-state is-' . esc_attr( $state[0] ) . '">' . esc_html( $state[1] ) . '</span></header>';

	echo '<nav class="sbsm-tabs" aria-label="Kistenstein SMTP Mailer">';
	foreach ( sbsm_pages() as $slug => $title ) {
		// The assistant is reached through the menu and the checklist.
		if ( current_user_can( sbsm_page_capability( $slug ) ) && ( 'sbsm-wizard' !== $slug || $slug === $page ) ) {
			printf( '<a href="%s"%s>%s</a>', esc_url( sbsm_url( $slug ) ), $slug === $page ? ' class="is-current" aria-current="page"' : '', esc_html( $title ) );
		}
	}
	echo '</nav><hr class="wp-header-end">';
	if ( sbsm_settings()['pause_sending'] ) {
		echo '<div class="sbsm-callout is-bad"><strong>' . esc_html__( 'Sending is paused.', 'kistenstein-smtp-mailer' ) . '</strong> ' . esc_html__( 'No emails leave this site.', 'kistenstein-smtp-mailer' ) . '</div>';
	}

	if ( $state[2] ) {
		echo '<div class="sbsm-callout is-' . esc_attr( $state[0] ) . '">' . esc_html( $state[2] );
		if ( $conflicts ) {
			echo ' <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to Plugins', 'kistenstein-smtp-mailer' ) . '</a>';
		}
		echo '</div>';
	}

	switch ( $page ) {
		case 'sbsm-log':
			$id = isset( $_GET['mail'] ) ? absint( $_GET['mail'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id ? sbsm_view_detail( $id ) : sbsm_view_log();
			break;
		case 'sbsm-connect':
			sbsm_view_connect();
			break;
		case 'sbsm-reports':
			sbsm_view_reports();
			break;
		case 'sbsm-routing':
			sbsm_view_routing();
			break;
		case 'sbsm-emails':
			sbsm_view_emails();
			break;
		case 'sbsm-wizard':
			sbsm_view_wizard();
			break;
		case 'sbsm-test':
			sbsm_view_test();
			break;
		case 'sbsm-settings':
			sbsm_view_settings();
			break;
		default:
			sbsm_view_overview();
	}
	echo '</div>';
}

/* ═══ DASHBOARD ══════════════════════════════════════════════════════════════ */

/** Guided setup, shown until everything is done. */
function sbsm_view_checklist() {
	$steps = array(
		array( sbsm_is_configured(), __( 'Set up the connection', 'kistenstein-smtp-mailer' ), __( 'Choose your provider and enter the credentials, or import them.', 'kistenstein-smtp-mailer' ), sbsm_url( 'sbsm-wizard' ) ),
		array( (bool) get_option( 'sbsm_test_ok' ), __( 'Send a test email', 'kistenstein-smtp-mailer' ), __( 'Check that the message arrives.', 'kistenstein-smtp-mailer' ), sbsm_url( 'sbsm-test' ) ),
		array( ! sbsm_is_passive(), __( 'Switch over', 'kistenstein-smtp-mailer' ), __( 'Deactivate other mail plugins so this plugin handles the delivery.', 'kistenstein-smtp-mailer' ), admin_url( 'plugins.php' ) ),
	);
	// The test step is only required while setting up.
	if ( $steps[0][0] && $steps[2][0] && ( $steps[1][0] || get_option( 'sbsm_setup_done' ) ) ) {
		update_option( 'sbsm_setup_done', 1, false );
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Get started', 'kistenstein-smtp-mailer' ) . '</h2></div><ol class="sbsm-steps">';
	foreach ( $steps as $i => $step ) {
		printf(
			'<li class="%s"><b aria-hidden="true">%s</b><div><a href="%s">%s</a><span class="sbsm-muted">%s</span></div></li>',
			$step[0] ? 'is-done' : '',
			$step[0] ? '&#10003;' : (int) ( $i + 1 ),
			esc_url( $step[3] ),
			esc_html( $step[1] ),
			esc_html( $step[2] )
		);
	}
	echo '</ol></section>';
}

function sbsm_view_overview() {
	global $wpdb;
	$table = sbsm_log_table();
	$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

	sbsm_view_checklist();

	$counts = array_fill_keys( array_keys( sbsm_statuses() ), 0 );
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE created_at > %s GROUP BY status", $since ) ) as $r ) { // phpcs:ignore WordPress.DB
		$counts[ $r->status ] = (int) $r->n;
	}
	$sent = $counts['sent'];
	$bad  = $counts['failed'];
	$rate = $sent + $bad ? round( 100 * $sent / ( $sent + $bad ) ) . ' %' : '–';

	$days  = sbsm_report_days( 14 );
	$today = end( $days );

	$cards = array(
		/* translators: %d: number of failed emails */
		array( __( 'Sent today', 'kistenstein-smtp-mailer' ), $today['sent'], $today['failed'] ? sprintf( __( '%d failed', 'kistenstein-smtp-mailer' ), $today['failed'] ) : __( 'no errors', 'kistenstein-smtp-mailer' ), '' ),
		/* translators: %d: number of intercepted emails */
		array( __( 'Sent in 30 days', 'kistenstein-smtp-mailer' ), $sent, $counts['intercepted'] ? sprintf( __( '%d intercepted', 'kistenstein-smtp-mailer' ), $counts['intercepted'] ) : __( 'accepted by the server', 'kistenstein-smtp-mailer' ), 'good' ),
		array( __( 'Failed in 30 days', 'kistenstein-smtp-mailer' ), $bad, $bad ? __( 'view in the log', 'kistenstein-smtp-mailer' ) : __( 'all good', 'kistenstein-smtp-mailer' ), $bad ? 'bad' : '' ),
		array( __( 'Success rate', 'kistenstein-smtp-mailer' ), $rate, __( 'sent compared with failed', 'kistenstein-smtp-mailer' ), '' ),
	);
	if ( $bad ) {
		$cards[2][4] = sbsm_url( 'sbsm-log', array( 'status' => 'failed' ) );
	}
	sbsm_kpis( $cards );
	sbsm_chart( $days, __( 'Last 14 days', 'kistenstein-smtp-mailer' ) );

	$rows    = $wpdb->get_results( "SELECT id, created_at, status, to_addr, subject, source_type, source_name FROM {$table} ORDER BY id DESC LIMIT 6" ); // phpcs:ignore WordPress.DB
	$sources = $wpdb->get_results( $wpdb->prepare( "SELECT source_type, source_name, COUNT(*) AS n FROM {$table} WHERE created_at > %s GROUP BY source_type, source_name ORDER BY n DESC LIMIT 6", $since ) ); // phpcs:ignore WordPress.DB

	echo '<div class="sbsm-grid"><section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Latest messages', 'kistenstein-smtp-mailer' ) . '</h2><a href="' . esc_url( sbsm_url( 'sbsm-log' ) ) . '">' . esc_html__( 'Full log', 'kistenstein-smtp-mailer' ) . '</a></div>';
	if ( ! $rows ) {
		echo '<p class="sbsm-empty">' . esc_html__( 'Nothing sent yet.', 'kistenstein-smtp-mailer' ) . '</p>';
	} else {
		echo '<ul class="sbsm-list">';
		foreach ( $rows as $r ) {
			echo '<li>' . sbsm_badge( $r->status ) . '<div><a href="' . esc_url( sbsm_url( 'sbsm-log', array( 'mail' => (int) $r->id ) ) ) . '">' . esc_html( '' !== $r->subject ? $r->subject : __( '(no subject)', 'kistenstein-smtp-mailer' ) ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<span class="sbsm-muted">' . esc_html( $r->to_addr . ' · ' . sbsm_source_label( $r->source_type, $r->source_name ) ) . '</span></div>';
			echo '<time class="sbsm-muted">' . sbsm_time( $r->created_at ) . '</time></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</ul>';
	}
	echo '</section><section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Who sends', 'kistenstein-smtp-mailer' ) . '</h2><span class="sbsm-muted">' . esc_html__( '30 days', 'kistenstein-smtp-mailer' ) . '</span></div>';
	if ( ! $sources ) {
		echo '<p class="sbsm-empty">' . esc_html__( 'No data yet.', 'kistenstein-smtp-mailer' ) . '</p>';
	} else {
		$top = (int) $sources[0]->n;
		echo '<ul class="sbsm-sources">';
		foreach ( $sources as $r ) {
			printf(
				'<li><a href="%s"><span>%s</span><b>%d</b></a><i style="width:%s%%"></i></li>',
				esc_url( sbsm_url( 'sbsm-log', array( 'source' => rawurlencode( $r->source_name ) ) ) ),
				esc_html( sbsm_source_label( $r->source_type, $r->source_name ) ),
				(int) $r->n,
				esc_attr( round( 100 * $r->n / max( 1, $top ), 2 ) )
			);
		}
		echo '</ul>';
	}
	echo '</section></div>';
}

/* ═══ EMAIL LOG ══════════════════════════════════════════════════════════════ */

/** All columns of the log table: key => label. */
function sbsm_columns() {
	return array(
		'status'       => __( 'Status', 'kistenstein-smtp-mailer' ),
		'message'      => __( 'Message', 'kistenstein-smtp-mailer' ),
		'source'       => __( 'Triggered by', 'kistenstein-smtp-mailer' ),
		'ip'           => __( 'IP address', 'kistenstein-smtp-mailer' ),
		'ip_forwarded' => __( 'Client IP (proxy)', 'kistenstein-smtp-mailer' ),
		'user_agent'   => __( 'User agent', 'kistenstein-smtp-mailer' ),
		'user_login'   => __( 'User', 'kistenstein-smtp-mailer' ),
		'context'      => __( 'Request type', 'kistenstein-smtp-mailer' ),
		'method'       => __( 'Method', 'kistenstein-smtp-mailer' ),
		'request'      => __( 'Address', 'kistenstein-smtp-mailer' ),
		'referer'      => __( 'Referrer', 'kistenstein-smtp-mailer' ),
		'from_addr'    => __( 'From', 'kistenstein-smtp-mailer' ),
		'cc'           => 'Cc',
		'bcc'          => 'Bcc',
		'reply_to'     => __( 'Reply to', 'kistenstein-smtp-mailer' ),
		'attachments'  => __( 'Attachments', 'kistenstein-smtp-mailer' ),
		'size'         => __( 'Size', 'kistenstein-smtp-mailer' ),
		'opens'        => __( 'Opened', 'kistenstein-smtp-mailer' ),
		'clicks'       => __( 'Clicked', 'kistenstein-smtp-mailer' ),
		'content_type' => __( 'Format', 'kistenstein-smtp-mailer' ),
		'transport'    => __( 'Route', 'kistenstein-smtp-mailer' ),
		'response'     => __( 'Server response', 'kistenstein-smtp-mailer' ),
		'source_func'  => __( 'Function', 'kistenstein-smtp-mailer' ),
		'source_file'  => __( 'File', 'kistenstein-smtp-mailer' ),
		'id'           => 'ID',
		'created_at'   => __( 'Time', 'kistenstein-smtp-mailer' ),
	);
}

/** Columns chosen by the current user. */
function sbsm_visible_columns() {
	$chosen = get_user_meta( get_current_user_id(), 'sbsm_columns', true );
	if ( ! is_array( $chosen ) || ! $chosen ) {
		$chosen = array( 'status', 'message', 'source', 'created_at' );
	}
	$chosen[] = 'message'; // Needed to open an entry.
	return array_values( array_intersect( array_keys( sbsm_columns() ), $chosen ) );
}

function sbsm_cell( $column, $r ) {
	switch ( $column ) {
		case 'status':
			return sbsm_badge( $r->status );
		case 'message':
			$html  = '<a class="sbsm-subject" href="' . esc_url( sbsm_url( 'sbsm-log', array( 'mail' => (int) $r->id ) ) ) . '">' . esc_html( '' !== $r->subject ? $r->subject : __( '(no subject)', 'kistenstein-smtp-mailer' ) ) . '</a>';
			$html .= '<span class="sbsm-muted">' . esc_html( $r->to_addr ) . '</span>';
			if ( $r->error ) {
				$html .= '<span class="sbsm-error">' . esc_html( wp_html_excerpt( $r->error, 140, '…' ) ) . '</span>';
			}
			return $html;
		case 'source':
			return '<span class="sbsm-source">' . esc_html( sbsm_source_label( $r->source_type, $r->source_name ) ) . '</span><span class="sbsm-muted">' . esc_html( $r->source_func ) . '</span>';
		case 'created_at':
			return sbsm_time( $r->created_at );
		case 'context':
			return esc_html( sbsm_context_label( $r->context ) );
		case 'size':
			return esc_html( $r->size ? size_format( $r->size ) : '' );
		default:
			return '<span class="sbsm-cell-' . esc_attr( $column ) . '">' . esc_html( $r->$column ?? '' ) . '</span>';
	}
}

function sbsm_view_log() {
	global $wpdb;
	$table = sbsm_log_table();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, cleaned by sbsm_log_where().
	list( $base_sql, $params, $filter ) = sbsm_log_where( $_GET );
	$status = $filter['status'];
	$source = $filter['source'];
	$search = $filter['s'];
	$from   = $filter['from'];
	$to     = $filter['to'];
	$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$admin  = current_user_can( 'manage_options' );

	$count_sql = "SELECT status, COUNT(*) AS n FROM {$table} WHERE {$base_sql} GROUP BY status";
	$counts    = array();
	foreach ( $wpdb->get_results( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql ) as $r ) { // phpcs:ignore WordPress.DB
		$counts[ $r->status ] = (int) $r->n;
	}
	$all   = array_sum( $counts );
	$total = $status ? ( $counts[ $status ] ?? 0 ) : $all;

	if ( $status ) {
		$base_sql .= ' AND status = %s';
		$params[]  = $status;
	}
	$per  = 25;
	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
		$wpdb->prepare(
			"SELECT id, created_at, status, to_addr, cc, bcc, from_addr, reply_to, subject, content_type, attachments, source_type, source_name, source_file, source_func, context, request, user_login, transport, response, error, ip, ip_forwarded, user_agent, referer, method, size, opens, clicks FROM {$table} WHERE {$base_sql} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB
			array_merge( $params, array( $per, ( $paged - 1 ) * $per ) )
		)
	);
	$sources = $wpdb->get_col( "SELECT DISTINCT source_name FROM {$table} ORDER BY source_name" ); // phpcs:ignore WordPress.DB

	$keep = array_filter( array( 'source' => $source, 's' => $search, 'from' => $from, 'to' => $to ) );

	echo '<div class="sbsm-chips">';
	foreach ( array_merge( array( '' => __( 'All', 'kistenstein-smtp-mailer' ) ), sbsm_statuses() ) as $value => $label ) {
		$args = array_map( 'rawurlencode', array_filter( array_merge( $keep, array( 'status' => $value ) ) ) );
		printf(
			'<a href="%s"%s>%s <b>%d</b></a>',
			esc_url( sbsm_url( 'sbsm-log', $args ) ),
			$value === $status ? ' class="is-current"' : '',
			esc_html( $label ),
			(int) ( '' === $value ? $all : ( $counts[ $value ] ?? 0 ) )
		);
	}
	echo '</div>';

	echo '<form method="get" class="sbsm-card sbsm-filter"><input type="hidden" name="page" value="sbsm-log"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
	printf( '<label class="is-wide">%s<input type="search" name="s" value="%s" placeholder="%s"></label>', esc_html__( 'Search', 'kistenstein-smtp-mailer' ), esc_attr( $search ), esc_attr__( 'Recipient, subject, IP, user agent', 'kistenstein-smtp-mailer' ) );
	echo '<label>' . esc_html__( 'Source', 'kistenstein-smtp-mailer' ) . '<select name="source"><option value="">' . esc_html__( 'All sources', 'kistenstein-smtp-mailer' ) . '</option>';
	foreach ( $sources as $name ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $name ), selected( $source, $name, false ), esc_html( $name ) );
	}
	echo '</select></label>';
	printf( '<label>%s<input type="date" name="from" value="%s"></label>', esc_html__( 'From date', 'kistenstein-smtp-mailer' ), esc_attr( $from ) );
	printf( '<label>%s<input type="date" name="to" value="%s"></label>', esc_html__( 'To date', 'kistenstein-smtp-mailer' ), esc_attr( $to ) );
	echo '<button type="submit" class="button button-primary">' . esc_html__( 'Filter', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<a class="button" href="' . esc_url( sbsm_url( 'sbsm-log' ) ) . '">' . esc_html__( 'Reset', 'kistenstein-smtp-mailer' ) . '</a></form>';

	$columns = sbsm_visible_columns();
	$labels  = sbsm_columns();

	echo '<details class="sbsm-columns"><summary class="button">' . esc_html__( 'Columns', 'kistenstein-smtp-mailer' ) . '</summary>';
	echo '<form method="post" class="sbsm-card" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_columns">';
	wp_nonce_field( 'sbsm_columns' );
	echo '<div class="sbsm-column-list">';
	foreach ( $labels as $key => $label ) {
		printf(
			'<label><input type="checkbox" name="columns[]" value="%s"%s%s> %s</label>',
			esc_attr( $key ),
			checked( in_array( $key, $columns, true ), true, false ),
			disabled( 'message' === $key, true, false ),
			esc_html( $label )
		);
	}
	echo '</div><button type="submit" class="button button-primary">' . esc_html__( 'Apply', 'kistenstein-smtp-mailer' ) . '</button></form></details>';

	if ( $admin ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_bulk">';
		wp_nonce_field( 'sbsm_bulk' );
	}
	echo '<section class="sbsm-card is-flush"><table class="sbsm-table"><thead><tr>';
	if ( $admin ) {
		echo '<th class="sbsm-check"><input type="checkbox" data-sbsm-all aria-label="' . esc_attr__( 'Select all', 'kistenstein-smtp-mailer' ) . '"></th>';
	}
	foreach ( $columns as $column ) {
		echo '<th>' . esc_html( $labels[ $column ] ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="' . ( count( $columns ) + 1 ) . '" class="sbsm-empty">' . esc_html__( 'No entries.', 'kistenstein-smtp-mailer' ) . '</td></tr>';
	}
	foreach ( $rows as $r ) {
		echo '<tr>';
		if ( $admin ) {
			echo '<td class="sbsm-check"><input type="checkbox" name="ids[]" value="' . (int) $r->id . '" aria-label="' . esc_attr( $r->subject ) . '"></td>';
		}
		foreach ( $columns as $column ) {
			echo '<td class="sbsm-col-' . esc_attr( $column ) . '" data-label="' . esc_attr( $labels[ $column ] ) . '">' . sbsm_cell( $column, $r ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tr>';
	}
	echo '</tbody></table></section>';
	if ( $admin ) {
		echo '<div class="sbsm-inline sbsm-bulk"><select name="bulk" aria-label="' . esc_attr__( 'Action for selected entries', 'kistenstein-smtp-mailer' ) . '"><option value="">' . esc_html__( 'Action for selected entries', 'kistenstein-smtp-mailer' ) . '</option><option value="resend">' . esc_html__( 'Send again', 'kistenstein-smtp-mailer' ) . '</option><option value="delete">' . esc_html__( 'Delete', 'kistenstein-smtp-mailer' ) . '</option></select><button type="submit" class="button">' . esc_html__( 'Apply', 'kistenstein-smtp-mailer' ) . '</button>';
		$export = array_map( 'rawurlencode', array_filter( $filter ) );
		foreach ( array( 'csv' => 'CSV', 'xlsx' => 'Excel' ) as $format => $name ) {
			/* translators: %s: file format */
			echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'sbsm_export', 'format' => $format ), $export ), admin_url( 'admin-post.php' ) ), 'sbsm_export' ) ) . '">' . esc_html( sprintf( __( 'Export %s', 'kistenstein-smtp-mailer' ), $name ) ) . '</a>';
		}
		echo '</div></form>';
	}

	$links = paginate_links(
		array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $paged,
			'total'     => (int) ceil( $total / $per ),
			'prev_text' => '&larr;',
			'next_text' => '&rarr;',
		)
	);
	if ( $links ) {
		echo '<div class="sbsm-pages">' . wp_kses_post( $links ) . '</div>';
	}
	echo '<p class="sbsm-muted">' . esc_html__( '"Sent" means accepted by the mail server. It does not prove that the message arrived.', 'kistenstein-smtp-mailer' ) . '</p>';
}

function sbsm_facts( array $fields ) {
	echo '<dl class="sbsm-facts">';
	foreach ( $fields as $label => $value ) {
		if ( '' !== trim( (string) $value ) ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
	}
	echo '</dl>';
}

function sbsm_view_detail( $id ) {
	global $wpdb;
	$table = sbsm_log_table();
	$r     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
	$l     = sbsm_columns();

	echo '<div class="sbsm-toolbar"><a class="button" href="' . esc_url( sbsm_url( 'sbsm-log' ) ) . '">&larr; ' . esc_html__( 'Back to the log', 'kistenstein-smtp-mailer' ) . '</a>';
	if ( ! $r ) {
		echo '</div><p class="sbsm-empty">' . esc_html__( 'Entry not found.', 'kistenstein-smtp-mailer' ) . '</p>';
		return;
	}
	echo '<button type="button" class="button" data-sbsm-print>' . esc_html__( 'Print', 'kistenstein-smtp-mailer' ) . '</button></div>';
	if ( current_user_can( 'manage_options' ) ) {
		sbsm_view_detail_actions( $r );
	}

	echo '<div class="sbsm-title">' . sbsm_badge( $r->status ) . '<h2>' . esc_html( '' !== $r->subject ? $r->subject : __( '(no subject)', 'kistenstein-smtp-mailer' ) ) . '</h2><span class="sbsm-muted">' . esc_html( sbsm_datetime( $r->created_at, true ) ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	if ( $r->error ) {
		echo '<div class="sbsm-callout is-bad">' . esc_html( $r->error ) . '</div>';
	}

	echo '<div class="sbsm-grid is-detail"><section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html( $l['message'] ) . '</h2><span class="sbsm-muted">' . esc_html( $r->content_type ) . '</span></div>';
	sbsm_facts(
		array(
			$l['from_addr']              => $r->from_addr,
			__( 'To', 'kistenstein-smtp-mailer' ) => $r->to_addr,
			'Cc'                         => $r->cc,
			'Bcc'                        => $r->bcc,
			$l['reply_to']               => $r->reply_to,
			$l['attachments']            => $r->attachments,
			$l['size']                   => $r->size ? size_format( $r->size ) : '',
		)
	);
	if ( '' === $r->body ) {
		echo '<p class="sbsm-empty">' . esc_html__( 'No content stored.', 'kistenstein-smtp-mailer' ) . '</p>';
	} elseif ( false !== stripos( $r->content_type, 'html' ) ) {
		// Isolated: no scripts and nothing loaded from other servers.
		$doc = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">' . $r->body;
		echo '<iframe class="sbsm-body" title="' . esc_attr__( 'Message content', 'kistenstein-smtp-mailer' ) . '" sandbox="" srcdoc="' . esc_attr( $doc ) . '"></iframe>';
	} else {
		echo '<pre class="sbsm-body">' . esc_html( $r->body ) . '</pre>';
	}
	echo '<p class="sbsm-muted">' . esc_html__( 'One-time links and passwords are removed before saving.', 'kistenstein-smtp-mailer' ) . '</p></section><div>';

	echo '<section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Origin', 'kistenstein-smtp-mailer' ) . '</h2></div>';
	sbsm_facts(
		array(
			$l['source']                       => sbsm_source_label( $r->source_type, $r->source_name ),
			$l['source_func']                  => $r->source_func,
			$l['source_file']                  => $r->source_file,
			$l['context']                      => sbsm_context_label( $r->context ),
			$l['request']                      => trim( $r->method . ' ' . $r->request ),
			__( 'Hooks', 'kistenstein-smtp-mailer' ) => $r->hooks,
		)
	);
	if ( $r->trace ) {
		echo '<details><summary>' . esc_html__( 'Show call chain', 'kistenstein-smtp-mailer' ) . '</summary><pre class="sbsm-code">' . esc_html( $r->trace ) . '</pre></details>';
	}
	echo '</section>';

	if ( $r->ip || $r->ip_forwarded || $r->user_agent || $r->referer || $r->user_login ) {
		echo '<section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Visitor', 'kistenstein-smtp-mailer' ) . '</h2></div>';
		sbsm_facts(
			array(
				$l['user_login']   => $r->user_login,
				$l['ip']           => $r->ip,
				$l['ip_forwarded'] => $r->ip_forwarded,
				$l['user_agent']   => $r->user_agent,
				$l['referer']      => $r->referer,
			)
		);
		echo '</section>';
	}

	echo '<section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html__( 'Delivery', 'kistenstein-smtp-mailer' ) . '</h2></div>';
	sbsm_facts(
		array(
			$l['transport'] => $r->transport,
			$l['response']  => $r->response,
			$l['opens']     => $r->opens ? $r->opens : '',
			$l['clicks']    => $r->clicks ? $r->clicks : '',
		)
	);
	if ( $r->debug ) {
		echo '<details><summary>' . esc_html__( 'Dialogue with the mail server', 'kistenstein-smtp-mailer' ) . '</summary><pre class="sbsm-code is-dark">' . esc_html( $r->debug ) . '</pre></details>';
	}
	echo '</section></div></div>';
}

/** Resend, forward, download and delete. Administrators only. */
function sbsm_view_detail_actions( $r ) {
	$action = admin_url( 'admin-post.php' );
	$id     = (int) $r->id;
	echo '<section class="sbsm-card sbsm-actions"><form method="post" class="sbsm-inline" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_resend"><input type="hidden" name="id" value="' . (int) $id . '">';
	wp_nonce_field( 'sbsm_resend_' . $id );
	echo '<button type="submit" class="button button-primary">' . esc_html__( 'Send again', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<input type="email" name="to" placeholder="' . esc_attr__( 'Forward to this address', 'kistenstein-smtp-mailer' ) . '" aria-label="' . esc_attr__( 'Forward to this address', 'kistenstein-smtp-mailer' ) . '"><button type="submit" class="button" name="forward" value="1">' . esc_html__( 'Forward', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sbsm_eml&id=' . $id ), 'sbsm_eml_' . $id ) ) . '">' . esc_html__( 'Download as .eml', 'kistenstein-smtp-mailer' ) . '</a></form>';
	$files = sbsm_files_list( $r->files );
	if ( $files ) {
		echo '<p><b>' . esc_html__( 'Stored attachments', 'kistenstein-smtp-mailer' ) . ':</b> ';
		foreach ( array_keys( $files ) as $name ) {
			echo '<a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'sbsm_attachment', 'id' => $id, 'file' => rawurlencode( $name ) ), $action ), 'sbsm_attachment_' . $id ) ) . '">' . esc_html( $name ) . '</a> ';
		}
		echo '</p>';
	}
	echo '<form method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_delete"><input type="hidden" name="id" value="' . (int) $id . '">';
	wp_nonce_field( 'sbsm_delete_' . $id );
	echo '<button type="submit" class="button sbsm-danger">' . esc_html__( 'Delete entry', 'kistenstein-smtp-mailer' ) . '</button></form></section>';
}

/* ═══ FORM HELPERS ═══════════════════════════════════════════════════════════ */

function sbsm_field( $name, $label, $value, $type = 'text', $help = '', $attrs = array() ) {
	printf( '<label class="sbsm-field"><span>%s</span><input type="%s" name="%s" value="%s" autocomplete="%s"', esc_html( $label ), esc_attr( $type ), esc_attr( $name ), esc_attr( $value ), 'password' === $type ? 'new-password' : 'off' );
	foreach ( $attrs as $key => $attr ) {
		printf( ' %s="%s"', esc_attr( $key ), esc_attr( $attr ) );
	}
	echo '>';
	if ( $help ) {
		echo '<small>' . esc_html( $help ) . '</small>';
	}
	echo '</label>';
}

function sbsm_secret_field( $name, $label ) {
	$stored = '' !== sbsm_secret( $name );
	sbsm_field(
		$name,
		$label,
		'',
		'password',
		$stored ? __( 'Stored encrypted. Leave empty to keep it.', 'kistenstein-smtp-mailer' ) : __( 'Nothing stored yet.', 'kistenstein-smtp-mailer' ),
		$stored ? array( 'placeholder' => '••••••••••' ) : array()
	);
}

function sbsm_switch( $name, $label, $value ) {
	printf(
		'<label class="sbsm-switch"><input type="checkbox" name="%s" value="1"%s><i aria-hidden="true"></i><span>%s</span></label>',
		esc_attr( $name ),
		checked( $value, true, false ),
		esc_html( $label )
	);
}

function sbsm_card_open( $title, $attrs = '' ) {
	echo '<section class="sbsm-card"' . $attrs . '><div class="sbsm-card-head"><h2>' . esc_html( $title ) . '</h2></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed strings from this file.
}

