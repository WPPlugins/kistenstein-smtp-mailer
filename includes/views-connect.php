<?php
/**
 * Output: connections and the setup assistant.
 */

defined( 'ABSPATH' ) || exit;

/** Title, short text, monogram and colour of every connection type. */
function sbsm_mailer_tiles() {
	$tiles = array(
		'smtp'      => array( __( 'SMTP (any provider)', 'kistenstein-smtp-mailer' ), __( 'Hosting providers and every mail server', 'kistenstein-smtp-mailer' ), '@', '#2457d6' ),
		'microsoft' => array( 'Microsoft 365', __( 'Organizations, Graph API', 'kistenstein-smtp-mailer' ), 'M', '#0f6cbd' ),
		'outlook'   => array( 'Outlook.com', __( 'Sign in with Microsoft', 'kistenstein-smtp-mailer' ), 'O', '#1b8ad3' ),
		'google'    => array( 'Google / Gmail', __( 'Sign in with Google', 'kistenstein-smtp-mailer' ), 'G', '#c5362b' ),
		'zoho'      => array( 'Zoho Mail', __( 'Sign in with Zoho', 'kistenstein-smtp-mailer' ), 'Z', '#b8560a' ),
	);
	$colours = array( '#0b7a62', '#6b3fb5', '#a5316b', '#35708f', '#7a5c12', '#3a4aa8', '#8c3b2c' );
	$i       = 0;
	foreach ( sbsm_api_services() as $id => $service ) {
		$name         = 'mandrill' === $id ? 'Mandrill' : $service['name'];
		$tiles[ $id ] = array( $name, __( 'API connection', 'kistenstein-smtp-mailer' ), strtoupper( substr( $name, 0, 1 ) ), $colours[ $i++ % count( $colours ) ] );
	}
	$tiles['default'] = array( __( 'PHP default', 'kistenstein-smtp-mailer' ), __( 'Not recommended', 'kistenstein-smtp-mailer' ), 'P', '#646970' );
	return $tiles;
}

/**
 * Symbol of a tile: the logo from assets/logos if there is one, otherwise a
 * coloured monogram.
 *
 * @param string $id   Mailer or provider ID.
 * @param array  $tile Title, short text, monogram, colour.
 */
function sbsm_tile_mark( $id, array $tile ) {
	$file = 'assets/logos/' . sanitize_key( $id ) . '.svg';
	if ( is_file( SBSM_DIR . '/' . $file ) ) {
		// A logo that consists of the written name needs a wider box.
		$wide = 'elastic' === $id;
		printf( '<i class="is-logo%s" aria-hidden="true"><img src="%s" alt="" width="%d" height="%d"></i>', $wide ? ' is-wide' : '', esc_url( plugins_url( $file, SBSM_FILE ) ), $wide ? 100 : 22, $wide ? 13 : 22 );
		return;
	}
	printf( '<i style="background:%s" aria-hidden="true">%s</i>', esc_attr( $tile[3] ), esc_html( $tile[2] ) );
}

function sbsm_connection_switcher( $current ) {
	echo '<div class="sbsm-chips">';
	foreach ( sbsm_connection_names() as $id => $name ) {
		$value = 'primary' === $id ? '' : $id;
		printf( '<a href="%s"%s>%s</a>', esc_url( sbsm_url( 'sbsm-connect', $value ? array( 'connection' => $value ) : array() ) ), $value === $current ? ' class="is-current"' : '', esc_html( $name ) );
	}
	echo '<details class="sbsm-add"><summary>+ ' . esc_html__( 'Add connection', 'kistenstein-smtp-mailer' ) . '</summary><form method="post" class="sbsm-card sbsm-inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_connection_add">';
	wp_nonce_field( 'sbsm_connection_add' );
	echo '<input type="text" name="name" required placeholder="' . esc_attr__( 'Name, for example Newsletter', 'kistenstein-smtp-mailer' ) . '"><button type="submit" class="button button-primary">' . esc_html__( 'Add', 'kistenstein-smtp-mailer' ) . '</button></form></details></div>';
}

