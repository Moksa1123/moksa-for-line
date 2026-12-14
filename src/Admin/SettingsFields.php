<?php
/**
 * The settings screen as moksa-kit sees it.
 *
 * The screen keeps its own hand-written form (views/settings.php). This class
 * describes that form's fields to moksa-kit, which then saves only the fields
 * that changed, over REST or the classic form post, with the same checks on
 * both paths.
 *
 * Every value is still read and written through Options, so option names,
 * the stored format ('1' / '0' booleans, JSON lists, encrypted credentials)
 * and autoload=false stay exactly as they were. The conversions here exist
 * only between Options and the kit:
 *  - booleans are 'yes' / 'no' to the kit and '1' / '0' in the database;
 *  - numbers and other scalars are handed to the kit as strings, which is how
 *    the browser reads them back from the form;
 *  - colours are compared in lower case, which is how a colour input reports
 *    them, so an untouched colour never counts as a change.
 *
 * @package Mofoline
 */

namespace Mofoline\Admin;

use Mofoline\Bot\Ai\Providers;
use Mofoline\Login\LoginModule;
use Mofoline\Support\Features;
use Mofoline\Support\Migrator;
use Mofoline\Support\Options;
use Moksa\Kit\Admin\Field;
use Moksa\Kit\Admin\Screen;
use Moksa\Kit\Admin\Store;
use Moksa\Kit\Admin\Validator;

defined( 'ABSPATH' ) || exit;

final class SettingsFields {

	const KIT_ID = 'mofoline';

	const REST_NS = 'mofoline/v1';

	const CAP = 'manage_options';

	/**
	 * The one moksa-kit page the screen is: every tab is a pane of the same
	 * form, so search and the section list reach all of them.
	 */
	const PAGE = 'main';

	/**
	 * Settings shown on each tab, in schema key form (without the prefix).
	 * Tabs are panes of the one settings page (see PAGE).
	 *
	 * Keys not listed here -- db_version, ai_fallback_only, pay_capture -- are
	 * not on the screen, so neither the form nor the REST route can change them.
	 */
	const PAGES = array(
		'general'   => array(
			'channel_id',
			'channel_secret',
			'auto_register',
			'new_user_role',
			'sync_profile',
			'request_email',
			'link_by_email',
			'login_disabled_roles',
			'bot_prompt',
			'login_redirect',
			'login_duration',
			'button_text',
			'button_bg_color',
			'button_text_color',
			'button_size',
			'button_position',
			'button_align',
			'button_divider',
		),
		'features'  => array(
			'inbox_enabled',
			'feature_autoreply',
			'ai_enabled',
			'feature_broadcast',
			'feature_richmenu',
			'feature_ordernotify',
			'feature_pay',
			'member_card',
			'feature_liff',
			'feature_connectors',
		),
		'messaging' => array(
			'messaging_channel_id',
			'messaging_secret',
			'token_mode',
			'messaging_token',
			'bot_basic_id',
			'greeting_message',
			'webhook_forward_url',
		),
		'ai'        => array(
			'ai_provider',
			'ai_bot_id',
			'ai_daily_cap',
			'ai_max_chars',
			'ai_handoff_keyword',
		),
		'liff'      => array(
			'liff_id',
			'liff_chat_id',
			'liff_pay_id',
		),
		'woo'       => array(
			'woo_notify',
			'woo_notify_statuses',
			'woo_notify_delay',
			'woo_wait_for_tracking',
			'woo_tracking_status',
			'woo_tracking_delay',
			'woo_tracking_retries',
			'woo_history_days',
			'woo_account_tab',
			'woo_login_buttons',
		),
		'pay'       => array(
			'pay_enabled',
			'pay_channel_id',
			'pay_channel_secret',
			'pay_sandbox',
			'pay_currency',
		),
		'advanced'  => array(
			'log_level',
			'log_retention_days',
			'inbox_retention_days',
		),
	);

	/**
	 * Settings whose change shows up elsewhere on the screen only after a
	 * reload: the button preview, rows that appear or go away, menu entries,
	 * and a credential's "stored" line and its "clear" box.
	 */
	const RELOAD = array(
		'channel_id',
		'channel_secret',
		'messaging_secret',
		'messaging_token',
		'pay_channel_secret',
		'button_text',
		'button_bg_color',
		'button_text_color',
		'button_size',
		'button_position',
		'button_align',
		'button_divider',
		'inbox_enabled',
		'ai_provider',
		'woo_login_buttons',
		'member_card',
		'feature_autoreply',
		'ai_enabled',
		'feature_broadcast',
		'feature_richmenu',
		'feature_ordernotify',
		'feature_pay',
		'feature_liff',
		'feature_connectors',
	);

	/**
	 * Order notification settings, shown only while the feature is on.
	 */
	const NOTIFY_KEYS = array(
		'woo_notify',
		'woo_notify_statuses',
		'woo_notify_delay',
		'woo_wait_for_tracking',
		'woo_tracking_status',
		'woo_tracking_delay',
		'woo_tracking_retries',
		'woo_history_days',
	);

	/**
	 * Settings a cached Messaging API token depends on.
	 */
	const TOKEN_KEYS = array( 'messaging_channel_id', 'messaging_secret', 'messaging_token', 'token_mode' );

