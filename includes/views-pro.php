<?php
/**
 * Output: reports, backup and routing, WordPress emails, test and tools, settings.
 */

defined( 'ABSPATH' ) || exit;

/** Bar chart of daily sent and failed messages. */
function sbsm_chart( array $days, $title ) {
	$max = 1;
	foreach ( $days as $d ) {
		$max = max( $max, $d['sent'] + $d['failed'] );
	}
	$every = max( 1, (int) ceil( count( $days ) / 15 ) );
	echo '<section class="sbsm-card"><div class="sbsm-card-head"><h2>' . esc_html( $title ) . '</h2><span class="sbsm-legend"><i class="is-sent"></i>' . esc_html__( 'Sent', 'kistenstein-smtp-mailer' ) . ' <i class="is-failed"></i>' . esc_html__( 'Failed', 'kistenstein-smtp-mailer' ) . '</span></div><div class="sbsm-chart' . ( count( $days ) > 31 ? ' is-dense' : '' ) . '">';
	$i = 0;
	foreach ( $days as $day => $d ) {
		$total = $d['sent'] + $d['failed'];
		$label = wp_date( 'j.n.', strtotime( $day . ' 12:00:00 UTC' ) );
		/* translators: 1: date, 2: number sent, 3: number failed */
		printf( '<div class="sbsm-col" title="%s">', esc_attr( sprintf( __( '%1$s: %2$d sent, %3$d failed', 'kistenstein-smtp-mailer' ), $label, $d['sent'], $d['failed'] ) ) );
		echo '<span class="sbsm-col-n">' . ( $total && count( $days ) <= 31 ? (int) $total : '' ) . '</span><div class="sbsm-bar">';
		printf( '<i class="is-failed" style="height:%s%%"></i>', esc_attr( round( 100 * $d['failed'] / $max, 2 ) ) );
		printf( '<i class="is-sent" style="height:%s%%"></i>', esc_attr( round( 100 * $d['sent'] / $max, 2 ) ) );
		echo '</div><span class="sbsm-col-day">' . ( 0 === ( $i++ % $every ) ? esc_html( $label ) : '&nbsp;' ) . '</span></div>';
	}
	echo '</div></section>';
}

