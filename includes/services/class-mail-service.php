<?php
/**
 * Mail checks, one service for the admin REST and the abilities (§20.2).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Conversations\Repository;
use TwentyOnePress\Sigma\Mail\Mailer;
use TwentyOnePress\Sigma\Mail\Smtp_Check;
use TwentyOnePress\Sigma\Mail\Transport;
use TwentyOnePress\Sigma\Security\Rate_Limiter;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The test email only ever goes to the configured support address, never to one a caller names, and
 * at most 5 an hour per user (§20.3).
 */
final class Mail_Service {

	/**
	 * The step-by-step SMTP report for the saved settings (§10a check 2).
	 *
	 * @return array{ok: bool, steps: list<array<string, mixed>>}
	 */
	public static function check(): array {
		$steps = Smtp_Check::run(
			array(
				'host'       => (string) Settings::get( 'smtp_host' ),
				'port'       => (int) Settings::get( 'smtp_port' ),
				'encryption' => (string) Settings::get( 'smtp_encryption' ),
				'auth'       => (bool) Settings::get( 'smtp_auth' ),
				'username'   => (string) Settings::get( 'smtp_username' ),
				'password'   => Settings::smtp_password(),
			),
			Transport::ssl_options()
		);
		return array(
			'ok'    => ! in_array( false, array_column( $steps, 'ok' ), true ),
			'steps' => $steps,
		);
	}

	/**
	 * A test email to the support address, the way a handoff goes (check 3).
	 *
	 * @return array{sent: bool, to: string, status: array<string, mixed>}|\WP_Error
	 */
	public static function send_test() {
		$who  = 'u' . get_current_user_id();
		$wait = Rate_Limiter::hit( 'mail_test_hour', $who );
		if ( $wait > 0 ) {
			return new \WP_Error(
				'rate_limited',
				__( 'That is 5 test emails this hour. Try again later.', 'sigma' ),
				array(
					'status'      => 429,
					'retry_after' => $wait,
				)
			);
		}
		$sent = ( new Mailer() )->send_test();
		return array(
			'sent'   => $sent,
			'to'     => Settings::support_email(),
			'status' => Transport::status(),
		);
	}

	/**
	 * Mail health for the overview.
	 *
	 * @return array<string, mixed>
	 */
	public static function health(): array {
		return array(
			'transport'       => (string) Settings::get( 'mail_transport' ),
			'support_email'   => Settings::support_email(),
			'warnings'        => Settings::mail_warnings( Settings::all() ),
			'failed_handoffs' => ( new Repository() )->count_email_failed(),
		) + Transport::status();
	}
}