	/**
	 * A LINE channel id is a number, usually ten digits. A value like an email
	 * address is almost always a browser autofill mistake.
	 */
	const CHANNEL_ID_PATTERN = '\d{7,15}';

	/**
	 * Keys written during this request, for the follow-up work after a save.
	 *
	 * @var string[]
	 */
	private static $written = array();

	/**
	 * Settings a REST save sent but this request dropped as unchanged; the
	 * response still reports them saved so the page stops marking them.
	 *
	 * @var string[]
	 */
	private static $dropped = array();

	/**
	 * Register the screen with moksa-kit. Runs on every request.
	 */
	public static function register(): void {
		Screen::register(
			array(
				'api'        => 1,
				'id'         => self::KIT_ID,
				'prefix'     => Options::PREFIX,
				'rest_ns'    => self::REST_NS,
				'capability' => self::CAP,
				'pages'      => array( self::PAGE ),
				'fields'     => array( self::class, 'for_page' ),
				'current'    => array( self::class, 'current_page' ),
				'messages'   => self::messages(),
				'store_get'  => array( self::class, 'store_get' ),
				'store_set'  => array( self::class, 'store_set' ),
			)
		);

		add_filter( 'rest_request_before_callbacks', array( self::class, 'rest_drop_unchanged' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'rest_after_save' ), 10, 3 );
	}

	/**
	 * Tabs that exist on this site. The WooCommerce tab needs WooCommerce;
	 * the AI, LIFF and LINE Pay tabs need their feature switched on.
	 *
	 * @return string[]
	 */
	public static function tabs(): array {
		$needs = array(
			'woo'  => class_exists( 'WooCommerce' ),
			'ai'   => Features::on( 'ai' ),
			'liff' => Features::on( 'liff' ),
			'pay'  => Features::on( 'pay' ),
		);

		return array_values(
			array_filter(
				array_keys( self::PAGES ),
				static function ( $tab ) use ( $needs ) {
					return $needs[ $tab ] ?? true;
				}
			)
		);
	}

	/**
	 * Settings on a shown tab that are not on the screen: switches for
	 * WooCommerce features without WooCommerce, and the order notification
	 * settings while that feature is off.
	 *
	 * @return string[]
	 */
	public static function hidden_keys(): array {
		$hidden = array();

		foreach ( array_diff( array_keys( Features::OPTIONS ), Features::available() ) as $feature ) {
			$hidden[] = Features::OPTIONS[ $feature ];
		}

		if ( ! Features::on( 'ordernotify' ) ) {
			$hidden = array_merge( $hidden, self::NOTIFY_KEYS );
		}

		return $hidden;
	}

	/**
	 * The tab a setting is shown on, by schema key.
	 *
	 * @return array<string,string>
	 */
	public static function tab_of(): array {
		$out    = array();
		$hidden = self::hidden_keys();

		foreach ( self::tabs() as $tab ) {
			foreach ( self::PAGES[ $tab ] as $key ) {
				if ( ! in_array( $key, $hidden, true ) ) {
					$out[ $key ] = $tab;
				}
			}
		}

		return $out;
	}

	/**
	 * Tabs the posted form was drawn with: the `panes` it lists, or, from a
	 * form that lists none, only the `tab` it was on. Tabs this site no
	 * longer has are left out.
	 *
	 * @return string[]
	 */
	public static function drawn_tabs(): array {
		$drawn = Ajax::keys( 'panes' );

		if ( ! $drawn ) {
			$drawn = array( Ajax::key( 'tab' ) );
		}

		return array_values( array_intersect( self::tabs(), $drawn ) );
	}

	/**
	 * The kit page on the settings screen, or '' anywhere else.
	 */
	public static function current_page(): string {
		if ( ! is_admin() || AdminModule::SLUG . '-settings' !== Ajax::query_key( 'page' ) ) {
			return '';
		}

		return self::PAGE;
	}

	/**
	 * The full option name of a schema key.
	 */
	public static function id( string $key ): string {
		return Options::PREFIX . $key;
	}

	/**
	 * Schema key of an option name, or '' when it is not one of ours.
	 */
	public static function key( string $id ): string {
		if ( 0 !== strpos( $id, Options::PREFIX ) ) {
			return '';
		}

		$key = substr( $id, strlen( Options::PREFIX ) );

		return isset( Options::schema()[ $key ] ) ? $key : '';
	}

