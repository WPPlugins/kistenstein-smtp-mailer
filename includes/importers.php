<?php
/**
 * Takes over the settings of other mail plugins directly from the database.
 * Passwords are decrypted in memory, encrypted again right away and never
 * shown. The other plugin is not modified.
 */

defined( 'ABSPATH' ) || exit;

/** Known mail plugins. */
function sbsm_importers() {
	return array(
		'wp-mail-smtp' => array( 'name' => 'WP Mail SMTP', 'file' => 'wp-mail-smtp/wp_mail_smtp.php', 'option' => 'wp_mail_smtp' ),
		'fluent-smtp'  => array( 'name' => 'FluentSMTP', 'file' => 'fluent-smtp/fluent-smtp.php', 'option' => 'fluentmail-settings' ),
		'post-smtp'    => array( 'name' => 'Post SMTP', 'file' => 'post-smtp/postman-smtp.php', 'option' => 'postman_options' ),
		'easy-wp-smtp' => array( 'name' => 'Easy WP SMTP', 'file' => 'easy-wp-smtp/easy-wp-smtp.php', 'option' => 'easy_wp_smtp' ),
		'easy-legacy'  => array( 'name' => 'Easy WP SMTP (1.x)', 'file' => 'easy-wp-smtp/easy-wp-smtp.php', 'option' => 'swpsmtp_options' ),
		'smtp-mailer'  => array( 'name' => 'SMTP Mailer', 'file' => 'smtp-mailer/main.php', 'option' => 'smtp_mailer_options' ),
		'solid-mail'   => array( 'name' => 'Solid Mail', 'file' => 'wp-smtp/wp-smtp.php', 'option' => 'solid_smtp_providers' ),
		'wp-smtp'      => array( 'name' => 'WP SMTP', 'file' => 'wp-smtp/wp-smtp.php', 'option' => 'wp_smtp_options' ),
		'gosmtp'       => array( 'name' => 'GoSMTP', 'file' => 'gosmtp/gosmtp.php', 'option' => 'gosmtp_options' ),
		'suremails'    => array( 'name' => 'SureMail', 'file' => 'suremails/suremails.php', 'option' => 'suremails_connections' ),
		'mailgun'      => array( 'name' => 'Mailgun', 'file' => 'mailgun/mailgun.php', 'option' => 'mailgun' ),
		'smtp2go'      => array( 'name' => 'SMTP2GO', 'file' => 'smtp2go/smtp2go-wordpress-plugin.php', 'option' => 'smtp2go_api_key' ),
		'postmark'     => array( 'name' => 'Postmark', 'file' => 'postmark-approved-wordpress-plugin/postmark.php', 'option' => 'postmark_settings' ),
		'brevo'        => array( 'name' => 'Brevo', 'file' => 'mailin/sendinblue.php', 'option' => 'sib_api_key_v3' ),
	);
}

/**
 * Plugins that connect to an email service. Returns the fields of this plugin.
 *
 * @param string $id Source ID.
 * @param mixed  $o  Stored option.
 * @return array|WP_Error|null Null if the source is not of this kind.
 */
