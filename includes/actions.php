<?php
/**
 * Actions on log entries: resend, forward, export, attachments.
 */

defined( 'ABSPATH' ) || exit;

/**
 * WHERE clause for the log filters, shared by the list and the export.
 *
 * @param array $get Filter values.
 * @return array{0:string,1:array,2:array} SQL, parameters, cleaned filters.
 */
function sbsm_log_where( array $get ) {
	global $wpdb;
	$value = function ( $key ) use ( $get ) {
		return isset( $get[ $key ] ) && is_scalar( $get[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $get[ $key ] ) ) : '';
	};
	$f     = array(
		'status' => sanitize_key( $value( 'status' ) ),
		'source' => $value( 'source' ),
		's'      => $value( 's' ),
		'from'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value( 'from' ) ) ? $value( 'from' ) : '',
		'to'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value( 'to' ) ) ? $value( 'to' ) : '',
	);
	$where  = array( '1=1' );
	$params = array();
	if ( $f['source'] ) {
		$where[]  = 'source_name = %s';
		$params[] = $f['source'];
	}
	if ( $f['s'] ) {
		$like    = '%' . $wpdb->esc_like( $f['s'] ) . '%';
		$where[] = '(to_addr LIKE %s OR cc LIKE %s OR bcc LIKE %s OR subject LIKE %s OR ip LIKE %s OR ip_forwarded LIKE %s OR user_agent LIKE %s OR user_login LIKE %s)';
		$params  = array_merge( $params, array_fill( 0, 8, $like ) );
	}
	if ( $f['from'] ) {
		$where[]  = 'created_at >= %s';
		$params[] = get_gmt_from_date( $f['from'] . ' 00:00:00' );
	}
	if ( $f['to'] ) {
		$where[]  = 'created_at <= %s';
		$params[] = get_gmt_from_date( $f['to'] . ' 23:59:59' );
	}
	return array( implode( ' AND ', $where ), $params, $f );
}

function sbsm_log_entry( $id ) {
	global $wpdb;
	$table = sbsm_log_table();
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
}

/**
 * Sends a logged message again.
 *
 * @param object $r  Log entry.
 * @param string $to Other recipient (forward), empty for the original ones.
 * @return true|WP_Error
 */
function sbsm_resend( $r, $to = '' ) {
	if ( ! $r || '' === $r->body ) {
		return new WP_Error( 'sbsm_resend', __( 'The content was not stored, so this message cannot be sent again.', 'kistenstein-smtp-mailer' ) );
	}
	if ( false !== strpos( $r->body, '[removed]' ) ) {
		return new WP_Error( 'sbsm_resend', __( 'One-time links or passwords were removed from this message. Please trigger it again at its source.', 'kistenstein-smtp-mailer' ) );
	}
	$headers = array();
	foreach ( explode( "\n", str_replace( "\r", '', $r->headers ) ) as $line ) {
		// A forwarded message goes only to the new address.
		if ( '' !== trim( $line ) && ( '' === $to || ! preg_match( '/^\s*(cc|bcc)\s*:/i', $line ) ) ) {
			$headers[] = $line;
		}
	}
	if ( $r->content_type && ! preg_grep( '/^\s*content-type\s*:/i', $headers ) ) {
		$headers[] = 'Content-Type: ' . sanitize_mime_type( $r->content_type ) . '; charset=UTF-8';
	}
	$recipient = $to ? $to : array_map( 'trim', explode( ',', $r->to_addr ) );
	$sent      = sbsm_files_send(
		$r->files,
		function () use ( $recipient, $r, $headers ) {
			return wp_mail( $recipient, $r->subject, $r->body, $headers );
		}
	);
	return $sent ? true : new WP_Error( 'sbsm_resend', __( 'Sending failed.', 'kistenstein-smtp-mailer' ) );
}

/** Deletes entries and their stored attachments. */
function sbsm_delete_entries( array $ids ) {
	global $wpdb;
	$table = sbsm_log_table();
	$queue = sbsm_queue_table();
	foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
		$r = sbsm_log_entry( $id );
		if ( $r ) {
			sbsm_files_delete( $r->files );
			$wpdb->delete( $queue, array( 'log_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
		}
	}
}

/** Sends a file to the browser. */
function sbsm_download_headers( $filename, $type ) {
	nocache_headers();
	header( 'Content-Type: ' . $type );
	header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
	header( 'X-Content-Type-Options: nosniff' );
}

/** Spreadsheet programs execute cells starting with these characters. */
function sbsm_safe_cell( $value ) {
	$value = (string) $value;
	return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
}

/** Rows of the export, header row first. */
function sbsm_export_rows( array $get, $limit = 20000 ) {
	global $wpdb;
	list( $where, $params, $f ) = sbsm_log_where( $get );
	if ( $f['status'] ) {
		$where   .= ' AND status = %s';
		$params[] = $f['status'];
	}
	$columns = array( 'created_at', 'status', 'to_addr', 'cc', 'bcc', 'from_addr', 'reply_to', 'subject', 'source_type', 'source_name', 'source_func', 'context', 'request', 'user_login', 'ip', 'ip_forwarded', 'user_agent', 'referer', 'transport', 'response', 'error', 'attachments', 'size', 'opens', 'clicks' );
	$table   = sbsm_log_table();
	$params[] = $limit;
	$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . implode( ',', $columns ) . " FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", $params ), ARRAY_N ); // phpcs:ignore WordPress.DB
	foreach ( $rows as &$row ) {
		$row[0] = get_date_from_gmt( $row[0] );
		$row    = array_map( 'sbsm_safe_cell', $row );
	}
	unset( $row );
	array_unshift( $rows, $columns );
	return $rows;
}