function sbsm_view_connect() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display and prefill only.
	$connection = sbsm_use_connection( isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '' );
	$wizard     = ! empty( $_GET['wizard'] );
	$prefill    = isset( $_GET['mailer'] ) ? sanitize_key( wp_unslash( $_GET['mailer'] ) ) : '';
	$preset     = isset( $_GET['preset'] ) ? sanitize_key( wp_unslash( $_GET['preset'] ) ) : '';
	// phpcs:enable
	$s      = sbsm_settings();
	$action = admin_url( 'admin-post.php' );

	if ( isset( sbsm_mailers()[ $prefill ] ) ) {
		$s['mailer'] = $prefill;
	}
	foreach ( sbsm_providers() as $providers ) {
		if ( isset( $providers[ $preset ] ) ) {
			$s['provider']   = $preset;
			$s['host']       = $providers[ $preset ]['host'];
			$s['port']       = $providers[ $preset ]['port'];
			$s['encryption'] = $providers[ $preset ]['enc'];
		}
	}

	echo '<div class="sbsm-narrow">';
	if ( $wizard ) {
		sbsm_wizard_progress( 2 );
	} else {
		sbsm_connection_switcher( $connection );
	}
	if ( sbsm_managed_by_network() ) {
		echo '<div class="sbsm-callout is-warn">' . esc_html__( 'The network manages these settings from the main site.', 'kistenstein-smtp-mailer' ) . '</div></div>';
		return;
	}

	$check = get_transient( 'sbsm_check_' . get_current_user_id() );
	if ( $check ) {
		delete_transient( 'sbsm_check_' . get_current_user_id() );
		$skip = $wizard && 'bad' === $check['state'] ? sbsm_url( 'sbsm-wizard', array( 'step' => 'features' ) ) : '';
		sbsm_check_callout( $check, $skip );
	}

	$importers = sbsm_available_importers();
	if ( $importers && ! $wizard ) {
		echo '<section class="sbsm-card"><details><summary>' . esc_html__( 'Import existing settings', 'kistenstein-smtp-mailer' ) . '</summary><p class="sbsm-muted">' . esc_html__( 'Settings of other mail plugins were found. The import takes over server, login and sender. The other plugin is not changed.', 'kistenstein-smtp-mailer' ) . '</p><div class="sbsm-inline">';
		sbsm_import_buttons( $importers, $connection );
		echo '</div></details></section>';
	}

	echo '<form method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_connect"><input type="hidden" name="connection" value="' . esc_attr( $connection ) . '">';
	if ( $wizard ) {
		echo '<input type="hidden" name="wizard" value="1">';
	}
	wp_nonce_field( 'sbsm_connect' );
	if ( '' !== $connection ) {
		sbsm_card_open( __( 'Connection', 'kistenstein-smtp-mailer' ) );
		sbsm_field( 'connection_name', __( 'Name', 'kistenstein-smtp-mailer' ), sbsm_current_connection_name() );
		echo '</section>';
	}

	/* Step 1 */
	sbsm_card_open( __( '1. How should emails be sent?', 'kistenstein-smtp-mailer' ) );
	$services = sbsm_api_services();
	echo '<div class="sbsm-tiles">';
	foreach ( sbsm_mailer_tiles() as $id => $tile ) {
		printf(
			'<label class="sbsm-tile"><input type="radio" name="mailer" value="%s" data-panel="%s" data-secret="%d" data-domain="%d"%s><span>',
			esc_attr( $id ),
			esc_attr( isset( $services[ $id ] ) ? 'api' : $id ),
			empty( $services[ $id ]['secret'] ) ? 0 : 1,
			empty( $services[ $id ]['domain'] ) ? 0 : 1,
			checked( $s['mailer'], $id, false )
		);
		sbsm_tile_mark( $id, $tile );
		printf( '<b>%s</b><small>%s</small></span></label>', esc_html( $tile[0] ), esc_html( $tile[1] ) );
	}
	echo '</div></section>';

	sbsm_view_smtp_panel( $s );
	sbsm_view_api_panel( $s, $services );

	/* Microsoft 365 */
	sbsm_card_open( __( '2. Microsoft 365', 'kistenstein-smtp-mailer' ), ' data-sbsm-panel="microsoft"' );
	echo '<ol class="sbsm-howto">';
	echo '<li>' . esc_html__( 'In the Microsoft Entra admin center, register a new app.', 'kistenstein-smtp-mailer' ) . '</li>';
	echo '<li>' . esc_html__( 'Under API permissions add Microsoft Graph, application permission Mail.Send, and grant admin consent.', 'kistenstein-smtp-mailer' ) . '</li>';
	echo '<li>' . esc_html__( 'Create a client secret and copy its value.', 'kistenstein-smtp-mailer' ) . '</li>';
	echo '<li>' . esc_html__( 'The sender address below must be a mailbox of your organization. Limit the app to this mailbox with an application access policy.', 'kistenstein-smtp-mailer' ) . '</li>';
	echo '</ol><div class="sbsm-fields">';
	sbsm_field( 'ms_tenant', __( 'Directory (tenant) ID', 'kistenstein-smtp-mailer' ), $s['ms_tenant'], 'text', '', array( 'spellcheck' => 'false' ) );
	sbsm_field( 'ms_client_id', __( 'Application (client) ID', 'kistenstein-smtp-mailer' ), $s['ms_client_id'], 'text', '', array( 'spellcheck' => 'false' ) );
	sbsm_secret_field( 'ms_client_secret', __( 'Client secret', 'kistenstein-smtp-mailer' ) );
	echo '</div></section>';

	/* Sign-in connections */
	sbsm_view_signin(
		'google',
		__( '2. Google / Gmail', 'kistenstein-smtp-mailer' ),
		array(
			__( 'In the Google Cloud console, create a project and enable the Gmail API.', 'kistenstein-smtp-mailer' ),
			__( 'Create an OAuth client of type web application and add this redirect URI:', 'kistenstein-smtp-mailer' ),
			__( 'Enter client ID and client secret, then sign in.', 'kistenstein-smtp-mailer' ),
		)
	);
	sbsm_view_signin(
		'outlook',
		__( '2. Outlook.com / Microsoft account', 'kistenstein-smtp-mailer' ),
		array(
			__( 'In the Microsoft Entra admin center, register a new app that allows personal Microsoft accounts.', 'kistenstein-smtp-mailer' ),
			__( 'Add this redirect URI of type Web:', 'kistenstein-smtp-mailer' ),
			__( 'Create a client secret, enter both values, then sign in.', 'kistenstein-smtp-mailer' ),
		)
	);
	sbsm_view_signin(
		'zoho',
		__( '2. Zoho Mail', 'kistenstein-smtp-mailer' ),
		array(
			__( 'In the Zoho API console, create a client of type server-based application.', 'kistenstein-smtp-mailer' ),
			__( 'Add this redirect URI:', 'kistenstein-smtp-mailer' ),
			__( 'Choose your data center, enter client ID and client secret, then sign in.', 'kistenstein-smtp-mailer' ),
		)
	);

	/* Sender */
	sbsm_card_open( __( '3. Sender', 'kistenstein-smtp-mailer' ) );
	echo '<div class="sbsm-fields">';
	sbsm_field( 'from_email', __( 'Sender address', 'kistenstein-smtp-mailer' ), $s['from_email'], 'email' );
	sbsm_field( 'from_name', __( 'Sender name', 'kistenstein-smtp-mailer' ), $s['from_name'] );
	echo '</div>';
	sbsm_switch( 'force_email', __( 'Always use this address, even if a plugin sets another one', 'kistenstein-smtp-mailer' ), $s['force_email'] );
	sbsm_switch( 'force_name', __( 'Always use this name, even if a plugin sets another one', 'kistenstein-smtp-mailer' ), $s['force_name'] );
	sbsm_switch( 'return_path', __( 'Set the return path to the sender address', 'kistenstein-smtp-mailer' ), $s['return_path'] );
	echo '</section>';

	echo '<div class="sbsm-save"><button type="submit" class="button button-primary button-hero">' . esc_html( $wizard ? __( 'Save and continue', 'kistenstein-smtp-mailer' ) : __( 'Save connection', 'kistenstein-smtp-mailer' ) ) . '</button></div></form>';

	foreach ( array_keys( sbsm_oauth_providers() ) as $provider ) {
		echo '<form id="sbsm-disconnect-' . esc_attr( $provider ) . '" method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="action" value="sbsm_disconnect"><input type="hidden" name="provider" value="' . esc_attr( $provider ) . '"><input type="hidden" name="connection" value="' . esc_attr( $connection ) . '">';
		wp_nonce_field( 'sbsm_disconnect' );
		echo '</form>';
	}
	if ( '' !== $connection ) {
		sbsm_card_open( __( 'Delete this connection', 'kistenstein-smtp-mailer' ) );
		echo '<form method="post" action="' . esc_url( $action ) . '" class="sbsm-inline"><input type="hidden" name="action" value="sbsm_connection_delete"><input type="hidden" name="connection" value="' . esc_attr( $connection ) . '">';
		wp_nonce_field( 'sbsm_connection_delete_' . $connection );
		echo '<label><input type="checkbox" required> ' . esc_html__( 'Delete the connection and its routing rules', 'kistenstein-smtp-mailer' ) . '</label><button type="submit" class="button sbsm-danger">' . esc_html__( 'Delete this connection', 'kistenstein-smtp-mailer' ) . '</button></form></section>';
	}
	echo '</div>';
	sbsm_use_connection( '' );
}

