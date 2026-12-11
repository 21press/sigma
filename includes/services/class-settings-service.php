<?php
/**
 * Settings, one service for the admin REST and the abilities (§20.2).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\Admin\Remy_Icon;
use TwentyOnePress\Sigma\AI\Answerer;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Conversations\Repository;
use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Knowledge\Knowledge_Base;
use TwentyOnePress\Sigma\Mail\Transport;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Security\Cloudflare;
use TwentyOnePress\Sigma\Security\Turnstile;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Team\Avatar_Status;
use TwentyOnePress\Sigma\Team\Avatars;
use TwentyOnePress\Sigma\Team\Team;
use TwentyOnePress\Sigma\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Reading and saving settings, with the side effects a save has (corpus, team caps, avatars).
 */
final class Settings_Service {

	/**
	 * Settings whose change needs a corpus rebuild (instructions are in the counted prefix, §7.7). The
	 * agent's provider, its Anthropic model and key are watched through Providers::corpus_watch() (§21.5).
	 */
	private const CORPUS_WATCH = array( 'sources', 'instructions' );

	/**
	 * What Settings shows: the settings (no keys), usage, and what the screen needs.
	 *
	 * @return array<string, mixed>
	 */
	public static function admin_payload(): array {
		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ), true ) || ! Settings::source_allowed( $type->name ) ) {
				continue; // §10b: only types visitors can view may be knowledge sources.
			}
			$counts  = wp_count_posts( $type->name );
			$types[] = array(
				'name'      => $type->name,
				'label'     => $type->labels->name,
				'published' => (int) ( $counts->publish ?? 0 ),
			);
		}
		return array(
			'settings'             => Settings::to_public(),
			'post_types'           => $types,
			'usage'                => Usage::summary(),
			'corpus'               => Corpus::status(),
			'cloudflare'           => Cloudflare::status(),
			'team'                 => array_map( array( Team::class, 'describe' ), Team::ids() ),
			'bot_avatar'           => self::bot_avatar(),
			'remy_icons'           => Remy_Icon::choices(),
			// §7.6: the knowledge base is always a source; Settings shows it checked and disabled.
			'knowledge'            => Knowledge_Service::counts(),
			// §7.7: the editable default (placeholders unfilled) and the protected rules, read-only.
			'instructions_default' => Settings::default_instructions(),
			'system_rules'         => Answerer::system_rules( 'whole' ),
			'instructions_max'     => Settings::INSTRUCTIONS_MAX,
			'mail'                 => Transport::status() + array( 'failed_handoffs' => ( new Repository() )->count_email_failed() ),
			'ai_status'            => Answerer::unavailable_reason(),
			'killed'               => Plugin::killed(),
			// §20.2: Settings → Advanced → Agent access.
			'abilities'            => Abilities::status(),
		);
	}

	/**
	 * Save a partial update, the way Settings does: same validation, same side effects.
	 *
	 * @param array<string, mixed> $input Fields to change (secrets included, for the admin screen).
	 * @return array{changed: list<string>}|\WP_Error
	 */
	public static function save( array $input ) {
		$before = Settings::all();
		$watch  = self::corpus_watch( $before );
		// Switching Turnstile on needs the saved keys to have passed "Test keys", unchanged (§10b).
		$enabling = filter_var( $input['turnstile_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN ) && ! Settings::get( 'turnstile_enabled' );
		$rekeying = ( array_key_exists( 'turnstile_site_key', $input ) && (string) Settings::get( 'turnstile_site_key' ) !== (string) $input['turnstile_site_key'] ) || ( isset( $input['turnstile_secret'] ) && '' !== (string) $input['turnstile_secret'] );
		if ( $enabling && ( $rekeying || ! Turnstile::tested( (string) Settings::get( 'turnstile_site_key' ), Settings::turnstile_secret() ) ) ) {
			return new \WP_Error(
				'invalid_setting',
				__( 'Save the Turnstile keys and test them first: "Test keys" must accept the secret before the protection can be switched on.', 'sigma' ),
				array(
					'status' => 400,
					'field'  => 'turnstile_enabled',
				)
			);
		}
		$updated = Settings::update( $input );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		// What the corpus or its exact token count depends on changed: rebuild and count again, in
		// WP-Cron right away (§10b: never inside the admin request).
		if ( self::corpus_watch( $updated ) !== $watch ) {
			Corpus::schedule_now();
		}
		if ( array_key_exists( 'team', $input ) ) {
			Team::sync_caps(); // Grant delta_assistant_reply to the team, remove it from everyone else.
			Avatars::refresh_team();
		} elseif ( array_key_exists( 'bot_avatar', $input ) ) {
			try {
				Avatars::refresh( Avatars::BOT ); // A new Remy image: copy it now (§8.6).
			} catch ( \Throwable $e ) {
				Avatars::refresh_soon(); // Try again in WP-Cron; the save itself stands.
			}
		}
		$changed = array();
		foreach ( $updated as $key => $value ) {
			if ( ( $before[ $key ] ?? null ) !== $value ) {
				$changed[] = (string) ( self::schema_secret_name( (string) $key ) ?? $key );
			}
		}
		foreach ( array( 'anthropic_key', 'openai_key' ) as $name ) {
			if ( isset( $input[ $name ] ) ) {
				$changed[] = $name; // §21.3: saved in the provider store, not in these settings.
			}
		}
		return array( 'changed' => array_values( array_unique( $changed ) ) );
	}

	/**
	 * What the corpus (and its exact token count) depends on, to compare before and after a save.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	public static function corpus_watch( array $settings ): array {
		return array_intersect_key( $settings, array_flip( self::CORPUS_WATCH ) ) + array( 'agent' => Providers::corpus_watch() );
	}

	/**
	 * An agent's partial update (sigma/update-settings): only writable, non-secret settings. Secrets
	 * go through set_secret(); `abilities_enabled` is never changed by an agent (§20.2).
	 *
	 * @param array<string, mixed> $input Fields to change.
	 * @return array{changed: list<string>, mail_warnings: list<string>}|\WP_Error
	 */
	public static function agent_update( array $input ) {
		if ( ! $input ) {
			return self::invalid( '', __( 'Give at least one setting to change.', 'sigma' ) );
		}
		$schema = Settings::schema();
		foreach ( array_keys( $input ) as $key ) {
			$refused = self::agent_refusal( (string) $key, $schema );
			if ( '' !== $refused ) {
				return self::invalid( (string) $key, $refused );
			}
		}
		$saved = self::save( $input );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return $saved + array( 'mail_warnings' => Settings::mail_warnings( Settings::all() ) );
	}

	/**
	 * Put sections or single settings back to their defaults. Secrets and `abilities_enabled` are
	 * never touched.
	 *
	 * @param string[] $sections Sections (see Settings::SECTIONS).
	 * @param string[] $keys     Settings.
	 * @return array{changed: list<string>, mail_warnings: list<string>}|\WP_Error
	 */
	public static function reset( array $sections, array $keys ) {
		$schema   = Settings::schema();
		$defaults = Settings::defaults();
		$patch    = array();
		foreach ( $keys as $key ) {
			$refused = self::agent_refusal( (string) $key, $schema );
			if ( '' !== $refused ) {
				return self::invalid( (string) $key, $refused );
			}
			$patch[ $key ] = $defaults[ $key ];
		}
		foreach ( $schema as $key => $field ) {
			if ( in_array( $field['section'], $sections, true ) && 'setting' === $field['kind'] && $field['writable'] ) {
				$patch[ $key ] = $defaults[ $key ];
			}
		}
		if ( ! $patch ) {
			return self::invalid( 'sections', __( 'Name at least one section or setting to reset.', 'sigma' ) );
		}
		return self::agent_update( $patch );
	}

	/**
	 * Set or clear one write-only secret. Fails when a wp-config.php constant controls it.
	 *
	 * @param string      $name  A key of Settings::SECRETS.
	 * @param string|null $value The new value; null with $clear.
	 * @param bool        $clear Remove the stored value.
	 * @return array{name: string, set: bool, source: string}|\WP_Error
	 */
	public static function set_secret( string $name, ?string $value, bool $clear ) {
		if ( ! isset( Settings::SECRETS[ $name ] ) ) {
			return self::invalid( 'name', __( 'Unknown secret.', 'sigma' ) );
		}
		if ( 'constant' === Settings::secret_status( $name )['source'] ) {
			return new \WP_Error(
				'secret_in_config',
				__( 'This secret is set in wp-config.php, so it can only be changed there.', 'sigma' ),
				array(
					'status' => 409,
					'field'  => $name,
				)
			);
		}
		if ( $clear ? null !== $value : null === $value ) {
			return self::invalid( 'value', __( 'Give either a value or clear: true.', 'sigma' ) );
		}
		if ( ! $clear && '' === trim( (string) $value ) ) {
			return self::invalid( 'value', __( 'The value is empty. Use clear: true to remove the secret.', 'sigma' ) );
		}
		$saved = self::save( array( $name => $clear ? '' : (string) $value ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return array( 'name' => $name ) + Settings::secret_status( $name );
	}

	/**
	 * Settings as an agent reads them, grouped by section: values of the readable settings, and only
	 * the status of each secret (§20.4).
	 *
	 * @param string $section One section, or '' for all.
	 * @return array<string, array<string, mixed>>
	 */
	public static function agent_view( string $section = '' ): array {
		$all = Settings::all();
		$out = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( '' !== $section && $section !== $field['section'] ) {
				continue;
			}
			if ( 'setting' === $field['kind'] ) {
				$out[ $field['section'] ][ $key ] = $all[ $key ];
			} elseif ( 'secret' === $field['kind'] ) {
				$out[ $field['section'] ][ $key ] = Settings::secret_status( $key );
			}
		}
		if ( '' === $section || 'advanced' === $section ) {
			$out['advanced']['abilities_enabled'] = Abilities::enabled(); // The effective value (SIGMA_ABILITIES wins).
		}
		return $out;
	}

	/**
	 * The schema an agent reads (sigma/get-settings-schema): per setting its type, rules, default,
	 * section and whether it can be written, plus the model choices.
	 *
	 * @return array<string, mixed>
	 */
	public static function agent_schema(): array {
		$fields = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'internal' === $field['kind'] ) {
				continue;
			}
			$entry = Settings::json_schema( $key ) + array(
				'section'  => $field['section'],
				'kind'     => $field['kind'],
				'writable' => $field['writable'],
			);
			if ( array_key_exists( 'default', $field ) ) {
				$entry['default'] = $field['default'];
			}
			if ( 'secret' === $field['kind'] ) {
				$entry['how'] = 'sigma/set-secret';
			}
			$fields[ $key ] = $entry;
		}
		return array(
			'sections'      => Settings::SECTIONS,
			'fields'        => $fields,
			'models'        => Settings::models(),
			'text_defaults' => Settings::text_defaults(),
			'notes'         => array(
				__( 'Empty widget texts use the defaults in text_defaults; {bot_name}, {product}, {name} and {days} are filled in.', 'sigma' ),
				__( 'turnstile_enabled can be switched on only after sigma/test-turnstile accepts the saved keys.', 'sigma' ),
				__( 'Changing the SMTP host, port, username or encryption clears the stored SMTP password: set it again with sigma/set-secret.', 'sigma' ),
				__( 'abilities_enabled is read-only for agents.', 'sigma' ),
			),
		);
	}

	/**
	 * Why an agent may not write a key ('' when it may).
	 *
	 * @param string                              $key    Key.
	 * @param array<string, array<string, mixed>> $schema Settings::schema().
	 */
	private static function agent_refusal( string $key, array $schema ): string {
		if ( ! isset( $schema[ $key ] ) ) {
			/* translators: %s: a setting name. */
			return sprintf( __( 'There is no setting %s. See sigma/get-settings-schema.', 'sigma' ), $key );
		}
		if ( 'setting' !== $schema[ $key ]['kind'] ) {
			return __( 'Secrets are write-only: use sigma/set-secret.', 'sigma' );
		}
		if ( ! $schema[ $key ]['writable'] ) {
			return __( 'Agent access can only be changed by an administrator in Settings → Advanced.', 'sigma' );
		}
		return '';
	}

	/**
	 * The secret name behind a stored field (anthropic_key_enc → anthropic_key), or null.
	 *
	 * @param string $key Stored field.
	 */
	private static function schema_secret_name( string $key ): ?string {
		foreach ( Settings::SECRETS as $name => $stored ) {
			if ( in_array( $key, $stored, true ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * The bot avatar for Settings → Remy: what the widget shows, the chosen image and the last refresh.
	 *
	 * @return array<string, mixed>
	 */
	private static function bot_avatar(): array {
		$attachment = (int) Settings::get( 'bot_avatar' );
		$status     = Avatars::status( Avatars::BOT );
		return array(
			'url'         => Avatars::bot_url(),
			'default'     => '' === Avatars::url( Avatars::BOT ),
			'default_url' => Avatars::bot_default_url(),
			'preview'     => $attachment ? (string) wp_get_attachment_image_url( $attachment, 'thumbnail' ) : '',
			'status'      => $status,
			'message'     => $attachment ? Avatar_Status::message( $status ) : __( 'No image chosen: the widget uses the default bot icon.', 'sigma' ),
		);
	}

	/**
	 * A 400 with the field named.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function invalid( string $field, string $message ): \WP_Error {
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
