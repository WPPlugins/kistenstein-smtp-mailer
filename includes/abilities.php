<?php
/**
 * Read-only abilities for the WordPress Abilities API (WordPress 6.9 and
 * later), so connected tools and AI assistants can look at the delivery.
 * Off unless the administrator switches it on.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_categories_init', 'sbsm_register_ability_category' );
function sbsm_register_ability_category() {
	if ( function_exists( 'wp_register_ability_category' ) && sbsm_settings()['abilities'] ) {
		wp_register_ability_category(
			'kistenstein-smtp-mailer',
			array(
				'label'       => 'Kistenstein SMTP Mailer',
				'description' => __( 'Email delivery of this site', 'kistenstein-smtp-mailer' ),
			)
		);
	}
}

add_action( 'wp_abilities_api_init', 'sbsm_register_abilities' );
function sbsm_register_abilities() {
	// The Abilities API exists since WordPress 6.9.
	if ( ! function_exists( 'wp_register_ability' ) || ! sbsm_settings()['abilities'] ) {
		return;
	}
	$register = function ( $name, $label, $description, $callback, array $input = array() ) {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => 'kistenstein-smtp-mailer',
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => $callback,
			'permission_callback' => function () {
				return current_user_can( 'sbsm_view_log' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = array( 'type' => 'object', 'properties' => $input, 'additionalProperties' => false, 'default' => array() );
		}
		wp_register_ability( 'kistenstein-smtp-mailer/' . $name, $args );
	};

	$register( 'get-status', __( 'Delivery status', 'kistenstein-smtp-mailer' ), __( 'Shows whether the connection is set up, whether sending is paused and how many emails failed.', 'kistenstein-smtp-mailer' ), 'sbsm_ability_status' );
	$register(
		'get-statistics',
		__( 'Delivery statistics', 'kistenstein-smtp-mailer' ),
		__( 'Counts sent, failed, opened and clicked emails of the last days.', 'kistenstein-smtp-mailer' ),
		'sbsm_ability_statistics',
		array( 'days' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 30 ) )
	);
	$register(
		'list-emails',
		__( 'Recent emails', 'kistenstein-smtp-mailer' ),
		__( 'Lists the latest entries of the email log with status, recipient, subject, source and error.', 'kistenstein-smtp-mailer' ),
		'sbsm_ability_emails',
		array(
			'status' => array( 'type' => 'string', 'enum' => array( 'sent', 'failed', 'queued', 'blocked', 'intercepted' ) ),
			'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
		)
	);
}

function sbsm_ability_status() {
	return array(
		'configured'      => sbsm_is_configured(),
		'connection'      => sbsm_connection_summary(),
		'logging_only'    => sbsm_is_passive(),
		'paused'          => (bool) sbsm_settings()['pause_sending'],
		'queued'          => sbsm_queue_count(),
		'failed_last_day' => sbsm_failed_since( DAY_IN_SECONDS ),
	);
}

function sbsm_ability_statistics( $input = array() ) {
	$days = min( 365, max( 1, (int) ( $input['days'] ?? 30 ) ) );
	return array_merge( array( 'days' => $days ), sbsm_report_totals( time() - $days * DAY_IN_SECONDS, time() + 60 ) );
}

function sbsm_ability_emails( $input = array() ) {
	global $wpdb;
	$table  = sbsm_log_table();
	$status = sanitize_key( $input['status'] ?? '' );
	$limit  = min( 100, max( 1, (int) ( $input['limit'] ?? 20 ) ) );
	// Message content, headers and visitor details are never handed out.
	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
		$wpdb->prepare(
			"SELECT id, created_at AS date_utc, status, to_addr AS recipient, subject, source_name AS source, error FROM {$table} WHERE ( %s = '' OR status = %s ) ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB
			$status,
			$status,
			$limit
		),
		ARRAY_A
	);
	return array( 'emails' => (array) $rows );
}
