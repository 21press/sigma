<?php
/**
 * `/admin/providers` (§21.5): the API Providers tab. Cookie auth + X-WP-Nonce, manage_options.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Rest;

use TwentyOnePress\Sigma\Services\Providers_Service;

defined( 'ABSPATH' ) || exit;

/**
 * The logic is in Providers_Service, shared with the abilities. No response ever holds a key.
 */
final class Providers_Controller {

	/** A provider id route segment: every native and preset, and custom-<n>. Unknown ids answer 404. */
	public const ID = '(?P<id>anthropic|openai|google|openrouter|mistral|xai|perplexity|azure|ollama|lmstudio|custom-[1-9][0-9]{0,5})';

	/** A custom provider id route segment. */
	public const CUSTOM_ID = '(?P<id>custom-[1-9][0-9]{0,5})';

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$ns   = Visitor_Controller::NAMESPACE;
		$text = static fn( int $max ): array => array(
			'type'      => 'string',
			'maxLength' => $max,
		);
		register_rest_route(
			$ns,
			'/admin/providers',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/custom',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_custom' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'name'     => array( 'required' => true ) + $text( 200 ),
					'base_url' => array( 'required' => true ) + $text( 500 ),
					'key'      => $text( 300 ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . self::ID,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'key'         => $text( 300 ),
					'base_url'    => $text( 500 ),
					'api_version' => $text( 30 ),
					'deployment'  => $text( 150 ),
					'test_model'  => $text( 150 ),
					'name'        => $text( 200 ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . self::CUSTOM_ID,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_custom' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . self::ID . '/key',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'remove_key' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . self::ID . '/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array( 'model' => $text( 150 ) ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . self::ID . '/models/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Only admins.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /admin/providers.
	 */
	public function list(): \WP_REST_Response {
		return new \WP_REST_Response( Providers_Service::list() );
	}

	/**
	 * POST /admin/providers/{id}: a key (an empty one removes the stored key) and the connection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ) {
		$fields = array();
		foreach ( array_merge( array( 'key' ), Providers_Service::CONNECTION ) as $field ) {
			if ( $request->has_param( $field ) && null !== $request->get_param( $field ) ) {
				$fields[ $field ] = (string) $request->get_param( $field );
			}
		}
		return self::respond( Providers_Service::save( (string) $request['id'], $fields ) );
	}

	/**
	 * POST /admin/providers/custom: 201 with the new provider.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_custom( \WP_REST_Request $request ) {
		$added = Providers_Service::add_custom( (string) $request['name'], (string) $request['base_url'], (string) ( $request['key'] ?? '' ) );
		return is_wp_error( $added ) ? $added : new \WP_REST_Response( $added, 201 );
	}

	/**
	 * DELETE /admin/providers/custom-<n>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_custom( \WP_REST_Request $request ) {
		return self::respond( Providers_Service::delete_custom( (string) $request['id'] ) );
	}

	/**
	 * DELETE /admin/providers/{id}/key: 409 provider_in_use while the agent uses it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_key( \WP_REST_Request $request ) {
		return self::respond( Providers_Service::remove_key( (string) $request['id'] ) );
	}

	/**
	 * POST /admin/providers/{id}/test: 200 with ok and a code, or 429 rate_limited over 10 a minute.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test( \WP_REST_Request $request ) {
		$model = $request->get_param( 'model' );
		return self::respond( Providers_Service::test( (string) $request['id'], is_string( $model ) ? $model : null ) );
	}

	/**
	 * POST /admin/providers/{id}/models/refresh.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh( \WP_REST_Request $request ) {
		return self::respond( Providers_Service::refresh( (string) $request['id'] ) );
	}

	/**
	 * A service result as a response.
	 *
	 * @param array<string, mixed>|\WP_Error $result Result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function respond( $result ) {
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}
}
