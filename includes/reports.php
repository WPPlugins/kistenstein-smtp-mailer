<?php
/**
 * Statistics, weekly summary email and dashboard widget.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Totals of a period.
 *
 * @param int $from Unix time.
 * @param int $to   Unix time.
 * @return array<string,int>
 */
function sbsm_report_totals( $from, $to ) {
	global $wpdb;
	$table = sbsm_log_table();
	$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB
		$wpdb->prepare(
			"SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN opens > 0 THEN 1 ELSE 0 END) AS opened, SUM(CASE WHEN clicks > 0 THEN 1 ELSE 0 END) AS clicked FROM {$table} WHERE created_at >= %s AND created_at < %s", // phpcs:ignore WordPress.DB
			gmdate( 'Y-m-d H:i:s', $from ),
			gmdate( 'Y-m-d H:i:s', $to )
		),
		ARRAY_A
	);
	return array_map( 'intval', (array) $row + array( 'total' => 0, 'sent' => 0, 'failed' => 0, 'opened' => 0, 'clicked' => 0 ) );
}

/** Counts per subject or per source. */
function sbsm_report_groups( $by, $from, $to, $limit = 20 ) {
	global $wpdb;
	$table  = sbsm_log_table();
	$column = 'source' === $by ? 'source_name' : 'subject';
	return $wpdb->get_results( // phpcs:ignore WordPress.DB
		$wpdb->prepare(
			"SELECT {$column} AS label, COUNT(*) AS total, SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN opens > 0 THEN 1 ELSE 0 END) AS opened, SUM(CASE WHEN clicks > 0 THEN 1 ELSE 0 END) AS clicked FROM {$table} WHERE created_at >= %s AND created_at < %s GROUP BY {$column} ORDER BY total DESC LIMIT %d", // phpcs:ignore WordPress.DB
			gmdate( 'Y-m-d H:i:s', $from ),
			gmdate( 'Y-m-d H:i:s', $to ),
			$limit
		)
	);
}

function sbsm_percent( $part, $whole ) {
	return $whole > 0 ? round( 100 * $part / $whole ) . ' %' : '–';
}

/** Daily counts in local time, oldest first. */
function sbsm_report_days( $days ) {
	global $wpdb;
	$table  = sbsm_log_table();
	$result = array();
	for ( $i = $days - 1; $i >= 0; $i-- ) {
		$result[ wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS ) ] = array( 'sent' => 0, 'failed' => 0 );
	}
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT created_at, status FROM {$table} WHERE created_at > %s ORDER BY id DESC LIMIT 100000", gmdate( 'Y-m-d H:i:s', time() - ( $days + 1 ) * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	foreach ( $rows as $r ) {
		$day = get_date_from_gmt( $r->created_at, 'Y-m-d' );
		if ( isset( $result[ $day ][ $r->status ] ) ) {
			++$result[ $day ][ $r->status ];
		}
	}
	return $result;
}

/* ═══ WEEKLY SUMMARY ═════════════════════════════════════════════════════════ */

add_action(
	'init',
	function () {
		$wanted = ! empty( sbsm_settings()['weekly_report'] );
		$next   = wp_next_scheduled( 'sbsm_weekly' );
		if ( $wanted && ! $next ) {
			// Next Monday, 08:00 local time.
			$monday = new DateTimeImmutable( 'next monday 08:00', wp_timezone() );
			wp_schedule_event( $monday->getTimestamp(), 'weekly', 'sbsm_weekly' );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( 'sbsm_weekly' );
		}
	}
);

