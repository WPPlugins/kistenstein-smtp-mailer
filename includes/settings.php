<?php
/**
 * Settings, encryption of secrets and provider templates.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_defaults() {
	return array(
		'mailer'           => 'smtp', // smtp, microsoft, google, default or an API service ID.
		'api_key'          => '',
		'api_secret'       => '',
		'api_domain'       => '',
		'api_region'       => '',
		'alert_email'      => '',
		'alert_slack'      => '',
		'alert_teams'      => '',
		'alert_discord'    => '',
		'alert_webhook'    => '',
		'alert_twilio_sid' => '',
		'alert_twilio_token' => '',
		'alert_twilio_from'  => '',
		'alert_twilio_to'    => '',
		'alert_interval'     => 15,
		'backup_connection'  => '',
		'pause_sending'      => false,
		'queue_enabled'      => false,
		'limit_minute'       => 0,
		'limit_hour'         => 0,
		'limit_day'          => 0,
		'limit_week'         => 0,
		'limit_month'        => 0,
		'log_attachments'    => false,
		'log_debug'          => true,
		'track_opens'        => false,
		'track_clicks'       => false,
		'weekly_report'      => false,
		'weekly_report_to'   => '',
		'delete_on_uninstall' => false,
		'admin_bar'          => true,
		'abilities'          => false,
		'autodiscovery'      => false, // Needs consent: contacts external services.
		'log_roles'          => array(),
		'disabled_emails'    => array(),
		'provider'         => '',
		'host'             => '',
		'port'             => 587,
		'encryption'       => 'tls',
		'autotls'          => true,
		'auth'             => true,
		'user'             => '',
		'pass'             => '', // Secrets are always stored encrypted.
		'ms_tenant'        => '',
		'ms_client_id'     => '',
		'ms_client_secret' => '',
		'g_client_id'      => '',
		'g_client_secret'  => '',
		'g_refresh_token'  => '',
		'g_email'          => '',
		'o_client_id'      => '',
		'o_client_secret'  => '',
		'o_refresh_token'  => '',
		'o_email'          => '',
		'z_region'         => 'eu',
		'z_client_id'      => '',
		'z_client_secret'  => '',
		'z_refresh_token'  => '',
		'z_email'          => '',
		'z_account_id'     => '',
		'from_email'       => '',
		'from_name'        => '',
		'force_email'      => false,
		'force_name'       => false,
		'return_path'      => false,
		'log_body'         => true,
		'log_client'       => false, // Visitor details only on request.
		'anonymize_ip'     => false,
		'retention_days'   => 90,
	);
}

/** Option of this site, or of the main site if the network manages the settings. */
function sbsm_stored_option( $name ) {
	if ( sbsm_managed_by_network() ) {
		return get_blog_option( get_main_site_id(), $name, array() );
	}
	return get_option( $name, array() );
}

function sbsm_managed_by_network() {
	return is_multisite() && ! is_main_site() && get_site_option( 'sbsm_network' );
}

/** Name of the wp-config.php constant that overrides a setting. */
function sbsm_constant_name( $field ) {
	return 'KSMTP_' . strtoupper( $field );
}

/** True if a constant fixes this field of the primary connection. */
function sbsm_is_constant( $field ) {
	return '' === sbsm_use_connection() && defined( sbsm_constant_name( $field ) );
}

/** Settings of the selected connection together with the general settings. */
function sbsm_settings() {
	$stored   = sbsm_stored_option( 'sbsm' );
	$defaults = sbsm_defaults();
	$s        = array_merge( $defaults, is_array( $stored ) ? $stored : array() );
	$id       = sbsm_use_connection();
	if ( '' !== $id ) {
		$connection = sbsm_connections()[ $id ];
		foreach ( sbsm_connection_fields() as $field ) {
			$s[ $field ] = $connection[ $field ] ?? $defaults[ $field ];
		}
		return $s;
	}
	foreach ( array_keys( $defaults ) as $field ) {
		if ( defined( sbsm_constant_name( $field ) ) ) {
			$s[ $field ] = in_array( $field, sbsm_secret_fields(), true ) ? 'constant' : constant( sbsm_constant_name( $field ) );
		}
	}
	return $s;
}