/**
 * Result of the connection check; the script marks the affected setting.
 *
 * @param array  $check Result of sbsm_check_connection().
 * @param string $skip  Link to continue anyway.
 */
function sbsm_check_callout( array $check, $skip = '' ) {
	printf( '<div class="sbsm-callout is-%s" role="status" data-sbsm-invalid="%s">%s', esc_attr( $check['state'] ), esc_attr( $check['field'] ), esc_html( $check['message'] ) );
	if ( $skip ) {
		echo ' <a href="' . esc_url( $skip ) . '">' . esc_html__( 'Continue without a successful check', 'kistenstein-smtp-mailer' ) . '</a>';
	}
	echo '</div>';
}

/** SMTP: the address comes first, the server settings are found from it. */
function sbsm_view_smtp_panel( array $s ) {
	sbsm_card_open( __( '2. Mail server', 'kistenstein-smtp-mailer' ), ' data-sbsm-panel="smtp"' );
	echo '<div class="sbsm-fields">';
	sbsm_field( 'user', __( 'Email address or username', 'kistenstein-smtp-mailer' ), $s['user'], 'text', __( 'Usually the full email address.', 'kistenstein-smtp-mailer' ), array( 'spellcheck' => 'false', 'data-sbsm-user' => '1' ) );
	sbsm_secret_field( 'pass', __( 'Password', 'kistenstein-smtp-mailer' ) );
	echo '</div><div class="sbsm-discover">';
	// Preset only with consent, and only while no server is entered, so existing settings are never overwritten.
	echo '<label class="sbsm-switch"><input type="checkbox" data-sbsm-auto' . checked( $s['autodiscovery'] && '' === $s['host'], true, false ) . '><i aria-hidden="true"></i><span>' . esc_html__( 'Autodiscovery: fill in the server settings from the email address', 'kistenstein-smtp-mailer' ) . '</span></label>';
	echo '<button type="button" class="button" data-sbsm-detect>' . esc_html__( 'Detect now', 'kistenstein-smtp-mailer' ) . '</button></div>';
	echo '<p class="sbsm-muted">' . esc_html( sbsm_autodiscovery_notice() ) . '</p>';
	echo '<p class="sbsm-callout" data-sbsm-status role="status" hidden></p>';

	echo '<label class="sbsm-field"><span>' . esc_html__( 'Provider template', 'kistenstein-smtp-mailer' ) . '</span><select name="provider" data-sbsm-provider><option value="">' . esc_html__( 'Other provider (enter manually)', 'kistenstein-smtp-mailer' ) . '</option>';
	$groups = sbsm_provider_groups();
	foreach ( sbsm_providers() as $group => $providers ) {
		echo '<optgroup label="' . esc_attr( $groups[ $group ] ?? $group ) . '">';
		uasort(
			$providers,
			function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		foreach ( $providers as $id => $p ) {
			printf(
				'<option value="%s" data-host="%s" data-port="%d" data-enc="%s" data-user="%s" data-note="%s"%s>%s</option>',
				esc_attr( $id ),
				esc_attr( $p['host'] ),
				(int) $p['port'],
				esc_attr( $p['enc'] ),
				esc_attr( $p['user'] ?? '' ),
				esc_attr( sbsm_provider_note( $p['note'] ?? '' ) ),
				selected( $s['provider'], $id, false ),
				esc_html( $p['name'] )
			);
		}
		echo '</optgroup>';
	}
	echo '</select></label><p class="sbsm-callout is-warn" data-sbsm-note hidden></p><div class="sbsm-fields">';
	sbsm_field( 'host', __( 'SMTP server', 'kistenstein-smtp-mailer' ), $s['host'], 'text', '', array( 'placeholder' => 'mail.example.com', 'spellcheck' => 'false' ) );
	echo '<label class="sbsm-field"><span>' . esc_html__( 'Encryption', 'kistenstein-smtp-mailer' ) . '</span><select name="encryption" data-sbsm-port>';
	foreach ( array( 'tls' => array( 'STARTTLS', 587 ), 'ssl' => array( 'SSL/TLS', 465 ), 'none' => array( __( 'None enforced', 'kistenstein-smtp-mailer' ), 25 ) ) as $value => $o ) {
		printf( '<option value="%s" data-port="%d"%s>%s</option>', esc_attr( $value ), (int) $o[1], selected( $s['encryption'], $value, false ), esc_html( $o[0] ) );
	}
	echo '</select></label>';
	sbsm_field( 'port', __( 'Port', 'kistenstein-smtp-mailer' ), $s['port'], 'number', '', array( 'min' => '1', 'max' => '65535' ) );
	echo '</div>';
	sbsm_switch( 'auth', __( 'The server requires a login', 'kistenstein-smtp-mailer' ), $s['auth'] );
	sbsm_switch( 'autotls', __( 'Use TLS automatically if the server offers it', 'kistenstein-smtp-mailer' ), $s['autotls'] );
	echo '</section>';
}

function sbsm_view_api_panel( array $s, array $services ) {
	sbsm_card_open( __( '2. Email service', 'kistenstein-smtp-mailer' ), ' data-sbsm-panel="api"' );
	echo '<div class="sbsm-fields">';
	foreach ( $services as $id => $service ) {
		if ( empty( $service['regions'] ) ) {
			continue;
		}
		echo '<label class="sbsm-field" data-sbsm-region="' . esc_attr( $id ) . '"><span>' . esc_html__( 'Region', 'kistenstein-smtp-mailer' ) . '</span><select name="api_region[' . esc_attr( $id ) . ']">';
		foreach ( $service['regions'] as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $s['api_region'], $value, false ), esc_html( $label ) );
		}
		echo '</select></label>';
	}
	sbsm_secret_field( 'api_key', __( 'API key (Amazon SES: access key ID)', 'kistenstein-smtp-mailer' ) );
	echo '<div data-sbsm-extra="secret">';
	sbsm_secret_field( 'api_secret', __( 'Secret key', 'kistenstein-smtp-mailer' ) );
	echo '</div><div data-sbsm-extra="domain">';
	sbsm_field( 'api_domain', __( 'Sending domain (SMTP.com: sender name of the channel)', 'kistenstein-smtp-mailer' ), $s['api_domain'], 'text', '', array( 'placeholder' => 'mg.example.com', 'spellcheck' => 'false' ) );
	echo '</div></div><p class="sbsm-muted">' . esc_html__( 'The sender address below must be verified with the service.', 'kistenstein-smtp-mailer' ) . '</p></section>';
}

