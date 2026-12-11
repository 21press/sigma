<?php
/**
 * API Providers (§21.5): list, save, add, remove, test and load models. One service for the admin
 * REST (Providers_Controller) and the abilities.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\AI\Anthropic_Provider;
use TwentyOnePress\Sigma\AI\Answer;
use TwentyOnePress\Sigma\AI\OpenAI_Provider;
use TwentyOnePress\Sigma\AI\Prompt;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Pricing;
use TwentyOnePress\Sigma\Security\Rate_Limiter;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Never returns a key: only whether one is set, where from, and its last 4 characters. The test and
 * the model refresh each send one request to the provider, only when an admin (or an agent acting as
 * one) asks; nothing here runs on its own.
 */
final class Providers_Service {

	/** Most output tokens a connection test asks for. */
	public const TEST_TOKENS = 16;

	/** The connection fields an OpenAI-compatible provider takes. */
	public const CONNECTION = array( 'base_url', 'api_version', 'deployment', 'test_model', 'name' );

	/**
	 * Every provider, in the screens' order: the natives, the presets, then the custom ones.
	 *
	 * @return array{providers: list<array<string, mixed>>}
	 */
	public static function list(): array {
		return array( 'providers' => array_map( array( self::class, 'describe' ), Providers::ids() ) );
	}

	/**
	 * One provider as the screens and agents see it (never its key).
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>
	 */
	public static function describe( string $id ): array {
		$item = array(
			'id'         => $id,
			'kind'       => Providers::kind( $id ),
			'label'      => Providers::label( $id ),
			'needs_key'  => Providers::needs_key( $id ),
			'key'        => Providers::status( $id ),
			'models'     => self::models( $id ),
			'used_by'    => Providers::used_by( $id ),
			'ready'      => Providers::ready( $id ),
			'configured' => Providers::configured( $id ),
			'test'       => Providers::last_test( $id ),
			'removable'  => Providers::removable( $id ),
		);
		if ( Providers::is_compat( $id ) ) {
			$profile            = Providers::profile( $id );
			$item['connection'] = array(
				'base_url'          => $profile['base_url'],
				'base_url_editable' => Providers::base_url_editable( $id ),
				'api_version'       => $profile['api_version'],
				'deployment'        => $profile['deployment'],
				'test_model'        => $profile['test_model'],
			);
			if ( 'custom' === $profile['preset'] ) {
				$item['connection']['name'] = $profile['name'];
			}
		}
		return $item;
	}

	/**
	 * A provider's models with their prices: Sigma's list for the natives, then the ones an admin
	 * loaded, then the agent's model when it is in neither (a typed one).
	 *
	 * @param string $id Provider id.
	 * @return list<array{id: string, label: string, context: int, price: array{in: float, out: float}|null, price_source: string, default?: bool}>
	 */
	public static function models( string $id ): array {
		$table = Pricing::table();
		$out   = array();
		$add   = static function ( string $model, string $label, int $context, ?bool $is_default = null ) use ( $table, &$out ): void {
			if ( '' === $model || isset( $out[ $model ] ) ) {
				return;
			}
			$known         = isset( $table[ $model ] );
			$row           = array(
				'id'           => $model,
				'label'        => '' !== $label ? $label : $model,
				'context'      => max( 0, $context ),
				'price'        => $known ? array(
					'in'  => (float) $table[ $model ]['input'],
					'out' => (float) $table[ $model ]['output'],
				) : null,
				'price_source' => $known ? 'registry' : 'unknown',
			);
			$out[ $model ] = null === $is_default ? $row : $row + array( 'default' => $is_default );
		};
		foreach ( Settings::models()[ $id ] ?? array() as $m ) {
			$add( (string) $m['id'], (string) $m['label'], 0, (bool) $m['default'] );
		}
		foreach ( Providers::live( $id ) as $m ) {
			$add( (string) ( $m['id'] ?? '' ), (string) ( $m['label'] ?? '' ), (int) ( $m['context'] ?? 0 ) );
		}
		if ( Providers::is_compat( $id ) ) {
			$add( Settings::model( $id ), '', 0 );
		}
		return array_values( $out );
	}