/** Writes settings back to the selected connection. Constants are never stored. */
function sbsm_save( array $values ) {
	$id = sbsm_use_connection();
	foreach ( array_keys( $values ) as $field ) {
		if ( sbsm_is_constant( $field ) ) {
			unset( $values[ $field ] );
		}
	}
	$stored = get_option( 'sbsm', array() );
	$stored = is_array( $stored ) ? $stored : array();
	if ( '' !== $id ) {
		$fields      = array_flip( sbsm_connection_fields() );
		$list        = sbsm_connections();
		$list[ $id ] = array_merge( $list[ $id ], array_intersect_key( $values, $fields ) );
		update_option( 'sbsm_connections', $list );
		$values = array_diff_key( $values, $fields );
	}
	update_option( 'sbsm', array_merge( $stored, $values ) );
}

function sbsm_mailers() {
	return array_merge(
		array(
			'smtp'      => __( 'SMTP (any provider)', 'kistenstein-smtp-mailer' ),
			'microsoft' => __( 'Microsoft 365', 'kistenstein-smtp-mailer' ),
			'outlook'   => __( 'Outlook.com (sign-in)', 'kistenstein-smtp-mailer' ),
			'google'    => __( 'Google / Gmail', 'kistenstein-smtp-mailer' ),
			'zoho'      => 'Zoho Mail',
		),
		wp_list_pluck( sbsm_api_services(), 'name' ),
		array( 'default' => __( 'PHP default (not recommended)', 'kistenstein-smtp-mailer' ) )
	);
}

function sbsm_is_api_mailer( $mailer ) {
	return in_array( $mailer, array( 'microsoft', 'outlook', 'google', 'zoho' ), true ) || array_key_exists( $mailer, sbsm_api_services() );
}

/**
 * Key derived from the WordPress salts in wp-config.php, so a database dump
 * alone does not reveal passwords. If the salts change, secrets must be
 * entered again.
 */
function sbsm_key() {
	return hash( 'sha256', wp_salt( 'auth' ) . '|sbsm', true );
}

function sbsm_encrypt( $plain ) {
	if ( '' === $plain ) {
		return '';
	}
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, sbsm_key() ) );
}

/**
 * @return string|false Plain text, or false if it cannot be decrypted.
 */
function sbsm_decrypt( $stored, $key = null ) {
	$raw = base64_decode( (string) $stored, true );
	if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
		return false;
	}
	$key = null === $key ? sbsm_key() : $key;
	if ( SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== strlen( $key ) ) {
		return false;
	}
	return sodium_crypto_secretbox_open(
		substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		$key
	);
}

/** Decrypted value of one of the secret settings. */
function sbsm_secret( $field ) {
	if ( sbsm_is_constant( $field ) ) {
		return (string) constant( sbsm_constant_name( $field ) );
	}
	$s = sbsm_settings();
	if ( empty( $s[ $field ] ) ) {
		return '';
	}
	$plain = sbsm_decrypt( $s[ $field ] );
	return false === $plain ? '' : $plain;
}

function sbsm_password() {
	return sbsm_secret( 'pass' );
}

/** All secrets of all connections in clear text, used to scrub messages. */
function sbsm_all_secrets() {
	$current = sbsm_use_connection();
	$secrets = array();
	foreach ( array_keys( sbsm_connection_names() ) as $id ) {
		sbsm_use_connection( $id );
		$secrets = array_merge( $secrets, array_filter( array_map( 'sbsm_secret', sbsm_secret_fields() ) ) );
	}
	sbsm_use_connection( $current );
	return array_values( array_unique( $secrets ) );
}

/** Settings that are stored encrypted. */
function sbsm_secret_fields() {
	return array( 'pass', 'ms_client_secret', 'g_client_secret', 'g_refresh_token', 'o_client_secret', 'o_refresh_token', 'z_client_secret', 'z_refresh_token', 'api_key', 'api_secret', 'alert_slack', 'alert_teams', 'alert_discord', 'alert_webhook', 'alert_twilio_token' );
}

