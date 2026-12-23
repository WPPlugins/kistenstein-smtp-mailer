<?php
/**
 * Email log: every message sent through wp_mail() including its origin.
 * A problem in the log must never stop the delivery.
 */

defined( 'ABSPATH' ) || exit;

define( 'SBSM_DB_VERSION', '4' );

function sbsm_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'sbsm_log';
}

function sbsm_log_install() {
	global $wpdb;
	$table   = sbsm_log_table();
	$charset = $wpdb->get_charset_collate();

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		"CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		created_at datetime NOT NULL,
		status varchar(16) NOT NULL DEFAULT 'unknown',
		to_addr text NOT NULL,
		cc text NOT NULL,
		bcc text NOT NULL,
		from_addr varchar(400) NOT NULL DEFAULT '',
		reply_to text NOT NULL,
		subject text NOT NULL,
		body longtext NOT NULL,
		content_type varchar(100) NOT NULL DEFAULT '',
		attachments text NOT NULL,
		source_type varchar(20) NOT NULL DEFAULT '',
		source_name varchar(190) NOT NULL DEFAULT '',
		source_file varchar(255) NOT NULL DEFAULT '',
		source_func varchar(190) NOT NULL DEFAULT '',
		trace text NOT NULL,
		hooks text NOT NULL,
		context varchar(20) NOT NULL DEFAULT '',
		request varchar(255) NOT NULL DEFAULT '',
		user_login varchar(60) NOT NULL DEFAULT '',
		transport varchar(190) NOT NULL DEFAULT '',
		response text NOT NULL,
		error text NOT NULL,
		ip varchar(45) NOT NULL DEFAULT '',
		ip_forwarded varchar(45) NOT NULL DEFAULT '',
		user_agent varchar(255) NOT NULL DEFAULT '',
		referer varchar(255) NOT NULL DEFAULT '',
		method varchar(10) NOT NULL DEFAULT '',
		size int(10) unsigned NOT NULL DEFAULT 0,
		headers text NOT NULL,
		files varchar(64) NOT NULL DEFAULT '',
		debug text NOT NULL,
		opens int(10) unsigned NOT NULL DEFAULT 0,
		clicks int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		KEY created_at (created_at),
		KEY status (status),
		KEY source_name (source_name)
		) {$charset};"
	);

	// Version 1 stored German keys.
	$map = array(
		'status'      => array( 'gesendet' => 'sent', 'fehler' => 'failed', 'abgefangen' => 'intercepted', 'offen' => 'unknown' ),
		'source_type' => array( 'Sonstiges' => 'Other', 'Unbekannt' => 'Unknown' ),
		'context'     => array( 'Backend' => 'Admin', 'Website' => 'Frontend' ),
	);
	foreach ( $map as $column => $values ) {
		foreach ( $values as $old => $new ) {
			$wpdb->update( $table, array( $column => $new ), array( $column => $old ) );
		}
	}

	sbsm_queue_install();
	sbsm_files_install();
	update_option( 'sbsm_db_version', SBSM_DB_VERSION );
}

add_action(
	'init',
	function () {
		if ( get_option( 'sbsm_db_version' ) !== SBSM_DB_VERSION ) {
			sbsm_log_install();
		}
		if ( ! wp_next_scheduled( 'sbsm_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sbsm_cleanup' );
		}
	}
);

add_action( 'sbsm_cleanup', 'sbsm_log_cleanup' );
function sbsm_log_cleanup() {
	global $wpdb;
	$days = (int) sbsm_settings()['retention_days'];
	if ( $days < 1 ) {
		return; // 0 = keep forever.
	}
	$table  = sbsm_log_table();
	$before = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT files FROM {$table} WHERE created_at < %s AND files <> ''", $before ) ) as $folder ) { // phpcs:ignore WordPress.DB
		sbsm_files_delete( $folder );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s AND status <> 'queued'", $before ) ); // phpcs:ignore WordPress.DB
}

/** IDs of messages currently being sent (a stack, in case sending nests). */
function &sbsm_log_stack() {
	static $stack = array();
	return $stack;
}

