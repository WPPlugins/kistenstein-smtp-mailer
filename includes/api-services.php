<?php
/**
 * Direct HTTP APIs of email services. Useful where hosts block SMTP ports.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Supported services. "secret" and "domain" mark additional required fields,
 * "regions" lists selectable API regions.
 */
function sbsm_api_services() {
	return array(
		'brevo'      => array( 'name' => 'Brevo' ),
		'elastic'    => array( 'name' => 'Elastic Email' ),
		'mailgun'    => array( 'name' => 'Mailgun', 'domain' => true, 'regions' => array( 'eu' => 'EU', 'us' => 'US' ) ),
		'mailjet'    => array( 'name' => 'Mailjet', 'secret' => true ),
		'mailersend' => array( 'name' => 'MailerSend' ),
		'mandrill'   => array( 'name' => 'Mailchimp Transactional (Mandrill)' ),
		'postmark'   => array( 'name' => 'Postmark' ),
		'resend'     => array( 'name' => 'Resend' ),
		'sendgrid'   => array( 'name' => 'SendGrid', 'regions' => array( 'global' => 'Global', 'eu' => 'EU' ) ),
		'sendlayer'  => array( 'name' => 'SendLayer' ),
		// The "domain" field holds the sender channel name of SMTP.com.
		'smtpcom'    => array( 'name' => 'SMTP.com', 'domain' => true ),
		'smtp2go'    => array( 'name' => 'SMTP2GO' ),
		'sparkpost'  => array( 'name' => 'SparkPost', 'regions' => array( 'eu' => 'EU', 'us' => 'US' ) ),
		'ses'        => array(
			'name'    => 'Amazon SES',
			'secret'  => true,
			'regions' => array(
				'eu-central-1' => 'Frankfurt (eu-central-1)',
				'eu-central-2' => 'Zurich (eu-central-2)',
				'eu-west-1'    => 'Ireland (eu-west-1)',
				'eu-west-2'    => 'London (eu-west-2)',
				'eu-west-3'    => 'Paris (eu-west-3)',
				'eu-north-1'   => 'Stockholm (eu-north-1)',
				'eu-south-1'   => 'Milan (eu-south-1)',
				'us-east-1'    => 'N. Virginia (us-east-1)',
				'us-west-2'    => 'Oregon (us-west-2)',
			),
		),
	);
}