/** Card for a connection with sign-in. */
function sbsm_view_signin( $provider, $title, array $steps ) {
	$s      = sbsm_settings();
	$prefix = sbsm_oauth_providers()[ $provider ]['prefix'];

	sbsm_card_open( $title, ' data-sbsm-panel="' . esc_attr( $provider ) . '"' );
	echo '<ol class="sbsm-howto"><li>' . esc_html( $steps[0] ) . '</li><li>' . esc_html( $steps[1] ) . ' <code>' . esc_html( sbsm_oauth_redirect_uri( $provider ) ) . '</code></li><li>' . esc_html( $steps[2] ) . '</li></ol><div class="sbsm-fields">';
	if ( 'zoho' === $provider ) {
		echo '<label class="sbsm-field"><span>' . esc_html__( 'Data center', 'kistenstein-smtp-mailer' ) . '</span><select name="z_region">';
		foreach ( sbsm_zoho_regions() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $s['z_region'], $value, false ), esc_html( $label ) );
		}
		echo '</select></label>';
	}
	sbsm_field( $prefix . '_client_id', __( 'Client ID', 'kistenstein-smtp-mailer' ), $s[ $prefix . '_client_id' ], 'text', '', array( 'spellcheck' => 'false' ) );
	sbsm_secret_field( $prefix . '_client_secret', __( 'Client secret', 'kistenstein-smtp-mailer' ) );
	echo '</div>';
	if ( '' !== sbsm_secret( $prefix . '_refresh_token' ) ) {
		/* translators: %s: email address of the connected account */
		echo '<div class="sbsm-callout is-good">' . esc_html( sprintf( __( 'Connected: %s', 'kistenstein-smtp-mailer' ), $s[ $prefix . '_email' ] ) ) . '</div>';
		echo '<button type="submit" class="button" form="sbsm-disconnect-' . esc_attr( $provider ) . '">' . esc_html__( 'Disconnect', 'kistenstein-smtp-mailer' ) . '</button> ';
	}
	echo '<button type="submit" class="button button-secondary" name="signin" value="' . esc_attr( $provider ) . '">' . esc_html__( 'Save and sign in', 'kistenstein-smtp-mailer' ) . '</button></section>';
}