	/**
	 * Field descriptions of the settings page (every tab on this site), in
	 * moksa-kit's format.
	 *
	 * @param string $page Kit page slug.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_page( string $page ): array {
		if ( self::PAGE !== $page ) {
			return array();
		}

		$schema = Options::schema();
		$out    = array();

		foreach ( array_keys( self::tab_of() ) as $key ) {
			if ( isset( $schema[ $key ] ) ) {
				$out[] = self::describe( $key, $schema[ $key ] );
			}
		}

		return $out;
	}

	/**
	 * What a section card says next to its title: for switches, how many are
	 * on (counted live by the page); for credentials, whether the channel is
	 * set up; otherwise how many settings differ from the defaults.
	 *
	 * @param string[] $keys  Schema keys in the card.
	 * @param string[] $setup Keys that must all hold a value for "set up".
	 * @return array{attr:string,value:string}|array{}
	 */
	public static function card_status( array $keys, array $setup = array() ): array {
		$schema = Options::schema();

		if ( $setup ) {
			foreach ( $setup as $key ) {
				if ( '' === (string) Options::get( $key ) ) {
					return array(
						'attr'  => 'data-status',
						'value' => __( 'Not set up yet', 'moksa-for-line' ),
					);
				}
			}

			return array(
				'attr'  => 'data-status',
				'value' => __( 'Set up', 'moksa-for-line' ),
			);
		}

		foreach ( $keys as $key ) {
			if ( 'bool' === ( $schema[ $key ]['type'] ?? '' ) ) {
				return array(
					'attr'  => 'data-status-template',
					/* translators: 1: number of switched-on settings in this section, 2: number of switches in it. */
					'value' => __( '%1$d of %2$d on', 'moksa-for-line' ),
				);
			}
		}

		$changed = 0;

		foreach ( $keys as $key ) {
			if ( ! isset( $schema[ $key ] ) || ! empty( $schema[ $key ]['secret'] ) ) {
				continue;
			}

			if ( wp_json_encode( self::to_kit( Options::get( $key ), $schema[ $key ], $key ) ) !== wp_json_encode( self::to_kit( $schema[ $key ]['default'], $schema[ $key ], $key ) ) ) {
				++$changed;
			}
		}

		if ( ! $changed ) {
			return array(
				'attr'  => 'data-status',
				'value' => __( 'Default settings', 'moksa-for-line' ),
			);
		}

		return array(
			'attr'  => 'data-status',
			/* translators: %d: number of settings in this section that differ from the defaults. */
			'value' => sprintf( _n( '%d setting changed', '%d settings changed', $changed, 'moksa-for-line' ), $changed ),
		);
	}

	/**
	 * One field in moksa-kit's format.
	 *
	 * @param string $key  Schema key.
	 * @param array  $spec Schema entry.
	 * @return array<string,mixed>
	 */
	private static function describe( string $key, array $spec ): array {
		$field = array(
			'id'            => self::id( $key ),
			'default'       => self::to_kit( $spec['default'], $spec, $key ),
			'after_save'    => in_array( $key, self::RELOAD, true ) ? 'reload' : '',
			// An emptied box is stored empty, as it always was; Options
			// reads an empty value as the default.
			'empty_default' => false,
		);

		if ( ! empty( $spec['secret'] ) ) {
			return $field + array( 'type' => 'secret' );
		}

		switch ( $key ) {
			case 'channel_id':
			case 'messaging_channel_id':
			case 'pay_channel_id':
				return $field + array(
					'type'    => 'text',
					'pattern' => self::CHANNEL_ID_PATTERN,
				);
			case 'button_bg_color':
			case 'button_text_color':
				return $field + array(
					'type'          => 'color',
					'empty_default' => true,
				);
			case 'new_user_role':
				return $field + array(
					'type'       => 'select',
					'options_cb' => array( LoginModule::class, 'registration_roles' ),
				);
			case 'ai_provider':
				return $field + array(
					'type'       => 'select',
					'options_cb' => array( Providers::class, 'choices' ),
				);
			case 'ai_bot_id':
				return $field + array(
					'type'      => 'text',
					'maxlength' => 191,
				);
			case 'ai_max_chars':
				// LINE refuses a text message longer than 5000 characters.
				return $field + array(
					'type' => 'number',
					'min'  => 1,
					'max'  => 5000,
					'step' => 1,
				);
			case 'woo_notify_statuses':
				return $field + array(
					'type'       => 'multiselect',
					'options_cb' => array( \Mofoline\Woo\WooModule::class, 'statuses' ),
				);
			case 'login_disabled_roles':
				return $field + array(
					'type'       => 'multiselect',
					'options_cb' => array( LoginModule::class, 'all_roles' ),
				);
			case 'woo_tracking_status':
				return $field + array(
					'type'       => 'select',
					'options_cb' => array( \Mofoline\Woo\NotifyTemplates::class, 'order_statuses' ),
				);
		}

		switch ( $spec['type'] ) {
			case 'bool':
				return $field + array( 'type' => 'toggle' );
			case 'int':
				return $field + array(
					'type' => 'number',
					'min'  => 0,
					'step' => 1,
				);
			case 'url':
				return $field + array( 'type' => 'url' );
			case 'text':
				return $field + array( 'type' => 'textarea' );
			case 'enum':
				$choices = isset( $spec['enum'] ) ? (array) $spec['enum'] : array();
				return $field + array(
					'type'    => 'select',
					'options' => array_combine( $choices, $choices ),
				);
		}

		return $field + array( 'type' => 'text' );
	}

	/**
	 * The stored value of a field, as moksa-kit and the browser see it.
	 *
	 * @param array<string,mixed> $field Normalized kit field.
	 * @return mixed
	 */
	public static function store_get( array $field ) {
		$key = self::key( (string) $field['id'] );

		if ( '' === $key ) {
			return '';
		}

		$spec = Options::schema()[ $key ];

		return self::to_kit( Options::get( $key ), $spec, $key );
	}

