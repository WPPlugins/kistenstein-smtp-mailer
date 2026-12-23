<?php
/**
 * PHPMailer with an additional "sbsmapi" transport. Loaded only on demand,
 * after the PHPMailer classes of WordPress are available.
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WP_PHPMailer' ) ) {
	class SBSM_PHPMailer_Base extends WP_PHPMailer {}
} else {
	class SBSM_PHPMailer_Base extends PHPMailer\PHPMailer\PHPMailer {}
}

class SBSM_PHPMailer extends SBSM_PHPMailer_Base implements SBSM_PHPMailer_Marker {

	/**
	 * Sends and, if that fails, tries the backup connection once. The caller of
	 * wp_mail() sees success if the backup delivers.
	 *
	 * @return bool
	 * @throws PHPMailer\PHPMailer\Exception If all attempts fail.
	 */
	public function send() {
		sbsm_backup_note( '' );
		try {
			return parent::send();
		} catch ( PHPMailer\PHPMailer\Exception $e ) {
			$backup = sbsm_backup_candidate();
			if ( '' === $backup || ! sbsm_switch_to_backup( $this, $backup, $e->getMessage() ) ) {
				throw $e;
			}
			return parent::send();
		}
	}

	/**
	 * Called by PHPMailer::postSend() when Mailer is "sbsmapi".
	 *
	 * @param string $header Message headers.
	 * @param string $body   Message body.
	 * @return bool
	 * @throws PHPMailer\PHPMailer\Exception On failure.
	 */
	protected function sbsmapiSend( $header, $body ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$result = sbsm_api_send( $this, $header, $body );
		if ( is_wp_error( $result ) ) {
			throw new PHPMailer\PHPMailer\Exception( esc_html( $result->get_error_message() ) );
		}
		return true;
	}
}
