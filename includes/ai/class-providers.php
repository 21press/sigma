<?php
/**
 * The provider store (§21): every API key and connection detail in one place; the agent only points
 * at one provider. Ported from Flareo AI 1.1.1's store (its D8, D27 and D30).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\AI;

use TwentyOnePress\Sigma\Config;
use TwentyOnePress\Sigma\Connectors;
use TwentyOnePress\Sigma\Hooks;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One item per provider. The natives (anthropic, openai, google) have their own drivers; every
 * OpenAI-compatible service is a provider of its own (openrouter, mistral, xai, perplexity, azure,
 * ollama, lmstudio, and any number of `custom-<n>`), sharing the OpenAI-compatible driver.
 *
 * The agent's choice lives in Settings (`agent_provider`, `{native}_model`, `provider_models`). The
 * 0.2.5 fields (`provider`, `anthropic_key_enc` …) are kept as they were, so a downgrade still works
 * (§21.3); `provider` is only ever written with a value 0.2.5 knows.
 */
final class Providers {

	/** The store: `{ rev, items: { id: { key_enc, key_last4, [connection fields] } }, custom, next_custom, migrated, copied }`. */
	public const OPTION = 'sigma_providers';

	/** Each provider's last connection test, `{ id: { at, ok, code, fp } }` (not autoloaded). */
	public const TESTS_OPTION = 'sigma_provider_tests';

	/** The migration lock (§21.4): add_option() is atomic, so one request migrates. */
	public const LOCK = 'sigma_providers_lock';

	/** The model lists an admin loaded, `{ id: { at, models } }` (not autoloaded). */
	public const LIVE_OPTION = 'sigma_models_live';

	/** Plugin::VERSION_OPTION: the version the site ran before this request (for `migrated.from`). */
	private const VERSION_OPTION = 'delta_assistant_version';

	/** How long a migration lock holds, in seconds. */
	public const LOCK_TTL = 60;

	/** The store's shape version. */
	public const REV = 1;

	/** The providers with their own driver. */
	public const NATIVE = array( 'anthropic', 'openai', 'google' );

	/** The 0.2.5 providers whose keys live in Settings: copied into the store, never moved. */
	public const LEGACY = array( 'anthropic', 'openai' );

	/** The choices 0.2.5 understands in `provider`. */
	public const LEGACY_CHOICES = array( 'anthropic', 'openai', 'mock' );

	/**
	 * The OpenAI-compatible presets: label, fixed base URL ('' = the admin types it), whether a key is
	 * needed, and whether the stream may ask for usage (`stream_options`; some servers reject it).
	 */
	public const PRESETS = array(
		'openrouter' => array(
			'label'        => 'OpenRouter',
			'base_url'     => 'https://openrouter.ai/api/v1',
			'needs_key'    => true,
			'stream_usage' => true,
		),
		'mistral'    => array(
			'label'        => 'Mistral',
			'base_url'     => 'https://api.mistral.ai/v1',
			'needs_key'    => true,
			'stream_usage' => false,
		),
		'xai'        => array(
			'label'        => 'xAI',
			'base_url'     => 'https://api.x.ai/v1',
			'needs_key'    => true,
			'stream_usage' => true,
		),
		'perplexity' => array(
			'label'        => 'Perplexity',
			'base_url'     => 'https://api.perplexity.ai',
			'needs_key'    => true,
			'stream_usage' => false,
		),
		'azure'      => array(
			'label'        => 'Azure OpenAI',
			'base_url'     => '',
			'needs_key'    => true,
			'stream_usage' => true,
		),
		'ollama'     => array(
			'label'        => 'Ollama (this server)',
			'base_url'     => 'http://localhost:11434/v1',
			'needs_key'    => false,
			'stream_usage' => false,
		),
		'lmstudio'   => array(
			'label'        => 'LM Studio (this server)',
			'base_url'     => 'http://localhost:1234/v1',
			'needs_key'    => false,
			'stream_usage' => false,
		),
	);

	/** A custom provider's driver settings (it may run without a key; its stream asks for no usage). */
	public const CUSTOM = array(
		'label'        => 'Custom',
		'base_url'     => '',
		'needs_key'    => false,
		'stream_usage' => false,
	);