function sbsm_csv( array $rows ) {
	$out = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	foreach ( $rows as $row ) {
		fputcsv( $out, $row, ';', '"', '\\' );
	}
	rewind( $out );
	return "\xEF\xBB\xBF" . stream_get_contents( $out );
}

/**
 * ZIP archive built in memory, so the export needs no temporary file.
 *
 * @param array $files Path in the archive => content.
 */
function sbsm_zip( array $files ) {
	$data      = '';
	$directory = '';
	foreach ( $files as $name => $content ) {
		$deflate    = function_exists( 'gzdeflate' );
		$packed     = $deflate ? gzdeflate( $content ) : $content;
		// Version, flags, method, time, date (1 January 1980), checksum, sizes, name length, extra length.
		$info       = pack( 'vvvvvVVVvv', 20, 0, $deflate ? 8 : 0, 0, 0x21, crc32( $content ), strlen( $packed ), strlen( $content ), strlen( $name ), 0 );
		$directory .= "PK\x01\x02" . pack( 'v', 20 ) . $info . pack( 'vvvVV', 0, 0, 0, 0, strlen( $data ) ) . $name;
		$data      .= "PK\x03\x04" . $info . $name . $packed;
	}
	return $data . $directory . "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, count( $files ), count( $files ), strlen( $directory ), strlen( $data ), 0 );
}

/** Minimal XLSX file with one sheet of text cells. */
function sbsm_xlsx( array $rows ) {
	$sheet = '';
	foreach ( $rows as $row ) {
		$sheet .= '<row>';
		foreach ( $row as $cell ) {
			$cell   = preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $cell );
			$sheet .= '<c t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars( substr( (string) $cell, 0, 32000 ), ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</t></is></c>';
		}
		$sheet .= '</row>';
	}
	$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
	return sbsm_zip(
		array(
			'[Content_Types].xml'        => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
			'_rels/.rels'                => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
			'xl/workbook.xml'            => $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Log" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
			'xl/worksheets/sheet1.xml'   => $head . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet . '</sheetData></worksheet>',
		)
	);
}

/** A single message as an .eml file. */
function sbsm_eml( $r ) {
	$clean = function ( $v ) {
		return trim( str_replace( array( "\r", "\n" ), ' ', (string) $v ) );
	};
	$encode  = function ( $v ) use ( $clean ) {
		$v = $clean( $v );
		return preg_match( '/[^\x20-\x7e]/', $v ) ? '=?UTF-8?B?' . base64_encode( $v ) . '?=' : $v;
	};
	$lines = array(
		'Date: ' . gmdate( 'r', strtotime( $r->created_at . ' UTC' ) ),
		'From: ' . $encode( $r->from_addr ),
		'To: ' . $encode( $r->to_addr ),
	);
	if ( $r->cc ) {
		$lines[] = 'Cc: ' . $encode( $r->cc );
	}
	$lines[] = 'Subject: ' . $encode( $r->subject );
	$lines[] = 'MIME-Version: 1.0';
	$lines[] = 'Content-Type: ' . ( $r->content_type ? $clean( $r->content_type ) : 'text/plain' ) . '; charset=UTF-8';
	$lines[] = 'Content-Transfer-Encoding: base64';
	return implode( "\r\n", $lines ) . "\r\n\r\n" . chunk_split( base64_encode( $r->body ) );
}

/* ═══ SETTINGS EXPORT AND IMPORT ═════════════════════════════════════════════ */

/** Settings without any secrets. */
function sbsm_settings_export() {
	$without = function ( array $data ) {
		return array_diff_key( $data, array_flip( array_merge( sbsm_secret_fields(), array( 'z_account_id' ) ) ) );
	};
	$base = get_option( 'sbsm', array() );
	return array(
		'plugin'      => 'kistenstein-smtp-mailer',
		'version'     => SBSM_VERSION,
		'settings'    => $without( is_array( $base ) ? $base : array() ),
		'connections' => array_map( $without, sbsm_connections() ),
		'routing'     => sbsm_routing_rules(),
	);
}