function sbsm_import_buttons( array $importers, $connection = '' ) {
	foreach ( $importers as $id => $importer ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_import"><input type="hidden" name="source" value="' . esc_attr( $id ) . '"><input type="hidden" name="connection" value="' . esc_attr( $connection ) . '">';
		wp_nonce_field( 'sbsm_import' );
		/* translators: %s: name of the other mail plugin */
		echo '<button type="submit" class="button">' . esc_html( sprintf( __( 'Import from %s', 'kistenstein-smtp-mailer' ), $importer['name'] ) ) . ( $importer['active'] ? ' ●' : '' ) . '</button></form>';
	}
}

/* ═══ SETUP ASSISTANT ════════════════════════════════════════════════════════ */

function sbsm_wizard_progress( $step ) {
	$steps = array( 1 => __( 'Provider', 'kistenstein-smtp-mailer' ), 2 => __( 'Connection', 'kistenstein-smtp-mailer' ), 3 => __( 'Features', 'kistenstein-smtp-mailer' ), 4 => __( 'Test', 'kistenstein-smtp-mailer' ) );
	echo '<ol class="sbsm-progress">';
	foreach ( $steps as $number => $label ) {
		printf( '<li class="%s"><b>%d</b>%s</li>', $number === $step ? 'is-current' : ( $number < $step ? 'is-done' : '' ), (int) $number, esc_html( $label ) );
	}
	echo '</ol>';
}

