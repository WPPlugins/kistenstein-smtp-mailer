<?php
/**
 * Switches off individual emails WordPress sends on its own.
 */

defined( 'ABSPATH' ) || exit;

/**
 * @return array<string,array> Key => group, label and the filter that stops the email.
 */
function sbsm_core_emails() {
	$users    = __( 'Users', 'kistenstein-smtp-mailer' );
	$comments = __( 'Comments', 'kistenstein-smtp-mailer' );
	$updates  = __( 'Automatic updates', 'kistenstein-smtp-mailer' );
	$admin    = __( 'Site administration', 'kistenstein-smtp-mailer' );
	return array(
		'new_user_admin'     => array( $users, __( 'New user registered (to the administrator)', 'kistenstein-smtp-mailer' ), 'wp_send_new_user_notification_to_admin' ),
		'new_user_user'      => array( $users, __( 'Welcome email with login details (to the new user)', 'kistenstein-smtp-mailer' ), 'wp_send_new_user_notification_to_user' ),
		'reset_request'      => array( $users, __( 'Password reset requested (to the user). Users can then no longer reset passwords themselves.', 'kistenstein-smtp-mailer' ), 'send_retrieve_password_email' ),
		'password_admin'     => array( $users, __( 'A user reset their password (to the administrator)', 'kistenstein-smtp-mailer' ), '' ),
		'password_user'      => array( $users, __( 'Password changed (to the user)', 'kistenstein-smtp-mailer' ), 'send_password_change_email' ),
		'email_user'         => array( $users, __( 'Email address changed (to the user)', 'kistenstein-smtp-mailer' ), 'send_email_change_email' ),
		'app_password'       => array( $users, __( 'Application password created (WordPress 7.2 and later)', 'kistenstein-smtp-mailer' ), 'wp_send_application_password_created_email' ),
		'comment_author'     => array( $comments, __( 'New comment (to the author of the post)', 'kistenstein-smtp-mailer' ), 'notify_post_author' ),
		'comment_moderation' => array( $comments, __( 'Comment awaiting moderation', 'kistenstein-smtp-mailer' ), 'notify_moderator' ),
		'update_core'        => array( $updates, __( 'WordPress was updated or the update failed', 'kistenstein-smtp-mailer' ), 'auto_core_update_send_email' ),
		'update_plugins'     => array( $updates, __( 'Plugins were updated', 'kistenstein-smtp-mailer' ), 'auto_plugin_update_send_email' ),
		'update_themes'      => array( $updates, __( 'Themes were updated', 'kistenstein-smtp-mailer' ), 'auto_theme_update_send_email' ),
		'update_debug'       => array( $updates, __( 'Technical report of the update process', 'kistenstein-smtp-mailer' ), 'automatic_updates_send_debug_email' ),
		'admin_email'        => array( $admin, __( 'Administration email address changed', 'kistenstein-smtp-mailer' ), 'send_site_admin_email_change_email' ),
		'network_email'      => array( $admin, __( 'Network administration email address changed', 'kistenstein-smtp-mailer' ), 'send_network_admin_email_change_email' ),
		'new_site'           => array( $admin, __( 'New site in a network', 'kistenstein-smtp-mailer' ), 'send_new_site_email' ),
	);
}

add_action( 'init', 'sbsm_apply_core_email_switches', 5 );
function sbsm_apply_core_email_switches() {
	$disabled = (array) sbsm_settings()['disabled_emails'];
	if ( ! $disabled ) {
		return;
	}
	$all = sbsm_core_emails();
	foreach ( $disabled as $key ) {
		if ( ! isset( $all[ $key ] ) ) {
			continue;
		}
		if ( 'password_admin' === $key ) {
			remove_action( 'after_password_reset', 'wp_password_change_notification' );
			continue;
		}
		add_filter( $all[ $key ][2], '__return_false', 100 );
	}
}