/**
 * Takes over an exported file. Only known fields with the expected type are
 * accepted; stored secrets stay as they are.
 *
 * @return true|WP_Error
 */
function sbsm_settings_import( $json ) {
	$data = json_decode( (string) $json, true );
	if ( ! is_array( $data ) || 'kistenstein-smtp-mailer' !== ( $data['plugin'] ?? '' ) ) {
		return new WP_Error( 'sbsm_import', __( 'This is not a settings file of Kistenstein SMTP Mailer.', 'kistenstein-smtp-mailer' ) );
	}
	$defaults = sbsm_defaults();
	$clean    = function ( array $in, array $allowed ) use ( $defaults ) {
		$out = array();
		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $in ) || in_array( $key, sbsm_secret_fields(), true ) ) {
				continue;
			}
			$default = $defaults[ $key ] ?? '';
			if ( is_bool( $default ) ) {
				$out[ $key ] = (bool) $in[ $key ];
			} elseif ( is_int( $default ) ) {
				$out[ $key ] = max( 0, (int) $in[ $key ] );
			} elseif ( is_array( $default ) ) {
				$out[ $key ] = array_values( array_map( 'sanitize_key', (array) $in[ $key ] ) );
			} else {
				$out[ $key ] = sanitize_text_field( is_scalar( $in[ $key ] ) ? (string) $in[ $key ] : '' );
			}
		}
		return $out;
	};
	// A file must never redirect stored passwords to another server: if the
	// destination of a connection changes, its secrets are removed.
	$protect = function ( array $old, array $new ) {
		foreach ( array( 'mailer', 'host', 'port', 'encryption', 'ms_tenant', 'ms_client_id', 'g_client_id', 'o_client_id', 'z_client_id', 'z_region', 'api_domain', 'api_region' ) as $key ) {
			if ( array_key_exists( $key, $new ) && (string) $new[ $key ] !== (string) ( $old[ $key ] ?? sbsm_defaults()[ $key ] ) ) {
				foreach ( array_intersect( sbsm_secret_fields(), sbsm_connection_fields() ) as $secret ) {
					$new[ $secret ] = '';
				}
				break;
			}
		}
		return array_merge( $old, $new );
	};
	$base = get_option( 'sbsm', array() );
	update_option( 'sbsm', $protect( is_array( $base ) ? $base : array(), $clean( (array) ( $data['settings'] ?? array() ), array_keys( $defaults ) ) ) );

	$existing    = sbsm_connections();
	$connections = array();
	foreach ( (array) ( $data['connections'] ?? array() ) as $id => $c ) {
		$id = sanitize_key( $id );
		if ( '' === $id || 'primary' === $id || ! is_array( $c ) ) {
			continue;
		}
		$connections[ $id ] = array_merge(
			$protect( $existing[ $id ] ?? array(), $clean( $c, sbsm_connection_fields() ) ),
			array( 'name' => sanitize_text_field( $c['name'] ?? $id ) )
		);
	}
	update_option( 'sbsm_connections', array_merge( $existing, $connections ) );
	update_option( 'sbsm_routing', sbsm_sanitize_rules( (array) ( $data['routing'] ?? array() ) ) );
	return true;
}

/** @return array|null The condition, null if it is incomplete or unknown. */
function sbsm_sanitize_condition( $condition ) {
	foreach ( array( 'field', 'operator', 'value' ) as $key ) {
		if ( ! isset( $condition[ $key ] ) || ! is_scalar( $condition[ $key ] ) ) {
			return null;
		}
	}
	$field    = (string) $condition['field'];
	$operator = (string) $condition['operator'];
	if ( ! isset( sbsm_routing_fields()[ $field ], sbsm_routing_operators()[ $operator ] ) ) {
		return null;
	}
	// Regular expressions keep their exact characters.
	$value = 'regex' === $operator
		? substr( str_replace( array( "\r", "\n", "\0" ), '', (string) $condition['value'] ), 0, 200 )
		: sanitize_text_field( (string) $condition['value'] );
	return '' === $value ? null : array( 'field' => $field, 'operator' => $operator, 'value' => $value );
}

/** Keeps only complete and known routing rules, in the given order. */
function sbsm_sanitize_rules( array $rules ) {
	$names  = sbsm_connection_names();
	$result = array();
	foreach ( $rules as $rule ) {
		$rule       = sbsm_normalize_rule( $rule );
		$connection = sanitize_key( $rule['connection'] );
		$groups     = array();
		foreach ( $rule['groups'] as $group ) {
			$conditions = array_values( array_filter( array_map( 'sbsm_sanitize_condition', $group ) ) );
			if ( $conditions ) {
				$groups[] = $conditions;
			}
		}
		if ( $groups && isset( $names[ $connection ] ) ) {
			$result[] = array(
				'connection' => $connection,
				'enabled'    => $rule['enabled'],
				'groups'     => $groups,
			);
		}
	}
	return $result;
}