	/**
	 * Save a provider: a new key (replacing one is always allowed; '' removes it, with remove_key()'s
	 * rules) and, for an OpenAI-compatible one, its connection.
	 *
	 * @param string               $id     Provider id.
	 * @param array<string, mixed> $fields   key (string), base_url, api_version, deployment, test_model, name.
	 * @param bool                 $keep_key Refuse a new address that would clear the stored key (the
	 *                                       ability: removing a key is sigma/remove-provider's job).
	 * @return array<string, mixed>|\WP_Error The provider.
	 */
	public static function save( string $id, array $fields, bool $keep_key = false ) {
		// Check everything first: a refused field leaves the stored key and the connection as they were.
		$valid = Providers::validate( $id, $fields );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( $keep_key && Providers::clears_key( $id, $fields ) ) {
			return new \WP_Error(
				'key_required',
				__( 'A new address needs its key in the same call, or use sigma/remove-provider.', 'sigma' ),
				array(
					'status' => 400,
					'field'  => 'base_url',
				)
			);
		}
		$key = isset( $fields['key'] ) && is_string( $fields['key'] ) ? $fields['key'] : null;
		if ( null !== $key && '' === trim( $key ) ) {
			$removed = Providers::remove_key( $id );
			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
			$key = null;
		}
		if ( Providers::is_compat( $id ) ) {
			$connection = array();
			foreach ( self::CONNECTION as $field ) {
				if ( array_key_exists( $field, $fields ) && null !== $fields[ $field ] ) {
					$connection[ $field ] = (string) $fields[ $field ];
				}
			}
			if ( null !== $key ) {
				$connection['key'] = $key;
			}
			if ( $connection ) {
				$saved = self::guarded( $id, $connection );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
		} elseif ( null !== $key ) {
			$saved = Providers::set_key( $id, $key );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return self::describe( $id );
	}

	/**
	 * Save a connection, unless the agent uses the provider and the save would leave it unusable (a new
	 * address that clears the stored key, or Azure's fields cleared): then 409 provider_in_use, nothing saved.
	 *
	 * @param string                $id         Provider id.
	 * @param array<string, string> $connection Fields.
	 * @return true|\WP_Error
	 */
	private static function guarded( string $id, array $connection ) {
		$was   = Providers::item( $id );
		$saved = Providers::save( $id, $connection );
		$lost  = '' !== $was['key_enc'] && '' === Providers::stored_key( $id ); // A new address cleared the key.
		if ( is_wp_error( $saved ) || ! Providers::used_by( $id ) || ( Providers::configured( $id ) && ! $lost ) ) {
			return $saved;
		}
		Providers::write( array( $id => $was ) ); // Put it back: the agent would stop answering.
		$in_use = Providers::in_use( $id );
		return $in_use ?? true;
	}

	/**
	 * Add a custom (OpenAI-compatible) provider.
	 *
	 * @param string $name     Name.
	 * @param string $base_url Base URL.
	 * @param string $key      Key, or ''.
	 * @return array<string, mixed>|\WP_Error The new provider.
	 */
	public static function add_custom( string $name, string $base_url, string $key = '' ) {
		$id = Providers::add_custom( $name, $base_url, $key );
		return is_wp_error( $id ) ? $id : self::describe( $id );
	}

	/**
	 * Remove a provider's stored key (409 while the agent uses it).
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function remove_key( string $id ) {
		$removed = Providers::remove_key( $id );
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		return $removed + array(
			'cleared'  => array(),
			'provider' => self::describe( $id ),
		);
	}

	/**
	 * Remove a provider (DELETE /admin/providers/{id}, sigma/remove-provider): a custom one goes
	 * entirely; any other goes back to empty, and the answer has the provider as it is now (a key from
	 * wp-config.php or Connectors still sets it up). 409 while the agent uses it.
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function remove( string $id ) {
		$custom  = 'custom' === Providers::kind( $id ); // Before: a removed custom provider has no kind.
		$removed = Providers::remove( $id );
		if ( is_wp_error( $removed ) || $custom ) {
			return $removed;
		}
		return $removed + array( 'provider' => self::describe( $id ) );
	}

	/**
	 * One tiny request (at most 16 output tokens) with the saved key: the model asked for (an
	 * OpenAI-compatible provider then keeps it as its test model), else the saved test model, else
	 * the agent's model for it. A reply with no text because the model spent the 16 tokens thinking
	 * still proves that the key and the address work.
	 *
	 * @param string      $id    Provider id.
	 * @param string|null $model Model to test with.
	 * @return array{ok: bool, code: string, message: string, latency_ms: int}|\WP_Error The WP_Error only for the limit (429).
	 */
	public static function test( string $id, ?string $model = null ) {
		if ( ! Providers::exists( $id ) ) {
			return self::result( false, 'unknown_provider', __( 'There is no such provider.', 'sigma' ), 0 );
		}
		$model = self::test_model( $id, trim( (string) $model ) );
		if ( is_array( $model ) ) {
			return $model;
		}
		$limited = self::limited( $id );
		if ( $limited ) {
			return $limited;
		}
		$provider = Providers::client( $id );
		$started  = microtime( true );
		$result   = $provider->answer(
			new Prompt( 'This is a connection test. Reply with the single word OK.', '' ),
			array(
				array(
					'role'    => 'user',
					'content' => 'Connection test: reply OK.',
				),
			),
			array(
				'model'      => $model,
				'max_tokens' => self::TEST_TOKENS,
			)
		);
		$latency  = (int) round( ( microtime( true ) - $started ) * 1000 );
		$compat   = Providers::is_compat( $id );
		if ( $result instanceof Answer ) {
			Usage::record( $result->usage, Pricing::cost( $result->model, $result->usage, $compat ) );
			Providers::record_test( $id, true, 'ok' );
			return self::result( true, 'ok', __( 'Connected.', 'sigma' ), $latency );
		}
		$data   = (array) $result->get_error_data();
		$reason = (string) ( $data['reason'] ?? $result->get_error_code() );
		if ( ! empty( $data['usage'] ) ) {
			$billed = (string) ( $data['usage_model'] ?? $model );
			Usage::record( (array) $data['usage'], Pricing::cost( $billed, (array) $data['usage'], $compat ) );
		}
		if ( in_array( $reason, array( 'length', 'empty' ), true ) || 'ai_refused' === $result->get_error_code() ) {
			Providers::record_test( $id, true, 'ok' );
			return self::result( true, 'ok', __( 'Connected (the model answered, without text, inside the 16-token test).', 'sigma' ), $latency );
		}
		Providers::record_test( $id, false, $reason ); // Only a request that was made: "fill in the URL first" isn't a failed test.
		return self::result( false, $reason, self::explain( $reason ), $latency );
	}

	/**
	 * The model a provider is tested with, or the result that says what is missing.
	 *
	 * @param string $id    Provider id.
	 * @param string $asked The model asked for, or ''.
	 * @return string|array{ok: bool, code: string, message: string, latency_ms: int}
	 */
	private static function test_model( string $id, string $asked ) {
		if ( ! Providers::is_compat( $id ) ) {
			if ( '' === Providers::key( $id ) ) {
				return self::result( false, 'no_key', __( 'No API key is set for this provider.', 'sigma' ), 0 );
			}
			return '' !== $asked && in_array( $asked, array_column( self::models( $id ), 'id' ), true ) ? $asked : Settings::model( $id );
		}
		$profile = Providers::profile( $id );
		if ( '' === $profile['base_url'] ) {
			return self::result( false, 'no_base_url', __( 'Fill in the base URL first.', 'sigma' ), 0 );
		}
		if ( $profile['needs_key'] && '' === Providers::key( $id ) ) {
			return self::result( false, 'no_key', __( 'No API key is set for this provider.', 'sigma' ), 0 );
		}
		if ( 'azure' === $profile['preset'] ) {
			if ( '' === $profile['deployment'] || '' === $profile['api_version'] ) {
				return self::result( false, 'not_configured', __( 'Fill in the Azure deployment and API version first.', 'sigma' ), 0 );
			}
			return $profile['deployment'];
		}
		if ( '' !== $asked ) {
			$saved = Providers::save( $id, array( 'test_model' => $asked ) );
			if ( is_wp_error( $saved ) ) {
				return self::result( false, 'bad_model', $saved->get_error_message(), 0 );
			}
			return $asked;
		}
		$model = '' !== $profile['test_model'] ? $profile['test_model'] : Settings::model( $id );
		return '' !== $model ? $model : self::result( false, 'needs_model', __( 'Load models, then pick one to test with.', 'sigma' ), 0 );
	}

	/**
	 * Count one call to a provider (§21.5: Test connection and Load models spend the owner's money):
	 * 10 a minute per provider per user. The 429, or null.
	 *
	 * @param string $id Provider id.
	 */
	private static function limited( string $id ): ?\WP_Error {
		$wait = Rate_Limiter::hit( 'provider_call_minute', 'u' . get_current_user_id() . ':' . $id );
		if ( $wait <= 0 ) {
			return null;
		}
		return new \WP_Error(
			'rate_limited',
			sprintf(
				/* translators: %d: seconds to wait. */
				_n( 'Too many tries for this provider. Wait %d second and try again.', 'Too many tries for this provider. Wait %d seconds and try again.', $wait, 'sigma' ),
				$wait
			),
			array(
				'status'      => 429,
				'retry_after' => $wait,
			)
		);
	}

	/**
	 * Load a provider's model list from the provider and keep it.
	 *
	 * @param string $id Provider id.
	 * @return array{models: list<array<string, mixed>>}|\WP_Error
	 */
	public static function refresh( string $id ) {
		if ( ! Providers::exists( $id ) ) {
			return Providers::unknown();
		}
		$fetched = self::fetch_models( $id );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}
		Providers::store_live( $id, $fetched );
		return array( 'models' => self::models( $id ) );
	}

	/**
	 * Fetch a provider's model list (one GET, no redirects, 15 s).
	 *
	 * @param string $id Provider id.
	 * @return list<array{id: string, label: string, context: int}>|\WP_Error
	 */
	public static function fetch_models( string $id ) {
		$key = Providers::key( $id );
		switch ( $id ) {
			case 'anthropic':
				$url     = 'https://api.anthropic.com/v1/models?limit=1000';
				$headers = array(
					'x-api-key'         => $key,
					'anthropic-version' => Anthropic_Provider::API_VERSION,
				);
				break;
			case 'openai':
				$url     = 'https://api.openai.com/v1/models';
				$headers = array( 'authorization' => 'Bearer ' . $key );
				break;
			case 'google':
				$url     = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000';
				$headers = array( 'x-goog-api-key' => $key );
				break;
			default:
				$profile = Providers::profile( $id );
				if ( 'azure' === $profile['preset'] ) {
					return new \WP_Error( 'not_supported', __( 'Azure OpenAI lists deployments in the Azure portal, not through this API. Type the deployment name.', 'sigma' ), array( 'status' => 400 ) );
				}
				if ( '' === $profile['base_url'] ) {
					return Providers::invalid( 'base_url', __( 'Fill in the base URL first.', 'sigma' ) );
				}
				$url     = untrailingslashit( $profile['base_url'] ) . '/models';
				$headers = '' !== $key ? array( 'authorization' => 'Bearer ' . $key ) : array();
		}
		if ( '' === $key && Providers::needs_key( $id ) ) {
			return Providers::invalid( 'key', __( 'No API key is set for this provider.', 'sigma' ) );
		}
		$limited = self::limited( $id );
		if ( $limited ) {
			return $limited;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0, // Never replay the key to another host.
				'headers'     => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'provider_unreachable', self::explain( 'http_error' ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return new \WP_Error(
				'provider_error',
				self::explain( 'status_' . $code ),
				array(
					'status' => 502,
					'reason' => 'status_' . $code,
				)
			);
		}
		$out = array();
		if ( 'google' === $id ) {
			foreach ( (array) ( $data['models'] ?? array() ) as $m ) {
				if ( is_array( $m ) && in_array( 'generateContent', (array) ( $m['supportedGenerationMethods'] ?? array() ), true ) ) {
					$out[] = self::model_row( (string) preg_replace( '#^models/#', '', (string) ( $m['name'] ?? '' ) ), (string) ( $m['displayName'] ?? '' ), (int) ( $m['inputTokenLimit'] ?? 0 ) );
				}
			}
		} else {
			foreach ( (array) ( $data['data'] ?? array() ) as $m ) {
				if ( is_array( $m ) ) {
					$row = self::model_row( (string) ( $m['id'] ?? '' ), (string) ( $m['display_name'] ?? $m['name'] ?? '' ), (int) ( $m['context_length'] ?? 0 ) );
					// OpenRouter: the lowest reasoning effort the model accepts, sent with each request (see OpenAI_Provider).
					if ( $row && 'openrouter' === Providers::preset_of( $id ) && '' !== OpenAI_Provider::openrouter_effort( $m ) ) {
						$row['reasoning'] = OpenAI_Provider::openrouter_effort( $m );
					}
					$out[] = $row;
				}
			}
		}
		return array_values( array_filter( $out ) );
	}

	/**
	 * One cleaned model row, or null for an id Settings would refuse.
	 *
	 * @param string $id      Id.
	 * @param string $label   Label.
	 * @param int    $context Context window.
	 * @return array{id: string, label: string, context: int}|null
	 */
	private static function model_row( string $id, string $label, int $context ): ?array {
		if ( ! preg_match( Providers::MODEL_PATTERN, $id ) ) {
			return null;
		}
		$label = trim( wp_strip_all_tags( $label ) );
		return array(
			'id'      => $id,
			'label'   => '' !== $label ? mb_substr( $label, 0, 100 ) : $id,
			'context' => max( 0, $context ),
		);
	}

	/**
	 * A test result.
	 *
	 * @param bool   $ok         Worked.
	 * @param string $code       Short code.
	 * @param string $message    For the admin.
	 * @param int    $latency_ms Round trip.
	 * @return array{ok: bool, code: string, message: string, latency_ms: int}
	 */
	private static function result( bool $ok, string $code, string $message, int $latency_ms ): array {
		return array(
			'ok'         => $ok,
			'code'       => $code,
			'message'    => $message,
			'latency_ms' => $latency_ms,
		);
	}

	/**
	 * A failure reason in words.
	 *
	 * @param string $reason A reason such as status_401, http_error or context_too_small.
	 */
	public static function explain( string $reason ): string {
		return match ( true ) {
			in_array( $reason, array( 'status_401', 'status_403' ), true ) => __( 'The provider refused the key.', 'sigma' ),
			'status_404' === $reason => __( 'The provider does not know this model or address. Check the base URL and the model.', 'sigma' ),
			'status_429' === $reason => __( 'The provider is rate limiting this key, or its quota is used up.', 'sigma' ),
			'context_too_small' === $reason => __( 'The model\'s context is too small: pick a model with a larger context, or lower context_budget with sigma/update-settings.', 'sigma' ),
			1 === preg_match( '/^status_3\d\d$/', $reason ) => __( 'The provider answered with a redirect. Sigma never follows one with your key; check the base URL.', 'sigma' ),
			'http_error' === $reason || str_starts_with( $reason, 'stream_' ) => __( 'The provider could not be reached from this server.', 'sigma' ),
			default => __( 'The provider answered with an error.', 'sigma' ),
		};
	}
}