/** Collects the parts of the message from PHPMailer in a neutral form. */
function sbsm_api_message( $m ) {
	$list = function ( array $addresses ) {
		$out = array();
		foreach ( $addresses as $a ) {
			$out[] = array( 'email' => $a[0], 'name' => (string) ( $a[1] ?? '' ) );
		}
		return $out;
	};
	$attachments = array();
	foreach ( $m->getAttachments() as $a ) {
		$content = $a[5] ? $a[0] : file_get_contents( $a[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			continue;
		}
		$attachments[] = array(
			'name'        => $a[2] ? $a[2] : $a[1],
			'content'     => base64_encode( $content ),
			'type'        => $a[4] ? $a[4] : 'application/octet-stream',
			'disposition' => $a[6] ? $a[6] : 'attachment',
			'cid'         => 'inline' === $a[6] ? (string) $a[7] : '',
		);
	}
	$headers = array();
	foreach ( $m->getCustomHeaders() as $h ) {
		if ( isset( $h[0], $h[1] ) ) {
			$headers[ $h[0] ] = (string) $h[1];
		}
	}
	$html = false !== stripos( $m->ContentType, 'html' ) || false !== stripos( $m->ContentType, 'multipart' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	return array(
		'from'        => $m->From, // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		'from_name'   => (string) $m->FromName, // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		'to'          => $list( $m->getToAddresses() ),
		'cc'          => $list( $m->getCcAddresses() ),
		'bcc'         => $list( $m->getBccAddresses() ),
		'reply_to'    => $list( array_values( $m->getReplyToAddresses() ) ),
		'subject'     => (string) $m->Subject, // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		'html'        => $html ? (string) $m->Body : '', // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		'text'        => $html ? (string) $m->AltBody : (string) $m->Body, // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		'attachments' => $attachments,
		'headers'     => $headers,
	);
}

/** "Name <address>" */
function sbsm_address( array $a ) {
	return '' === $a['name'] ? $a['email'] : '"' . str_replace( array( '"', "\r", "\n" ), '', $a['name'] ) . '" <' . $a['email'] . '>';
}

/** Removes empty values, which several APIs reject. */
function sbsm_filled( array $data ) {
	return array_filter(
		$data,
		function ( $v ) {
			return '' !== $v && array() !== $v && null !== $v;
		}
	);
}

/** Signature Version 4 key, see the AWS documentation. */
function sbsm_aws_signing_key( $secret, $date, $region, $service ) {
	$key = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
	$key = hash_hmac( 'sha256', $region, $key, true );
	$key = hash_hmac( 'sha256', $service, $key, true );
	return hash_hmac( 'sha256', 'aws4_request', $key, true );
}

function sbsm_aws_headers( $access_key, $secret, $region, $host, $path, $body, $method = 'POST' ) {
	$stamp  = gmdate( 'Ymd\THis\Z' );
	$date   = substr( $stamp, 0, 8 );
	$signed = 'content-type;host;x-amz-date';
	$canon  = "{$method}\n{$path}\n\ncontent-type:application/json\nhost:{$host}\nx-amz-date:{$stamp}\n\n{$signed}\n" . hash( 'sha256', $body );
	$scope  = "{$date}/{$region}/ses/aws4_request";
	$sign   = "AWS4-HMAC-SHA256\n{$stamp}\n{$scope}\n" . hash( 'sha256', $canon );
	return array(
		'Content-Type'  => 'application/json',
		'X-Amz-Date'    => $stamp,
		'Authorization' => "AWS4-HMAC-SHA256 Credential={$access_key}/{$scope}, SignedHeaders={$signed}, Signature=" . hash_hmac( 'sha256', $sign, sbsm_aws_signing_key( $secret, $date, $region, 'ses' ) ),
	);
}

/**
 * Builds the HTTP request for a service.
 *
 * @param string $service Service ID.
 * @param array  $msg     Message from sbsm_api_message().
 * @param string $mime    Complete MIME message without Bcc header.
 * @return array{0:string,1:array,2:int[]} URL, request arguments, success codes.
 */
function sbsm_api_request( $service, array $msg, $mime ) {
	$s      = sbsm_settings();
	$key    = sbsm_secret( 'api_key' );
	$secret = sbsm_secret( 'api_secret' );
	$region = $s['api_region'];
	$all    = array_merge( $msg['to'], $msg['cc'], $msg['bcc'] );
	$emails = function ( array $list ) {
		return array_column( $list, 'email' );
	};
	$named  = function ( array $list, $email_key = 'email', $name_key = 'name' ) {
		return array_map(
			function ( $a ) use ( $email_key, $name_key ) {
				return sbsm_filled( array( $email_key => $a['email'], $name_key => $a['name'] ) );
			},
			$list
		);
	};
	$strings = function ( array $list ) {
		return array_map( 'sbsm_address', $list );
	};
	$from    = array( 'email' => $msg['from'], 'name' => $msg['from_name'] );
	$json    = function ( $url, array $headers, array $body, array $codes = array( 200 ) ) {
		return array(
			$url,
			array(
				'headers' => array_merge( array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), $headers ),
				'body'    => wp_json_encode( $body ),
			),
			$codes,
		);
	};

	switch ( $service ) {
		case 'sendgrid':
			$content = array();
			if ( '' !== $msg['text'] ) {
				$content[] = array( 'type' => 'text/plain', 'value' => $msg['text'] );
			}
			if ( '' !== $msg['html'] ) {
				$content[] = array( 'type' => 'text/html', 'value' => $msg['html'] );
			}
			return $json(
				'eu' === $region ? 'https://api.eu.sendgrid.com/v3/mail/send' : 'https://api.sendgrid.com/v3/mail/send',
				array( 'Authorization' => 'Bearer ' . $key ),
				sbsm_filled(
					array(
						'personalizations' => array( sbsm_filled( array( 'to' => $named( $msg['to'] ), 'cc' => $named( $msg['cc'] ), 'bcc' => $named( $msg['bcc'] ) ) ) ),
						'from'             => sbsm_filled( $from ),
						'reply_to_list'    => $named( $msg['reply_to'] ),
						'subject'          => $msg['subject'],
						'content'          => $content,
						'headers'          => $msg['headers'],
						'attachments'      => array_map(
							function ( $a ) {
								return sbsm_filled( array( 'content' => $a['content'], 'filename' => $a['name'], 'type' => $a['type'], 'disposition' => $a['disposition'], 'content_id' => $a['cid'] ) );
							},
							$msg['attachments']
						),
					)
				),
				array( 202 )
			);

		case 'brevo':
			return $json(
				'https://api.brevo.com/v3/smtp/email',
				array( 'api-key' => $key ),
				sbsm_filled(
					array(
						'sender'      => sbsm_filled( $from ),
						'to'          => $named( $msg['to'] ),
						'cc'          => $named( $msg['cc'] ),
						'bcc'         => $named( $msg['bcc'] ),
						'replyTo'     => $msg['reply_to'] ? sbsm_filled( $msg['reply_to'][0] ) : array(),
						'subject'     => $msg['subject'],
						'htmlContent' => $msg['html'],
						'textContent' => $msg['text'],
						'headers'     => $msg['headers'],
						'attachment'  => array_map(
							function ( $a ) {
								return array( 'content' => $a['content'], 'name' => $a['name'] );
							},
							$msg['attachments']
						),
					)
				),
				array( 201, 202 )
			);

		case 'postmark':
			return $json(
				'https://api.postmarkapp.com/email',
				array( 'X-Postmark-Server-Token' => $key ),
				sbsm_filled(
					array(
						'From'          => sbsm_address( $from ),
						'To'            => implode( ', ', $strings( $msg['to'] ) ),
						'Cc'            => implode( ', ', $strings( $msg['cc'] ) ),
						'Bcc'           => implode( ', ', $strings( $msg['bcc'] ) ),
						'ReplyTo'       => implode( ', ', $strings( $msg['reply_to'] ) ),
						'Subject'       => $msg['subject'],
						'HtmlBody'      => $msg['html'],
						'TextBody'      => $msg['text'],
						'MessageStream' => 'outbound',
						'Headers'       => array_map(
							function ( $name, $value ) {
								return array( 'Name' => $name, 'Value' => $value );
							},
							array_keys( $msg['headers'] ),
							$msg['headers']
						),
						'Attachments'   => array_map(
							function ( $a ) {
								return sbsm_filled( array( 'Name' => $a['name'], 'Content' => $a['content'], 'ContentType' => $a['type'], 'ContentID' => $a['cid'] ? 'cid:' . $a['cid'] : '' ) );
							},
							$msg['attachments']
						),
					)
				)
			);

		case 'resend':
			return $json(
				'https://api.resend.com/emails',
				array( 'Authorization' => 'Bearer ' . $key ),
				sbsm_filled(
					array(
						'from'        => sbsm_address( $from ),
						'to'          => $strings( $msg['to'] ),
						'cc'          => $strings( $msg['cc'] ),
						'bcc'         => $strings( $msg['bcc'] ),
						'reply_to'    => $strings( $msg['reply_to'] ),
						'subject'     => $msg['subject'],
						'html'        => $msg['html'],
						'text'        => $msg['text'],
						'headers'     => $msg['headers'],
						'attachments' => array_map(
							function ( $a ) {
								return sbsm_filled( array( 'filename' => $a['name'], 'content' => $a['content'], 'content_id' => $a['cid'] ) );
							},
							$msg['attachments']
						),
					)
				)
			);

		case 'mailersend':
			return $json(
				'https://api.mailersend.com/v1/email',
				array( 'Authorization' => 'Bearer ' . $key ),
				sbsm_filled(
					array(
						'from'        => sbsm_filled( $from ),
						'to'          => $named( $msg['to'] ),
						'cc'          => $named( $msg['cc'] ),
						'bcc'         => $named( $msg['bcc'] ),
						'reply_to'    => $msg['reply_to'] ? sbsm_filled( $msg['reply_to'][0] ) : array(),
						'subject'     => $msg['subject'],
						'html'        => $msg['html'],
						'text'        => $msg['text'],
						'attachments' => array_map(
							function ( $a ) {
								return sbsm_filled( array( 'content' => $a['content'], 'filename' => $a['name'], 'disposition' => $a['disposition'], 'id' => $a['cid'] ) );
							},
							$msg['attachments']
						),
					)
				),
				array( 202 )
			);

		case 'mailjet':
			$files = function ( $inline ) use ( $msg ) {
				$out = array();
				foreach ( $msg['attachments'] as $a ) {
					if ( ( 'inline' === $a['disposition'] ) === $inline ) {
						$out[] = sbsm_filled( array( 'ContentType' => $a['type'], 'Filename' => $a['name'], 'Base64Content' => $a['content'], 'ContentID' => $a['cid'] ) );
					}
				}
				return $out;
			};
			return $json(
				'https://api.mailjet.com/v3.1/send',
				array( 'Authorization' => 'Basic ' . base64_encode( $key . ':' . $secret ) ),
				array(
					'Messages' => array(
						sbsm_filled(
							array(
								'From'               => sbsm_filled( array( 'Email' => $msg['from'], 'Name' => $msg['from_name'] ) ),
								'To'                 => $named( $msg['to'], 'Email', 'Name' ),
								'Cc'                 => $named( $msg['cc'], 'Email', 'Name' ),
								'Bcc'                => $named( $msg['bcc'], 'Email', 'Name' ),
								'ReplyTo'            => $msg['reply_to'] ? sbsm_filled( array( 'Email' => $msg['reply_to'][0]['email'], 'Name' => $msg['reply_to'][0]['name'] ) ) : array(),
								'Subject'            => $msg['subject'],
								'HTMLPart'           => $msg['html'],
								'TextPart'           => $msg['text'],
								'Headers'            => $msg['headers'],
								'Attachments'        => $files( false ),
								'InlinedAttachments' => $files( true ),
							)
						),
					),
				)
			);

		case 'smtp2go':
			return $json(
				'https://api.smtp2go.com/v3/email/send',
				array( 'X-Smtp2go-Api-Key' => $key ),
				sbsm_filled(
					array(
						'sender'         => sbsm_address( $from ),
						'to'             => $strings( $msg['to'] ),
						'cc'             => $strings( $msg['cc'] ),
						'bcc'            => $strings( $msg['bcc'] ),
						'subject'        => $msg['subject'],
						'html_body'      => $msg['html'],
						'text_body'      => $msg['text'],
						'custom_headers' => array_merge(
							$msg['reply_to'] ? array( array( 'header' => 'Reply-To', 'value' => implode( ', ', $strings( $msg['reply_to'] ) ) ) ) : array(),
							array_map(
								function ( $name, $value ) {
									return array( 'header' => $name, 'value' => $value );
								},
								array_keys( $msg['headers'] ),
								$msg['headers']
							)
						),
						'attachments'    => array_map(
							function ( $a ) {
								return array( 'filename' => $a['name'], 'fileblob' => $a['content'], 'mimetype' => $a['type'] );
							},
							$msg['attachments']
						),
					)
				)
			);

		case 'sendlayer':
			$person = function ( array $list ) {
				return array_map(
					function ( $a ) {
						return sbsm_filled( array( 'Email' => $a['email'], 'Name' => $a['name'] ) );
					},
					$list
				);
			};
			return $json(
				'https://console.sendlayer.com/api/v1/email',
				array( 'Authorization' => 'Bearer ' . $key ),
				sbsm_filled(
					array(
						'From'         => sbsm_filled( array( 'Email' => $msg['from'], 'Name' => $msg['from_name'] ) ),
						'To'           => $person( $msg['to'] ),
						'Cc'           => $person( $msg['cc'] ),
						'Bcc'          => $person( $msg['bcc'] ),
						'ReplyTo'      => $person( $msg['reply_to'] ),
						'Subject'      => $msg['subject'],
						'ContentType'  => '' !== $msg['html'] ? 'html' : 'plain',
						'HTMLContent'  => $msg['html'],
						'PlainContent' => $msg['text'],
						'Headers'      => $msg['headers'],
						'Attachments'  => array_map(
							function ( $a ) {
								return sbsm_filled( array( 'Filename' => $a['name'], 'Content' => $a['content'], 'Type' => $a['type'], 'Disposition' => $a['disposition'], 'ContentId' => $a['cid'] ) );
							},
							$msg['attachments']
						),
					)
				)
			);

		case 'smtpcom':
			$person = function ( array $a ) {
				return sbsm_filled( array( 'address' => $a['email'], 'name' => $a['name'] ) );
			};
			$parts  = array();
			foreach ( array( 'text/plain' => $msg['text'], 'text/html' => $msg['html'] ) as $type => $content ) {
				if ( '' !== $content ) {
					$parts[] = array( 'type' => $type, 'content' => $content, 'charset' => 'UTF-8' );
				}
			}
			return $json(
				'https://api.smtp.com/v4/messages',
				array( 'Authorization' => 'Bearer ' . $key ),
				sbsm_filled(
					array(
						'channel'        => $s['api_domain'],
						'originator'     => sbsm_filled( array( 'from' => $person( $from ), 'reply_to' => $msg['reply_to'] ? $person( $msg['reply_to'][0] ) : array() ) ),
						'recipients'     => sbsm_filled( array( 'to' => array_map( $person, $msg['to'] ), 'cc' => array_map( $person, $msg['cc'] ), 'bcc' => array_map( $person, $msg['bcc'] ) ) ),
						'subject'        => $msg['subject'],
						'custom_headers' => $msg['headers'],
						'body'           => sbsm_filled(
							array(
								'parts'       => $parts,
								'attachments' => array_map(
									function ( $a ) {
										return sbsm_filled( array( 'content' => chunk_split( $a['content'] ), 'type' => $a['type'], 'encoding' => 'base64', 'filename' => $a['name'], 'disposition' => $a['disposition'], 'cid' => $a['cid'] ) );
									},
									$msg['attachments']
								),
							)
						),
					)
				)
			);

		case 'elastic':
			$content = array();
			foreach ( array( 'PlainText' => $msg['text'], 'HTML' => $msg['html'] ) as $type => $text ) {
				if ( '' !== $text ) {
					$content[] = array( 'ContentType' => $type, 'Content' => $text, 'Charset' => 'utf-8' );
				}
			}
			return $json(
				'https://api.elasticemail.com/v4/emails/transactional',
				array( 'X-ElasticEmail-ApiKey' => $key ),
				array(
					'Recipients' => sbsm_filled( array( 'To' => $strings( $msg['to'] ), 'CC' => $strings( $msg['cc'] ), 'BCC' => $strings( $msg['bcc'] ) ) ),
					'Content'    => sbsm_filled(
						array(
							'From'        => sbsm_address( $from ),
							'ReplyTo'     => $msg['reply_to'] ? sbsm_address( $msg['reply_to'][0] ) : '',
							'Subject'     => $msg['subject'],
							'Body'        => $content,
							'Headers'     => $msg['headers'],
							'Attachments' => array_map(
								function ( $a ) {
									return array( 'Name' => $a['name'], 'BinaryContent' => $a['content'], 'ContentType' => $a['type'] );
								},
								$msg['attachments']
							),
						)
					),
				)
			);

		case 'mailgun':
			$boundary = wp_generate_password( 32, false );
			$body     = "--{$boundary}\r\nContent-Disposition: form-data; name=\"to\"\r\n\r\n" . implode( ',', $emails( $all ) ) . "\r\n"
				. "--{$boundary}\r\nContent-Disposition: form-data; name=\"message\"; filename=\"message.mime\"\r\nContent-Type: message/rfc822\r\n\r\n{$mime}\r\n--{$boundary}--\r\n";
			return array(
				( 'eu' === $region ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net' ) . '/v3/' . rawurlencode( $s['api_domain'] ) . '/messages.mime',
				array(
					'headers' => array(
						'Authorization' => 'Basic ' . base64_encode( 'api:' . $key ),
						'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
					),
					'body'    => $body,
				),
				array( 200 ),
			);

		case 'sparkpost':
			return $json(
				( 'eu' === $region ? 'https://api.eu.sparkpost.com' : 'https://api.sparkpost.com' ) . '/api/v1/transmissions',
				array( 'Authorization' => $key ),
				array(
					'recipients' => array_map(
						function ( $email ) {
							return array( 'address' => array( 'email' => $email ) );
						},
						$emails( $all )
					),
					'content'    => array( 'email_rfc822' => $mime ),
				)
			);

		case 'mandrill':
			return $json(
				'https://mandrillapp.com/api/1.0/messages/send-raw',
				array(),
				array( 'key' => $key, 'raw_message' => $mime, 'to' => $emails( $all ) )
			);

		case 'ses':
			$region = $region ? $region : 'eu-central-1';
			$host   = 'email.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- API endpoint of Amazon SES, no assets are loaded from it.
			$path   = '/v2/email/outbound-emails';
			$body   = wp_json_encode(
				array(
					'Content'     => array( 'Raw' => array( 'Data' => base64_encode( $mime ) ) ),
					'Destination' => sbsm_filled( array( 'ToAddresses' => $emails( $msg['to'] ), 'CcAddresses' => $emails( $msg['cc'] ), 'BccAddresses' => $emails( $msg['bcc'] ) ) ),
				)
			);
			return array(
				'https://' . $host . $path,
				array( 'headers' => sbsm_aws_headers( $key, $secret, $region, $host, $path, $body ), 'body' => $body ),
				array( 200 ),
			);
	}
	return array( '', array(), array() );
}

/**
 * Some services answer with success codes although a recipient was refused.
 *
 * @return string Error text, empty if everything was accepted.
 */
function sbsm_api_soft_error( $service, array $response ) {
	$b = $response['body'];
	if ( 'smtp2go' === $service && empty( $b['data']['succeeded'] ) ) {
		return (string) ( $b['data']['error'] ?? wp_json_encode( $b['data']['failures'] ?? $b ) );
	}
	if ( 'mandrill' === $service ) {
		foreach ( $b as $row ) {
			if ( isset( $row['status'] ) && in_array( $row['status'], array( 'rejected', 'invalid' ), true ) ) {
				return $row['status'] . ': ' . ( $row['email'] ?? '' ) . ' ' . ( $row['reject_reason'] ?? '' );
			}
		}
	}
	if ( 'mailjet' === $service && 'success' !== ( $b['Messages'][0]['Status'] ?? '' ) ) {
		return (string) ( $b['Messages'][0]['Errors'][0]['ErrorMessage'] ?? $response['raw'] );
	}
	return '';
}

/** Message ID reported by the service, if any. */
function sbsm_api_message_id( array $b ) {
	$id = $b['id'] ?? $b['messageId'] ?? $b['MessageID'] ?? $b['MessageId'] ?? $b['TransactionID'] ?? $b['results']['id'] ?? $b['data']['email_id'] ?? $b['data']['message'] ?? $b['data']['messageId'] ?? $b['Messages'][0]['To'][0]['MessageID'] ?? $b[0]['_id'] ?? '';
	return is_scalar( $id ) ? (string) $id : '';
}