/** Removes one-time links and passwords, so the log cannot be abused. */
function sbsm_redact( $text ) {
	$text = (string) $text;
	// Link parameters: password reset, confirmations, recovery mode.
	$text = preg_replace(
		'/((?:[?&]|&amp;|&#0?38;)(?:key|token|rp_key|reset_key|confirm_key|rm_token|rm_key|hash|adminhash|newuseremail|_wpnonce|code|auth|sig|signature)=)[^&\s"\'<>]+/i',
		'$1[removed]',
		$text
	);
	// "Password: xyz" in plain text or HTML, in common languages.
	$text = preg_replace(
		'/\b((?:passwort|password|kennwort|mot de passe|contraseña|wachtwoord|senha|hasło)\s*:\s*(?:<[^>]+>\s*)*)[^\s<]+/iu',
		'$1[removed]',
		(string) $text
	);
	return (string) $text;
}

function sbsm_list_to_string( $value ) {
	if ( is_array( $value ) ) {
		$value = implode( ', ', array_filter( array_map( 'strval', $value ) ) );
	}
	return (string) $value;
}

/**
 * Assigns a file to a plugin, a theme or WordPress itself.
 *
 * @return array{0:string,1:string,2:string} Type, name, relative path.
 */
function sbsm_classify_file( $file ) {
	$file = wp_normalize_path( $file );
	$abs  = wp_normalize_path( ABSPATH );
	$rel  = 0 === strpos( $file, $abs ) ? substr( $file, strlen( $abs ) ) : basename( $file );

	$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
	if ( 0 === strpos( $file, $plugins ) ) {
		$slug = strtok( substr( $file, strlen( $plugins ) ), '/' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( get_plugins() as $main => $data ) {
			if ( $main === $slug || 0 === strpos( $main, $slug . '/' ) ) {
				return array( 'Plugin', $data['Name'], $rel );
			}
		}
		return array( 'Plugin', $slug, $rel );
	}

	$mu = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
	if ( 0 === strpos( $file, $mu ) ) {
		return array( 'MU-Plugin', strtok( substr( $file, strlen( $mu ) ), '/' ), $rel );
	}

	$themes = trailingslashit( wp_normalize_path( get_theme_root() ) );
	if ( 0 === strpos( $file, $themes ) ) {
		$slug  = strtok( substr( $file, strlen( $themes ) ), '/' );
		$theme = wp_get_theme( $slug );
		return array( 'Theme', $theme->exists() ? $theme->get( 'Name' ) : $slug, $rel );
	}

	// Includes the WordPress files in the root folder, such as wp-login.php.
	if ( preg_match( '#^(wp-includes/|wp-admin/|(wp-[a-z-]+|xmlrpc|index)\.php$)#', $rel ) ) {
		return array( 'WordPress', 'WordPress', $rel );
	}
	// Under WP-CLI everything outside the WordPress folder belongs to WP-CLI itself.
	if ( false !== strpos( $file, 'wp-cli' ) || ( defined( 'WP_CLI' ) && WP_CLI && 0 !== strpos( $file, $abs ) ) ) {
		return array( 'WP-CLI', 'WP-CLI', $rel );
	}
	return array( 'Other', basename( $file ), $rel );
}

/** Finds where wp_mail() was called and what triggered the call. */
function sbsm_find_source() {
	$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace

	$start = null;
	foreach ( $frames as $i => $f ) {
		if ( 'wp_mail' === $f['function'] && empty( $f['class'] ) ) {
			$start = $i;
		}
	}

	$result = array(
		'source_type' => 'Unknown',
		'source_name' => 'Unknown',
		'source_file' => '',
		'source_func' => '',
		'trace'       => '',
	);
	if ( null === $start ) {
		return $result;
	}

	$trace  = array();
	$direct = null;
	$origin = null;
	$count  = count( $frames );
	for ( $i = $start; $i < $count; $i++ ) {
		$f = $frames[ $i ];
		if ( empty( $f['file'] ) ) {
			continue;
		}
		// The function containing this line is named by the next entry.
		$next = $frames[ $i + 1 ] ?? array();
		$func = isset( $next['function'] ) ? ( $next['class'] ?? '' ) . ( $next['type'] ?? '' ) . $next['function'] . '()' : '';
		list( $type, $name, $rel ) = sbsm_classify_file( $f['file'] );
		$entry = array( $type, $name, $rel . ':' . ( $f['line'] ?? 0 ), $func );

		if ( null === $direct ) {
			$direct = $entry;
		}
		if ( null === $origin && ! in_array( $type, array( 'WordPress', 'WP-CLI' ), true ) ) {
			$origin = $entry;
		}
		if ( count( $trace ) < 20 ) {
			$trace[] = $entry[2] . ( $func ? '  ' . $func : '' );
		}
	}

	// A plugin calling a WordPress function is the real source.
	$main = $origin ? $origin : $direct;
	if ( $main ) {
		$result = array(
			'source_type' => $main[0],
			'source_name' => $main[1],
			'source_file' => $main[2],
			'source_func' => $main[3],
			'trace'       => implode( "\n", $trace ),
		);
	}
	return $result;
}

function sbsm_server_value( $key, $max = 255 ) {
	if ( empty( $_SERVER[ $key ] ) ) {
		return '';
	}
	return substr( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ), 0, $max );
}