function sbsm_read_service_settings( $id, $o ) {
	$not_readable = new WP_Error( 'sbsm_import', __( 'The settings could not be read. Please set up the connection manually.', 'kistenstein-smtp-mailer' ) );
	switch ( $id ) {
		case 'suremails':
			$connections = is_array( $o ) ? ( $o['connections'] ?? array() ) : array();
			$default     = $o['default_connection']['id'] ?? '';
			$c           = $connections[ $default ] ?? reset( $connections );
			if ( ! $c ) {
				return $not_readable;
			}
			// SureMail stores secrets base64 encoded.
			$decode = function ( $v ) {
				$plain = base64_decode( str_pad( (string) $v, (int) ( 4 * ceil( strlen( (string) $v ) / 4 ) ), '=' ), true );
				return false === $plain ? '' : $plain;
			};
			$common = array( 'from_email' => $c['from_email'] ?? '', 'from_name' => $c['from_name'] ?? '' );
			$type   = strtolower( (string) ( $c['type'] ?? '' ) );
			if ( 'smtp' === $type ) {
				return $common + array(
					'mailer'     => 'smtp',
					'host'       => $c['host'] ?? '',
					'port'       => $c['port'] ?? 587,
					'encryption' => $c['encryption'] ?? 'none',
					'user'       => $c['username'] ?? '',
					'password'   => $decode( $c['password'] ?? '' ),
				);
			}
			if ( 'aws' === $type ) {
				return $common + array( 'mailer' => 'ses', 'api_key' => $decode( $c['username'] ?? '' ), 'api_secret' => $decode( $c['password'] ?? '' ), 'api_region' => $c['region'] ?? '' );
			}
			if ( in_array( $type, array( 'sendgrid', 'brevo', 'mailgun', 'postmark', 'smtp2go' ), true ) ) {
				return $common + array(
					'mailer'     => $type,
					'api_key'    => $decode( $c['api_key'] ?? $c['server_token'] ?? '' ),
					'api_domain' => $c['domain'] ?? '',
					'api_region' => strtolower( (string) ( $c['region'] ?? '' ) ),
				);
			}
			return $not_readable;

		case 'mailgun':
			if ( ! is_array( $o ) ) {
				return $not_readable;
			}
			$region = 'eu' === ( $o['region'] ?? '' ) ? 'eu' : 'us';
			$common = array( 'from_email' => $o['from-address'] ?? '', 'from_name' => $o['from-name'] ?? '', 'force' => ! empty( $o['override-from'] ) );
			if ( ! empty( $o['useAPI'] ) && ! empty( $o['apiKey'] ) ) {
				return $common + array( 'mailer' => 'mailgun', 'api_key' => $o['apiKey'], 'api_domain' => $o['domain'] ?? '', 'api_region' => $region );
			}
			return $common + array(
				'mailer'     => 'smtp',
				'host'       => 'eu' === $region ? 'smtp.eu.mailgun.org' : 'smtp.mailgun.org',
				'port'       => 587,
				'encryption' => 'tls',
				'user'       => $o['username'] ?? '',
				'password'   => (string) ( $o['password'] ?? '' ),
			);

		case 'smtp2go':
			$key = (string) $o;
			if ( 0 !== strpos( $key, 'api-' ) ) {
				$key = sbsm_decrypt_smtp2go( $key );
			}
			return $key ? array( 'mailer' => 'smtp2go', 'api_key' => $key ) : $not_readable;

		case 'postmark':
			$data = is_string( $o ) ? json_decode( $o, true ) : $o;
			if ( empty( $data['api_key'] ) ) {
				return $not_readable;
			}
			return array( 'mailer' => 'postmark', 'api_key' => $data['api_key'], 'from_email' => $data['sender_address'] ?? '' );

		case 'brevo':
			return is_string( $o ) && '' !== $o ? array( 'mailer' => 'brevo', 'api_key' => $o ) : $not_readable;
	}
	return null;
}

/** SMTP2GO encrypts its key with AES-256-CTR and a key from wp-config.php. */
function sbsm_decrypt_smtp2go( $stored ) {
	$raw = base64_decode( $stored, true );
	if ( ! function_exists( 'openssl_decrypt' ) || false === $raw || strlen( $raw ) <= 16 ) {
		return '';
	}
	foreach ( array( 'SMTP2GO_ENCRYPTION_KEY', 'AUTH_KEY' ) as $constant ) {
		if ( defined( $constant ) ) {
			$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-ctr', constant( $constant ), 0, substr( $raw, 0, 16 ) );
			if ( is_string( $plain ) && 0 === strpos( $plain, 'api-' ) ) {
				return $plain;
			}
		}
	}
	return '';
}

/** Stores the result of sbsm_read_service_settings(). */
function sbsm_import_service( array $data ) {
	$s = sbsm_settings();

	$s['mailer'] = $data['mailer'];
	if ( 'smtp' === $data['mailer'] ) {
		$enc             = strtolower( (string) $data['encryption'] );
		$s['provider']   = '';
		$s['host']       = sanitize_text_field( $data['host'] );
		$s['port']       = (int) $data['port'] ? (int) $data['port'] : 587;
		$s['encryption'] = in_array( $enc, array( 'tls', 'ssl' ), true ) ? $enc : 'none';
		$s['auth']       = true;
		$s['user']       = (string) $data['user'];
		$s['pass']       = sbsm_encrypt( (string) $data['password'] );
	} else {
		$s['api_key']    = sbsm_encrypt( (string) $data['api_key'] );
		$s['api_secret'] = sbsm_encrypt( (string) ( $data['api_secret'] ?? '' ) );
		$s['api_domain'] = sanitize_text_field( $data['api_domain'] ?? '' );
		$s['api_region'] = sanitize_key( $data['api_region'] ?? '' );
	}
	if ( ! empty( $data['from_email'] ) ) {
		$s['from_email'] = sanitize_email( $data['from_email'] );
	}
	if ( ! empty( $data['from_name'] ) ) {
		$s['from_name'] = sanitize_text_field( $data['from_name'] );
	}
	if ( ! empty( $data['force'] ) ) {
		$s['force_email'] = true;
	}
	sbsm_save( $s );
	return true;
}

