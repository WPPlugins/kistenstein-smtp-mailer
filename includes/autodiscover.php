<?php
/**
 * Finds the SMTP settings for an email address.
 *
 * Sources, in order: the autoconfig file of the domain, the Mozilla database,
 * DNS SRV records (RFC 6186 and 8314), the mail provider behind the MX record
 * and common host names. Only the domain is sent anywhere, never the address.
 *
 * Because the domain is user input, requests only go to public IP addresses and
 * mail ports.
 */

defined( 'ABSPATH' ) || exit;

/** @return string Domain in ASCII form, empty if invalid. */
function sbsm_discover_domain( $email ) {
	$domain = strtolower( trim( (string) substr( strrchr( '@' . $email, '@' ), 1 ) ) );
	if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $domain ) ) {
		$domain = (string) idn_to_ascii( $domain );
	}
	return preg_match( '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/', $domain ) ? $domain : '';
}

/** True if the host name resolves only to public addresses. */
function sbsm_is_public_host( $host ) {
	if ( ! preg_match( '/^[a-z0-9.-]{4,253}$/i', $host ) || filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	$ips = gethostbynamel( $host );
	if ( ! $ips ) {
		return false;
	}
	foreach ( $ips as $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
	}
	return true;
}

/** Reads an autoconfig XML file and returns the outgoing servers. */
function sbsm_discover_xml( $url ) {
	$response = wp_safe_remote_get( $url, array( 'timeout' => 6, 'redirection' => 2, 'limit_response_size' => 100000 ) );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}
	$xml = wp_remote_retrieve_body( $response );
	// No document type declarations, so no entity expansion.
	if ( false !== stripos( $xml, '<!DOCTYPE' ) || ! function_exists( 'simplexml_load_string' ) ) {
		return array();
	}
	$previous = libxml_use_internal_errors( true );
	$document = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
	libxml_use_internal_errors( $previous );
	if ( ! $document ) {
		return array();
	}
	$found = array();
	foreach ( (array) $document->xpath( '//outgoingServer[@type="smtp"]' ) as $server ) {
		$socket  = strtoupper( (string) $server->socketType );
		$found[] = array(
			'host' => strtolower( trim( (string) $server->hostname ) ),
			'port' => (int) $server->port,
			'enc'  => 'SSL' === $socket ? 'ssl' : ( 'STARTTLS' === $socket ? 'tls' : 'none' ),
			'user' => (string) $server->username,
		);
	}
	return $found;
}

/** Provider templates matching the MX host of a domain. */
function sbsm_discover_mx( $domain ) {
	$map   = array(
		'cyon.ch'                => 'cyon',
		'cyon.net'               => 'cyon',
		'hostpoint.ch'           => 'hostpoint',
		'metanet.ch'             => 'metanet',
		'infomaniak'             => 'infomaniak',
		'servicehoster.ch'       => 'green_web',
		'mail-ch.ch'             => 'green_consumer',
		'novatrend.ch'           => 'novatrend',
		'genotec.ch'             => 'genotec',
		'webland.ch'             => 'webland',
		'bluewin.ch'             => 'bluewin',
		'sunrise.ch'             => 'sunrise',
		'protonmail.ch'          => 'proton',
		'google.com'             => 'gmail',
		'googlemail.com'         => 'gmail',
		'outlook.com'            => 'm365smtp',
		'ionos.'                 => 'ionos',
		'kundenserver.de'        => 'ionos',
		'strato.de'              => 'strato',
		'rzone.de'               => 'strato',
		'your-server.de'         => 'hetzner',
		'ispgateway.de'          => 'ispgateway',
		'agenturserver.de'       => 'mittwald',
		'gmx.net'                => 'gmx',
		'web.de'                 => 'webde',
		't-online.de'            => 'tonline',
		'mailbox.org'            => 'mailboxorg',
		'posteo.de'              => 'posteo',
		'ovh.net'                => 'ovh',
		'gandi.net'              => 'gandi',
		'transip.'               => 'transip',
		'mailprotect.be'         => 'combell',
		'one.com'                => 'onecom',
		'simply.com'             => 'simply',
		'loopia.se'              => 'loopia',
		'aruba.it'               => 'aruba',
		'hostinger'              => 'hostinger',
		'zoho.eu'                => 'zohoeu',
		'messagingengine.com'    => 'fastmail',
		'icloud.com'             => 'icloud',
		'yahoodns.net'           => 'yahoo',
	);
	$hosts = array();
	if ( ! function_exists( 'getmxrr' ) || ! getmxrr( $domain, $hosts ) ) {
		return array();
	}
	$providers = array();
	foreach ( sbsm_providers() as $group ) {
		$providers += $group;
	}
	$found = array();
	foreach ( $hosts as $mx ) {
		foreach ( $map as $needle => $id ) {
			if ( false !== stripos( $mx, $needle ) && isset( $providers[ $id ] ) ) {
				$p             = $providers[ $id ];
				$found[ $id ] = array(
					'host'     => 'placeholder' === ( $p['note'] ?? '' ) ? '' : $p['host'],
					'port'     => $p['port'],
					'enc'      => $p['enc'],
					'user'     => '%EMAILADDRESS%',
					'provider' => $id,
					'name'     => $p['name'],
					'note'     => sbsm_provider_note( $p['note'] ?? '' ),
				);
			}
		}
	}
	return array_values( $found );
}

