<?php
/**
 * Abilities: mail (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Mail_Service;

defined( 'ABSPATH' ) || exit;

/**
 * The test email goes only to the configured support address: an agent can't name a recipient.
 */
final class Mail_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a = Abilities::class;
		return array(
			'check-mail'      => array(
				'label'       => __( 'Check the SMTP connection', 'sigma' ),
				'description' => __( 'Connect to the saved SMTP server step by step (DNS, connect, TLS, login) without sending anything, and report each step.', 'sigma' ),
				'category'    => 'sigma-mail',
				'annotations' => $a::read(),
				'output'      => $a::object(
					array(
						'ok'    => $a::boolean( __( 'Whether every step passed.', 'sigma' ) ),
						'steps' => $a::list_of( $a::object() ),
					),
					array( 'ok', 'steps' )
				),
				'execute'     => static fn(): array => Mail_Service::check(),
			),
			'send-test-email' => array(
				'label'       => __( 'Send a test email', 'sigma' ),
				'description' => __( 'Send a test email to the configured support address, the way handoffs go. Never to another address. 5 an hour per user.', 'sigma' ),
				'category'    => 'sigma-mail',
				'annotations' => $a::write( false, false ),
				'output'      => $a::object(
					array(
						'sent'   => $a::boolean( __( 'Whether it was sent.', 'sigma' ) ),
						'to'     => $a::string( __( 'The support address it went to.', 'sigma' ) ),
						'status' => $a::object(),
					),
					array( 'sent', 'to', 'status' )
				),
				'execute'     => static fn() => Mail_Service::send_test(),
			),
		);
	}
}