/** Third step: what happens with the messages besides sending them. */
function sbsm_view_wizard_features() {
	$s = sbsm_settings();
	echo '<div class="sbsm-narrow">';
	sbsm_wizard_progress( 3 );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_features">';
	wp_nonce_field( 'sbsm_features' );

	sbsm_card_open( __( 'Email log', 'kistenstein-smtp-mailer' ) );
	echo '<p class="sbsm-muted">' . esc_html__( 'Every message is recorded in the log. You can change all of this later in the settings.', 'kistenstein-smtp-mailer' ) . '</p>';
	sbsm_switch( 'log_body', __( 'Store the content of messages', 'kistenstein-smtp-mailer' ), $s['log_body'] );
	sbsm_switch( 'log_attachments', __( 'Store attachments', 'kistenstein-smtp-mailer' ), $s['log_attachments'] );
	echo '</section>';

	sbsm_card_open( __( 'Failure notifications', 'kistenstein-smtp-mailer' ) );
	sbsm_field( 'alert_email', __( 'Email addresses', 'kistenstein-smtp-mailer' ), $s['alert_email'], 'text', __( 'Sent directly by the server, separate several with commas.', 'kistenstein-smtp-mailer' ) );
	echo '</section>';

	sbsm_card_open( __( 'Weekly summary', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'weekly_report', __( 'Send a summary every Monday', 'kistenstein-smtp-mailer' ), $s['weekly_report'] );
	echo '</section>';

	sbsm_card_open( __( 'Tracking', 'kistenstein-smtp-mailer' ) );
	sbsm_switch( 'track_opens', __( 'Count opened HTML emails', 'kistenstein-smtp-mailer' ), $s['track_opens'] );
	sbsm_switch( 'track_clicks', __( 'Count clicked links', 'kistenstein-smtp-mailer' ), $s['track_clicks'] );
	echo '<p class="sbsm-muted">' . esc_html__( 'Tracking observes recipients. Inform them in your privacy policy before you switch it on.', 'kistenstein-smtp-mailer' ) . '</p></section>';

	echo '<div class="sbsm-save sbsm-inline"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Save and continue', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<a href="' . esc_url( sbsm_url( 'sbsm-test', array( 'wizard' => 1 ) ) ) . '">' . esc_html__( 'Skip this step', 'kistenstein-smtp-mailer' ) . '</a></div></form></div>';
}

/** What the search sends where; shown wherever it can be switched on or started. */
function sbsm_autodiscovery_notice() {
	return __( 'The search looks up the domain of the address, never the full address, at the domain itself, in DNS and in the Mozilla provider database (autoconfig.thunderbird.net), and contacts the mail server it finds.', 'kistenstein-smtp-mailer' );
}

/** Asks once, at the start of the setup, whether the search may run on its own. */
function sbsm_view_consent() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	sbsm_card_open( __( 'Automatic server detection', 'kistenstein-smtp-mailer' ) );
	if ( get_option( 'sbsm_consent_asked' ) ) {
		echo '<p>' . esc_html( sbsm_settings()['autodiscovery'] ? __( 'On: the server settings are searched as soon as you enter an email address.', 'kistenstein-smtp-mailer' ) : __( 'Off: the search only runs when you click "Detect now".', 'kistenstein-smtp-mailer' ) ) . ' <a href="' . esc_url( sbsm_url( 'sbsm-settings' ) ) . '">' . esc_html__( 'Change in the settings', 'kistenstein-smtp-mailer' ) . '</a></p></section>';
		return;
	}
	echo '<p>' . esc_html__( 'May the plugin search for your mail server settings as soon as you enter an email address?', 'kistenstein-smtp-mailer' ) . '</p>';
	echo '<p class="sbsm-muted">' . esc_html( sbsm_autodiscovery_notice() ) . '</p>';
	echo '<form method="post" class="sbsm-inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sbsm_consent">';
	wp_nonce_field( 'sbsm_consent' );
	echo '<button type="submit" class="button button-primary" name="autodiscovery" value="1">' . esc_html__( 'Yes, search automatically', 'kistenstein-smtp-mailer' ) . '</button>';
	echo '<button type="submit" class="button" name="autodiscovery" value="0">' . esc_html__( 'No, only when I click', 'kistenstein-smtp-mailer' ) . '</button></form></section>';
}