	/**
	 * Write a value the kit has validated, through Options as always.
	 *
	 * @param array<string,mixed> $field Normalized kit field.
	 * @param mixed               $value Clean value; a secret arrives as the
	 *                                   new credential, or '' to clear it.
	 */
	public static function store_set( array $field, $value ): void {
		$key = self::key( (string) $field['id'] );

		if ( '' === $key ) {
			return;
		}

		$spec = Options::schema()[ $key ];

		switch ( $spec['type'] ) {
			case 'bool':
				$value = 'yes' === $value;
				break;
			case 'int':
				$value = (int) $value;
				break;
			case 'json':
				$value = array_values( array_map( 'strval', (array) $value ) );
				break;
			default:
				$value = is_scalar( $value ) ? (string) $value : '';
		}

		Options::set( $key, $value );
		self::$written[] = $key;
	}

	/**
	 * Convert a value read through Options to what the kit compares and shows.
	 *
	 * @param mixed  $value Value from Options::get() or a schema default.
	 * @param array  $spec  Schema entry.
	 * @param string $key   Schema key.
	 * @return mixed
	 */
	private static function to_kit( $value, array $spec, string $key ) {
		switch ( $spec['type'] ) {
			case 'bool':
				return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true ) ? 'yes' : 'no';
			case 'json':
				if ( 'woo_notify_statuses' === $key ) {
					$listed = array_keys( \Mofoline\Woo\WooModule::statuses() );
				} elseif ( 'login_disabled_roles' === $key ) {
					$listed = array_keys( LoginModule::all_roles() );
				} else {
					return is_array( $value ) ? $value : array();
				}
				// In the order the form lists them, so reading the form back
				// gives the same list. A stored entry the form cannot show
				// (no longer registered) is left out, which also means it is
				// never rewritten unless the list is changed.
				$stored = array_map( 'strval', is_array( $value ) ? $value : array() );
				return array_values( array_filter( array_map( 'strval', $listed ), static fn( string $slug ): bool => in_array( $slug, $stored, true ) ) );
		}

		$value = is_scalar( $value ) ? (string) $value : '';

		if ( in_array( $key, array( 'button_bg_color', 'button_text_color' ), true ) ) {
			$value = strtolower( $value );
		}