/** HTML of the summary for the last seven days. */
function sbsm_weekly_html() {
	$now      = time() + 1; // The upper bound is exclusive.
	$current  = sbsm_report_totals( $now - WEEK_IN_SECONDS, $now );
	$previous = sbsm_report_totals( $now - 2 * WEEK_IN_SECONDS, $now - WEEK_IN_SECONDS );
	$cell     = 'style="padding:8px 14px;border-bottom:1px solid #e0e2e7;text-align:left"';
	$labels   = array(
		'sent'    => __( 'Sent', 'kistenstein-smtp-mailer' ),
		'failed'  => __( 'Failed', 'kistenstein-smtp-mailer' ),
		'opened'  => __( 'Opened', 'kistenstein-smtp-mailer' ),
		'clicked' => __( 'Clicked', 'kistenstein-smtp-mailer' ),
	);
	$html     = '<div style="font-family:sans-serif;max-width:620px"><h2>' . esc_html__( 'Email summary of the last seven days', 'kistenstein-smtp-mailer' ) . '</h2><p>' . esc_html( home_url() ) . '</p><table style="border-collapse:collapse;width:100%"><tr><th ' . $cell . '></th><th ' . $cell . '>' . esc_html__( 'This week', 'kistenstein-smtp-mailer' ) . '</th><th ' . $cell . '>' . esc_html__( 'Week before', 'kistenstein-smtp-mailer' ) . '</th></tr>';
	$settings = sbsm_settings();
	foreach ( $labels as $key => $label ) {
		if ( ( 'opened' === $key && ! $settings['track_opens'] ) || ( 'clicked' === $key && ! $settings['track_clicks'] ) ) {
			continue;
		}
		$html .= '<tr><td ' . $cell . '>' . esc_html( $label ) . '</td><td ' . $cell . '><b>' . (int) $current[ $key ] . '</b></td><td ' . $cell . '>' . (int) $previous[ $key ] . '</td></tr>';
	}
	$html    .= '</table><h3>' . esc_html__( 'Most frequent subjects', 'kistenstein-smtp-mailer' ) . '</h3><table style="border-collapse:collapse;width:100%">';
	foreach ( sbsm_report_groups( 'subject', $now - WEEK_IN_SECONDS, $now, 5 ) as $g ) {
		$html .= '<tr><td ' . $cell . '>' . esc_html( $g->label ) . '</td><td ' . $cell . '>' . (int) $g->total . '</td></tr>';
	}
	return $html . '</table><p><a href="' . esc_url( admin_url( 'admin.php?page=sbsm-reports' ) ) . '">' . esc_html__( 'Open the reports', 'kistenstein-smtp-mailer' ) . '</a></p></div>';
}

add_action( 'sbsm_weekly', 'sbsm_weekly_send' );
function sbsm_weekly_send() {
	$s = sbsm_settings();
	if ( ! $s['weekly_report'] ) {
		return false;
	}
	$to = $s['weekly_report_to'] ? $s['weekly_report_to'] : get_option( 'admin_email' );
	return wp_mail(
		array_filter( array_map( 'trim', explode( ',', $to ) ), 'is_email' ),
		/* translators: %s: site name */
		sprintf( __( 'Weekly email summary for %s', 'kistenstein-smtp-mailer' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		sbsm_weekly_html(),
		array( 'Content-Type: text/html; charset=UTF-8' )
	);
}

/* ═══ DASHBOARD WIDGET ═══════════════════════════════════════════════════════ */

add_action( 'wp_dashboard_setup', 'sbsm_dashboard_setup' );
function sbsm_dashboard_setup() {
	if ( current_user_can( 'sbsm_view_log' ) ) {
		wp_add_dashboard_widget( 'sbsm_widget', 'Kistenstein SMTP Mailer', 'sbsm_dashboard_widget' );
	}
}

function sbsm_dashboard_widget() {
	$days = sbsm_report_days( 7 );
	$max  = 1;
	foreach ( $days as $d ) {
		$max = max( $max, $d['sent'] + $d['failed'] );
	}
	$totals = sbsm_report_totals( time() - WEEK_IN_SECONDS, time() + 60 );
	if ( ! sbsm_is_configured() && ! sbsm_is_passive() ) {
		echo '<p><strong>' . esc_html__( 'Not set up', 'kistenstein-smtp-mailer' ) . '</strong></p>';
	}
	echo '<p>';
	/* translators: 1: number sent, 2: number failed */
	echo esc_html( sprintf( __( 'Last seven days: %1$d sent, %2$d failed.', 'kistenstein-smtp-mailer' ), $totals['sent'], $totals['failed'] ) );
	echo '</p><div style="display:flex;align-items:flex-end;gap:6px;height:80px">';
	foreach ( $days as $day => $d ) {
		$label = wp_date( 'j.n.', strtotime( $day . ' 12:00:00 UTC' ) );
		echo '<div title="' . esc_attr( $label . ' ' . $d['sent'] . ' / ' . $d['failed'] ) . '" style="flex:1;display:flex;flex-direction:column;justify-content:flex-end;height:100%;border-bottom:1px solid #dcdcde">';
		echo '<i style="display:block;background:#d6453d;height:' . esc_attr( round( 100 * $d['failed'] / $max ) ) . '%"></i><i style="display:block;background:#2457d6;height:' . esc_attr( round( 100 * $d['sent'] / $max ) ) . '%"></i></div>';
	}
	echo '</div><p><a href="' . esc_url( admin_url( 'admin.php?page=sbsm-log' ) ) . '">' . esc_html__( 'Email log', 'kistenstein-smtp-mailer' ) . '</a> | <a href="' . esc_url( admin_url( 'admin.php?page=sbsm-reports' ) ) . '">' . esc_html__( 'Reports', 'kistenstein-smtp-mailer' ) . '</a></p>';
}