function sbsm_kpis( array $cards ) {
	echo '<div class="sbsm-kpis">';
	foreach ( $cards as $c ) {
		$inner = '<span class="sbsm-kpi-label">' . esc_html( $c[0] ) . '</span><strong>' . esc_html( $c[1] ) . '</strong><span class="sbsm-muted">' . esc_html( $c[2] ) . '</span>';
		if ( ! empty( $c[4] ) ) {
			echo '<a class="sbsm-card sbsm-kpi is-' . esc_attr( $c[3] ) . '" href="' . esc_url( $c[4] ) . '">' . $inner . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo '<div class="sbsm-card sbsm-kpi is-' . esc_attr( $c[3] ) . '">' . $inner . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
	echo '</div>';
}

/* ═══ REPORTS ════════════════════════════════════════════════════════════════ */

function sbsm_view_reports() {
	$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$days = in_array( $days, array( 7, 30, 90, 365 ), true ) ? $days : 30;
	$from = time() - $days * DAY_IN_SECONDS;
	$to   = time() + 60;
	$s    = sbsm_settings();
	$t    = sbsm_report_totals( $from, $to );

	echo '<div class="sbsm-toolbar"><div class="sbsm-chips">';
	foreach ( array( 7, 30, 90, 365 ) as $d ) {
		/* translators: %d: number of days */
		printf( '<a href="%s"%s>%s</a>', esc_url( sbsm_url( 'sbsm-reports', array( 'days' => $d ) ) ), $d === $days ? ' class="is-current"' : '', esc_html( sprintf( __( '%d days', 'kistenstein-smtp-mailer' ), $d ) ) );
	}
	echo '</div><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sbsm_report_export&days=' . $days ), 'sbsm_report_export' ) ) . '">' . esc_html__( 'Export CSV', 'kistenstein-smtp-mailer' ) . '</a></div>';

	$cards = array(
		array( __( 'Messages', 'kistenstein-smtp-mailer' ), $t['total'], '', '' ),
		array( __( 'Sent', 'kistenstein-smtp-mailer' ), $t['sent'], sbsm_percent( $t['sent'], $t['total'] ), 'good' ),
		array( __( 'Failed', 'kistenstein-smtp-mailer' ), $t['failed'], sbsm_percent( $t['failed'], $t['total'] ), $t['failed'] ? 'bad' : '', sbsm_url( 'sbsm-log', array( 'status' => 'failed' ) ) ),
	);
	if ( $s['track_opens'] ) {
		$cards[] = array( __( 'Open rate', 'kistenstein-smtp-mailer' ), sbsm_percent( $t['opened'], $t['sent'] ), $t['opened'] . ' ' . __( 'Opened', 'kistenstein-smtp-mailer' ), '' );
	}
	if ( $s['track_clicks'] ) {
		$cards[] = array( __( 'Click rate', 'kistenstein-smtp-mailer' ), sbsm_percent( $t['clicked'], $t['sent'] ), $t['clicked'] . ' ' . __( 'Clicked', 'kistenstein-smtp-mailer' ), '' );
	}
	sbsm_kpis( $cards );
	if ( ! $s['track_opens'] && ! $s['track_clicks'] ) {
		echo '<div class="sbsm-callout is-warn">' . esc_html__( 'Open and click rates appear once tracking is switched on in the settings.', 'kistenstein-smtp-mailer' ) . '</div>';
	}
	/* translators: %d: number of days */
	sbsm_chart( sbsm_report_days( $days ), sprintf( __( '%d days', 'kistenstein-smtp-mailer' ), $days ) );

	foreach ( array( 'subject' => __( 'By subject', 'kistenstein-smtp-mailer' ), 'source' => __( 'By source', 'kistenstein-smtp-mailer' ) ) as $by => $title ) {
		echo '<section class="sbsm-card is-flush"><table class="sbsm-table"><thead><tr><th>' . esc_html( $title ) . '</th><th>' . esc_html__( 'Messages', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Sent', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Failed', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Open rate', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Click rate', 'kistenstein-smtp-mailer' ) . '</th></tr></thead><tbody>';
		$groups = sbsm_report_groups( $by, $from, $to );
		if ( ! $groups ) {
			echo '<tr><td colspan="6" class="sbsm-empty">' . esc_html__( 'No data yet.', 'kistenstein-smtp-mailer' ) . '</td></tr>';
		}
		foreach ( $groups as $g ) {
			$args = 'source' === $by ? array( 'source' => rawurlencode( $g->label ) ) : array( 's' => rawurlencode( $g->label ) );
			printf(
				'<tr><td><a href="%s">%s</a></td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_url( sbsm_url( 'sbsm-log', $args ) ),
				esc_html( '' !== $g->label ? $g->label : __( '(no subject)', 'kistenstein-smtp-mailer' ) ),
				(int) $g->total,
				(int) $g->sent,
				(int) $g->failed,
				esc_html( $s['track_opens'] ? sbsm_percent( $g->opened, $g->sent ) : '–' ),
				esc_html( $s['track_clicks'] ? sbsm_percent( $g->clicked, $g->sent ) : '–' )
			);
		}
		echo '</tbody></table></section>';
	}
}

/* ═══ BACKUP AND ROUTING ═════════════════════════════════════════════════════ */

function sbsm_connection_select( $name, $current, $empty = '' ) {
	echo '<select name="' . esc_attr( $name ) . '">';
	if ( $empty ) {
		echo '<option value="">' . esc_html( $empty ) . '</option>';
	}
	foreach ( sbsm_connection_names() as $id => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $current, $id, false ), esc_html( $label ) );
	}
	echo '</select>';
}

/**
 * One row of a rule. The names of rows, groups and rules may contain
 * placeholders; the script replaces them when it adds a copy of a template.
 */
function sbsm_condition_editor( $name, array $c = array() ) {
	echo '<div class="sbsm-condition" data-sbsm-condition>';
	foreach ( array( 'field' => array( __( 'Field', 'kistenstein-smtp-mailer' ), sbsm_routing_fields() ), 'operator' => array( __( 'Comparison', 'kistenstein-smtp-mailer' ), sbsm_routing_operators() ) ) as $part => $select ) {
		printf( '<select name="%s[%s]" aria-label="%s">', esc_attr( $name ), esc_attr( $part ), esc_attr( $select[0] ) );
		foreach ( $select[1] as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $c[ $part ] ?? '', $key, false ), esc_html( $label ) );
		}
		echo '</select>';
	}
	$value = __( 'Value', 'kistenstein-smtp-mailer' );
	printf( '<input type="text" name="%s[value]" value="%s" placeholder="%s" aria-label="%s">', esc_attr( $name ), esc_attr( $c['value'] ?? '' ), esc_attr( $value ), esc_attr( $value ) );
	printf( '<button type="button" class="button sbsm-remove" data-sbsm-remove aria-label="%1$s" title="%1$s">&times;</button></div>', esc_attr__( 'Remove condition', 'kistenstein-smtp-mailer' ) );
}