/** URL without query string, which may contain secrets. */
function sbsm_strip_query( $url ) {
	return substr( (string) strtok( esc_url_raw( (string) $url ), '?#' ), 0, 255 );
}

/** Type of request and address. */
function sbsm_request_info() {
	$path = '';
	if ( ! empty( $_SERVER['REQUEST_URI'] ) ) {
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return array( 'WP-CLI', '' );
	}
	if ( wp_doing_cron() ) {
		return array( 'Cron', '' );
	}
	if ( wp_doing_ajax() ) {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return array( 'AJAX', $path . ( $action ? ' (action ' . $action . ')' : '' ) );
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return array( 'REST', $path );
	}
	return array( is_admin() ? 'Admin' : 'Frontend', $path );
}

/** IP address, user agent and referrer of the visitor who caused the email. */
function sbsm_client_info() {
	$s    = sbsm_settings();
	$info = array(
		'ip'           => '',
		'ip_forwarded' => '',
		'user_agent'   => '',
		'referer'      => '',
		'method'       => '',
	);
	if ( ! $s['log_client'] || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return $info;
	}
	$info['ip'] = sbsm_server_value( 'REMOTE_ADDR', 45 );
	// Reported by a proxy such as Cloudflare; a visitor can forge it without one.
	$forwarded            = sbsm_server_value( 'HTTP_CF_CONNECTING_IP' );
	$forwarded            = $forwarded ? $forwarded : trim( (string) strtok( sbsm_server_value( 'HTTP_X_FORWARDED_FOR' ), ',' ) );
	$info['ip_forwarded'] = filter_var( $forwarded, FILTER_VALIDATE_IP ) ? $forwarded : '';
	if ( $s['anonymize_ip'] ) {
		$info['ip']           = $info['ip'] ? wp_privacy_anonymize_ip( $info['ip'] ) : '';
		$info['ip_forwarded'] = $info['ip_forwarded'] ? wp_privacy_anonymize_ip( $info['ip_forwarded'] ) : '';
	}
	$info['user_agent'] = sbsm_server_value( 'HTTP_USER_AGENT' );
	$info['referer']    = sbsm_strip_query( sbsm_server_value( 'HTTP_REFERER', 500 ) );
	$info['method']     = sbsm_server_value( 'REQUEST_METHOD', 10 );
	return $info;
}