function sbsm_plugin_is_active( $file ) {
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	// WP Mail SMTP Pro uses its own folder name.
	$files = array( $file );
	if ( 'wp-mail-smtp/wp_mail_smtp.php' === $file ) {
		$files[] = 'wp-mail-smtp-pro/wp_mail_smtp.php';
	}
	return (bool) array_intersect( $files, $active );
}

/** Importers for which settings exist on this site. */
function sbsm_available_importers() {
	$found = array();
	foreach ( sbsm_importers() as $id => $importer ) {
		if ( ! empty( get_option( $importer['option'] ) ) ) {
			$importer['active'] = sbsm_plugin_is_active( $importer['file'] );
			$found[ $id ]       = $importer;
		}
	}
	// Active plugins first, because their settings are the current ones.
	uasort(
		$found,
		function ( $a, $b ) {
			return (int) $b['active'] - (int) $a['active'];
		}
	);
	return $found;
}

/** Names of other mail plugins that are currently active. */
function sbsm_active_conflicts() {
	$names = array();
	foreach ( sbsm_importers() as $importer ) {
		if ( sbsm_plugin_is_active( $importer['file'] ) ) {
			$names[ $importer['file'] ] = preg_replace( '/ \(.*\)$/', '', $importer['name'] );
		}
	}
	return array_values( $names );
}

/**
 * @return true|WP_Error
 */
function sbsm_import( $id ) {
	$importers = sbsm_importers();
	if ( ! isset( $importers[ $id ] ) ) {
		return new WP_Error( 'sbsm_import', __( 'Unknown source.', 'kistenstein-smtp-mailer' ) );
	}
	$options = get_option( $importers[ $id ]['option'] );
	if ( empty( $options ) ) {
		return new WP_Error( 'sbsm_import', __( 'No settings found.', 'kistenstein-smtp-mailer' ) );
	}
	$service = sbsm_read_service_settings( $id, $options );
	if ( null !== $service ) {
		return is_wp_error( $service ) ? $service : sbsm_import_service( $service );
	}
	if ( ! is_array( $options ) ) {
		return new WP_Error( 'sbsm_import', __( 'No settings found.', 'kistenstein-smtp-mailer' ) );
	}
	if ( ( 'wp-mail-smtp' === $id || 'easy-wp-smtp' === $id ) && isset( $options['mail']['mailer'] ) && 'smtp' !== $options['mail']['mailer'] ) {
		return sbsm_import_api( $options );
	}
	$data = sbsm_read_foreign_settings( $id, $options );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$s = sbsm_settings();

	$s['mailer']     = 'smtp';
	$s['provider']   = '';
	$s['host']       = sanitize_text_field( $data['host'] );
	$s['port']       = (int) $data['port'] ? (int) $data['port'] : 587;
	$enc             = strtolower( (string) $data['encryption'] );
	$s['encryption'] = in_array( $enc, array( 'tls', 'ssl' ), true ) ? $enc : 'none';
	$s['autotls']    = (bool) ( $data['autotls'] ?? true );
	$s['auth']       = (bool) $data['auth'];
	$s['user']       = (string) $data['user'];
	if ( '' !== (string) ( $data['from_email'] ?? '' ) ) {
		$s['from_email'] = sanitize_email( $data['from_email'] );
	}
	if ( '' !== (string) ( $data['from_name'] ?? '' ) ) {
		$s['from_name'] = sanitize_text_field( $data['from_name'] );
	}
	$s['force_email'] = ! empty( $data['force_email'] );
	$s['force_name']  = ! empty( $data['force_name'] );
	$s['return_path'] = ! empty( $data['return_path'] );
	if ( is_string( $data['password'] ) && '' !== $data['password'] ) {
		$s['pass'] = sbsm_encrypt( $data['password'] );
	}

	sbsm_save( $s );

	if ( $s['auth'] && false === $data['password'] ) {
		return new WP_Error( 'sbsm_import', __( 'Settings imported, but the password could not be read. Please enter it under Connection.', 'kistenstein-smtp-mailer' ) );
	}
	return true;
}