/** Conditions that all have to match. */
function sbsm_group_editor( $name, array $conditions ) {
	printf( '<div class="sbsm-group" data-sbsm-group="%s" data-or="%s">', esc_attr( $name ), esc_attr__( 'or', 'kistenstein-smtp-mailer' ) );
	foreach ( $conditions ? $conditions : array( array() ) as $j => $condition ) {
		sbsm_condition_editor( $name . '[' . $j . ']', $condition );
	}
	echo '<button type="button" class="button button-small" data-sbsm-add="condition">' . esc_html__( '+ And', 'kistenstein-smtp-mailer' ) . '</button></div>';
}

function sbsm_rule_editor( $name, array $rule = array() ) {
	$connections = sbsm_connections();
	$rule        = $rule ? $rule : array(
		// A new rule usually points away from the primary connection.
		'connection' => $connections ? (string) array_keys( $connections )[0] : 'primary',
		'enabled'    => true,
		'groups'     => array(),
	);
	printf( '<section class="sbsm-card sbsm-rule" data-sbsm-rule="%s">', esc_attr( $name ) );
	echo '<div class="sbsm-card-head"><h2>' . esc_html__( 'Rule', 'kistenstein-smtp-mailer' ) . '</h2>';
	// An unchecked box sends nothing, so the hidden field carries "off".
	echo '<input type="hidden" name="' . esc_attr( $name ) . '[enabled]" value="0">';
	sbsm_switch( $name . '[enabled]', __( 'Active', 'kistenstein-smtp-mailer' ), $rule['enabled'] );
	echo '<span class="sbsm-rule-tools">';
	printf( '<button type="button" class="button" data-sbsm-move="up" aria-label="%1$s" title="%1$s">&uarr;</button>', esc_attr__( 'Move up', 'kistenstein-smtp-mailer' ) );
	printf( '<button type="button" class="button" data-sbsm-move="down" aria-label="%1$s" title="%1$s">&darr;</button>', esc_attr__( 'Move down', 'kistenstein-smtp-mailer' ) );
	echo '<button type="button" class="button sbsm-danger" data-sbsm-delete>' . esc_html__( 'Delete rule', 'kistenstein-smtp-mailer' ) . '</button></span></div>';
	echo '<div class="sbsm-inline"><span>' . esc_html__( 'Send through', 'kistenstein-smtp-mailer' ) . '</span>';
	sbsm_connection_select( $name . '[connection]', $rule['connection'] );
	echo '<span>' . esc_html__( 'if', 'kistenstein-smtp-mailer' ) . '</span></div><div class="sbsm-groups">';
	foreach ( $rule['groups'] ? $rule['groups'] : array( array() ) as $g => $conditions ) {
		sbsm_group_editor( $name . '[groups][' . $g . ']', $conditions );
	}
	echo '</div><button type="button" class="button" data-sbsm-add="group">' . esc_html__( '+ Or group', 'kistenstein-smtp-mailer' ) . '</button></section>';
}

