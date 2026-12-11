<?php
/**
 * Admin endpoints (§8): settings, transcripts, corpus status. Cookie auth + X-WP-Nonce.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Rest;

use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Services\Ai_Service;
use TwentyOnePress\Sigma\Services\Conversation_Service;
use TwentyOnePress\Sigma\Services\Knowledge_Service;
use TwentyOnePress\Sigma\Services\Mail_Service;
use TwentyOnePress\Sigma\Services\Settings_Service;
use TwentyOnePress\Sigma\Services\Status_Service;
use TwentyOnePress\Sigma\Services\Team_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Settings and the corpus need manage_options; transcripts need delta_assistant_view. The logic is in
 * includes/services (§20.2), shared with the abilities.
 */
final class Admin_Controller {

	private const UUID = '(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$ns = Visitor_Controller::NAMESPACE;
		register_rest_route(
			$ns,
			'/admin/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/conversations',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_conversations' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
					'status'   => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'open', 'waiting', 'active', 'emailed', 'closed' ),
					),
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/conversations/' . self::UUID,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_conversation' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/abilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_abilities' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/corpus',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_corpus' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		foreach ( array(
			'/admin/mail/check' => 'check_mail',
			'/admin/mail/test'  => 'test_mail',
		) as $route => $callback ) {
			register_rest_route(
				$ns,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'can_manage' ),
				)
			);
		}
		register_rest_route(
			$ns,
			'/admin/stream-test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'stream_test' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/conversations/' . self::UUID . '/retry-email',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'retry_email' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/team/candidates',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'team_candidates' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/team/refresh-avatars',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh_avatars' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/cloudflare-ranges/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh_cloudflare' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/preview/ask',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'preview_ask' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/turnstile/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test_turnstile' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/corpus/rebuild',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rebuild_corpus' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Settings and the corpus.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Transcripts.
	 */
	public function can_view(): bool {
		return current_user_can( Plugin::CAP_VIEW ) || current_user_can( 'manage_options' );
	}

	/**
	 * GET /admin/settings: the settings (no keys), usage, and what the screen needs to show.
	 */
	public function get_settings(): \WP_REST_Response {
		return new \WP_REST_Response( Settings_Service::admin_payload() );
	}

	/**
	 * POST /admin/settings: a partial update.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( \WP_REST_Request $request ) {
		$saved = Settings_Service::save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : $this->get_settings();
	}

	/**
	 * GET /admin/conversations.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function list_conversations( \WP_REST_Request $request ): \WP_REST_Response {
		$result   = Conversation_Service::list( (int) $request['page'], (int) $request['per_page'], (string) $request['status'], (string) $request['search'] );
		$response = new \WP_REST_Response( $result );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		return $response;
	}

	/**
	 * GET /admin/conversations/{uuid}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_conversation( \WP_REST_Request $request ) {
		return self::wrap( Conversation_Service::get( (string) $request['uuid'] ) );
	}

	/**
	 * POST /admin/preview/ask (§7.7): answer a question from Settings' live preview with the unsaved
	 * instructions. Nothing is stored but the usage; 20 an hour per admin.
	 *
	 * Body: { question, instructions?: string|null, history?: [{ role: user|assistant, content }] }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_ask( \WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		return self::wrap( Ai_Service::preview( (string) ( $body['question'] ?? '' ), isset( $body['instructions'] ) ? (string) $body['instructions'] : null, (array) ( $body['history'] ?? array() ) ) );
	}

	/**
	 * POST /admin/stream-test: a canned 5-second stream from this server, no AI, no cost (§8.3).
	 * The browser times the first event against the last: when they arrive together, something
	 * between PHP and the browser buffers responses.
	 *
	 * @return \WP_REST_Response
	 */
	public function stream_test(): \WP_REST_Response {
		$sse = new Sse();
		$sse->open();
		$started = microtime( true );
		$sse->event( 'start', array( 'test' => true ) );
		/**
		 * Filters the pause between self-test events, in microseconds (tests use 0).
		 *
		 * @param int $pause Microseconds.
		 */
		$pause = (int) \TwentyOnePress\Sigma\Hooks::filter( 'stream_test_pause', 500000 );
		for ( $i = 1; $i <= 10; $i++ ) {
			if ( $pause > 0 ) {
				usleep( $pause );
			}
			/* translators: 1: part, 2: parts. */
			$sse->event( 'delta', array( 'text' => sprintf( __( 'Part %1$d of %2$d. ', 'sigma' ), $i, 10 ) ) );
		}
		$sse->event( 'done', array( 'server_seconds' => round( microtime( true ) - $started, 2 ) ) );
		$sse->close();
		return new \WP_REST_Response( null, 200 ); // Only reached when a test captures the stream.
	}

	/**
	 * POST /admin/mail/check: the step-by-step SMTP report for the saved settings (§10a check 2).
	 */
	public function check_mail(): \WP_REST_Response {
		return new \WP_REST_Response( Mail_Service::check() );
	}

	/**
	 * POST /admin/mail/test: a test email to the support address, the way a handoff goes (check 3).
	 * 5 an hour per user (§20.3).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test_mail() {
		return self::wrap( Mail_Service::send_test() );
	}

	/**
	 * POST /admin/conversations/{uuid}/retry-email: send a failed handoff email again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function retry_email( \WP_REST_Request $request ) {
		return self::wrap( Conversation_Service::retry_email( (string) $request['uuid'] ) );
	}

	/**
	 * GET /admin/team/candidates: users who can be on the team (Author and above).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function team_candidates( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( Team_Service::candidates( (string) $request['search'] ) );
	}

	/**
	 * POST /admin/team/refresh-avatars: make the team's avatar copies again now (Settings → Team).
	 * Returns the team with each member's avatar status.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_avatars() {
		return self::wrap( Team_Service::refresh_avatars() );
	}

	/**
	 * POST /admin/cloudflare-ranges/refresh: download Cloudflare's current IP ranges.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_cloudflare() {
		return self::wrap( Status_Service::refresh_cloudflare() );
	}

	/**
	 * GET /admin/corpus.
	 */
	public function get_corpus(): \WP_REST_Response {
		return new \WP_REST_Response( Knowledge_Service::corpus() );
	}

	/**
	 * POST /admin/corpus/rebuild.
	 */
	public function rebuild_corpus(): \WP_REST_Response {
		return new \WP_REST_Response( Knowledge_Service::rebuild_corpus() );
	}

	/**
	 * POST /admin/turnstile/test: siteverify with the saved secret and a dummy token (§10b).
	 */
	public function test_turnstile(): \WP_REST_Response {
		return new \WP_REST_Response( Status_Service::test_turnstile() );
	}

	/**
	 * A service result as a response.
	 *
	 * @param mixed $result Data or an error.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function wrap( $result ) {
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * GET /admin/abilities (§21.10): the MCP Access page's list, also while agent access is off.
	 */
	public function get_abilities(): \WP_REST_Response {
		return new \WP_REST_Response( Abilities::catalogue() );
	}
}