	/** The natives' names. */
	public const NATIVE_LABELS = array(
		'anthropic' => 'Anthropic',
		'openai'    => 'OpenAI',
		'google'    => 'Google Gemini',
	);

	/** An OpenAI-compatible provider's own fields, besides its key. */
	public const FIELDS = array( 'base_url', 'api_version', 'deployment', 'test_model', 'name' );

	/** The wp-config constants (SIGMA_*; the old DELTA_ASSISTANT_* names work for the first two). */
	public const KEY_CONSTANTS = array(
		'anthropic'  => 'ANTHROPIC_KEY',
		'openai'     => 'OPENAI_KEY',
		'google'     => 'GOOGLE_KEY',
		'openrouter' => 'OPENROUTER_KEY',
		'mistral'    => 'MISTRAL_KEY',
		'xai'        => 'XAI_KEY',
		'perplexity' => 'PERPLEXITY_KEY',
		'azure'      => 'AZURE_KEY',
	);

	/** A constant key whose address the admin types goes only to the host this constant names. */
	public const HOST_PINS = array( 'azure' => 'AZURE_HOST' );

	/** The longest name of a custom provider. */
	public const NAME_MAX = 60;

	/** The most custom providers a site may add. */
	public const CUSTOM_MAX = 50;

	/** A custom provider's id. */
	public const CUSTOM_PATTERN = '/^custom-[1-9]\d{0,5}$/';

	/** A model, deployment or test model name. */
	public const MODEL_PATTERN = '/^[A-Za-z0-9._:\/\-@]{1,150}$/';

	/**
	 * Request memo of the store.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $memo = null;

	/**
	 * The store, or null before the migration wrote it.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function store(): ?array {
		if ( null === self::$memo ) {
			$stored = get_option( self::OPTION, null );
			if ( ! is_array( $stored ) || ! is_array( $stored['items'] ?? null ) ) {
				return null;
			}
			self::$memo = $stored;
		}
		return self::$memo;
	}

	/**
	 * Forget the request memo (after a write, and between tests).
	 */
	public static function flush(): void {
		self::$memo = null;
	}

	/**
	 * When and from which version the store was made: `{ from, at }`, or null before the migration.
	 * `from` is '' on a fresh install (nothing to carry over), so the "moved" notice shows only on
	 * upgraded sites.
	 *
	 * @return array{from: string, at: int}|null
	 */
	public static function migrated(): ?array {
		$store = self::store();
		if ( null === $store ) {
			return null;
		}
		return array(
			'from' => (string) ( $store['migrated']['from'] ?? '' ),
			'at'   => (int) ( $store['migrated']['at'] ?? 0 ),
		);
	}

	/* ------------------------------------------------------------------- ids */

	/**
	 * Every provider id, in the order the screens list them: the natives, the presets, then the
	 * custom ones in the order they were added.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_merge( self::NATIVE, array_keys( self::PRESETS ), self::custom_ids() );
	}

	/**
	 * The custom providers, in the order they were added.
	 *
	 * @return list<string>
	 */
	public static function custom_ids(): array {
		$ids = (array) ( self::store()['custom'] ?? array() );
		return array_values( array_filter( array_map( 'strval', $ids ), static fn( string $id ): bool => 1 === preg_match( self::CUSTOM_PATTERN, $id ) ) );
	}

	/**
	 * Whether an id is a provider of this site.
	 *
	 * @param string $id Id.
	 */
	public static function exists( string $id ): bool {
		return in_array( $id, self::ids(), true );
	}

	/**
	 * Whether a provider runs on the OpenAI-compatible driver (a preset or a custom one).
	 *
	 * @param string $id Id.
	 */
	public static function is_compat( string $id ): bool {
		return isset( self::PRESETS[ $id ] ) || in_array( $id, self::custom_ids(), true );
	}

	/**
	 * The preset a provider follows ('custom' for a custom one), or ''.
	 *
	 * @param string $id Id.
	 */
	public static function preset_of( string $id ): string {
		if ( isset( self::PRESETS[ $id ] ) ) {
			return $id;
		}
		return in_array( $id, self::custom_ids(), true ) ? 'custom' : '';
	}

	/**
	 * The preset's driver settings (label, base_url, needs_key, stream_usage).
	 *
	 * @param string $id Id.
	 * @return array{label: string, base_url: string, needs_key: bool, stream_usage: bool}
	 */
	public static function preset( string $id ): array {
		$preset = self::preset_of( $id );
		return 'custom' === $preset || '' === $preset ? self::CUSTOM : self::PRESETS[ $preset ];
	}

