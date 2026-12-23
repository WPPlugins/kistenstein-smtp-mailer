<?php
/**
 * Multisite: the network can manage the settings of all sites from the main site.
 * Also decides who may see the log.
 */

defined( 'ABSPATH' ) || exit;

/**
 * "sbsm_view_log" is granted to administrators and to the roles chosen in the
 * settings. Changing anything still requires "manage_options".
 */
add_filter( 'map_meta_cap', 'sbsm_map_log_capability', 10, 3 );
function sbsm_map_log_capability( $caps, $cap, $user_id ) {
	if ( 'sbsm_view_log' !== $cap ) {
		return $caps;
	}
	$user    = get_userdata( $user_id );
	$allowed = (array) sbsm_settings()['log_roles'];
	return $user && array_intersect( $allowed, (array) $user->roles ) ? array( 'read' ) : array( 'manage_options' );
}

add_action( 'network_admin_menu', 'sbsm_network_menu' );
function sbsm_network_menu() {
	add_submenu_page( 'settings.php', 'Kistenstein SMTP Mailer', 'Kistenstein SMTP Mailer', 'manage_network_options', 'sbsm-network', 'sbsm_network_page' );
}

function sbsm_network_page() {
	if ( ! current_user_can( 'manage_network_options' ) ) {
		return;
	}
	if ( isset( $_POST['sbsm_network_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sbsm_network_nonce'] ) ), 'sbsm_network' ) ) {
		update_site_option( 'sbsm_network', empty( $_POST['sbsm_network'] ) ? 0 : 1 );
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'kistenstein-smtp-mailer' ) . '</p></div>';
	}
	echo '<div class="wrap"><h1>Kistenstein SMTP Mailer</h1><form method="post">';
	wp_nonce_field( 'sbsm_network', 'sbsm_network_nonce' );
	echo '<p><label><input type="checkbox" name="sbsm_network" value="1"' . checked( (bool) get_site_option( 'sbsm_network' ), true, false ) . '> ' . esc_html__( 'All sites use the connections and settings of the main site', 'kistenstein-smtp-mailer' ) . '</label></p>';
	echo '<p><a class="button" href="' . esc_url( get_admin_url( get_main_site_id(), 'admin.php?page=sbsm-connect' ) ) . '">' . esc_html__( 'Set up the connection on the main site', 'kistenstein-smtp-mailer' ) . '</a></p>';
	submit_button();
	echo '</form></div>';
}