/**
 * API connections of WP Mail SMTP and Easy WP SMTP.
 *
 * @return true|WP_Error
 */
function sbsm_import_api( array $o ) {
	$map     = array(
		'sendgrid'   => 'sendgrid',
		'sendinblue' => 'brevo',
		'mailgun'    => 'mailgun',
		'mailjet'    => 'mailjet',
		'mailersend' => 'mailersend',
		'mandrill'   => 'mandrill',
		'postmark'   => 'postmark',
		'resend'     => 'resend',
		'smtp2go'    => 'smtp2go',
		'sparkpost'  => 'sparkpost',
		'amazonses'  => 'ses',
		'sendlayer'  => 'sendlayer',
		'smtpcom'    => 'smtpcom',
		'elasticemail' => 'elastic',
	);
	$foreign = (string) $o['mail']['mailer'];
	if ( ! isset( $map[ $foreign ] ) ) {
		return new WP_Error( 'sbsm_import', __( 'This connection type cannot be imported. Please set up the connection manually.', 'kistenstein-smtp-mailer' ) );
	}
	$c   = $o[ $foreign ] ?? array();
	$key = (string) ( $c['api_key'] ?? $c['server_api_token'] ?? $c['client_id'] ?? '' );
	if ( '' === $key ) {
		return new WP_Error( 'sbsm_import', __( 'No settings found.', 'kistenstein-smtp-mailer' ) );
	}
	$s               = sbsm_settings();
	$s['mailer']     = $map[ $foreign ];
	$s['api_key']    = sbsm_encrypt( $key );
	$s['api_secret'] = sbsm_encrypt( (string) ( $c['secret_key'] ?? $c['client_secret'] ?? '' ) );
	$s['api_domain'] = sanitize_text_field( $c['domain'] ?? $c['channel'] ?? '' );
	$s['api_region'] = strtolower( sanitize_text_field( $c['region'] ?? '' ) );
	$s['from_email'] = sanitize_email( $o['mail']['from_email'] ?? '' );
	$s['from_name']  = sanitize_text_field( $o['mail']['from_name'] ?? '' );
	$s['force_email'] = ! empty( $o['mail']['from_email_force'] );
	$s['force_name']  = ! empty( $o['mail']['from_name_force'] );
	sbsm_save( $s );
	return true;
}

/**
 * Normalises the format of the other plugin. "password" is false if it exists
 * but cannot be read.
 *
 * @return array|WP_Error
 */
