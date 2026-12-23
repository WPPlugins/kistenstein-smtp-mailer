<?php
/**
 * Open and click tracking of HTML emails. Off by default.
 *
 * The public addresses only accept values signed by this site, so they cannot
 * be used to redirect to foreign pages.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_track_signature( $id, $data ) {
	return substr( hash_hmac( 'sha256', $id . '|' . $data, sbsm_key() ), 0, 32 );
}

function sbsm_track_base64( $text ) {
	return rtrim( strtr( base64_encode( $text ), '+/', '-_' ), '=' );
}

/** Adds the pixel and rewrites links of the message being sent. */
function sbsm_track_html( $html, $id ) {
	$s = sbsm_settings();
	if ( $s['track_clicks'] ) {
		$html = preg_replace_callback(
			'/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(https?:\/\/[^"\']+)\2/i',
			function ( $m ) use ( $id ) {
				$url = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				// Links with keys or tokens never pass through the tracker.
				if ( sbsm_redact( $url ) !== $url || strlen( $url ) > 1500 ) {
					return $m[0];
				}
				$tracked = add_query_arg(
					array( 'm' => $id, 'u' => sbsm_track_base64( $url ), 's' => sbsm_track_signature( $id, $url ) ),
					rest_url( 'kistenstein-smtp-mailer/v1/click' )
				);
				return $m[1] . $m[2] . esc_url( $tracked ) . $m[2];
			},
			$html
		);
	}
	if ( $s['track_opens'] ) {
		$pixel = '<img src="' . esc_url( add_query_arg( array( 'm' => $id, 's' => sbsm_track_signature( $id, 'open' ) ), rest_url( 'kistenstein-smtp-mailer/v1/open' ) ) ) . '" width="1" height="1" alt="" style="border:0;width:1px;height:1px">';
		$html  = false !== stripos( $html, '</body>' ) ? preg_replace( '/<\/body>/i', $pixel . '</body>', $html, 1 ) : $html . $pixel;
	}
	return $html;
}

add_action( 'phpmailer_init', 'sbsm_track_message', PHP_INT_MAX );
function sbsm_track_message( $phpmailer ) {
	$s = sbsm_settings();
	if ( ( ! $s['track_opens'] && ! $s['track_clicks'] ) || sbsm_test_mode() || ! sbsm_handles_transport() || false === stripos( $phpmailer->ContentType, 'html' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		return;
	}
	$stack = &sbsm_log_stack();
	$id    = $stack ? (int) end( $stack ) : 0;
	if ( $id ) {
		$phpmailer->Body = sbsm_track_html( $phpmailer->Body, $id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}
}

add_action(
	'rest_api_init',
	function () {
		foreach ( array( 'open', 'click' ) as $route ) {
			register_rest_route(
				'kistenstein-smtp-mailer/v1',
				'/' . $route,
				array(
					'methods'             => 'GET',
					'callback'            => 'sbsm_track_' . $route,
					// Called by mail programs. The signature is checked in the callback.
					'permission_callback' => '__return_true',
				)
			);
		}
	}
);

function sbsm_track_count( $id, $column ) {
	global $wpdb;
	$table  = sbsm_log_table();
	$column = 'clicks' === $column ? 'clicks' : 'opens';
	$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = {$column} + 1 WHERE id = %d AND {$column} < 100000", $id ) ); // phpcs:ignore WordPress.DB
}

function sbsm_track_open( $request ) {
	$id = absint( $request->get_param( 'm' ) );
	if ( $id && hash_equals( sbsm_track_signature( $id, 'open' ), (string) $request->get_param( 's' ) ) ) {
		sbsm_track_count( $id, 'opens' );
	}
	nocache_headers();
	header( 'Content-Type: image/gif' );
	echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed 1x1 image.
	exit;
}

function sbsm_track_click( $request ) {
	$id  = absint( $request->get_param( 'm' ) );
	$url = (string) base64_decode( strtr( (string) $request->get_param( 'u' ), '-_', '+/' ) );
	if ( ! $id || ! preg_match( '#^https?://#i', $url ) || ! hash_equals( sbsm_track_signature( $id, $url ), (string) $request->get_param( 's' ) ) ) {
		return new WP_Error( 'sbsm_link', __( 'This link is not valid.', 'kistenstein-smtp-mailer' ), array( 'status' => 400 ) );
	}
	sbsm_track_count( $id, 'clicks' );
	$response = new WP_REST_Response( null, 302 );
	$response->header( 'Location', esc_url_raw( $url ) );
	$response->header( 'Referrer-Policy', 'no-referrer' );
	return $response;
}