function sbsm_view_routing() {
	$s = sbsm_settings();
	echo '<div class="sbsm-narrow">';
	if ( ! sbsm_connections() ) {
		echo '<div class="sbsm-callout is-warn">' . esc_html__( 'Add a second connection first. Backup and routing choose between connections.', 'kistenstein-smtp-mailer' ) . ' <a href="' . esc_url( sbsm_url( 'sbsm-connect' ) ) . '">' . esc_html__( 'Connections', 'kistenstein-smtp-mailer' ) . '</a></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_routing">';
	wp_nonce_field( 'sbsm_routing' );
	sbsm_card_open( __( 'Backup connection', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'If sending fails, the message is sent once more through this connection.', 'kistenstein-smtp-mailer' ) . '</p>';
	sbsm_connection_select( 'backup_connection', $s['backup_connection'], __( 'No backup', 'kistenstein-smtp-mailer' ) );
	echo '</section>';

	echo '<h2 class="sbsm-section">' . esc_html__( 'Smart routing', 'kistenstein-smtp-mailer' ) . '</h2><p class="sbsm-muted">' . esc_html__( 'Rules are checked from top to bottom, the first match wins. Without a match the primary connection is used.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<p class="sbsm-muted">' . esc_html__( 'All conditions inside a group must match, one matching group is enough. Changes apply after saving.', 'kistenstein-smtp-mailer' ) . '</p>';
	$rules = sbsm_routing_rules();
	echo '<div class="sbsm-rules">';
	// Without rules an empty one is offered; it is dropped on save if left empty.
	foreach ( $rules ? $rules : array( array() ) as $i => $rule ) {
		sbsm_rule_editor( 'rules[' . $i . ']', $rule );
	}
	echo '</div><button type="button" class="button" data-sbsm-add="rule">' . esc_html__( '+ Add rule', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<template data-sbsm-template="rule">';
	sbsm_rule_editor( 'rules[__rule__]' );
	echo '</template><template data-sbsm-template="group">';
	sbsm_group_editor( '__name__', array() );
	echo '</template><template data-sbsm-template="condition">';
	sbsm_condition_editor( '__name__' );
	echo '</template>';
	echo '<div class="sbsm-save"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Save settings', 'kistenstein-smtp-mailer' ) . '</button></div></form></div>';
}

/* ═══ WORDPRESS EMAILS ═══════════════════════════════════════════════════════ */

function sbsm_view_emails() {
	$disabled = (array) sbsm_settings()['disabled_emails'];
	echo '<div class="sbsm-narrow"><p class="sbsm-muted">' . esc_html__( 'Choose which emails WordPress sends on its own. A switch that is off stops the email.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_emails">';
	wp_nonce_field( 'sbsm_emails' );
	$group = '';
	foreach ( sbsm_core_emails() as $key => $email ) {
		if ( $email[0] !== $group ) {
			echo $group ? '</section>' : '';
			$group = $email[0];
			sbsm_card_open( $group );
		}
		printf( '<label class="sbsm-switch"><input type="checkbox" name="enabled[]" value="%s"%s><i aria-hidden="true"></i><span>%s</span></label>', esc_attr( $key ), checked( ! in_array( $key, $disabled, true ), true, false ), esc_html( $email[1] ) );
	}
	echo '</section><div class="sbsm-save"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Save settings', 'kistenstein-smtp-mailer' ) . '</button></div></form></div>';
}

/* ═══ TEST AND TOOLS ═════════════════════════════════════════════════════════ */

/** Error log as its own view of the tools page. */
function sbsm_view_events() {
	$events = sbsm_events();
	$types  = sbsm_event_types();
	echo '<section class="sbsm-card is-flush"><table class="sbsm-table"><thead><tr><th>' . esc_html__( 'Date', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Area', 'kistenstein-smtp-mailer' ) . '</th><th>' . esc_html__( 'Error', 'kistenstein-smtp-mailer' ) . '</th></tr></thead><tbody>';
	if ( ! $events ) {
		echo '<tr><td colspan="3" class="sbsm-empty">' . esc_html__( 'No errors recorded.', 'kistenstein-smtp-mailer' ) . '</td></tr>';
	}
	foreach ( $events as $event ) {
		$area = $types[ $event['type'] ] ?? $event['type'];
		if ( ! empty( $event['connection'] ) ) {
			$area .= ' (' . $event['connection'] . ')';
		}
		printf( '<tr><td class="sbsm-when">%s</td><td>%s</td><td>%s</td></tr>', esc_html( wp_date( get_option( 'date_format' ) . ' H:i:s', (int) $event['time'] ) ), esc_html( $area ), esc_html( $event['message'] ) );
	}
	echo '</tbody></table></section><p class="sbsm-muted">' . esc_html__( 'The last 100 entries are kept.', 'kistenstein-smtp-mailer' ) . '</p>';
	if ( $events ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_events_clear">';
		wp_nonce_field( 'sbsm_events_clear' );
		echo '<button type="submit" class="button sbsm-danger">' . esc_html__( 'Clear the error log', 'kistenstein-smtp-mailer' ) . '</button></form>';
	}
}

function sbsm_view_test() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
	$events = isset( $_GET['view'] ) && 'events' === $_GET['view'];
	$wizard = ! empty( $_GET['wizard'] );
	// phpcs:enable
	if ( ! $wizard ) {
		echo '<div class="sbsm-chips">';
		printf( '<a href="%s"%s>%s</a>', esc_url( sbsm_url( 'sbsm-test' ) ), $events ? '' : ' class="is-current"', esc_html__( 'Test and tools', 'kistenstein-smtp-mailer' ) );
		printf( '<a href="%s"%s>%s</a></div>', esc_url( sbsm_url( 'sbsm-test', array( 'view' => 'events' ) ) ), $events ? ' class="is-current"' : '', esc_html__( 'Error log', 'kistenstein-smtp-mailer' ) );
	}
	if ( $events ) {
		sbsm_view_events();
		return;
	}
	$key    = 'sbsm_test_' . get_current_user_id();
	$result = get_transient( $key );
	if ( $result ) {
		delete_transient( $key );
	}
	$to     = $result ? $result['to'] : wp_get_current_user()->user_email;
	$action = admin_url( 'admin-post.php' );

	echo '<div class="sbsm-narrow">';
	if ( ! empty( $_GET['wizard'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		sbsm_wizard_progress( 4 );
	}
	sbsm_card_open( __( 'Send a test email', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'Always uses the saved settings of this plugin, even while another mail plugin is active.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<form method="post" class="sbsm-inline" data-sbsm-busy="' . esc_attr__( 'Sending…', 'kistenstein-smtp-mailer' ) . '" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_test">';
	wp_nonce_field( 'sbsm_test' );
	printf( '<label class="screen-reader-text" for="sbsm-to">%s</label><input type="email" id="sbsm-to" name="to" required value="%s">', esc_html__( 'Recipient', 'kistenstein-smtp-mailer' ), esc_attr( $to ) );
	if ( sbsm_connections() ) {
		sbsm_connection_select( 'connection', $result && $result['connection'] ? $result['connection'] : 'primary' );
	}
	echo '<button type="submit" class="button button-primary">' . esc_html__( 'Send test email', 'kistenstein-smtp-mailer' ) . '</button>';
	sbsm_switch( 'html', __( 'Send as HTML (off: plain text)', 'kistenstein-smtp-mailer' ), $result ? ! empty( $result['html'] ) : true );
	echo '</form></section>';

	if ( $result ) {
		if ( $result['ok'] ) {
			/* translators: %s: recipient address */
			echo '<div class="sbsm-callout is-good"><strong>' . esc_html__( 'Accepted for delivery.', 'kistenstein-smtp-mailer' ) . '</strong> ' . esc_html( sprintf( __( 'Now check the inbox of %s, including the spam folder.', 'kistenstein-smtp-mailer' ), $result['to'] ) ) . '</div>';
		} else {
			echo '<div class="sbsm-callout is-bad"><strong>' . esc_html__( 'Sending failed.', 'kistenstein-smtp-mailer' ) . '</strong> ' . esc_html( $result['error'] ) . '</div>';
		}
		if ( ! empty( $result['check'] ) && $result['check']['message'] !== $result['error'] ) {
			sbsm_check_callout( $result['check'] );
			echo '<p><a class="button" href="' . esc_url( sbsm_url( 'sbsm-connect', $result['connection'] ? array( 'connection' => $result['connection'] ) : array() ) ) . '">' . esc_html__( 'Correct the connection', 'kistenstein-smtp-mailer' ) . '</a></p>';
		}
		if ( '' !== $result['transcript'] ) {
			echo '<section class="sbsm-card"><details' . ( $result['ok'] ? '' : ' open' ) . '><summary>' . esc_html__( 'Dialogue with the mail server', 'kistenstein-smtp-mailer' ) . '</summary><pre class="sbsm-code is-dark">' . esc_html( $result['transcript'] ) . '</pre></details></section>';
		}
	}

	sbsm_view_domain_check();

	$waiting = sbsm_queue_count();
	sbsm_card_open( __( 'Queue', 'kistenstein-smtp-mailer' ) );
	/* translators: %d: number of waiting messages */
	echo '<p>' . esc_html( sprintf( __( 'Waiting messages: %d', 'kistenstein-smtp-mailer' ), $waiting ) ) . '</p>';
	if ( $waiting ) {
		echo '<form method="post" class="sbsm-inline" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_queue">';
		wp_nonce_field( 'sbsm_queue' );
		echo '<button type="submit" class="button" name="do" value="run">' . esc_html__( 'Send now', 'kistenstein-smtp-mailer' ) . '</button><button type="submit" class="button sbsm-danger" name="do" value="clear">' . esc_html__( 'Discard all', 'kistenstein-smtp-mailer' ) . '</button></form>';
	}
	echo '</section>';

	sbsm_card_open( __( 'Settings file', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'Move connections, routing and settings to another site. Passwords and keys are never part of the file.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sbsm_settings_export' ), 'sbsm_settings_export' ) ) . '">' . esc_html__( 'Download settings', 'kistenstein-smtp-mailer' ) . '</a></p>';
	echo '<form method="post" enctype="multipart/form-data" class="sbsm-inline" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_settings_import">';
	wp_nonce_field( 'sbsm_settings_import' );
	echo '<input type="file" name="file" accept=".json,application/json" required><button type="submit" class="button">' . esc_html__( 'Import settings', 'kistenstein-smtp-mailer' ) . '</button></form></section></div>';
}

function sbsm_view_domain_check() {
	$s        = sbsm_settings();
	$domain   = $s['from_email'] ? substr( strrchr( $s['from_email'], '@' ), 1 ) : '';
	$selector = '';
	$rows     = array();
	// Reading public DNS records changes nothing; the nonce keeps others from triggering lookups.
	if ( isset( $_GET['domain'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sbsm_domain' ) ) {
		$domain   = sbsm_discover_domain( sanitize_text_field( wp_unslash( $_GET['domain'] ) ) );
		$selector = preg_replace( '/[^a-z0-9._-]/i', '', sanitize_text_field( wp_unslash( $_GET['selector'] ?? '' ) ) );
		$rows     = $domain ? array_merge( sbsm_check_domain( $domain, $selector ), sbsm_check_reputation( $domain ) ) : array();
	}
	sbsm_card_open( __( 'Domain check', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'Checks the DNS records that decide whether your emails end up as spam.', 'kistenstein-smtp-mailer' ) . ' ' . esc_html__( 'Also looks up the server addresses and the domain on public blocklists. An email service may send from other addresses.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<p class="sbsm-muted">' . esc_html__( 'For a spam score, send a test email to the address shown by an external testing service such as', 'kistenstein-smtp-mailer' ) . ' <a href="https://www.mail-tester.com/" target="_blank" rel="noopener noreferrer">mail-tester.com</a></p>';
	echo '<form method="get" class="sbsm-inline"><input type="hidden" name="page" value="sbsm-test">';
	wp_nonce_field( 'sbsm_domain', '_wpnonce', false );
	printf( '<input type="text" name="domain" required value="%s" placeholder="example.com"><input type="text" name="selector" value="%s" placeholder="%s">', esc_attr( $domain ), esc_attr( $selector ), esc_attr__( 'DKIM selector (optional)', 'kistenstein-smtp-mailer' ) );
	echo '<button type="submit" class="button">' . esc_html__( 'Check domain', 'kistenstein-smtp-mailer' ) . '</button></form>';
	if ( $rows ) {
		echo '<ul class="sbsm-checks">';
		foreach ( $rows as $r ) {
			printf( '<li class="is-%s"><b>%s</b><span>%s</span></li>', esc_attr( $r['state'] ), esc_html( $r['name'] ), esc_html( $r['text'] ) );
		}
		echo '</ul>';
	}
	echo '</section>';
}

/* ═══ SETTINGS ═══════════════════════════════════════════════════════════════ */

function sbsm_view_alerts() {
	$s = sbsm_settings();
	sbsm_card_open( __( 'Failure notifications', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'Get notified as soon as an email fails. Fill in only the channels you want.', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_alerts">';
	wp_nonce_field( 'sbsm_alerts' );
	echo '<div class="sbsm-fields">';
	sbsm_field( 'alert_email', __( 'Email addresses', 'kistenstein-smtp-mailer' ), $s['alert_email'], 'text', __( 'Sent directly by the server, separate several with commas.', 'kistenstein-smtp-mailer' ) );
	sbsm_field( 'alert_interval', __( 'Minutes between notifications', 'kistenstein-smtp-mailer' ), $s['alert_interval'], 'number', '', array( 'min' => '1' ) );
	foreach ( array( 'alert_slack' => 'Slack Webhook-URL', 'alert_teams' => 'Microsoft Teams Webhook-URL', 'alert_discord' => 'Discord Webhook-URL', 'alert_webhook' => 'Webhook-URL (JSON)' ) as $field => $label ) {
		echo '<div>';
		sbsm_secret_field( $field, $label );
		if ( '' !== $s[ $field ] ) {
			echo '<label><input type="checkbox" name="remove[' . esc_attr( $field ) . ']" value="1"> ' . esc_html__( 'Remove', 'kistenstein-smtp-mailer' ) . '</label>';
		}
		echo '</div>';
	}
	echo '</div><details><summary>' . esc_html__( 'SMS via Twilio', 'kistenstein-smtp-mailer' ) . '</summary><div class="sbsm-fields">';
	sbsm_field( 'alert_twilio_sid', 'Account SID', $s['alert_twilio_sid'] );
	sbsm_secret_field( 'alert_twilio_token', 'Auth Token' );
	sbsm_field( 'alert_twilio_from', __( 'Sender number', 'kistenstein-smtp-mailer' ), $s['alert_twilio_from'], 'tel' );
	sbsm_field( 'alert_twilio_to', __( 'Recipient number', 'kistenstein-smtp-mailer' ), $s['alert_twilio_to'], 'tel' );
	echo '</div>';
	if ( '' !== $s['alert_twilio_token'] ) {
		echo '<label><input type="checkbox" name="remove[alert_twilio_token]" value="1"> ' . esc_html__( 'Remove', 'kistenstein-smtp-mailer' ) . '</label>';
	}
	echo '</details><div class="sbsm-inline"><button type="submit" class="button button-primary">' . esc_html__( 'Save notifications', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<button type="submit" class="button" name="test_alert" value="1">' . esc_html__( 'Save and send test notification', 'kistenstein-smtp-mailer' ) . '</button></div></form></section>';
}

function sbsm_view_settings() {
	$s      = sbsm_settings();
	$action = admin_url( 'admin-post.php' );

	echo '<div class="sbsm-narrow"><form method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_settings">';
	wp_nonce_field( 'sbsm_settings' );

	sbsm_card_open( __( 'Sending', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'pause_sending', __( 'Pause: do not send any emails', 'kistenstein-smtp-mailer' ), $s['pause_sending'] );
	sbsm_switch( 'queue_enabled', __( 'Send in the background, so pages load without waiting for the mail server', 'kistenstein-smtp-mailer' ), $s['queue_enabled'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'Limits per period. Messages above a limit wait in the queue. 0 means no limit.', 'kistenstein-smtp-mailer' ) . '</p><div class="sbsm-fields">';
	$limits = array(
		'limit_minute' => __( 'Per minute', 'kistenstein-smtp-mailer' ),
		'limit_hour'   => __( 'Per hour', 'kistenstein-smtp-mailer' ),
		'limit_day'    => __( 'Per day', 'kistenstein-smtp-mailer' ),
		'limit_week'   => __( 'Per week', 'kistenstein-smtp-mailer' ),
		'limit_month'  => __( 'Per 30 days', 'kistenstein-smtp-mailer' ),
	);
	foreach ( $limits as $key => $label ) {
		sbsm_field( $key, $label, $s[ $key ], 'number', '', array( 'min' => '0' ) );
	}
	echo '</div></section>';

	sbsm_card_open( __( 'Email log', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'log_body', __( 'Store the content of messages', 'kistenstein-smtp-mailer' ), $s['log_body'] );
	sbsm_switch( 'log_attachments', __( 'Store attachments', 'kistenstein-smtp-mailer' ), $s['log_attachments'] );
	sbsm_switch( 'log_debug', __( 'Keep the server dialogue of failed messages', 'kistenstein-smtp-mailer' ), $s['log_debug'] );
	sbsm_switch( 'admin_bar', __( 'Show a warning in the admin bar when emails fail', 'kistenstein-smtp-mailer' ), $s['admin_bar'] );
	echo '<div class="sbsm-fields">';
	sbsm_field( 'retention_days', __( 'Keep entries for (days)', 'kistenstein-smtp-mailer' ), $s['retention_days'], 'number', __( 'Older entries are deleted daily. 0 keeps everything.', 'kistenstein-smtp-mailer' ), array( 'min' => '0' ) );
	echo '</div><p><b>' . esc_html__( 'Who may view the log and reports besides administrators', 'kistenstein-smtp-mailer' ) . '</b></p><div class="sbsm-column-list">';
	foreach ( wp_roles()->get_names() as $role => $label ) {
		if ( 'administrator' !== $role ) {
			printf( '<label><input type="checkbox" name="log_roles[]" value="%s"%s> %s</label>', esc_attr( $role ), checked( in_array( $role, (array) $s['log_roles'], true ), true, false ), esc_html( translate_user_role( $label ) ) );
		}
	}
	echo '</div></section>';

	sbsm_card_open( __( 'Tracking', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'track_opens', __( 'Count opened HTML emails', 'kistenstein-smtp-mailer' ), $s['track_opens'] );
	sbsm_switch( 'track_clicks', __( 'Count clicked links', 'kistenstein-smtp-mailer' ), $s['track_clicks'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'Tracking observes recipients. Inform them in your privacy policy before you switch it on.', 'kistenstein-smtp-mailer' ) . '</p></section>';

	sbsm_card_open( __( 'Weekly summary', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'weekly_report', __( 'Send a summary every Monday', 'kistenstein-smtp-mailer' ), $s['weekly_report'] );
	echo '<div class="sbsm-fields">';
	sbsm_field( 'weekly_report_to', __( 'Recipients', 'kistenstein-smtp-mailer' ), $s['weekly_report_to'], 'text', __( 'Empty: the administration email address of the site.', 'kistenstein-smtp-mailer' ), array( 'placeholder' => get_option( 'admin_email' ) ) );
	echo '</div><button type="submit" class="button" form="sbsm-weekly-test">' . esc_html__( 'Send me a preview', 'kistenstein-smtp-mailer' ) . '</button></section>';

	sbsm_card_open( __( 'Privacy', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'log_client', __( 'Record IP address, user agent and referrer of the visitor', 'kistenstein-smtp-mailer' ), $s['log_client'] );
	sbsm_switch( 'anonymize_ip', __( 'Shorten IP addresses before saving', 'kistenstein-smtp-mailer' ), $s['anonymize_ip'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'The log contains personal data. Mention it in your privacy policy.', 'kistenstein-smtp-mailer' ) . '</p>';
	sbsm_switch( 'autodiscovery', __( 'Search mail server settings automatically when an email address is entered', 'kistenstein-smtp-mailer' ), $s['autodiscovery'] );
	echo '<p class="sbsm-muted">' . esc_html( sbsm_autodiscovery_notice() ) . '</p></section>';
	sbsm_card_open( __( 'AI tools', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'abilities', __( 'Let connected tools and AI assistants read status, statistics and the email log', 'kistenstein-smtp-mailer' ), $s['abilities'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'Uses the Abilities API of WordPress 6.9 and later. Only users who may view the log get access, nothing can be changed. Recipients and subjects are personal data.', 'kistenstein-smtp-mailer' ) . '</p></section>';
	sbsm_card_open( __( 'Uninstall', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'delete_on_uninstall', __( 'Delete all settings, connections and the log when the plugin is deleted', 'kistenstein-smtp-mailer' ), $s['delete_on_uninstall'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'Off: everything stays in the database, so a new installation continues where you left off.', 'kistenstein-smtp-mailer' ) . '</p></section>';
	echo '<div class="sbsm-save"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Save settings', 'kistenstein-smtp-mailer' ) . '</button></div></form>';
	echo '<form id="sbsm-weekly-test" method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_weekly_test">';
	wp_nonce_field( 'sbsm_weekly_test' );
	echo '</form>';

	sbsm_view_alerts();

	echo '<section class="sbsm-card is-danger"><div class="sbsm-card-head"><h2>' . esc_html__( 'Clear the log', 'kistenstein-smtp-mailer' ) . '</h2></div><form method="post" class="sbsm-inline" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_clear">';
	wp_nonce_field( 'sbsm_clear' );
	echo '<label><input type="checkbox" required name="confirm" value="1"> ' . esc_html__( 'Delete all entries permanently', 'kistenstein-smtp-mailer' ) . '</label><button type="submit" class="button sbsm-danger">' . esc_html__( 'Clear the log', 'kistenstein-smtp-mailer' ) . '</button></form></section></div>';
}