	/**
	 * The kind of provider: native, preset or custom.
	 *
	 * @param string $id Id.
	 */
	public static function kind( string $id ): string {
		return in_array( $id, self::NATIVE, true ) ? 'native' : ( 'custom' === self::preset_of( $id ) ? 'custom' : 'preset' );
	}

	/**
	 * Whether the admin may change the base URL: Azure (its resource), local servers (their port) and custom.
	 *
	 * @param string $id Id.
	 */
	public static function base_url_editable( string $id ): bool {
		return in_array( self::preset_of( $id ), array( 'azure', 'ollama', 'lmstudio', 'custom' ), true );
	}

	/**
	 * A provider's name: the native's, the preset's, or the admin's for a custom one.
	 *
	 * @param string $id Id.
	 */
	public static function label( string $id ): string {
		if ( isset( self::NATIVE_LABELS[ $id ] ) ) {
			return self::NATIVE_LABELS[ $id ];
		}
		if ( 'mock' === $id ) {
			return __( 'Test provider', 'sigma' );
		}
		if ( 'custom' === self::preset_of( $id ) ) {
			$name = self::item( $id )['name'];
			return '' !== $name ? $name : $id;
		}
		return (string) ( self::PRESETS[ $id ]['label'] ?? $id );
	}

	/**
	 * Whether a provider needs a key (Ollama, LM Studio and custom servers may run without one).
	 *
	 * @param string $id Id.
	 */
	public static function needs_key( string $id ): bool {
		if ( in_array( $id, self::NATIVE, true ) ) {
			return true;
		}
		return self::preset( $id )['needs_key'];
	}

	/* ------------------------------------------------------------------ items */

	/**
	 * One item, with every field present ('' when unset).
	 *
	 * @param string $id Provider id.
	 * @return array<string, string>
	 */
	public static function item( string $id ): array {
		$empty = array(
			'key_enc'   => '',
			'key_last4' => '',
		);
		if ( self::is_compat( $id ) ) {
			$empty += array_fill_keys( self::FIELDS, '' );
		}
		$store  = self::store() ?? self::base_store();
		$stored = (array) ( $store['items'][ $id ] ?? array() );
		return array_map( 'strval', array_intersect_key( $stored, $empty ) + $empty );
	}

	/**
	 * An OpenAI-compatible provider's connection as the driver takes it: the preset, its base URL (the
	 * preset's fixed one, or the saved one), Azure's fields, the test model and the name.
	 *
	 * @param string $id Id.
	 * @return array{preset: string, base_url: string, api_version: string, deployment: string, test_model: string, name: string, needs_key: bool, stream_usage: bool}
	 */
	public static function profile( string $id ): array {
		$item   = self::item( $id );
		$preset = self::preset( $id );
		$base   = self::base_url_editable( $id ) && '' !== $item['base_url'] ? $item['base_url'] : $preset['base_url'];
		return array(
			'preset'       => self::preset_of( $id ),
			'base_url'     => $base,
			'api_version'  => $item['api_version'],
			'deployment'   => $item['deployment'],
			'test_model'   => $item['test_model'],
			'name'         => $item['name'],
			'needs_key'    => $preset['needs_key'],
			'stream_usage' => $preset['stream_usage'],
		);
	}

	/**
	 * The host a provider's key goes to (lowercase; '' for a native, whose host is fixed in its driver).
	 *
	 * @param string $id Id.
	 */
	public static function host( string $id ): string {
		return self::is_compat( $id ) ? self::url_host( self::profile( $id )['base_url'] ) : '';
	}