function sbsm_read_foreign_settings( $id, array $o ) {
	$not_smtp = new WP_Error( 'sbsm_import', __( 'The source does not use an SMTP connection. Please set up the connection manually.', 'kistenstein-smtp-mailer' ) );
	$empty    = array(
		'host'       => '',
		'port'       => 587,
		'encryption' => 'tls',
		'auth'       => true,
		'user'       => '',
		'password'   => '',
	);

	switch ( $id ) {
		case 'wp-mail-smtp':
		case 'easy-wp-smtp':
			$mail = $o['mail'] ?? array();
			$smtp = $o['smtp'] ?? array();
			if ( 'smtp' !== ( $mail['mailer'] ?? '' ) || empty( $smtp['host'] ) ) {
				return $not_smtp;
			}
			$password = '';
			if ( ! empty( $smtp['pass'] ) ) {
				$is_wpms  = 'wp-mail-smtp' === $id;
				$constant = $is_wpms ? 'WPMS_CRYPTO_KEY' : 'EASY_WP_SMTP_CRYPTO_KEY';
				$key      = defined( $constant )
					? constant( $constant )
					: base64_decode( (string) get_option( $is_wpms ? 'wp_mail_smtp_mail_key' : 'easy_wp_smtp_mail_key', '' ) );
				$password = sbsm_decrypt( $smtp['pass'], $key );
				if ( false !== $password ) {
					// These plugins strip slashes only when reading the value.
					$password = stripslashes( $password );
				}
			}
			return array(
				'host'        => $smtp['host'],
				'port'        => $smtp['port'] ?? 587,
				'encryption'  => $smtp['encryption'] ?? 'none',
				'autotls'     => ! empty( $smtp['autotls'] ),
				'auth'        => ! empty( $smtp['auth'] ),
				'user'        => $smtp['user'] ?? '',
				'password'    => $password,
				'from_email'  => $mail['from_email'] ?? '',
				'from_name'   => $mail['from_name'] ?? '',
				'force_email' => $mail['from_email_force'] ?? false,
				'force_name'  => $mail['from_name_force'] ?? false,
				'return_path' => $mail['return_path'] ?? false,
			);

		case 'fluent-smtp':
			$connections = $o['connections'] ?? array();
			$key         = $o['misc']['default_connection'] ?? '';
			$connection  = $connections[ $key ] ?? reset( $connections );
			$c           = $connection['provider_settings'] ?? array();
			if ( 'smtp' !== ( $c['provider'] ?? '' ) ) {
				return $not_smtp;
			}
			$password = (string) ( $c['password'] ?? '' );
			if ( '' !== $password && ! empty( $o['use_encrypt'] ) && 'yes' !== ( $c['disable_encryption'] ?? '' ) ) {
				$password = sbsm_decrypt_fluent( $password );
			}
			return array(
				'host'        => $c['host'] ?? '',
				'port'        => $c['port'] ?? 587,
				'encryption'  => $c['encryption'] ?? 'none',
				'autotls'     => 'no' !== ( $c['auto_tls'] ?? 'yes' ),
				'auth'        => 'no' !== ( $c['auth'] ?? 'yes' ),
				'user'        => $c['username'] ?? '',
				'password'    => $password,
				'from_email'  => $c['sender_email'] ?? '',
				'from_name'   => $c['sender_name'] ?? '',
				'force_email' => 'no' !== ( $c['force_from_email'] ?? 'no' ),
				'force_name'  => 'yes' === ( $c['force_from_name'] ?? 'no' ),
			);

		case 'post-smtp':
			if ( 'smtp' !== ( $o['transport_type'] ?? 'smtp' ) || empty( $o['hostname'] ) || 'oauth2' === ( $o['auth_type'] ?? '' ) ) {
				return $not_smtp;
			}
			$stored   = (string) ( $o['basic_auth_password'] ?? '' );
			$decoded  = base64_decode( $stored, true );
			return array(
				'host'        => $o['hostname'],
				'port'        => $o['port'] ?? 587,
				'encryption'  => $o['enc_type'] ?? 'none',
				'auth'        => 'none' !== ( $o['auth_type'] ?? 'login' ),
				'user'        => $o['basic_auth_username'] ?? '',
				'password'    => false === $decoded ? $stored : $decoded,
				'from_email'  => $o['sender_email'] ?? '',
				'from_name'   => $o['sender_name'] ?? '',
				'force_email' => ! empty( $o['prevent_sender_email_override'] ),
				'force_name'  => ! empty( $o['prevent_sender_name_override'] ),
				'return_path' => ! empty( $o['envelope_sender'] ),
			);

		case 'easy-legacy':
			$c = $o['smtp_settings'] ?? array();
			if ( empty( $c['host'] ) ) {
				return $not_smtp;
			}
			$stored   = (string) ( $c['password'] ?? '' );
			$decoded  = base64_decode( $stored, true );
			// Newer 1.x versions could encrypt the value; that cannot be read here.
			$readable = false !== $decoded && 1 === preg_match( '//u', $decoded );
			return array(
				'host'       => $c['host'],
				'port'       => $c['port'] ?? 587,
				'encryption' => $c['type_encryption'] ?? 'none',
				'auth'       => 'yes' === ( $c['autentication'] ?? 'yes' ),
				'user'       => $c['username'] ?? '',
				'password'   => '' === $stored ? '' : ( $readable ? $decoded : false ),
				'from_email' => $o['from_email_field'] ?? '',
				'from_name'  => $o['from_name_field'] ?? '',
			);

		case 'smtp-mailer':
			if ( empty( $o['smtp_host'] ) ) {
				return $not_smtp;
			}
			return array(
				'host'        => $o['smtp_host'],
				'port'        => $o['smtp_port'] ?? 587,
				'encryption'  => $o['type_of_encryption'] ?? 'none',
				'auth'        => 'false' !== ( $o['smtp_auth'] ?? 'true' ),
				'user'        => $o['smtp_username'] ?? '',
				'password'    => base64_decode( (string) ( $o['smtp_password'] ?? '' ) ),
				'from_email'  => $o['from_email'] ?? '',
				'from_name'   => $o['from_name'] ?? '',
				'force_email' => ! empty( $o['force_from_address'] ),
			);

		case 'solid-mail':
			$chosen = null;
			foreach ( $o as $provider ) {
				if ( is_array( $provider ) && ! empty( $provider['smtp_host'] ) && ( null === $chosen || ! empty( $provider['is_default'] ) ) ) {
					$chosen = $provider;
				}
			}
			if ( ! $chosen ) {
				return $not_smtp;
			}
			return array_merge(
				$empty,
				array(
					'host'       => $chosen['smtp_host'],
					'port'       => $chosen['smtp_port'] ?? 587,
					'encryption' => $chosen['smtp_secure'] ?? 'none',
					'auth'       => 'no' !== ( $chosen['smtp_auth'] ?? 'yes' ),
					'user'       => $chosen['smtp_username'] ?? '',
					'password'   => (string) ( $chosen['smtp_password'] ?? '' ),
					'from_email' => $chosen['from_email'] ?? '',
					'from_name'  => $chosen['from_name'] ?? '',
				)
			);

		case 'wp-smtp':
			if ( empty( $o['host'] ) ) {
				return $not_smtp;
			}
			return array(
				'host'       => $o['host'],
				'port'       => $o['port'] ?? 587,
				'encryption' => $o['smtpsecure'] ?? 'none',
				'auth'       => 'no' !== ( $o['smtpauth'] ?? 'yes' ),
				'user'       => $o['username'] ?? '',
				'password'   => (string) ( $o['password'] ?? '' ),
				'from_email' => $o['from'] ?? '',
				'from_name'  => $o['fromname'] ?? '',
			);

		case 'gosmtp':
			$c = $o['mailer'][0] ?? array();
			if ( empty( $c['smtp_host'] ) ) {
				return $not_smtp;
			}
			return array(
				'host'        => $c['smtp_host'],
				'port'        => $c['smtp_port'] ?? 587,
				'encryption'  => $c['encryption'] ?? 'none',
				'autotls'     => false,
				'auth'        => 'Yes' === ( $c['smtp_auth'] ?? 'Yes' ),
				'user'        => $c['smtp_username'] ?? '',
				'password'    => (string) ( $c['smtp_password'] ?? '' ),
				'from_email'  => $o['from_email'] ?? '',
				'from_name'   => $o['from_name'] ?? '',
				'force_email' => ! empty( $o['force_from_email'] ),
				'force_name'  => ! empty( $o['force_from_name'] ),
			);
	}
	return $not_smtp;
}

