<?php
/**
 * Additional connections, smart routing and the backup connection.
 *
 * The primary connection lives in the "sbsm" option. While another connection
 * is selected, sbsm_settings() returns its server and sender fields instead.
 */

defined( 'ABSPATH' ) || exit;

/** Settings that belong to a single connection. */
function sbsm_connection_fields() {
	return array(
		'mailer', 'provider', 'host', 'port', 'encryption', 'autotls', 'auth', 'user', 'pass',
		'ms_tenant', 'ms_client_id', 'ms_client_secret',
		'g_client_id', 'g_client_secret', 'g_refresh_token', 'g_email',
		'o_client_id', 'o_client_secret', 'o_refresh_token', 'o_email',
		'z_region', 'z_client_id', 'z_client_secret', 'z_refresh_token', 'z_email', 'z_account_id',
		'api_key', 'api_secret', 'api_domain', 'api_region',
		'from_email', 'from_name', 'force_email', 'force_name', 'return_path',
	);
}

/** Additional connections: ID => settings including "name". */
function sbsm_connections() {
	$list = sbsm_stored_option( 'sbsm_connections' );
	return is_array( $list ) ? $list : array();
}

/** All connections for selection lists: ID => name. */
function sbsm_connection_names() {
	return array_merge( array( 'primary' => __( 'Primary connection', 'kistenstein-smtp-mailer' ) ), wp_list_pluck( sbsm_connections(), 'name' ) );
}

/**
 * Selects the connection used from now on.
 *
 * @param string|null $id Connection ID, "primary" or "" for the primary one, null to read.
 * @return string Current ID, empty for the primary connection.
 */
function sbsm_use_connection( $id = null ) {
	static $current = '';
	if ( null !== $id ) {
		$current = ( 'primary' !== $id && '' !== $id && isset( sbsm_connections()[ $id ] ) ) ? $id : '';
	}
	return $current;
}

function sbsm_current_connection_name() {
	$id = sbsm_use_connection();
	return '' === $id ? '' : (string) sbsm_connections()[ $id ]['name'];
}

/** @return string New connection ID. */
function sbsm_add_connection( $name ) {
	$list = sbsm_connections();
	$id   = 'c' . substr( md5( uniqid( '', true ) ), 0, 8 );
	/* translators: %d: number of the connection */
	$list[ $id ] = array( 'name' => $name ? $name : sprintf( __( 'Connection %d', 'kistenstein-smtp-mailer' ), count( $list ) + 2 ) );
	update_option( 'sbsm_connections', $list );
	return $id;
}

function sbsm_delete_connection( $id ) {
	$list = sbsm_connections();
	unset( $list[ $id ] );
	update_option( 'sbsm_connections', $list );
	sbsm_use_connection( '' );
	$rules = array_filter(
		sbsm_routing_rules(),
		function ( $rule ) use ( $id ) {
			return $rule['connection'] !== $id;
		}
	);
	update_option( 'sbsm_routing', array_values( $rules ) );
	if ( sbsm_settings()['backup_connection'] === $id ) {
		sbsm_save( array( 'backup_connection' => '' ) );
	}
}

/* ═══ SMART ROUTING ══════════════════════════════════════════════════════════ */

function sbsm_routing_rules() {
	$rules = sbsm_stored_option( 'sbsm_routing' );
	return is_array( $rules ) ? array_map( 'sbsm_normalize_rule', array_values( $rules ) ) : array();
}

/**
 * Brings a rule into its current form. The groups are alternatives (or), all
 * conditions inside a group have to match (and). Rules of earlier versions
 * with "all" or "any" are converted.
 */
function sbsm_normalize_rule( $rule ) {
	$rule = is_array( $rule ) ? $rule : array();
	if ( isset( $rule['groups'] ) ) {
		$groups = array_map( 'array_values', array_values( array_filter( (array) $rule['groups'], 'is_array' ) ) );
	} else {
		$conditions = array_values( array_filter( (array) ( $rule['conditions'] ?? array() ), 'is_array' ) );
		if ( 'any' === ( $rule['match'] ?? '' ) ) {
			$groups = array_map(
				function ( $condition ) {
					return array( $condition );
				},
				$conditions
			);
		} else {
			$groups = $conditions ? array( $conditions ) : array();
		}
	}
	return array(
		'connection' => is_string( $rule['connection'] ?? null ) ? $rule['connection'] : '',
		'enabled'    => ! isset( $rule['enabled'] ) || ! empty( $rule['enabled'] ),
		'groups'     => $groups,
	);
}

function sbsm_routing_fields() {
	return array(
		'subject'  => __( 'Subject', 'kistenstein-smtp-mailer' ),
		'message'  => __( 'Content', 'kistenstein-smtp-mailer' ),
		'to'       => __( 'Recipient', 'kistenstein-smtp-mailer' ),
		'from'     => __( 'Sender address', 'kistenstein-smtp-mailer' ),
		'cc'       => 'Cc',
		'bcc'      => 'Bcc',
		'reply_to' => __( 'Reply to', 'kistenstein-smtp-mailer' ),
		'headers'  => __( 'Headers', 'kistenstein-smtp-mailer' ),
		'source'   => __( 'Triggering plugin or theme', 'kistenstein-smtp-mailer' ),
	);
}

function sbsm_routing_operators() {
	return array(
		'contains'     => __( 'contains', 'kistenstein-smtp-mailer' ),
		'not_contains' => __( 'does not contain', 'kistenstein-smtp-mailer' ),
		'is'           => __( 'is exactly', 'kistenstein-smtp-mailer' ),
		'is_not'       => __( 'is not', 'kistenstein-smtp-mailer' ),
		'starts'       => __( 'starts with', 'kistenstein-smtp-mailer' ),
		'ends'         => __( 'ends with', 'kistenstein-smtp-mailer' ),
		'regex'        => __( 'matches the regular expression', 'kistenstein-smtp-mailer' ),
	);
}