		return $value;
	}

	/**
	 * Values from the classic form, cleaned for their type.
	 *
	 * An unticked box posts nothing and means "no"; an unticked list means
	 * "none". A secret posted empty keeps the stored one; `<id>__clear` asks
	 * to remove it.
	 *
	 * Because silence means "off", only settings on the tabs the form was
	 * drawn with are read, and of boxes and lists only those it drew. A form drawn while WooCommerce was off has no
	 * WooCommerce tab, and a form that lists no panes holds a single tab;
	 * neither may switch off what it never showed.
	 *
	 * @param string $page Kit page slug.
	 * @return array<string,mixed> id => value, only for fields the user may change.
	 */
	public static function posted( string $page ): array {
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return array();
		}

		$changes = array();
		$drawn   = self::drawn_tabs();
		$tab_of  = self::tab_of();
		$bases   = self::posted_bases();

		foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) ) {
				continue;
			}

			if ( ! in_array( $tab_of[ self::key( (string) $id ) ] ?? '', $drawn, true ) ) {
				continue;
			}

			// A box or list the form did not draw (its feature, or WooCommerce,
			// was off when the page was opened) posts nothing too; that silence
			// is not an "off". The form lists what it drew in moksa_shown.
			if ( array() !== $bases && in_array( $field['type'], array( 'toggle', 'multiselect' ), true ) && ! isset( $bases[ (string) $id ] ) ) {
				continue;
			}

			switch ( $field['type'] ) {
				case 'toggle':
					$changes[ $id ] = Ajax::flag( $id ) ? 'yes' : 'no';
					break;
				case 'multiselect':
					$changes[ $id ] = Ajax::texts( $id );
					break;
				case 'secret':
					if ( Ajax::flag( $id . '__clear' ) ) {
						$changes[ $id ] = array( 'action' => 'clear' );
					} else {
						$secret = Ajax::credential( $id );
						if ( '' !== trim( $secret ) ) {
							$changes[ $id ] = array(
								'action' => 'replace',
								'value'  => $secret,
							);
						}
					}
					break;
				case 'url':
					if ( Ajax::has( $id ) ) {
						$changes[ $id ] = Ajax::raw_url( $id );
					}
					break;
				case 'textarea':
					if ( Ajax::has( $id ) ) {
						$changes[ $id ] = Ajax::textarea( $id );
					}
					break;
				default:
					if ( Ajax::has( $id ) ) {
						$changes[ $id ] = Ajax::text( $id );
					}
			}
		}

		return $changes;
	}

	/**
	 * Secret versions the classic form was drawn with, so clearing or
	 * replacing a credential someone else just changed is refused there too.
	 *
	 * @param array<string,mixed> $changes Changes about to be saved.
	 * @return array<string,string> id => version.
	 */
	public static function posted_secret_bases( array $changes ): array {
		$bases = array();

		foreach ( array_keys( $changes ) as $id ) {
			$key = self::key( (string) $id );

			if ( '' !== $key && ! empty( Options::schema()[ $key ]['secret'] ) && Ajax::has( $id . '__rev' ) ) {
				$bases[ $id ] = Ajax::text( $id . '__rev' );
			}
		}

		return $bases;
	}

	/**
	 * Drop submitted values that are the stored ones, so a stored value the
	 * current rules would refuse never blocks saving the other settings.
	 *
	 * A valid value is compared after cleaning ("5" and "05" match); a value
	 * the rules refuse counts as untouched only when it is exactly what is
	 * stored. Secrets are always changes.
	 *
	 * @param string              $page    Tab slug.
	 * @param array<string,mixed> $changes id => submitted value.
	 * @return array<string,mixed>
	 */
	public static function drop_unchanged( string $page, array $changes ): array {
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return $changes;
		}

		$fields = Screen::fields( $screen, $page );

		foreach ( $changes as $id => $raw ) {
			$field = $fields[ (string) $id ] ?? null;

			if ( null === $field || ! Field::writable( $field ) || 'secret' === $field['type'] ) {
				continue;
			}

			// An emptied number box has always meant 0 here (the help text
			// says so: 0 is "no limit" or "keep forever").
			if ( 'number' === $field['type'] && is_string( $raw ) && '' === trim( $raw ) ) {
				$raw            = '0';
				$changes[ $id ] = '0';
			}

			if ( self::unchanged( $field, $raw, $screen ) ) {
				unset( $changes[ $id ] );
			}
		}

		return $changes;
	}

	/**
	 * Versions of the settings as the form was drawn (id => version), to be
	 * posted back with it. Credentials carry their own `__rev` field.
	 *
	 * @return array<string,string>
	 */
	public static function shown_bases(): array {
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return array();
		}

		$out = array();

		foreach ( Screen::fields( $screen, self::PAGE ) as $id => $field ) {
			if ( Field::writable( $field ) && 'secret' !== $field['type'] ) {
				$out[ (string) $id ] = Store::base( $field, $screen );
			}
		}

		return $out;
	}

	/**
	 * Versions posted back by the form (see shown_bases()), for this
	 * screen's settings only.
	 *
	 * @return array<string,string>
	 */
	public static function posted_bases(): array {
		$out = array();

		foreach ( Ajax::fields( 'moksa_shown' ) as $id => $base ) {
			if ( is_string( $base ) && '' !== self::key( (string) $id ) ) {
				$out[ (string) $id ] = $base;
			}
		}

		return $out;
	}

	/**
	 * Drop settings the form sends back exactly as it showed them. The form
	 * holds every tab, so most of what it sends was never touched; if one of
	 * those changed since the page was drawn (someone else saved it), the
	 * stale copy must not be written back over it.
	 *
	 * @param string               $page    Kit page slug.
	 * @param array<string,mixed>  $changes id => submitted value.
	 * @param array<string,string> $shown   id => version the form was drawn with.
	 * @return array<string,mixed>
	 */
	public static function drop_untouched( string $page, array $changes, array $shown ): array {
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return $changes;
		}

		$fields = Screen::fields( $screen, $page );

		foreach ( $changes as $id => $raw ) {
			$field = $fields[ (string) $id ] ?? null;

			if ( null === $field || 'secret' === $field['type'] || ! isset( $shown[ (string) $id ] ) ) {
				continue;
			}

			$result = Validator::clean( $field, self::normalize( $field, $raw ) );

			if ( $result['ok'] && Store::hash( $result['value'] ) === $shown[ (string) $id ] ) {
				unset( $changes[ $id ] );
			}
		}

		return $changes;
	}

	/**
	 * A submitted value in the form the stored one is compared with: colours
	 * in lower case, line breaks as LF.
	 *
	 * @param array<string,mixed> $field Normalized kit field.
	 * @param mixed               $raw   Submitted value.
	 * @return mixed
	 */
	private static function normalize( array $field, $raw ) {
		if ( 'color' === $field['type'] && is_string( $raw ) ) {
			return strtolower( trim( $raw ) );
		}

		if ( 'textarea' === $field['type'] && is_string( $raw ) ) {
			return str_replace( "\r\n", "\n", $raw );
		}

		return $raw;
	}

	/**
	 * Whether a submitted value is the stored one.
	 *
	 * @param array<string,mixed> $field  Normalized kit field.
	 * @param mixed               $raw    Submitted value.
	 * @param array<string,mixed> $screen Normalized kit screen.
	 */
	private static function unchanged( array $field, $raw, array $screen ): bool {
		$current = Store::get( $field, $screen );
		$raw     = self::normalize( $field, $raw );

		// A form posts line breaks as CRLF, the script as LF: the same text.
		if ( 'textarea' === $field['type'] && is_string( $raw ) && is_string( $current ) ) {
			$raw     = str_replace( "\r\n", "\n", $raw );
			$current = str_replace( "\r\n", "\n", $current );
			if ( $raw === $current ) {
				return true;
			}
		}

		$result = Validator::clean( $field, $raw );

		if ( $result['ok'] ) {
			return Store::hash( $result['value'] ) === Store::hash( $current );
		}

		if ( is_array( $raw ) && is_array( $current ) ) {
			$a = array_map( 'strval', array_filter( $raw, 'is_scalar' ) );
			$b = array_map( 'strval', array_filter( $current, 'is_scalar' ) );
			sort( $a );
			sort( $b );
			return count( $a ) === count( $raw ) && $a === $b;
		}

		return is_scalar( $raw ) && is_scalar( $current ) && (string) $raw === (string) $current;
	}

	/**
	 * Settings of a tab whose stored value the current rules refuse. They are
	 * left as they are; the screen only says so.
	 *
	 * @param string $page Tab slug.
	 * @return array<string,bool> Schema key => true.
	 */
	public static function invalid_stored( string $page ): array {
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return array();
		}

		$out = array();

		foreach ( Screen::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) || 'secret' === $field['type'] ) {
				continue;
			}

			// The raw option, not the value Options hands back: an unknown
			// choice already reads as its default there, and is harmless.
			$key = self::key( $id );
			$raw = get_option( $id, null );

			if ( null === $raw || '' === $raw || in_array( Options::schema()[ $key ]['type'], array( 'bool', 'json', 'enum' ), true ) ) {
				continue;
			}

			$result = Validator::clean( $field, Store::get( $field, $screen ) );

			if ( ! $result['ok'] ) {
				$out[ $key ] = true;
			}
		}

		return $out;
	}

	/**
	 * Version token of a secret, for the classic form.
	 *
	 * @param string $key Schema key.
	 */
	public static function secret_rev( string $key ): string {
		$rev = get_option( self::id( $key ) . Store::REV_SUFFIX, '0' );

		return is_scalar( $rev ) ? (string) $rev : '0';
	}

	/**
	 * Save the classic form (every tab is in it). The caller has checked the
	 * nonce.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save_form() {
		$page   = self::PAGE;
		$screen = Screen::get( self::KIT_ID );

		if ( null === $screen ) {
			return new \WP_Error( 'moksa_unknown_screen', 'moksa_unknown_screen', array( 'status' => 400 ) );
		}

		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksa_forbidden', 'moksa_forbidden', array( 'status' => 403 ) );
		}

		// Settings left as the page showed them are not written; the ones
		// edited carry the version they were edited from, so a setting
		// someone else saved in the meantime is reported, not overwritten.
		// A form without versions has every value written as sent.
		$shown   = self::posted_bases();
		$changes = self::drop_untouched( $page, self::drop_unchanged( $page, self::posted( $page ) ), $shown );
		$bases   = self::posted_secret_bases( $changes ) + array_intersect_key( $shown, $changes );
		$force   = array_values( array_diff( array_keys( $changes ), array_keys( $bases ) ) );
		$result  = Screen::save( $screen, $page, $changes, $bases, $force, 'ui' );

		self::after_save();

		return $result;
	}

	/**
	 * REST save of this screen: drop the values that are the stored ones
	 * before moksa-kit checks the request, the same rule the form uses.
	 * Permission, versions and validation stay with the kit.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function rest_drop_unchanged( $response, $handler, $request ) {
		unset( $handler );

		$page = self::rest_page( $request );

		if ( '' === $page || ! current_user_can( self::CAP ) ) {
			return $response;
		}

		$body = $request->get_json_params();

		if ( ! is_array( $body ) || ! isset( $body['changes'] ) || ! is_array( $body['changes'] ) ) {
			return $response;
		}

		$kept          = self::drop_unchanged( $page, $body['changes'] );
		self::$dropped = array_values( array_diff( array_map( 'strval', array_keys( $body['changes'] ) ), array_map( 'strval', array_keys( $kept ) ) ) );

		if ( wp_json_encode( $kept ) !== wp_json_encode( $body['changes'] ) ) {
			$body['changes'] = (object) $kept;
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return $response;
	}

	/**
	 * After a REST save of this screen, the same follow-up work as the form.
	 *
	 * @param mixed            $response Response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function rest_after_save( $response, $handler, $request ) {
		unset( $handler );

		$page = self::rest_page( $request );

		if ( '' === $page ) {
			return $response;
		}

		self::after_save();

		// Settings dropped as unchanged are reported as saved, with their
		// current version, so the page stops counting them as unsaved.
		$dropped       = self::$dropped;
		self::$dropped = array();
		$screen        = Screen::get( self::KIT_ID );

		if ( $dropped && null !== $screen && $response instanceof \WP_REST_Response && 200 === $response->get_status() ) {
			$data   = (array) $response->get_data();
			$fields = Screen::fields( $screen, $page );

			foreach ( $dropped as $id ) {
				if ( isset( $fields[ $id ] ) && ! isset( $data['saved'][ $id ] ) ) {
					$data['saved'][ $id ] = Store::public_value( $fields[ $id ], $screen );
					$data['base'][ $id ]  = Store::base( $fields[ $id ], $screen );
				}
			}

			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Tab slug of a POST to this screen's settings route, or ''.
	 *
	 * @param mixed $request Request.
	 */
	private static function rest_page( $request ): string {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return '';
		}

		// WordPress matches routes without regard to case, so this does too.
		if ( 1 !== preg_match( '#^/' . preg_quote( self::REST_NS, '#' ) . '/settings/([a-z0-9_-]+)$#i', (string) $request->get_route(), $m ) ) {
			return '';
		}

		return self::PAGE === strtolower( $m[1] ) ? self::PAGE : '';
	}

	/**
	 * Work that follows a save, only when something was written.
	 */
	private static function after_save(): void {
		if ( ! self::$written ) {
			return;
		}

		$written       = self::$written;
		self::$written = array();

		Options::flush_cache();

		// A cached token was issued for the old channel credentials.
		if ( array_intersect( $written, self::TOKEN_KEYS ) ) {
			\Mofoline\Api\TokenManager::forget();
			self::switch_on_broadcast();
		}

		// Turning a module on can need its tables.
		Migrator::maybe_upgrade();
	}

	/**
	 * Broadcast needs the Messaging API, so it comes on by itself the first
	 * time the Messaging API credentials are complete. A switch the owner
	 * has already saved, either way, is left as it is.
	 */
	private static function switch_on_broadcast(): void {
		if ( null !== get_option( Options::PREFIX . 'feature_broadcast', null ) ) {
			return;
		}

		if ( ! \Mofoline\Api\TokenManager::is_configured() ) {
			return;
		}

		Options::set( 'feature_broadcast', true );
	}

	/**
	 * What clearing a credential stops, shown beside its "clear" box.
	 *
	 * @param string $key Schema key.
	 */
	public static function clear_effect( string $key ): string {
		switch ( $key ) {
			case 'channel_secret':
				return __( 'Signing in with LINE stops working until a new secret is saved.', 'moksa-for-line' );
			case 'messaging_secret':
				return __( 'Incoming messages can no longer be verified, so the bot stops answering and the inbox stops receiving.', 'moksa-for-line' );
			case 'messaging_token':
				return __( 'Messages sent with the long-lived token stop: replies, broadcasts and order notifications, unless short-lived tokens are selected above.', 'moksa-for-line' );
			case 'pay_channel_secret':
				return __( 'LINE Pay stops taking payments until a new secret is saved.', 'moksa-for-line' );
		}

		return '';
	}

	/**
	 * Names of the settings, for the notice that lists refused ones. They
	 * say which channel a field belongs to, since three tabs have a
	 * "Channel ID".
	 *
	 * @return array<string,string> Schema key => name.
	 */
	public static function labels(): array {
		return array(
			'channel_id'            => __( 'LINE Login Channel ID', 'moksa-for-line' ),
			'channel_secret'        => __( 'Channel secret', 'moksa-for-line' ),
			'auto_register'         => __( 'New visitors', 'moksa-for-line' ),
			'new_user_role'         => __( 'Role for new accounts', 'moksa-for-line' ),
			'sync_profile'          => __( 'Profile sync', 'moksa-for-line' ),
			'request_email'         => __( 'Email address', 'moksa-for-line' ),
			'link_by_email'         => __( 'Match by email', 'moksa-for-line' ),
			'login_disabled_roles'  => __( 'No LINE sign-in for', 'moksa-for-line' ),
			'bot_prompt'            => __( 'Invite to add the bot', 'moksa-for-line' ),
			'login_redirect'        => __( 'Default destination', 'moksa-for-line' ),
			'login_duration'        => __( 'Stay signed in for', 'moksa-for-line' ),
			'button_text'           => __( 'Button text', 'moksa-for-line' ),
			'button_bg_color'       => __( 'Background', 'moksa-for-line' ),
			'button_text_color'     => __( 'Text colour', 'moksa-for-line' ),
			'button_size'           => __( 'Size', 'moksa-for-line' ),
			'button_position'       => __( 'Position', 'moksa-for-line' ),
			'button_align'          => __( 'Alignment', 'moksa-for-line' ),
			'button_divider'        => __( 'Divider', 'moksa-for-line' ),
			'messaging_channel_id'  => __( 'Messaging API Channel ID', 'moksa-for-line' ),
			'messaging_secret'      => __( 'Channel secret', 'moksa-for-line' ),
			'token_mode'            => __( 'Channel access token', 'moksa-for-line' ),
			'messaging_token'       => __( 'Long-lived token', 'moksa-for-line' ),
			'bot_basic_id'          => __( 'Official account ID', 'moksa-for-line' ),
			'greeting_message'      => __( 'Greeting message', 'moksa-for-line' ),
			'webhook_forward_url'   => __( 'Forward events to', 'moksa-for-line' ),
			'inbox_enabled'         => __( 'Inbox', 'moksa-for-line' ),
			'ai_provider'           => __( 'AI service', 'moksa-for-line' ),
			'ai_enabled'            => __( 'AI replies', 'moksa-for-line' ),
			'ai_bot_id'             => __( 'Chatbot', 'moksa-for-line' ),
			'ai_daily_cap'          => __( 'Daily reply limit', 'moksa-for-line' ),
			'ai_max_chars'          => __( 'Maximum reply length', 'moksa-for-line' ),
			'ai_handoff_keyword'    => __( 'Hand-off keyword', 'moksa-for-line' ),
			'liff_id'               => __( 'Default LIFF ID', 'moksa-for-line' ),
			'liff_chat_id'          => __( 'Chat LIFF ID', 'moksa-for-line' ),
			'liff_pay_id'           => __( 'Payment LIFF ID', 'moksa-for-line' ),
			'woo_notify'            => __( 'Order notifications', 'moksa-for-line' ),
			'woo_notify_statuses'   => __( 'Notify on', 'moksa-for-line' ),
			'woo_notify_delay'      => __( 'Delay before sending', 'moksa-for-line' ),
			'woo_wait_for_tracking' => __( 'Wait for tracking', 'moksa-for-line' ),
			'woo_tracking_status'   => __( 'Tracking wait', 'moksa-for-line' ),
			'woo_tracking_delay'    => __( 'Tracking wait', 'moksa-for-line' ),
			'woo_tracking_retries'  => __( 'Tracking wait', 'moksa-for-line' ),
			'woo_history_days'      => __( 'Keep notification history for', 'moksa-for-line' ),
			'woo_account_tab'       => __( 'My Account tab', 'moksa-for-line' ),
			'woo_login_buttons'     => __( 'Login buttons', 'moksa-for-line' ),
			'member_card'           => __( 'Membership card', 'moksa-for-line' ),
			'feature_autoreply'     => __( 'Auto replies and flows', 'moksa-for-line' ),
			'feature_broadcast'     => __( 'Broadcast', 'moksa-for-line' ),
			'feature_richmenu'      => __( 'Rich menus', 'moksa-for-line' ),
			'feature_ordernotify'   => __( 'Order notifications', 'moksa-for-line' ),
			'feature_pay'           => __( 'LINE Pay', 'moksa-for-line' ),
			'feature_liff'          => __( 'LIFF', 'moksa-for-line' ),
			'feature_connectors'    => __( 'Connectors', 'moksa-for-line' ),
			'pay_enabled'           => __( 'LINE Pay', 'moksa-for-line' ),
			'pay_channel_id'        => __( 'LINE Pay Channel ID', 'moksa-for-line' ),
			'pay_channel_secret'    => __( 'Pay Channel secret', 'moksa-for-line' ),
			'pay_sandbox'           => __( 'Sandbox', 'moksa-for-line' ),
			'pay_currency'          => __( 'Currency', 'moksa-for-line' ),
			'log_level'             => __( 'Log level', 'moksa-for-line' ),
			'log_retention_days'    => __( 'Keep logs for', 'moksa-for-line' ),
			'inbox_retention_days'  => __( 'Keep conversations for', 'moksa-for-line' ),
		);
	}

	/**
	 * Sentences the kit's script shows. moksa-kit has none of its own.
	 *
	 * @return array<string,mixed>
	 */
	public static function messages(): array {
		return array(
			'saved'           => __( 'Settings saved.', 'moksa-for-line' ),
			'saved_reload'    => __( 'Settings saved. Reload the page to see every change.', 'moksa-for-line' ),
			'reload'          => __( 'Reload', 'moksa-for-line' ),
			'unsaved_one'     => __( '1 unsaved change', 'moksa-for-line' ),
			/* translators: %d: number of changed settings that are not saved yet (2 or more). */
			'unsaved_many'    => __( '%d unsaved changes', 'moksa-for-line' ),
			'invalid'         => __( 'Some values were not accepted. Check the highlighted settings; nothing was saved.', 'moksa-for-line' ),
			'conflict_title'  => __( 'These settings were changed by someone else', 'moksa-for-line' ),
			'conflict_desc'   => __( 'They were saved after you opened this page. Nothing has been saved yet.', 'moksa-for-line' ),
			'theirs'          => __( 'now saved as:', 'moksa-for-line' ),
			'on'              => __( 'On', 'moksa-for-line' ),
			'off'             => __( 'Off', 'moksa-for-line' ),
			'empty'           => __( '(empty)', 'moksa-for-line' ),
			'secret_changed'  => __( 'replaced by someone else', 'moksa-for-line' ),
			'use_mine'        => __( 'Keep my changes', 'moksa-for-line' ),
			'use_theirs'      => __( 'Use the saved values', 'moksa-for-line' ),
			'cancel'          => __( 'Cancel', 'moksa-for-line' ),
			'session_expired' => __( 'Your login has expired. Log in again, then save; your changes are still on this page.', 'moksa-for-line' ),
			'network_error'   => __( 'Could not save. Check your connection and try again.', 'moksa-for-line' ),
			'retry'           => __( 'Try again', 'moksa-for-line' ),
			/* translators: %s: time of day the settings were saved, e.g. 12:03. */
			'saved_at'        => __( 'Saved · %s', 'moksa-for-line' ),
			'loading'         => __( 'Loading…', 'moksa-for-line' ),
			'load_failed'     => __( 'Could not load this section.', 'moksa-for-line' ),
			'errors'          => self::error_messages(),
		);
	}

	/**
	 * Sentence for each error code a save can report on a field.
	 *
	 * @return array<string,string>
	 */
	public static function error_messages(): array {
		return array(
			'required'       => __( 'This setting cannot be empty.', 'moksa-for-line' ),
			'invalid_choice' => __( 'Choose one of the listed options.', 'moksa-for-line' ),
			'out_of_range'   => __( 'The value is out of the allowed range.', 'moksa-for-line' ),
			'too_long'       => __( 'The value is too long.', 'moksa-for-line' ),
			'bad_format'     => __( 'The value is not in a valid format.', 'moksa-for-line' ),
			'conflict'       => __( 'Someone else changed this after you opened the page. Nothing was saved; check it and save again.', 'moksa-for-line' ),
		);
	}
}