function sbsm_view_wizard() {
	$step =isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( 'features' === $step && current_user_can( 'manage_options' ) ) {
		sbsm_view_wizard_features();
		return;
	}
	echo '<div class="sbsm-narrow">';
	sbsm_wizard_progress( 1 );
	sbsm_view_consent();
	$importers = sbsm_available_importers();
	if ( $importers ) {
		sbsm_card_open( __( 'Take over your existing settings', 'kistenstein-smtp-mailer' ) );
		echo '<div class="sbsm-inline">';
		sbsm_import_buttons( $importers );
		echo '</div></section>';
	}
	$link  = function ( $mailer, $preset, array $tile ) {
		$args = array_filter( array( 'wizard' => 1, 'mailer' => $mailer, 'preset' => $preset ) );
		printf( '<a class="sbsm-tile" href="%s"><span>', esc_url( sbsm_url( 'sbsm-connect', $args ) ) );
		sbsm_tile_mark( $preset ? $preset : $mailer, $tile );
		printf( '<b>%s</b><small>%s</small></span></a>', esc_html( $tile[0] ), esc_html( $tile[1] ) );
	};
	$hosts = array();
	foreach ( sbsm_providers() as $group ) {
		$hosts += $group;
	}
	sbsm_card_open( __( 'Where is your mailbox?', 'kistenstein-smtp-mailer' ) );
	echo '<div class="sbsm-tiles">';
	foreach ( array( 'cyon', 'hostpoint', 'metanet', 'infomaniak', 'ionos', 'strato', 'hetzner' ) as $id ) {
		$link( 'smtp', $id, array( $hosts[ $id ]['name'], __( 'Hosting provider', 'kistenstein-smtp-mailer' ), strtoupper( substr( $hosts[ $id ]['name'], 0, 1 ) ), '#2457d6' ) );
	}
	$link( 'smtp', '', array( __( 'Other host or server', 'kistenstein-smtp-mailer' ), __( 'With autodiscovery', 'kistenstein-smtp-mailer' ), '@', '#16264d' ) );
	echo '</div></section>';
	sbsm_card_open( __( 'Cloud and email services', 'kistenstein-smtp-mailer' ) );
	echo '<div class="sbsm-tiles">';
	foreach ( sbsm_mailer_tiles() as $id => $tile ) {
		if ( 'smtp' !== $id && 'default' !== $id ) {
			$link( $id, '', $tile );
		}
	}
	echo '</div></section></div>';
}