/** Values of a message that routing rules compare against. */
function sbsm_routing_values( array $atts ) {
	$headers = $atts['headers'] ?? array();
	$headers = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;
	$header  = function ( $name ) use ( $headers ) {
		return preg_match_all( '/^' . preg_quote( $name, '/' ) . ':\s*(.+)$/mi', $headers, $m ) ? implode( ', ', $m[1] ) : '';
	};
	$source = sbsm_find_source();
	return array(
		'subject'  => (string) ( $atts['subject'] ?? '' ),
		'message'  => (string) ( $atts['message'] ?? '' ),
		'to'       => sbsm_list_to_string( $atts['to'] ?? '' ),
		'from'     => $header( 'From' ),
		'cc'       => $header( 'Cc' ),
		'bcc'      => $header( 'Bcc' ),
		'reply_to' => $header( 'Reply-To' ),
		'headers'  => $headers,
		'source'   => $source['source_name'],
	);
}

function sbsm_condition_matches( array $condition, array $values ) {
	$haystack = $values[ $condition['field'] ] ?? '';
	$needle   = (string) $condition['value'];
	$lower    = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
	$h        = $lower( $haystack );
	$n        = $lower( $needle );
	switch ( $condition['operator'] ) {
		case 'contains':
			return '' !== $n && false !== strpos( $h, $n );
		case 'not_contains':
			return '' !== $n && false === strpos( $h, $n );
		case 'is':
			return $h === $n;
		case 'is_not':
			return $h !== $n;
		case 'starts':
			return '' !== $n && 0 === strpos( $h, $n );
		case 'ends':
			return '' !== $n && substr( $h, -strlen( $n ) ) === $n;
		case 'regex':
			// An invalid expression never matches.
			return '' !== $needle && 1 === @preg_match( '~' . str_replace( '~', '\~', $needle ) . '~iu', $haystack ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	return false;
}

/** All conditions of a group have to match; an empty group never does. */
function sbsm_group_matches( array $conditions, array $values ) {
	foreach ( $conditions as $condition ) {
		if ( ! sbsm_condition_matches( $condition, $values ) ) {
			return false;
		}
	}
	return (bool) $conditions;
}

/** @return string Connection ID of the first matching rule, empty if none matches. */
function sbsm_route_for( array $atts ) {
	$values = null;
	foreach ( sbsm_routing_rules() as $rule ) {
		if ( ! $rule['enabled'] ) {
			continue;
		}
		if ( null === $values ) {
			$values = sbsm_routing_values( $atts );
		}
		foreach ( $rule['groups'] as $group ) {
			if ( sbsm_group_matches( $group, $values ) ) {
				return $rule['connection'];
			}
		}
	}
	return '';
}

add_filter( 'wp_mail', 'sbsm_apply_routing', PHP_INT_MAX - 20 );
function sbsm_apply_routing( $atts ) {
	if ( ! sbsm_test_mode() ) {
		sbsm_use_connection( (string) apply_filters( 'sbsm_route_connection', sbsm_route_for( (array) $atts ), $atts ) );
		// An incomplete connection would send without login; keep the primary one.
		if ( '' !== sbsm_use_connection() && ! sbsm_is_configured() ) {
			sbsm_use_connection( '' );
		}
	}
	return $atts;
}

/** Back to the primary connection once a message is done. */
function sbsm_reset_connection() {
	if ( ! sbsm_test_mode() ) {
		sbsm_use_connection( '' );
	}
}
add_action( 'wp_mail_succeeded', 'sbsm_reset_connection', 999 );
add_action( 'wp_mail_failed', 'sbsm_reset_connection', 999 );

/* ═══ BACKUP CONNECTION ══════════════════════════════════════════════════════ */

/** @return string Connection to try after a failure, empty if there is none. */
function sbsm_backup_candidate() {
	if ( sbsm_test_mode() || ! sbsm_handles_transport() ) {
		return '';
	}
	$backup  = (string) sbsm_settings()['backup_connection'];
	$current = sbsm_use_connection() ? sbsm_use_connection() : 'primary';
	if ( '' === $backup || $backup === $current || ! array_key_exists( $backup, sbsm_connection_names() ) ) {
		return '';
	}
	return $backup;
}

/** Note about the last switch to the backup, picked up by the log. */
function sbsm_backup_note( $set = null ) {
	static $note = '';
	if ( null !== $set ) {
		$note = $set;
	}
	return $note;
}

/**
 * Reconfigures PHPMailer for the backup connection.
 *
 * @return bool False if the backup is not configured.
 */
function sbsm_switch_to_backup( $mailer, $backup, $reason ) {
	$previous = sbsm_use_connection();
	sbsm_use_connection( $backup );
	if ( ! sbsm_is_configured() ) {
		sbsm_use_connection( $previous );
		return false;
	}
	$mailer->smtpClose();
	$mailer->isMail();
	$s = sbsm_settings();
	if ( '' !== $s['from_email'] ) {
		$mailer->setFrom( $s['from_email'], $s['from_name'] ? $s['from_name'] : $mailer->FromName, false ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}
	sbsm_configure( $mailer );
	/* translators: %s: error of the primary connection */
	sbsm_backup_note( sprintf( __( 'Sent through the backup connection. The first attempt failed: %s', 'kistenstein-smtp-mailer' ), sbsm_scrub( $reason ) ) );
	sbsm_log_headers( $mailer );
	return true;
}