	/**
	 * The host of a URL, lowercased ('' when it has none). Pure.
	 *
	 * @param string $url URL.
	 */
	public static function url_host( string $url ): string {
		$host = wp_parse_url( trim( $url ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Write items (only the fields an item has). The store is never autoloaded: only a request that
	 * calls a provider, or an admin screen, reads it.
	 *
	 * @param array<string, array<string, string>> $items Items by id, partial.
	 */
	public static function write( array $items ): void {
		$store = self::store() ?? self::base_store();
		foreach ( $items as $id => $fields ) {
			$id = (string) $id;
			if ( ! self::exists( $id ) ) {
				continue;
			}
			$store['items'][ $id ] = array_intersect_key( array_map( 'strval', $fields ), self::item( $id ) ) + self::item( $id );
		}
		self::put( $store );
	}

	/**
	 * Save the whole store.
	 *
	 * @param array<string, mixed> $store Store.
	 */
	private static function put( array $store ): void {
		update_option( self::OPTION, $store, false );
		self::flush();
	}

	/**
	 * The store as the migration writes it: the 0.2.5 keys copied byte for byte from Settings. Every
	 * first write uses it, so a key saved while another request still holds the migration lock never
	 * drops the copied ones.
	 *
	 * @param array<string, mixed>|null $settings The stored delta_assistant_settings (null: read them).
	 * @return array<string, mixed>
	 */
	private static function base_store( ?array $settings = null ): array {
		if ( null === $settings ) {
			$stored   = get_option( Settings::OPTION, array() );
			$settings = is_array( $stored ) ? $stored : array();
		}
		$items  = array();
		$copied = array();
		foreach ( self::LEGACY as $id ) {
			$items[ $id ]  = array(
				'key_enc'   => (string) ( $settings[ $id . '_key_enc' ] ?? '' ),
				'key_last4' => (string) ( $settings[ $id . '_key_last4' ] ?? '' ),
			);
			$copied[ $id ] = md5( $items[ $id ]['key_enc'] );
		}
		return array(
			'rev'         => self::REV,
			'items'       => $items,
			'custom'      => array(),
			'next_custom' => 1,
			'copied'      => $copied,
		);
	}

	/* -------------------------------------------------------------- migration */

	/**
	 * §21.4, once: copy the 0.2.5 keys into the store (ciphertext as is: same key derivation, so a
	 * migration bug can't lose a key) and point the agent at the 0.2.5 provider. Nothing in the 0.2.5
	 * fields changes, so a downgrade keeps working. Cheap after the first run: one autoloaded read.
	 *
	 * A second run (after a downgrade, 0.2.5's own save drops `choice_rev`) takes the 0.2.5 choice
	 * again and copies a key that 0.2.5 changed meanwhile; keys added since stay.
	 *
	 * @return bool Whether this request migrated.
	 */
	public static function maybe_migrate(): bool {
		$settings = get_option( Settings::OPTION, null );
		if ( ! is_array( $settings ) || (int) ( $settings['choice_rev'] ?? 0 ) >= 1 ) {
			// Done, or a fresh site: nothing to carry over. Its first settings save sets choice_rev, and
			// its first key write starts the store (base_store()).
			return false;
		}
		if ( ! self::lock() ) {
			return false; // Another request is migrating; until it is done every read falls back to the 0.2.5 fields.
		}
		try {
			// Read again under the lock: a request that read before another one migrated and released the
			// lock must not migrate a second time with its stale copy (it would undo a newer choice).
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( Settings::OPTION, 'options' );
			wp_cache_delete( self::OPTION, 'options' );
			Settings::flush();
			self::flush();
			$settings = get_option( Settings::OPTION, null );
			if ( ! is_array( $settings ) || (int) ( $settings['choice_rev'] ?? 0 ) >= 1 ) {
				return false;
			}
			$store = self::recopy( self::store() ?? self::base_store( $settings ), $settings );
			if ( ! isset( $store['migrated'] ) ) {
				// Also when a key saved while the lock was held started the store: the notice still shows.
				$from              = (string) get_option( self::VERSION_OPTION, '' );
				$store['migrated'] = array(
					'from' => '' !== $from ? $from : 'unknown',
					'at'   => time(),
				);
			}
			self::put( $store );
			$old                        = (string) ( $settings['provider'] ?? Settings::defaults()['provider'] );
			$settings['agent_provider'] = in_array( $old, self::LEGACY_CHOICES, true ) ? $old : Settings::defaults()['provider'];
			$settings['choice_rev']     = 1;
			update_option( Settings::OPTION, $settings, true );
			Settings::flush();
			/**
			 * Fires after the provider store migration ran (§21.4).
			 *
			 * @param array{from: string, at: int}|null $migrated What the store says.
			 */
			do_action( 'sigma_providers_migrated', self::migrated() );
		} finally {
			self::unlock();
		}
		return true;
	}

	/**
	 * Take the migration lock: one row in the options table, inserted with INSERT IGNORE, so exactly one
	 * of many parallel requests gets it. (add_option() is no lock: it checks, then upserts, so two
	 * requests can both "add".) A lock older than LOCK_TTL (a request that died) is taken over.
	 */
	public static function lock(): bool {
		global $wpdb;
		$now = time();
		$won = (int) $wpdb->query( self::lock_sql( $wpdb->options, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- An atomic lock (the options API has none); prepared in lock_sql().
		if ( 1 !== $won ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only a stale lock is removed, by its own value.
			$stale = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", self::LOCK, $now - self::LOCK_TTL ) );
			if ( 1 === $stale ) {
				$won = (int) $wpdb->query( self::lock_sql( $wpdb->options, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- See above.
			}
		}
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $won;
	}

	/**
	 * The lock's INSERT IGNORE (one affected row for the one request that gets it). Public for the
	 * parallel test, which runs it against a copy of the options table.
	 *
	 * @param string $table Options table.
	 * @param int    $now   Unix time.
	 */
	public static function lock_sql( string $table, int $now ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The options table name.
		return (string) $wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, (string) $now );
	}

	/**
	 * Let the migration lock go.
	 */
	private static function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row lock() inserted.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		wp_cache_delete( self::LOCK, 'options' );
	}

	/**
	 * After a downgrade: copy a 0.2.5 key that 0.2.5 changed since the first copy.
	 *
	 * @param array<string, mixed> $store    Store.
	 * @param array<string, mixed> $settings Stored settings.
	 * @return array<string, mixed> The store, with the changed keys copied.
	 */
	private static function recopy( array $store, array $settings ): array {
		foreach ( self::LEGACY as $id ) {
			$enc = (string) ( $settings[ $id . '_key_enc' ] ?? '' );
			if ( md5( $enc ) === (string) ( $store['copied'][ $id ] ?? '' ) ) {
				continue;
			}
			$store['items'][ $id ]  = array(
				'key_enc'   => $enc,
				'key_last4' => (string) ( $settings[ $id . '_key_last4' ] ?? '' ),
			);
			$store['copied'][ $id ] = md5( $enc );
		}
		return $store;
	}

	/**
	 * Encrypt every stored key again under the current key (Settings::rekey(), the 0.1.7 migration).
	 * Keys that can't be read stay as they are and keep showing "unreadable".
	 */
	public static function rekey(): void {
		$store = self::store();
		if ( null === $store ) {
			return;
		}
		$changed  = false;
		$settings = get_option( Settings::OPTION, array() );
		foreach ( self::LEGACY as $id ) {
			// Settings::rekey() re-encrypted the 0.2.5 field: it is the same key, not a change made by 0.2.5,
			// so recopy() must not take it over a key replaced in 0.3.x.
			$enc = is_array( $settings ) ? (string) ( $settings[ $id . '_key_enc' ] ?? '' ) : '';
			if ( isset( $store['copied'][ $id ] ) && md5( $enc ) !== $store['copied'][ $id ] ) {
				$store['copied'][ $id ] = md5( $enc );
				$changed                = true;
			}
		}
		foreach ( (array) $store['items'] as $id => $item ) {
			$plain = empty( $item['key_enc'] ) ? '' : Settings::decrypt( (string) $item['key_enc'] );
			if ( '' !== $plain ) {
				$store['items'][ $id ]['key_enc'] = Settings::encrypt( $plain );
				$changed                          = true;
			}
		}
		if ( $changed ) {
			self::put( $store );
		}
	}

	/* ------------------------------------------------------------------- keys */

	/**
	 * A provider key from wp-config.php, or ''. A key whose address the admin types (Azure) goes only
	 * to the host its *_HOST constant names when that is defined; without it the key is used and the
	 * admin is warned (status()).
	 *
	 * @param string $id Provider id.
	 */
	public static function key_constant( string $id ): string {
		$constant = self::KEY_CONSTANTS[ $id ] ?? '';
		if ( '' === $constant || '' === Config::string( $constant ) ) {
			return '';
		}
		$pin = self::HOST_PINS[ $id ] ?? '';
		if ( '' !== $pin && ! self::constant_key_applies( self::host( $id ), Config::has( $pin ) ? Config::string( $pin ) : null ) ) {
			return '';
		}
		return Config::string( $constant );
	}

	/**
	 * Whether a pinned constant key may go to a host: always when no pin is defined (the admin is
	 * warned), else only to that host. Pure.
	 *
	 * @param string      $host        The saved base URL's host (lowercase).
	 * @param string|null $pinned_host The *_HOST constant, or null when it is not defined.
	 */
	public static function constant_key_applies( string $host, ?string $pinned_host ): bool {
		return null === $pinned_host || ( '' !== $host && strtolower( trim( $pinned_host ) ) === $host );
	}

	/**
	 * The stored encrypted key of a provider ('' when none).
	 *
	 * @param string $id Provider id.
	 */
	public static function stored_key( string $id ): string {
		return self::item( $id )['key_enc'];
	}

	/**
	 * The API key of a provider (§21.3): the wp-config constant, else the stored encrypted key, else
	 * WordPress Connectors (natives, only while nothing is stored), then the `sigma_api_key` filter.
	 *
	 * @param string $id Provider id.
	 */
	public static function key( string $id ): string {
		$key = self::key_constant( $id );
		$enc = '' === $key ? self::stored_key( $id ) : '';
		if ( '' === $key ) {
			$key = Settings::decrypt( $enc );
		}
		if ( '' === $key && '' === $enc ) {
			$key = Connectors::key( $id );
		}
		/**
		 * Filters the provider API key.
		 *
		 * @param string $key      Key, or ''.
		 * @param string $provider Provider id (anthropic, openai, google, openrouter, …, custom-<n>).
		 */
		return (string) Hooks::filter( 'api_key', $key, $id );
	}

	/**
	 * What the admin screens may know about a key: set, where from, the last 4 characters.
	 * Sources: constant, settings, connectors, filter, unreadable, none.
	 *
	 * @param string $id Provider id.
	 * @return array{set: bool, source: string, last4: string, host?: string, host_pinned?: bool}
	 */
	public static function status( string $id ): array {
		$constant = self::key_constant( $id );
		if ( '' !== $constant ) {
			$status = array(
				'set'    => true,
				'source' => 'constant',
				'last4'  => substr( $constant, -4 ),
			);
			$pin    = self::HOST_PINS[ $id ] ?? '';
			if ( '' !== $pin ) {
				$status['host']        = self::host( $id );
				$status['host_pinned'] = Config::has( $pin );
			}
			return $status;
		}
		$item = self::item( $id );
		if ( '' !== $item['key_enc'] && '' === Settings::decrypt( $item['key_enc'] ) ) {
			// Stored but not readable (the site's keys changed): never treated as set (§10b).
			return array(
				'set'    => false,
				'source' => 'unreadable',
				'last4'  => $item['key_last4'],
			);
		}
		if ( '' !== $item['key_enc'] ) {
			return array(
				'set'    => true,
				'source' => 'settings',
				'last4'  => $item['key_last4'],
			);
		}
		$shared = Connectors::key( $id );
		if ( '' !== $shared ) {
			return array(
				'set'    => true,
				'source' => 'connectors',
				'last4'  => substr( $shared, -4 ),
			);
		}
		$filtered = (string) Hooks::filter( 'api_key', '', $id );
		if ( '' !== $filtered ) {
			return array(
				'set'    => true,
				'source' => 'filter',
				'last4'  => substr( $filtered, -4 ),
			);
		}
		return array(
			'set'    => false,
			'source' => 'none',
			'last4'  => '',
		);
	}

	/**
	 * A key, encrypted, with its last 4 characters ('' when none).
	 *
	 * @param string $key Key.
	 * @return array{0: string, 1: string}|\WP_Error
	 */
	public static function encrypt_key( string $key ) {
		$key = trim( $key );
		if ( '' === $key ) {
			return array( '', '' );
		}
		if ( ! preg_match( '/^[\x21-\x7e]{8,300}$/', $key ) ) {
			return self::invalid( 'key', __( 'That does not look like an API key.', 'sigma' ) );
		}
		return array( Settings::encrypt( $key ), substr( $key, -4 ) );
	}

	/**
	 * Save a provider's key ('' removes the stored one, with remove_key()'s rules).
	 *
	 * @param string $id  Provider id.
	 * @param string $key Key.
	 * @return true|\WP_Error
	 */
	public static function set_key( string $id, string $key ) {
		if ( ! self::exists( $id ) ) {
			return self::unknown();
		}
		if ( '' === trim( $key ) ) {
			$removed = self::remove_key( $id );
			return is_wp_error( $removed ) ? $removed : true;
		}
		$enc = self::encrypt_key( $key );
		if ( is_wp_error( $enc ) ) {
			return $enc;
		}
		self::write(
			array(
				$id => array(
					'key_enc'   => $enc[0],
					'key_last4' => $enc[1],
				),
			)
		);
		return true;
	}

	/**
	 * Remove a provider's stored key: blocked (409 provider_in_use) while the agent uses it. A key from
	 * wp-config.php, Connectors or the filter isn't stored here, so there is nothing to remove.
	 *
	 * @param string $id Provider id.
	 * @return array{removed: bool}|\WP_Error
	 */
	public static function remove_key( string $id ) {
		if ( ! self::exists( $id ) ) {
			return self::unknown();
		}
		if ( '' === self::stored_key( $id ) ) {
			return array( 'removed' => false );
		}
		$in_use = self::in_use( $id );
		if ( $in_use ) {
			return $in_use;
		}
		self::write(
			array(
				$id => array(
					'key_enc'   => '',
					'key_last4' => '',
				),
			)
		);
		return array( 'removed' => true );
	}

	/* ------------------------------------------------------------- readiness */

	/**
	 * Whether a provider is set up, without a model (the model is the agent's choice): what the
	 * Connection card offers. OpenAI-compatible: the address, Azure's deployment and API version, and
	 * a key unless the service needs none. A keyless preset counts once something was saved for it.
	 *
	 * @param string $id Provider id.
	 */
	public static function configured( string $id ): bool {
		if ( 'mock' === $id ) {
			return Settings::provider_allowed( 'mock' );
		}
		if ( ! self::exists( $id ) ) {
			return false;
		}
		if ( ! self::is_compat( $id ) ) {
			return '' !== self::key( $id );
		}
		$profile = self::profile( $id );
		if ( '' === $profile['base_url'] ) {
			return false;
		}
		if ( 'azure' === $profile['preset'] && ( '' === $profile['deployment'] || '' === $profile['api_version'] ) ) {
			return false;
		}
		if ( $profile['needs_key'] ) {
			return '' !== self::key( $id );
		}
		return 'custom' === $profile['preset'] || isset( ( self::store() ?? array() )['items'][ $id ] );
	}

	/**
	 * Whether a provider can be called now.
	 *
	 * @param string $id Provider id.
	 */
	public static function ready( string $id ): bool {
		return self::configured( $id );
	}

	/* ------------------------------------------------------------------ agent */

	/**
	 * What the agent chose, ready or not. Until the migration set `choice_rev`, the 0.2.5 field.
	 *
	 * @return array{provider: string, model: string}
	 */
	public static function choice(): array {
		if ( (int) Settings::get( 'choice_rev' ) >= 1 ) {
			$id = (string) Settings::get( 'agent_provider' );
		} else {
			$id = (string) Settings::get( 'provider' );
			if ( ! is_array( get_option( Settings::OPTION, null ) ) && ! self::configured( $id ) ) {
				$id = ''; // A fresh site: no provider until one is set up (the empty state), unless a constant, Connectors or the filter gives the default one a key.
			}
		}
		return array(
			'provider' => $id,
			'model'    => Settings::model( $id ),
		);
	}

	/**
	 * Why the agent's provider can't answer, or '': no_provider (none chosen, removed, or a compatible
	 * one without a model), provider_not_allowed (the test provider off a local site), no_key.
	 */
	public static function agent_problem(): string {
		$choice = self::choice();
		$id     = $choice['provider'];
		if ( 'mock' === $id ) {
			return Settings::provider_allowed( 'mock' ) ? '' : 'provider_not_allowed';
		}
		if ( '' === $id || ! self::exists( $id ) || ! self::has_driver( $id ) ) {
			return 'no_provider';
		}
		if ( self::configured( $id ) ) {
			if ( self::is_compat( $id ) && 'azure' !== self::preset_of( $id ) && '' === $choice['model'] ) {
				return 'no_provider'; // An OpenAI-compatible provider has no default model: the agent must pick one.
			}
			return '';
		}
		return self::needs_key( $id ) && '' === self::key( $id ) && ( ! self::is_compat( $id ) || '' !== self::profile( $id )['base_url'] ) ? 'no_key' : 'no_provider';
	}

	/**
	 * Whether Sigma has a driver for a provider. Until the Google and OpenAI-compatible drivers land
	 * (PR 2), only Anthropic and OpenAI: another id must never reach client()'s Anthropic default.
	 *
	 * @param string $id Provider id.
	 */
	public static function has_driver( string $id ): bool {
		return in_array( $id, self::LEGACY, true );
	}

	/**
	 * The agent's provider, model and driver (§21.5), or `no_provider`.
	 *
	 * @return array{id: string, model: string, client: Provider}|\WP_Error
	 */
	public static function for_agent() {
		$problem = self::agent_problem();
		if ( '' !== $problem ) {
			return new \WP_Error(
				'no_provider',
				'no_key' === $problem ? __( 'The AI provider has no API key. Add it in Settings → API Providers.', 'sigma' ) : __( 'Choose a provider in Settings → API Providers.', 'sigma' ),
				array(
					'status' => 409,
					'reason' => $problem,
				)
			);
		}
		$choice = self::choice();
		return array(
			'id'     => $choice['provider'],
			'model'  => $choice['model'],
			'client' => self::client( $choice['provider'] ),
		);
	}

	/**
	 * The driver for a provider, with its key. The `sigma_provider` filter can plug in another one.
	 *
	 * @param string $id Provider id (or mock).
	 */
	public static function client( string $id ): Provider {
		/**
		 * Filters the provider (a site can plug in its own).
		 *
		 * @param Provider|null $provider Null for the built-in one.
		 * @param string        $id       Provider id.
		 */
		$custom = Hooks::filter( 'provider', null, $id );
		if ( $custom instanceof Provider ) {
			return $custom;
		}
		if ( self::is_compat( $id ) ) {
			return OpenAI_Provider::compatible( $id, self::profile( $id ), self::key( $id ) );
		}
		return match ( $id ) {
			'mock'   => new Mock_Provider(),
			'openai' => new OpenAI_Provider( self::key( 'openai' ) ),
			'google' => new Google_Provider( self::key( 'google' ) ),
			default  => new Anthropic_Provider( self::key( 'anthropic' ) ),
		};
	}

	/**
	 * "Used by" (§21.5): the agent, when it points at this provider. On means AI answers are on.
	 *
	 * @param string $id Provider id.
	 * @return list<array{feature: string, use: string, model: string, on: bool}>
	 */
	public static function used_by( string $id ): array {
		$choice = self::choice();
		if ( '' === $id || $choice['provider'] !== $id ) {
			return array();
		}
		return array(
			array(
				'feature' => 'agent',
				'use'     => 'answers',
				'model'   => $choice['model'],
				'on'      => (bool) Settings::get( 'ai_enabled' ),
			),
		);
	}

	/**
	 * The 409 while the agent uses a provider, or null.
	 *
	 * @param string $id Provider id.
	 */
	public static function in_use( string $id ): ?\WP_Error {
		$users = self::used_by( $id );
		if ( ! $users ) {
			return null;
		}
		return new \WP_Error(
			'provider_in_use',
			__( 'The AI agent uses this provider. Choose another provider in AI agent → Connection first.', 'sigma' ),
			array(
				'status'  => 409,
				'used_by' => $users,
			)
		);
	}

	/**
	 * What the corpus's exact token count depends on (Corpus::count_exact()): the agent's provider,
	 * and the Anthropic model and key when it is Anthropic. Never the key itself: a hash.
	 */
	public static function corpus_watch(): string {
		$choice = self::choice();
		if ( 'anthropic' !== $choice['provider'] ) {
			return $choice['provider'];
		}
		return 'anthropic|' . $choice['model'] . '|' . md5( self::key( 'anthropic' ) );
	}

	/* -------------------------------------------------------------- errors */

	/**
	 * 404 unknown_provider.
	 */
	public static function unknown(): \WP_Error {
		return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'sigma' ), array( 'status' => 404 ) );
	}

	/**
	 * A 400 with the field named.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	public static function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'invalid_setting',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
