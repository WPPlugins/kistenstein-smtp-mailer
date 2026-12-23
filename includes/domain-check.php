<?php
/**
 * Checks the DNS records of the sender domain: MX, SPF, DKIM and DMARC.
 */

defined( 'ABSPATH' ) || exit;

/** @return string[] TXT records of a name. */
function sbsm_txt_records( $name ) {
	if ( ! function_exists( 'dns_get_record' ) ) {
		return array();
	}
	$records = @dns_get_record( $name, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	$out     = array();
	foreach ( (array) $records as $r ) {
		$out[] = isset( $r['entries'] ) ? implode( '', $r['entries'] ) : (string) ( $r['txt'] ?? '' );
	}
	return $out;
}

/** Public blocklists for server addresses: DNS zone => name. */
function sbsm_blocklists() {
	return array(
		'zen.spamhaus.org' => 'Spamhaus ZEN',
		'bl.spamcop.net'   => 'SpamCop',
		'psbl.surriel.com' => 'PSBL',
	);
}

/**
 * @param string $name Full DNS name of the list entry.
 * @return string listed, clear or unknown (the list refused or did not answer).
 */
function sbsm_blocklist_state( $name ) {
	if ( ! function_exists( 'dns_get_record' ) ) {
		return 'unknown';
	}
	$records = @dns_get_record( $name, DNS_A ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	if ( false === $records ) {
		return 'unknown';
	}
	foreach ( $records as $record ) {
		$answer = (string) ( $record['ip'] ?? '' );
		// 127.255.255.x tells that the query itself was refused.
		return 0 === strpos( $answer, '127.' ) && 0 !== strpos( $answer, '127.255.' ) ? 'listed' : 'unknown';
	}
	return 'clear';
}

/**
 * Public IPv4 addresses of the web server and of the configured mail server.
 * The address of the website itself is not used, a proxy may stand in front.
 *
 * @return array Address => server name.
 */
function sbsm_server_addresses() {
	$found = array();
	if ( ! empty( $_SERVER['SERVER_ADDR'] ) ) {
		$found[ sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) ] = (string) gethostname();
	}
	$s = sbsm_settings();
	if ( 'smtp' === $s['mailer'] && '' !== $s['host'] ) {
		foreach ( array_slice( (array) gethostbynamel( $s['host'] ), 0, 2 ) as $ip ) {
			$found[ (string) $ip ] = $s['host'];
		}
	}
	return array_filter(
		$found,
		function ( $ip ) {
			return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		},
		ARRAY_FILTER_USE_KEY
	);
}

/**
 * Reverse DNS names and blocklist entries of the sending side.
 *
 * @return array[] Rows like sbsm_check_domain().
 */
function sbsm_check_reputation( $domain ) {
	$rows = array();
	$add  = function ( $name, $state, $text ) use ( &$rows ) {
		$rows[] = compact( 'name', 'state', 'text' );
	};
	$start = time();
	foreach ( sbsm_server_addresses() as $ip => $host ) {
		$reverse = gethostbyaddr( $ip );
		if ( $reverse && $reverse !== $ip ) {
			/* translators: 1: IP address, 2: server name, 3: reverse DNS name */
			$add( 'PTR', 'good', sprintf( __( '%1$s (%2$s) resolves to %3$s', 'kistenstein-smtp-mailer' ), $ip, $host, $reverse ) );
		} else {
			/* translators: 1: IP address, 2: server name */
			$add( 'PTR', 'warn', sprintf( __( '%1$s (%2$s) has no reverse DNS name', 'kistenstein-smtp-mailer' ), $ip, $host ) );
		}
		$reversed = implode( '.', array_reverse( explode( '.', $ip ) ) );
		$checks   = array();
		foreach ( sbsm_blocklists() as $zone => $list ) {
			if ( time() - $start <= 20 ) {
				$checks[ $list ] = sbsm_blocklist_state( $reversed . '.' . $zone );
			}
		}
		sbsm_blocklist_rows( $add, $ip, $checks );
	}
	if ( $domain ) {
		sbsm_blocklist_rows( $add, $domain, array( 'Spamhaus DBL' => sbsm_blocklist_state( $domain . '.dbl.spamhaus.org' ) ) );
	}
	return $rows;
}

/** Summarises the answers of the lists for one address or domain. */
function sbsm_blocklist_rows( $add, $subject, array $checks ) {
	$labels = array(
		/* translators: 1: IP address or domain, 2: names of blocklists */
		'listed'  => array( 'bad', __( '%1$s is listed on: %2$s', 'kistenstein-smtp-mailer' ) ),
		/* translators: 1: IP address or domain, 2: names of blocklists */
		'clear'   => array( 'good', __( '%1$s is not listed on: %2$s', 'kistenstein-smtp-mailer' ) ),
		/* translators: 1: IP address or domain, 2: names of blocklists */
		'unknown' => array( 'warn', __( '%1$s could not be checked on: %2$s. The list does not answer this name server.', 'kistenstein-smtp-mailer' ) ),
	);
	foreach ( $labels as $state => $label ) {
		$lists = array_keys( $checks, $state, true );
		if ( $lists ) {
			$add( __( 'Blocklist', 'kistenstein-smtp-mailer' ), $label[0], sprintf( $label[1], $subject, implode( ', ', $lists ) ) );
		}
	}
}

/** DKIM selectors used by common providers. */
function sbsm_dkim_selectors() {
	return array( 'default', 'dkim', 'mail', 'selector1', 'selector2', 'google', 'k1', 's1', 's2', 'mte1', 'smtp', 'zmail', 'zoho', 'protonmail', 'fm1', 'mxvault', 'brevo1', 'mailjet' );
}

/**
 * @param string $domain   Domain name.
 * @param string $selector Additional DKIM selector.
 * @return array[] Rows with "name", "state" (good, warn, bad) and "text".
 */
function sbsm_check_domain( $domain, $selector = '' ) {
	$rows = array();
	$add  = function ( $name, $state, $text ) use ( &$rows ) {
		$rows[] = compact( 'name', 'state', 'text' );
	};

	$mx = array();
	if ( function_exists( 'getmxrr' ) && getmxrr( $domain, $mx ) ) {
		$add( 'MX', 'good', implode( ', ', array_slice( $mx, 0, 5 ) ) );
	} else {
		$add( 'MX', 'warn', __( 'No mail server for incoming messages. Replies cannot be delivered.', 'kistenstein-smtp-mailer' ) );
	}

	$spf = array_values( preg_grep( '/^v=spf1(\s|$)/i', sbsm_txt_records( $domain ) ) );
	if ( ! $spf ) {
		$add( 'SPF', 'bad', __( 'No SPF record. Add one that allows your mail service to send for this domain.', 'kistenstein-smtp-mailer' ) );
	} elseif ( count( $spf ) > 1 ) {
		$add( 'SPF', 'bad', __( 'Several SPF records. Only one is allowed.', 'kistenstein-smtp-mailer' ) );
	} elseif ( preg_match( '/\+all|\s\?all/i', $spf[0] ) ) {
		$add( 'SPF', 'warn', $spf[0] );
	} else {
		$add( 'SPF', 'good', $spf[0] );
	}

	$selectors = array_unique( array_filter( array_merge( array( $selector ), sbsm_dkim_selectors() ) ) );
	$found     = array();
	$start     = time();
	foreach ( $selectors as $sel ) {
		if ( time() - $start > 15 || count( $found ) >= 3 ) {
			break;
		}
		$records = preg_grep( '/(^|;)\s*(v=DKIM1|k=rsa|k=ed25519|p=[A-Za-z0-9+\/]{40,})/i', sbsm_txt_records( $sel . '._domainkey.' . $domain ) );
		if ( $records ) {
			$found[] = $sel;
		}
	}
	if ( $found ) {
		/* translators: %s: DKIM selectors */
		$add( 'DKIM', 'good', sprintf( __( 'Key found for the selectors: %s', 'kistenstein-smtp-mailer' ), implode( ', ', $found ) ) );
	} else {
		$add( 'DKIM', 'warn', __( 'No key found with common selectors. If your provider uses another one, enter it above.', 'kistenstein-smtp-mailer' ) );
	}

	$dmarc = array_values( preg_grep( '/^v=DMARC1/i', sbsm_txt_records( '_dmarc.' . $domain ) ) );
	if ( ! $dmarc ) {
		$add( 'DMARC', 'bad', __( 'No DMARC record. Start with: v=DMARC1; p=none; rua=mailto:you@example.com', 'kistenstein-smtp-mailer' ) );
	} else {
		$add( 'DMARC', preg_match( '/;\s*p=none/i', $dmarc[0] ) ? 'warn' : 'good', $dmarc[0] );
	}
	return $rows;
}