/** Servers announced in DNS. */
function sbsm_discover_srv( $domain ) {
	$found = array();
	if ( ! function_exists( 'dns_get_record' ) ) {
		return $found;
	}
	foreach ( array( '_submissions._tcp.' => 'ssl', '_submission._tcp.' => 'tls' ) as $prefix => $enc ) {
		$records = @dns_get_record( $prefix . $domain, DNS_SRV ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( (array) $records as $r ) {
			if ( ! empty( $r['target'] ) && '.' !== $r['target'] ) {
				$found[] = array( 'host' => strtolower( rtrim( $r['target'], '.' ) ), 'port' => (int) $r['port'], 'enc' => $enc, 'user' => '%EMAILADDRESS%' );
			}
		}
	}
	return $found;
}

/**
 * Connects, greets and checks the offered encryption. No login, nothing is sent.
 */
function sbsm_probe_server( $host, $port, $enc, $timeout = 4 ) {
	if ( ! in_array( (int) $port, array( 25, 465, 587, 2525 ), true ) || ! sbsm_is_public_host( $host ) ) {
		return false;
	}
	require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
	$options          = array( 'ssl' => array( 'peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true ) );
	$smtp             = new PHPMailer\PHPMailer\SMTP();
	$smtp->Timeout    = $timeout; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	$smtp->Timelimit  = $timeout; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	try {
		if ( ! $smtp->connect( ( 'ssl' === $enc ? 'ssl://' : '' ) . $host, (int) $port, $timeout, $options ) ) {
			return false;
		}
		$ok = $smtp->hello( 'autodiscover.invalid' ) && ( 'tls' !== $enc || $smtp->startTLS() );
		$smtp->quit();
		$smtp->close();
		return (bool) $ok;
	} catch ( \Throwable $e ) {
		$smtp->close();
		return false;
	}
}

/**
 * @param string $email Email address.
 * @return array|WP_Error Settings with "host", "port", "enc", "user", "source" and "verified".
 */
function sbsm_discover( $email ) {
	$domain = sbsm_discover_domain( $email );
	if ( '' === $domain || ! is_email( $email ) ) {
		return new WP_Error( 'sbsm_discover', __( 'Please enter a valid email address.', 'kistenstein-smtp-mailer' ) );
	}
	$sources = array(
		__( 'Autoconfig file of the domain', 'kistenstein-smtp-mailer' ) => function () use ( $domain ) {
			$found = sbsm_is_public_host( 'autoconfig.' . $domain ) ? sbsm_discover_xml( 'https://autoconfig.' . $domain . '/mail/config-v1.1.xml' ) : array();
			return $found ? $found : sbsm_discover_xml( 'https://' . $domain . '/.well-known/autoconfig/mail/config-v1.1.xml' );
		},
		__( 'Mozilla provider database', 'kistenstein-smtp-mailer' )    => function () use ( $domain ) {
			return sbsm_discover_xml( 'https://autoconfig.thunderbird.net/v1.1/' . rawurlencode( $domain ) );
		},
		__( 'DNS service records', 'kistenstein-smtp-mailer' )          => function () use ( $domain ) {
			return sbsm_discover_srv( $domain );
		},
		__( 'Provider of the mail exchanger', 'kistenstein-smtp-mailer' ) => function () use ( $domain ) {
			return sbsm_discover_mx( $domain );
		},
		__( 'Common server names', 'kistenstein-smtp-mailer' )          => function () use ( $domain ) {
			$found = array();
			foreach ( array( 'mail.' . $domain, 'smtp.' . $domain ) as $host ) {
				$found[] = array( 'host' => $host, 'port' => 587, 'enc' => 'tls', 'user' => '%EMAILADDRESS%', 'guess' => true );
				$found[] = array( 'host' => $host, 'port' => 465, 'enc' => 'ssl', 'user' => '%EMAILADDRESS%', 'guess' => true );
			}
			return $found;
		},
	);

	$start = time();
	foreach ( $sources as $source => $lookup ) {
		$candidates = $lookup();
		// Encrypted submission ports first.
		usort(
			$candidates,
			function ( $a, $b ) {
				$rank = array( 587 => 0, 465 => 1, 2525 => 2, 25 => 3 );
				return ( $rank[ $a['port'] ] ?? 9 ) - ( $rank[ $b['port'] ] ?? 9 );
			}
		);
		$unverified = null;
		foreach ( $candidates as $c ) {
			if ( 'none' === $c['enc'] ) {
				continue; // Never suggest an unencrypted login.
			}
			$verified = '' !== $c['host'] && time() - $start < 25 && sbsm_probe_server( $c['host'], $c['port'], $c['enc'] );
			if ( $verified || ( null === $unverified && empty( $c['guess'] ) ) ) {
				$result = array(
					'host'     => sanitize_text_field( $c['host'] ),
					'port'     => (int) $c['port'],
					'enc'      => $c['enc'],
					'user'     => sanitize_text_field( str_replace( array( '%EMAILADDRESS%', '%EMAILLOCALPART%', '%EMAILDOMAIN%' ), array( $email, strstr( $email, '@', true ), $domain ), $c['user'] ) ),
					'provider' => $c['provider'] ?? '',
					'note'     => $c['note'] ?? '',
					'source'   => $source,
					'verified' => $verified,
				);
				if ( $verified ) {
					return $result;
				}
				$unverified = $result;
			}
		}
		if ( $unverified ) {
			return $unverified;
		}
	}
	return new WP_Error( 'sbsm_discover', __( 'No settings found. Choose a provider template or enter the server by hand.', 'kistenstein-smtp-mailer' ) );
}

add_action( 'wp_ajax_sbsm_discover', 'sbsm_ajax_discover' );
function sbsm_ajax_discover() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'kistenstein-smtp-mailer' ) ), 403 );
	}
	check_ajax_referer( 'sbsm_discover' );
	$result = sbsm_discover( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	$result['message'] = $result['verified']
		/* translators: 1: server name, 2: where the information comes from */
		? sprintf( __( 'Found and checked: %1$s (%2$s). Enter your password and save.', 'kistenstein-smtp-mailer' ), $result['host'], $result['source'] )
		/* translators: %s: where the information comes from */
		: sprintf( __( 'Suggestion from: %s. The server could not be checked, so verify it with a test email.', 'kistenstein-smtp-mailer' ), $result['source'] );
	if ( $result['note'] ) {
		$result['message'] .= ' ' . $result['note'];
	}
	wp_send_json_success( $result );
}