add_filter( 'wp_mail', 'sbsm_log_start', PHP_INT_MAX );
function sbsm_log_start( $atts ) {
	$stack = &sbsm_log_stack();
	try {
		global $wpdb, $wp_current_filter;

		$s    = sbsm_settings();
		$body = (string) ( $atts['message'] ?? '' );
		$size = strlen( $body );
		if ( ! $s['log_body'] ) {
			$body = '';
		} else {
			$body = sbsm_redact( $body );
			if ( strlen( $body ) > 200000 ) {
				$body = substr( $body, 0, 200000 );
				$body = wp_check_invalid_utf8( $body, true ) . "\n[…]";
			}
		}

		$attachments = $atts['attachments'] ?? array();
		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}
		$names = array();
		foreach ( array_filter( $attachments ) as $key => $file ) {
			$names[] = is_string( $key ) ? $key : wp_basename( (string) $file );
			$size   += is_string( $file ) && is_readable( $file ) ? (int) filesize( $file ) : 0;
		}
		// A message that is sent again brings its stored attachments.
		foreach ( sbsm_files_list( sbsm_files_pending() ) as $name => $file ) {
			$names[] = (string) $name;
			$size   += $file['size'];
		}

		$headers = $atts['headers'] ?? '';
		$headers = sbsm_redact( is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers );

		// A message from the queue already has its entry.
		$queued = sbsm_queue_current();
		if ( $queued ) {
			sbsm_log_update( $queued, array( 'status' => 'unknown', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'response' => '', 'error' => '' ) );
			$stack[] = $queued;
			return $atts;
		}

		$files = $s['log_attachments'] ? sbsm_files_store( $atts['attachments'] ?? array() )[0] : '';

		$hooks                     = array_diff( (array) $wp_current_filter, array( 'wp_mail' ) );
		list( $context, $request ) = sbsm_request_info();
		$user                      = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;

		$row = array_merge(
			array(
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
				'status'       => 'unknown',
				'to_addr'      => sbsm_list_to_string( $atts['to'] ?? '' ),
				'cc'           => '',
				'bcc'          => '',
				'from_addr'    => '',
				'reply_to'     => '',
				'subject'      => sbsm_redact( $atts['subject'] ?? '' ),
				'body'         => $body,
				'content_type' => '',
				'attachments'  => implode( ', ', $names ),
				'hooks'        => implode( ' > ', $hooks ),
				'context'      => $context,
				'request'      => substr( $request, 0, 255 ),
				'user_login'   => $user && $user->exists() ? $user->user_login : '',
				'transport'    => '',
				'response'     => '',
				'error'        => '',
				'size'         => $size,
				'headers'      => $headers,
				'files'        => $files,
				'debug'        => '',
			),
			sbsm_client_info(),
			sbsm_find_source()
		);
		$row = (array) apply_filters( 'sbsm_log_row', $row, $atts );

		$stack[] = false === $wpdb->insert( sbsm_log_table(), $row ) ? 0 : (int) $wpdb->insert_id;
	} catch ( \Throwable $e ) {
		$stack[] = 0;
		error_log( 'Kistenstein SMTP Mailer log: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
	return $atts;
}

function sbsm_log_update( $id, array $data ) {
	global $wpdb;
	if ( $id ) {
		$wpdb->update( sbsm_log_table(), $data, array( 'id' => $id ) );
	}
}

/** Another plugin takes over delivery and wp_mail() stops early. */
add_filter( 'pre_wp_mail', 'sbsm_log_intercepted', PHP_INT_MAX );
function sbsm_log_intercepted( $result ) {
	if ( null !== $result ) {
		$stack = &sbsm_log_stack();
		sbsm_log_update(
			(int) array_pop( $stack ),
			array(
				'status'   => 'intercepted',
				'response' => $result
					? __( 'Another plugin handled the delivery and reported success.', 'kistenstein-smtp-mailer' )
					: __( 'Another plugin stopped the delivery.', 'kistenstein-smtp-mailer' ),
			)
		);
	}
	return $result;
}

/** Actual headers and route after all plugins have configured PHPMailer. */
add_action( 'phpmailer_init', 'sbsm_log_headers', PHP_INT_MAX );
function sbsm_log_headers( $phpmailer ) {
	$stack = &sbsm_log_stack();
	if ( ! $stack ) {
		return;
	}
	try {
		$format = function ( array $list ) {
			$out = array();
			foreach ( $list as $a ) {
				$out[] = empty( $a[1] ) ? $a[0] : $a[1] . ' <' . $a[0] . '>';
			}
			return implode( ', ', $out );
		};
		if ( 'smtp' === $phpmailer->Mailer ) {
			$transport = 'SMTP ' . $phpmailer->Host . ':' . $phpmailer->Port;
		} elseif ( 'sbsmapi' === $phpmailer->Mailer ) {
			$mailer    = sbsm_settings()['mailer'];
			$names     = array_merge( wp_list_pluck( sbsm_api_services(), 'name' ), array( 'google' => 'Gmail', 'microsoft' => 'Microsoft Graph', 'outlook' => 'Outlook.com', 'zoho' => 'Zoho Mail' ) );
			$transport = ( $names[ $mailer ] ?? $mailer ) . ' API';
		} else {
			$transport = 'mail' === $phpmailer->Mailer ? 'PHP mail()' : $phpmailer->Mailer;
		}
		$conflicts = sbsm_active_conflicts();
		if ( $conflicts && ! sbsm_test_mode() ) {
			$transport .= ' (' . implode( ', ', $conflicts ) . ')';
		}
		if ( '' !== sbsm_current_connection_name() ) {
			$transport .= ' · ' . sbsm_current_connection_name();
		}
		$data = array(
			'from_addr'    => $phpmailer->FromName ? $phpmailer->FromName . ' <' . $phpmailer->From . '>' : $phpmailer->From,
			'cc'           => $format( $phpmailer->getCcAddresses() ),
			'bcc'          => $format( $phpmailer->getBccAddresses() ),
			'reply_to'     => $format( array_values( $phpmailer->getReplyToAddresses() ) ),
			'content_type' => $phpmailer->ContentType,
			'transport'    => $transport,
		);
		// For invalid addresses keep the recipient as originally given.
		$to = $format( $phpmailer->getToAddresses() );
		if ( '' !== $to ) {
			$data['to_addr'] = $to;
		}
		sbsm_log_update( (int) end( $stack ), $data );
	} catch ( \Throwable $e ) {
		error_log( 'Kistenstein SMTP Mailer log: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

add_action( 'wp_mail_succeeded', 'sbsm_log_success' );
function sbsm_log_success() {
	global $phpmailer;
	$stack    = &sbsm_log_stack();
	$id       = (int) array_pop( $stack );
	$response = array();
	try {
		if ( $phpmailer && 'smtp' === $phpmailer->Mailer ) {
			$transaction = $phpmailer->getSMTPInstance()->getLastTransactionID();
			if ( $transaction ) {
				/* translators: %s: transaction ID of the mail server */
				$response[] = sprintf( __( 'Accepted by the server, transaction %s', 'kistenstein-smtp-mailer' ), $transaction );
			}
		} elseif ( $phpmailer && 'sbsmapi' === $phpmailer->Mailer ) {
			$response[] = sbsm_api_response();
		}
		if ( $phpmailer ) {
			$response[] = 'Message-ID ' . $phpmailer->getLastMessageID();
		}
		$response[] = sbsm_backup_note();
	} catch ( \Throwable $e ) {
		$response[] = '';
	}
	sbsm_backup_note( '' );
	sbsm_debug_lines( false );
	sbsm_log_update( $id, array( 'status' => 'sent', 'response' => trim( implode( "\n", $response ) ) ) );
}

add_action( 'wp_mail_failed', 'sbsm_log_failure' );
function sbsm_log_failure( $error ) {
	$stack   = &sbsm_log_stack();
	$id      = (int) array_pop( $stack );
	$message = is_wp_error( $error ) ? wp_strip_all_tags( $error->get_error_message() ) : __( 'Unknown error', 'kistenstein-smtp-mailer' );
	$message = sbsm_scrub( $message );
	$debug   = sbsm_scrub( implode( "\n", sbsm_debug_lines() ) );
	sbsm_debug_lines( false );
	sbsm_log_update( $id, array( 'status' => 'failed', 'error' => $message, 'debug' => $debug ) );
	if ( ! sbsm_test_mode() ) {
		$data = is_wp_error( $error ) ? (array) $error->get_error_data() : array();
		sbsm_alert_queue(
			array(
				'subject' => sbsm_redact( $data['subject'] ?? '' ),
				'to'      => sbsm_list_to_string( $data['to'] ?? '' ),
				'error'   => $message,
			)
		);
	}
}