/** True if everything needed for the selected mailer is present. */
function sbsm_is_configured() {
	$s = sbsm_settings();
	switch ( $s['mailer'] ) {
		case 'microsoft':
			return '' !== $s['ms_tenant'] && '' !== $s['ms_client_id'] && '' !== sbsm_secret( 'ms_client_secret' ) && '' !== $s['from_email'];
		case 'google':
		case 'outlook':
		case 'zoho':
			$prefix = sbsm_oauth_providers()[ $s['mailer'] ]['prefix'];
			return '' !== $s[ $prefix . '_client_id' ] && '' !== sbsm_secret( $prefix . '_client_secret' ) && '' !== sbsm_secret( $prefix . '_refresh_token' )
				&& ( 'zoho' !== $s['mailer'] || '' !== $s['z_account_id'] );
		case 'default':
			return true;
		default:
			$services = sbsm_api_services();
			if ( isset( $services[ $s['mailer'] ] ) ) {
				$service = $services[ $s['mailer'] ];
				return '' !== sbsm_secret( 'api_key' ) && '' !== $s['from_email']
					&& ( empty( $service['secret'] ) || '' !== sbsm_secret( 'api_secret' ) )
					&& ( empty( $service['domain'] ) || '' !== $s['api_domain'] );
			}
			if ( '' === $s['host'] ) {
				return false;
			}
			return ! $s['auth'] || ( '' !== $s['user'] && '' !== sbsm_password() );
	}
}

/** Short description of the active connection for the page header. */
function sbsm_connection_summary() {
	$s = sbsm_settings();
	if ( 'microsoft' === $s['mailer'] ) {
		return __( 'Sending via Microsoft 365 (Graph API)', 'kistenstein-smtp-mailer' );
	}
	if ( 'google' === $s['mailer'] ) {
		return __( 'Sending via Google (Gmail API)', 'kistenstein-smtp-mailer' );
	}
	if ( 'outlook' === $s['mailer'] || 'zoho' === $s['mailer'] ) {
		/* translators: %s: name of the email service */
		return sprintf( __( 'Sending via the %s API', 'kistenstein-smtp-mailer' ), 'zoho' === $s['mailer'] ? 'Zoho Mail' : 'Outlook.com' );
	}
	if ( 'default' === $s['mailer'] ) {
		return __( 'Sending via the PHP mail function of the server', 'kistenstein-smtp-mailer' );
	}
	$services = sbsm_api_services();
	if ( isset( $services[ $s['mailer'] ] ) ) {
		/* translators: %s: name of the email service */
		return sprintf( __( 'Sending via the %s API', 'kistenstein-smtp-mailer' ), $services[ $s['mailer'] ]['name'] );
	}
	if ( '' === $s['host'] ) {
		return __( 'No mail server configured yet', 'kistenstein-smtp-mailer' );
	}
	/* translators: 1: host name, 2: port number */
	return sprintf( __( 'Sending via %1$s, port %2$d', 'kistenstein-smtp-mailer' ), $s['host'], $s['port'] );
}

/** Provider templates grouped by region. */
function sbsm_providers() {
	static $providers = null;
	if ( null === $providers ) {
		$providers = json_decode( (string) file_get_contents( SBSM_DIR . '/includes/providers.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$providers = is_array( $providers ) ? $providers : array();
	}
	return $providers;
}

function sbsm_provider_groups() {
	return array(
		'ch'    => __( 'Switzerland', 'kistenstein-smtp-mailer' ),
		'dach'  => __( 'Germany and Austria', 'kistenstein-smtp-mailer' ),
		'eu'    => __( 'Rest of Europe', 'kistenstein-smtp-mailer' ),
		'cloud' => __( 'Cloud and email services', 'kistenstein-smtp-mailer' ),
	);
}

function sbsm_provider_note( $note ) {
	$notes = array(
		'panel'        => __( 'The server name can differ per account. Compare it with your customer panel.', 'kistenstein-smtp-mailer' ),
		'placeholder'  => __( 'Replace the server name with the one shown in your customer panel.', 'kistenstein-smtp-mailer' ),
		'token'        => __( 'Requires a separate SMTP token created in your account.', 'kistenstein-smtp-mailer' ),
		'app_password' => __( 'Create an app password in your account and use it instead of your normal password.', 'kistenstein-smtp-mailer' ),
		'relay'        => __( 'The relay service must be enabled in the Google Admin console.', 'kistenstein-smtp-mailer' ),
		'credentials'  => __( 'Use the SMTP credentials from the provider console, not your login.', 'kistenstein-smtp-mailer' ),
		'apikey'       => __( 'The password is an API key from the provider console.', 'kistenstein-smtp-mailer' ),
		'm365_basic'   => __( 'Microsoft disables password login for SMTP by default at the end of December 2026. Use the Microsoft 365 connection instead.', 'kistenstein-smtp-mailer' ),
	);
	return $notes[ $note ] ?? '';
}