/** FluentSMTP uses AES-256-CTR with keys from wp-config.php. */
function sbsm_decrypt_fluent( $stored ) {
	if ( ! function_exists( 'openssl_decrypt' ) ) {
		return false;
	}
	$salt = defined( 'FLUENTMAIL_ENCRYPT_SALT' ) ? FLUENTMAIL_ENCRYPT_SALT : ( defined( 'LOGGED_IN_SALT' ) && '' !== LOGGED_IN_SALT ? LOGGED_IN_SALT : 'this-is-a-fallback-salt-but-not-secure' );
	$key  = defined( 'FLUENTMAIL_ENCRYPT_KEY' ) ? FLUENTMAIL_ENCRYPT_KEY : ( defined( 'LOGGED_IN_KEY' ) && '' !== LOGGED_IN_KEY ? LOGGED_IN_KEY : 'this-is-a-fallback-key-but-not-secure' );
	$raw  = base64_decode( $stored, true );
	if ( false === $raw ) {
		return false;
	}
	$length = openssl_cipher_iv_length( 'aes-256-ctr' );
	$iv     = str_pad( substr( $raw, 0, $length ), 16, "\0" );
	$plain  = openssl_decrypt( substr( $raw, $length ), 'aes-256-ctr', $key, 0, $iv );
	if ( ! $plain || substr( $plain, -strlen( $salt ) ) !== $salt ) {
		return false;
	}
	return substr( $plain, 0, -strlen( $salt ) );
}
