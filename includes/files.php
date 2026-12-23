<?php
/**
 * Attachments of queued and logged messages. They are kept in the database
 * and handed to PHPMailer from memory; the plugin never writes them to disk.
 */

defined( 'ABSPATH' ) || exit;

function sbsm_files_table() {
	global $wpdb;
	return $wpdb->prefix . 'sbsm_files';
}

function sbsm_files_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		'CREATE TABLE ' . sbsm_files_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		folder varchar(32) NOT NULL DEFAULT '',
		name varchar(190) NOT NULL DEFAULT '',
		size int(10) unsigned NOT NULL DEFAULT 0,
		content longtext NOT NULL,
		PRIMARY KEY  (id),
		KEY folder (folder)
		) {$wpdb->get_charset_collate()};"
	);
}

/** Largest total size of the attachments kept for one message, in bytes. */
function sbsm_files_max_bytes() {
	return (int) apply_filters( 'sbsm_max_attachment_bytes', 10 * MB_IN_BYTES );
}

/** Group of stored files that belongs to the wp_mail() call now running. */
function sbsm_files_pending( $set = null ) {
	static $folder = '';
	if ( null !== $set ) {
		$folder = (string) $set;
	}
	return $folder;
}

/** @return array name => array( 'id' => int, 'size' => int ) */
function sbsm_files_list( $folder ) {
	global $wpdb;
	if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', (string) $folder ) ) {
		return array();
	}
	$table = sbsm_files_table();
	$out   = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, name, size FROM {$table} WHERE folder = %s ORDER BY id", $folder ) ) as $row ) { // phpcs:ignore WordPress.DB
		$out[ $row->name ] = array( 'id' => (int) $row->id, 'size' => (int) $row->size );
	}
	return $out;
}

/** @return string|false Content of one stored file. */
function sbsm_files_content( $id ) {
	global $wpdb;
	$table = sbsm_files_table();
	$data  = $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
	return null === $data ? false : base64_decode( $data, true );
}

/**
 * Stores the attachments of a message, because the original files are often
 * temporary: those passed to wp_mail() and those of a pending group (a message
 * that is sent again or comes from the queue).
 *
 * @param array|string $attachments As passed to wp_mail().
 * @return array{0:string,1:bool} Group ID (empty if nothing was stored) and
 *                                whether every attachment was kept.
 */
function sbsm_files_store( $attachments ) {
	global $wpdb;
	if ( ! is_array( $attachments ) ) {
		$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
	}
	$files    = array();
	$complete = true;
	$left     = sbsm_files_max_bytes();
	$add      = function ( $name, $content ) use ( &$files, &$left, &$complete ) {
		if ( false === $content || strlen( $content ) > $left ) {
			$complete = false;
			return;
		}
		$left  -= strlen( $content );
		$name   = mb_substr( sanitize_text_field( wp_basename( (string) $name ) ), -180 );
		$name   = '' === $name ? 'attachment' : $name;
		$unique = $name;
		for ( $i = 2; isset( $files[ $unique ] ); $i++ ) {
			$unique = $i . '-' . $name;
		}
		$files[ $unique ] = $content;
	};

	foreach ( sbsm_files_list( sbsm_files_pending() ) as $name => $file ) {
		$add( $name, sbsm_files_content( $file['id'] ) );
	}
	foreach ( array_filter( $attachments ) as $key => $path ) {
		$readable = is_string( $path ) && ! wp_is_stream( $path ) && is_file( $path ) && is_readable( $path ) && filesize( $path ) <= $left;
		$add(
			is_string( $key ) ? $key : wp_basename( (string) $path ),
			$readable ? file_get_contents( $path ) : false // phpcs:ignore WordPress.WP.AlternativeFunctions
		);
	}
	if ( ! $files ) {
		return array( '', $complete );
	}

	$folder = wp_generate_password( 32, false );
	$stored = 0;
	// A file the database does not accept counts as not kept.
	$quiet = $wpdb->suppress_errors();
	foreach ( $files as $name => $content ) {
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB
			sbsm_files_table(),
			array(
				'folder'  => $folder,
				'name'    => (string) $name,
				'size'    => strlen( $content ),
				'content' => base64_encode( $content ),
			)
		);
		if ( $ok ) {
			++$stored;
		} else {
			$complete = false;
		}
	}
	$wpdb->suppress_errors( $quiet );
	return array( $stored ? $folder : '', $complete );
}

function sbsm_files_delete( $folder ) {
	global $wpdb;
	if ( preg_match( '/^[A-Za-z0-9]{32}$/', (string) $folder ) ) {
		$wpdb->delete( sbsm_files_table(), array( 'folder' => $folder ) ); // phpcs:ignore WordPress.DB
	}
}

/**
 * Runs a wp_mail() call and adds the stored files of a group to the message.
 *
 * @param string   $folder Group ID, may be empty.
 * @param callable $send   Calls wp_mail() without attachments.
 * @return bool Result of $send.
 */
function sbsm_files_send( $folder, callable $send ) {
	$attach = function ( $phpmailer ) {
		$folder = sbsm_files_pending();
		sbsm_files_pending( '' );
		foreach ( sbsm_files_list( $folder ) as $name => $file ) {
			$content = sbsm_files_content( $file['id'] );
			if ( false !== $content ) {
				$phpmailer->addStringAttachment( $content, (string) $name );
			}
		}
	};
	$before = sbsm_files_pending();
	sbsm_files_pending( (string) $folder );
	add_action( 'phpmailer_init', $attach, 5 );
	try {
		return $send();
	} finally {
		remove_action( 'phpmailer_init', $attach, 5 );
		sbsm_files_pending( $before );
	}
}
