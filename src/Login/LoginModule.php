<?php
/**
 * LINE Login: authorization request, callback, account linking.
 *
 * How a login is tied together:
 *
 * - State and nonce are separate and both random. The nonce does only its own
 *   job (replay protection); the transient is keyed by a hash of the state.
 * - Identity is the `sub` claim of an ID token LINE has verified.
 * - The post-login redirect goes through wp_validate_redirect, so it always
 *   stays on this site.
 * - PKCE is used, so an authorization code is not enough on its own.
 *
 * @package Mofoline
 */

namespace Mofoline\Login;

use Mofoline\Admin\Ajax;
use Mofoline\Data\Users;
use Mofoline\Support\Logger;
use Mofoline\Support\Options;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

class LoginModule {

	const AUTHORIZE_URL = 'https://access.line.me/oauth2/v2.1/authorize';
	const TOKEN_URL     = 'https://api.line.me/oauth2/v2.1/token';
	const PROFILE_URL   = 'https://api.line.me/v2/profile';
	const REVOKE_URL    = 'https://api.line.me/oauth2/v2.1/revoke';

	/** Login attempts are abandoned after ten minutes. */
	const STATE_TTL = 600;

	/**
	 * The cookie that ties a login attempt to the browser that started it.
	 *
	 * The state parameter proves the callback belongs to a login this site
	 * began; this cookie proves it belongs to the browser that began it, so a
	 * login always finishes where it started. The cookie is set when the
	 * login starts and must come back with the callback; the transient holds
	 * only its hash.
	 */
	const BROWSER_COOKIE = 'mofoline_login';

	/**
	 * Hook the module into WordPress.
	 */
	public function register(): void {
		add_action( 'wp_ajax_nopriv_mofoline_callback', array( $this, 'handle_callback' ) );
		add_action( 'wp_ajax_mofoline_callback', array( $this, 'handle_callback' ) );

		add_action( 'wp_ajax_nopriv_mofoline_start', array( $this, 'handle_start' ) );
		add_action( 'wp_ajax_mofoline_start', array( $this, 'handle_start' ) );

		add_action( 'wp_ajax_mofoline_unlink', array( $this, 'handle_unlink' ) );

		add_filter( 'get_avatar_url', array( $this, 'filter_avatar_url' ), 10, 2 );

		PlaceholderEmail::register();
		add_action( 'delete_user', array( $this, 'on_user_deleted' ) );
	}

	// --- Authorization request ------------------------------------------------

	/**
	 * The URL LINE redirects back to. Kept stable on purpose: it is
	 * registered in the LINE Console and changing it would break every
	 * existing install until an administrator edited the channel.
	 */
	public static function callback_url(): string {
		return admin_url( 'admin-ajax.php?action=mofoline_callback' );
	}

	/**
	 * Build an authorization URL and stash the matching state server-side.
	 *
	 * @param string $redirect_to Where to send the user afterwards.
	 * @param array  $args        link (bool) to bind rather than log in.
	 * @return string Authorization URL, or '#' when the channel is unconfigured.
	 */
	public static function authorize_url( string $redirect_to = '', array $args = array() ): string {
		$channel_id = (string) Options::get( 'channel_id' );

		if ( '' === $channel_id ) {
			return '#';
		}

		$state         = wp_generate_password( 40, false, false );
		$nonce         = wp_generate_password( 40, false, false );
		$code_verifier = self::random_verifier();
		$browser       = wp_generate_password( 40, false, false );

		if ( '' === $redirect_to ) {
			$configured  = (string) Options::get( 'login_redirect' );
			$redirect_to = '' !== $configured ? $configured : self::current_url();
		}

		set_transient(
			self::state_key( $state ),
			array(
				'nonce'         => $nonce,
				'code_verifier' => $code_verifier,
				'redirect'      => $redirect_to,
				'link_to'       => ! empty( $args['link'] ) ? get_current_user_id() : 0,
				'browser'       => hash( 'sha256', $browser ),
				'created'       => time(),
			),
			self::STATE_TTL
		);

		self::set_browser_cookie( $browser, time() + self::STATE_TTL );

		$scope = array( 'openid', 'profile' );

		if ( Options::get( 'request_email' ) ) {
			$scope[] = 'email';
		}

		$params = array(
			'response_type'         => 'code',
			'client_id'             => $channel_id,
			'redirect_uri'          => self::callback_url(),
			'state'                 => $state,
			'scope'                 => implode( ' ', $scope ),
			'nonce'                 => $nonce,
			'code_challenge'        => self::code_challenge( $code_verifier ),
			'code_challenge_method' => 'S256',
		);

		$bot_prompt = (string) Options::get( 'bot_prompt' );

		if ( 'none' !== $bot_prompt ) {
			$params['bot_prompt'] = $bot_prompt;
		}

		return self::AUTHORIZE_URL . '?' . http_build_query( $params );
	}

	/**
	 * Front-end entry point: /wp-admin/admin-ajax.php?action=mofoline_start
	 * Sends the visitor to LINE. Having a server-side starter means the state
	 * is created at click time, not at page render time, so a cached page can
	 * still produce a valid login.
	 */
	public function handle_start(): void {
		// Every start writes a state; a browser that starts logins faster
		// than a person could is asked to wait rather than allowed to fill
		// the options table.
		if ( ! self::within_start_rate_limit() ) {
			wp_die( esc_html__( 'Too many login attempts. Please wait a minute and try again.', 'moksa-for-line' ), 429 );
		}

		$redirect = Ajax::query_url( 'redirect_to' );
		$link     = Ajax::query_flag( 'link' ) && is_user_logged_in();

		if ( $link && ! wp_verify_nonce( Ajax::query_text( '_wpnonce' ), 'mofoline_link' ) ) {
			wp_die( esc_html__( 'This link expired. Please go back and try again.', 'moksa-for-line' ), 403 );
		}

		$url = self::authorize_url( $redirect, array( 'link' => $link ) );

		if ( '#' === $url ) {
			wp_die( esc_html__( 'LINE Login is not configured on this site yet.', 'moksa-for-line' ) );
		}

		// The destination is access.line.me, which is not on this site's
		// redirect allowlist; it is added for this one redirect only. The URL
		// is built by authorize_url() from the configured channel, not from
		// the request.
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_line_host' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * At most thirty login starts a minute from one address.
	 *
	 * The address is whatever PHP reports; behind a proxy that is the proxy,
	 * which makes the limit coarser, never looser for a real visitor.
	 */
	private static function within_start_rate_limit(): bool {
		$address = (string) filter_input( INPUT_SERVER, 'REMOTE_ADDR', FILTER_VALIDATE_IP );

		if ( '' === $address ) {
			return true;
		}

		$key   = 'mofoline_start_rate_' . substr( hash( 'sha256', $address ), 0, 24 );
		$count = (int) get_transient( $key );

		if ( $count >= 30 ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Write, or clear, the cookie that ties a login attempt to this browser.
	 *
	 * Lax rather than Strict: the callback is a top-level navigation back
	 * from LINE, which Lax sends the cookie on and Strict would not.
	 *
	 * @param string $value   Token, or '' to clear.
	 * @param int    $expires Unix time.
	 */
	private static function set_browser_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}

		setcookie(
			self::BROWSER_COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Let wp_safe_redirect() send a visitor to LINE's authorisation page.
	 *
	 * @param string[] $hosts Hosts WordPress already allows.
	 * @return string[]
	 */
	public static function allow_line_host( array $hosts ): array {
		$hosts[] = 'access.line.me';

		return $hosts;
	}

	// --- Callback ---------------------------------------------------------------

	/**
	 * Handle LINE's redirect back to the site.
	 */
	public function handle_callback(): void {
		$state = Ajax::query_text( 'state' );

		if ( '' === $state ) {
			$this->fail( __( 'This login request is missing its state. Please start again.', 'moksa-for-line' ) );
		}

		$stored = get_transient( self::state_key( $state ) );

		// Consuming the state immediately makes the code single-use even if the
		// user reloads the callback URL.
		delete_transient( self::state_key( $state ) );

		if ( ! is_array( $stored ) ) {
			$this->fail( __( 'This login link has expired. Please try again.', 'moksa-for-line' ) );
		}

		// The browser that opens the callback must be the one that started
		// the login. A callback URL carried to another browser -- the login
		// CSRF -- fails here, before the code is worth anything.
		$browser = (string) filter_input( INPUT_COOKIE, self::BROWSER_COOKIE );

		self::set_browser_cookie( '', time() - DAY_IN_SECONDS );

		if ( '' === $browser || ! hash_equals( (string) ( $stored['browser'] ?? '' ), hash( 'sha256', $browser ) ) ) {
			Logger::warning( 'A LINE login callback arrived in a browser other than the one that started it', array(), 'login' );

			$this->fail( __( 'This login was started in a different browser. Please start again from this one.', 'moksa-for-line' ) );
		}

		// LINE reports user-side cancellation as an error parameter.
		if ( Ajax::query_has( 'error' ) ) {
			$description = Ajax::query_text( 'error_description', Ajax::query_text( 'error' ) );

			Logger::info( 'LINE login was not completed', array( 'detail' => $description ), 'login' );

			wp_safe_redirect( $this->safe_redirect( $stored['redirect'] ?? '' ) );
			exit;
		}

		$code = Ajax::query_text( 'code' );

		if ( '' === $code ) {
			$this->fail( __( 'LINE did not return an authorization code.', 'moksa-for-line' ) );
		}

		// A link has to finish in the session that started it: the sign-in at
		// the end switches the browser to the account being linked, so only
		// that account's own session may complete it.
		if ( (int) ( $stored['link_to'] ?? 0 ) > 0 && get_current_user_id() !== (int) $stored['link_to'] ) {
			Logger::warning(
				'A LINE account link was opened from a different session than started it',
				array(
					'started_by' => (int) $stored['link_to'],
					'opened_by'  => get_current_user_id(),
				),
				'login'
			);

			$this->fail( __( 'This link was started from a different account. Please start again from your own account page.', 'moksa-for-line' ) );
		}

		$tokens = $this->exchange_code( $code, (string) ( $stored['code_verifier'] ?? '' ) );

		if ( is_wp_error( $tokens ) ) {
			$this->fail( $tokens->get_error_message() );
		}

		$claims = IdToken::verify(
			(string) ( $tokens['id_token'] ?? '' ),
			(string) ( $stored['nonce'] ?? '' )
		);

		if ( is_wp_error( $claims ) ) {
			$this->fail( $claims->get_error_message() );
		}

		$line_user_id = (string) $claims['sub'];

		// The ID token carries name/picture only for some scope combinations,
		// so top up from the profile endpoint when they are missing.
		$profile = $this->build_profile( $claims, (string) ( $tokens['access_token'] ?? '' ) );

		$link_to = (int) ( $stored['link_to'] ?? 0 );

		$user_id = $link_to > 0
			? $this->link_existing_account( $link_to, $line_user_id, $profile )
			: $this->resolve_user( $line_user_id, $profile );

		if ( is_wp_error( $user_id ) ) {
			$this->fail( $user_id->get_error_message() );
		}

		Users::upsert(
			$line_user_id,
			array(
				'wp_user_id'     => $user_id,
				'display_name'   => $profile['displayName'],
				'picture_url'    => $profile['pictureUrl'],
				'status_message' => $profile['statusMessage'],
				'email'          => $profile['email'],
				'last_login_at'  => current_time( 'mysql', true ),
			)
		);

		if ( '' !== $profile['pictureUrl'] ) {
			update_user_meta( $user_id, 'mofoline_avatar', $profile['pictureUrl'] );
		}

		update_user_meta( $user_id, 'mofoline_user_id', $line_user_id );

		if ( get_current_user_id() !== $user_id ) {
			$this->start_session( $user_id );
		}

		/**
		 * Fires after a successful LINE login or account link.
		 *
		 * @param int    $user_id      WordPress user id.
		 * @param string $line_user_id LINE user id.
		 * @param array  $profile      Normalised profile data.
		 */
		do_action( 'mofoline_logged_in', $user_id, $line_user_id, $profile );

		wp_safe_redirect( $this->safe_redirect( $stored['redirect'] ?? '' ) );
		exit;
	}

	/**
	 * Trade the authorization code for tokens.
	 *
	 * @param string $code          Authorization code.
	 * @param string $code_verifier PKCE verifier.
	 * @return array|WP_Error
	 */
	private function exchange_code( string $code, string $code_verifier ) {
		$body = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => self::callback_url(),
			'client_id'     => (string) Options::get( 'channel_id' ),
			'client_secret' => (string) Options::get( 'channel_secret' ),
		);

		if ( '' !== $code_verifier ) {
			$body['code_verifier'] = $code_verifier;
		}

		$response = wp_safe_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::capture( $response, 'Token exchange could not reach LINE', 'login' );

			return new WP_Error(
				'mofoline_token_unreachable',
				__( 'Could not reach LINE to complete the login. Please try again.', 'moksa-for-line' )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || empty( $data['access_token'] ) ) {
			$detail = is_array( $data ) && isset( $data['error_description'] )
				? (string) $data['error_description']
				: 'HTTP ' . $status;

			Logger::error( 'Token exchange rejected', array( 'detail' => $detail ), 'login' );

			// The page this lands on is the one a customer is looking at, and
			// telling them to check a Channel Secret is both useless to them
			// and a description of our own setup. The detail is in the log
			// above, which is where the person who can act on it will look.
			return new WP_Error(
				'mofoline_token_rejected',
				__( 'LINE could not complete this login. Please try again.', 'moksa-for-line' )
			);
		}

		return $data;
	}

	/**
	 * Merge ID token claims with the profile endpoint.
	 *
	 * @param array  $claims       Verified claims.
	 * @param string $access_token User access token.
	 * @return array{displayName:string,pictureUrl:string,statusMessage:string,email:string}
	 */
	private function build_profile( array $claims, string $access_token ): array {
		$profile = array(
			'displayName'   => isset( $claims['name'] ) ? (string) $claims['name'] : '',
			'pictureUrl'    => isset( $claims['picture'] ) ? (string) $claims['picture'] : '',
			'statusMessage' => '',
			'email'         => isset( $claims['email'] ) ? sanitize_email( (string) $claims['email'] ) : '',
		);

		if ( '' !== $profile['displayName'] && '' !== $profile['pictureUrl'] ) {
			return $profile;
		}

		if ( '' === $access_token ) {
			return $profile;
		}

		$response = wp_safe_remote_get(
			self::PROFILE_URL,
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $profile;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) ) {
			return $profile;
		}

		foreach ( array( 'displayName', 'pictureUrl', 'statusMessage' ) as $key ) {
			if ( '' === $profile[ $key ] && ! empty( $data[ $key ] ) ) {
				$profile[ $key ] = sanitize_text_field( (string) $data[ $key ] );
			}
		}

		return $profile;
	}

	// --- Account resolution --------------------------------------------------

	/**
	 * Find or create the WordPress account for a LINE identity.
	 *
	 * @param string $line_user_id LINE user id.
	 * @param array  $profile      Normalised profile.
	 * @return int|WP_Error
	 */
	private function resolve_user( string $line_user_id, array $profile ) {
		$record = Users::by_line_id( $line_user_id );

		if ( $record && (int) $record->wp_user_id > 0 ) {
			$existing = get_userdata( (int) $record->wp_user_id );

			if ( $existing instanceof WP_User ) {
				if ( self::login_blocked( $existing ) ) {
					return self::blocked_error();
				}

				if ( Options::get( 'sync_profile' ) ) {
					$this->sync_profile( $existing->ID, $profile );
				}

				return $existing->ID;
			}

			// The WordPress account was deleted underneath us; drop the link
			// rather than sign in with an id that no longer exists.
			Users::upsert( $line_user_id, array( 'wp_user_id' => 0 ) );
		}

		// An account that already uses the LINE email address is the same
		// person: link it and sign them in instead of opening a second account.
		// Roles listed under "login_disabled_roles" never sign in through LINE.
		$by_email = self::account_for_email( $profile['email'] );

		if ( $by_email instanceof WP_User ) {
			if ( Users::by_wp_id( $by_email->ID ) ) {
				return new WP_Error(
					'mofoline_email_account_linked',
					__( 'The account with your LINE email address is already linked to a different LINE account. Sign in with that LINE account or with your password.', 'moksa-for-line' )
				);
			}

			if ( self::login_blocked( $by_email ) ) {
				return self::blocked_error();
			}

			Users::link( $line_user_id, $by_email->ID );

			// Whoever was signed in to this account before it was linked is
			// signed out; from now on the account belongs to this LINE login
			// and to whoever knows its password.
			\WP_Session_Tokens::get_instance( $by_email->ID )->destroy_all();

			if ( Options::get( 'sync_profile' ) ) {
				$this->sync_profile( $by_email->ID, $profile );
			}

			return $by_email->ID;
		}

		if ( ! Options::get( 'auto_register' ) ) {
			return new WP_Error(
				'mofoline_registration_closed',
				__( 'This site is not accepting new registrations through LINE. Please sign in with your existing account first, then link LINE from your profile.', 'moksa-for-line' )
			);
		}

		return $this->create_user( $line_user_id, $profile );
	}

	/**
	 * Create a WordPress account for a first-time LINE user.
	 *
	 * @param string $line_user_id LINE user id.
	 * @param array  $profile      Normalised profile.
	 * @return int|WP_Error
	 */
	private function create_user( string $line_user_id, array $profile ) {
		$username = 'line_' . substr( preg_replace( '/[^A-Za-z0-9]/', '', $line_user_id ), 0, 24 );
		$suffix   = 1;
		$base     = $username;

		while ( username_exists( $username ) ) {
			$username = $base . '_' . $suffix;
			++$suffix;
		}

		$email = $profile['email'];

		if ( '' === $email || email_exists( $email ) ) {
			$email = PlaceholderEmail::make( $username );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_pass'    => wp_generate_password( 24, true, true ),
				'user_email'   => $email,
				'display_name' => '' !== $profile['displayName'] ? $profile['displayName'] : $username,
				'nickname'     => '' !== $profile['displayName'] ? $profile['displayName'] : $username,
				'first_name'   => $profile['displayName'],
				'role'         => $this->new_user_role(),
			)
		);

		if ( is_wp_error( $user_id ) ) {
			Logger::capture( $user_id, 'Could not create a WordPress account for a LINE user', 'login' );

			return $user_id;
		}

		Users::link( $line_user_id, (int) $user_id );

		/**
		 * Fires after a WordPress account is created from a LINE login.
		 *
		 * @param int    $user_id      New user id.
		 * @param string $line_user_id LINE user id.
		 * @param array  $profile      Normalised profile.
		 */
		do_action( 'mofoline_user_registered', (int) $user_id, $line_user_id, $profile );

		return (int) $user_id;
	}

	/**
	 * Bind a LINE identity to the account the visitor is already signed into.
	 *
	 * @param int    $wp_user_id   Signed-in user.
	 * @param string $line_user_id LINE user id.
	 * @param array  $profile      Normalised profile.
	 * @return int|WP_Error
	 */
	private function link_existing_account( int $wp_user_id, string $line_user_id, array $profile ) {
		if ( ! get_userdata( $wp_user_id ) ) {
			return new WP_Error(
				'mofoline_link_target_missing',
				__( 'The account to link to no longer exists.', 'moksa-for-line' )
			);
		}

		$record = Users::by_line_id( $line_user_id );

		if ( $record && (int) $record->wp_user_id > 0 && (int) $record->wp_user_id !== $wp_user_id ) {
			return new WP_Error(
				'mofoline_already_linked',
				__( 'This LINE account is already linked to another user on this site.', 'moksa-for-line' )
			);
		}

		$current = Users::by_wp_id( $wp_user_id );

		if ( $current && (string) $current->line_user_id !== $line_user_id ) {
			return new WP_Error(
				'mofoline_account_has_line',
				__( 'This account is already linked to a different LINE account. Unlink it first, then link the new one.', 'moksa-for-line' )
			);
		}

		Users::link( $line_user_id, $wp_user_id );

		if ( Options::get( 'sync_profile' ) ) {
			$this->sync_profile( $wp_user_id, $profile );
		}

		return $wp_user_id;
	}

	/**
	 * The account on this site that the LINE email address belongs to, when
	 * matching by email is on.
	 *
	 * Stand-in addresses are never matched. On a network only members of this
	 * site are matched, and a super admin is never matched: roles on one site
	 * say nothing about them.
	 *
	 * @param string $email Email address from the verified LINE ID token.
	 * @return WP_User|false
	 */
	private static function account_for_email( string $email ) {
		if ( ! Options::get( 'link_by_email' ) || '' === $email || PlaceholderEmail::is_placeholder( $email ) ) {
			return false;
		}

		$user = get_user_by( 'email', $email );

		if ( ! $user instanceof WP_User ) {
			return false;
		}

		if ( is_multisite() && ( is_super_admin( $user->ID ) || ! is_user_member_of_blog( $user->ID ) ) ) {
			return false;
		}

		return $user;
	}

	/**
	 * Whether the site has turned off LINE sign-in for one of the user's roles.
	 *
	 * @param WP_User $user The user.
	 */
	private static function login_blocked( WP_User $user ): bool {
		// A connector's account is for an outside system's application
		// password only; nobody signs in to it through LINE.
		if ( null !== \Mofoline\Integration\Connectors::for_user( $user->ID ) ) {
			return true;
		}

		$disabled = array_map( 'strval', (array) Options::get( 'login_disabled_roles' ) );

		return array() !== array_intersect( $disabled, (array) $user->roles );
	}

	/**
	 * The message for an account whose role may not sign in through LINE.
	 */
	private static function blocked_error(): WP_Error {
		return new WP_Error(
			'mofoline_role_login_disabled',
			__( 'This account cannot sign in with LINE. Sign in with your password instead.', 'moksa-for-line' )
		);
	}

	/**
	 * Every role on the site, for the "no LINE sign-in" setting.
	 *
	 * @return array<string,string> Role slug => display name.
	 */
	public static function all_roles(): array {
		$roles = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[ (string) $slug ] = translate_user_role( (string) $role['name'] );
		}

		return $roles;
	}

	/**
	 * Copy the LINE display name onto the WordPress profile.
	 *
	 * The email is deliberately not synced: changing a user's email address
	 * as a side effect of signing in is a foothold for account takeover.
	 *
	 * @param int   $user_id WordPress user id.
	 * @param array $profile Normalised profile.
	 */
	private function sync_profile( int $user_id, array $profile ): void {
		if ( '' === $profile['displayName'] ) {
			return;
		}

		wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => $profile['displayName'],
				'nickname'     => $profile['displayName'],
			)
		);
	}

	/**
	 * Role for newly registered users, falling back to the site default.
	 */
	private function new_user_role(): string {
		$allowed = self::registration_roles();
		$role    = (string) Options::get( 'new_user_role' );

		if ( isset( $allowed[ $role ] ) ) {
			return $role;
		}

		$default = (string) get_option( 'default_role', 'subscriber' );

		return isset( $allowed[ $default ] ) ? $default : 'subscriber';
	}

	/**
	 * The roles a self-service sign-up may be given.
	 *
	 * Somebody who arrives through LINE has proven only that they hold a LINE
	 * account, so the account made for them may carry no more than the right
	 * to read the site: a role qualifies only when every capability it grants
	 * is one of "read" and "level_0". That admits subscriber and WooCommerce's
	 * customer, and rules out anything that can write, upload or manage --
	 * including administrator, editor and author.
	 *
	 * @return array<string,string> Role slug => display name.
	 */
	public static function registration_roles(): array {
		$harmless = array( 'read', 'level_0' );
		$allowed  = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$granted = array_keys( array_filter( (array) ( $role['capabilities'] ?? array() ) ) );

			if ( array() === array_diff( $granted, $harmless ) ) {
				$allowed[ $slug ] = translate_user_role( (string) $role['name'] );
			}
		}

		if ( ! isset( $allowed['subscriber'] ) && isset( wp_roles()->roles['subscriber'] ) ) {
			$allowed['subscriber'] = translate_user_role( (string) wp_roles()->roles['subscriber']['name'] );
		}

		return $allowed;
	}

	// --- Unlink and cleanup ---------------------------------------------------

	/**
	 * Let a signed-in user detach their LINE account.
	 */
	public function handle_unlink(): void {
		check_ajax_referer( 'mofoline_link', 'nonce' );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			wp_send_json_error( array( 'message' => __( 'You are not signed in.', 'moksa-for-line' ) ), 403 );
		}

		$target = Ajax::int( 'user_id', $user_id );

		if ( $target !== $user_id && ! current_user_can( 'edit_users' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot unlink another user.', 'moksa-for-line' ) ), 403 );
		}

		// An account with only a placeholder address signs in through LINE
		// alone; unlinking it would leave its owner no way back in. An
		// administrator acting on someone else's account is not stopped.
		if ( $target === $user_id && PlaceholderEmail::user_needs_email( $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Add an email address to your account before unlinking LINE. Without one you could not sign in again.', 'moksa-for-line' ) ), 409 );
		}

		Users::unlink( $target, $target === $user_id ? Users::REASON_USER : Users::REASON_ADMIN );

		wp_send_json_success( array( 'message' => __( 'LINE account unlinked.', 'moksa-for-line' ) ) );
	}

	/**
	 * Release the binding when a WordPress user is deleted, so the LINE id can
	 * be reused rather than pointing at a dead account forever.
	 *
	 * @param int $user_id Deleted user.
	 */
	public function on_user_deleted( $user_id ): void {
		Users::unlink( (int) $user_id, Users::REASON_ACCOUNT_DELETED );
	}

	/**
	 * Serve the LINE profile picture as the user's avatar.
	 *
	 * @param string $url  Existing avatar URL.
	 * @param mixed  $id_or_email User identifier.
	 * @return string
	 */
	public function filter_avatar_url( $url, $id_or_email ) {
		$user_id = 0;

		if ( is_numeric( $id_or_email ) ) {
			$user_id = (int) $id_or_email;
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_id = $id_or_email->ID;
		} elseif ( is_object( $id_or_email ) && isset( $id_or_email->user_id ) ) {
			$user_id = (int) $id_or_email->user_id;
		} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user    = get_user_by( 'email', $id_or_email );
			$user_id = $user ? $user->ID : 0;
		}

		if ( ! $user_id ) {
			return $url;
		}

		$avatar = get_user_meta( $user_id, 'mofoline_avatar', true );

		return $avatar ? esc_url_raw( $avatar ) : $url;
	}

	// --- Helpers ---------------------------------------------------------------

	/**
	 * Sign the user in, the way WordPress signs anyone in.
	 *
	 * LINE has already authenticated this person. That is said to WordPress
	 * through the authenticate filter, and wp_signon() then does everything a
	 * login does: writes the cookie, sets the current user, and fires
	 * wp_login for whatever is listening -- session handling, security
	 * plugins, analytics.
	 *
	 * @param int $user_id Who is signing in.
	 */
	private function start_session( int $user_id ): void {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User ) {
			return;
		}

		$seconds = self::session_length();

		$vouch = static function () use ( $user ) {
			return $user;
		};

		// A positive length is a chosen number of days; -1 leaves the length
		// to WordPress; 0 ('browser') means no remembering, so the browser
		// drops the cookie when it closes.
		$extend = static function () use ( $seconds ) {
			return $seconds;
		};

		add_filter( 'authenticate', $vouch, 1 );

		if ( $seconds > 0 ) {
			add_filter( 'auth_cookie_expiration', $extend, 99 );
		}

		$signed = wp_signon(
			array(
				'user_login'    => $user->user_login,
				'user_password' => '',
				'remember'      => 0 !== $seconds,
			),
			is_ssl()
		);

		remove_filter( 'authenticate', $vouch, 1 );
		remove_filter( 'auth_cookie_expiration', $extend, 99 );

		if ( is_wp_error( $signed ) ) {
			Logger::capture( $signed, 'WordPress refused the sign-in after LINE had authenticated', 'login' );
			$this->fail( __( 'The sign-in could not be completed. Please try again.', 'moksa-for-line' ) );
		}
	}

	/**
	 * The configured session length in seconds.
	 *
	 * @return int Seconds, 0 for a browser session, or -1 to leave it to
	 *             WordPress.
	 */
	public static function session_length(): int {
		$setting = (string) Options::get( 'login_duration' );

		if ( 'browser' === $setting ) {
			return 0;
		}

		if ( ctype_digit( $setting ) && (int) $setting > 0 ) {
			return (int) $setting * DAY_IN_SECONDS;
		}

		return -1;
	}

	/**
	 * Transient key for a state value. The state itself is never used as the
	 * key so a very long state cannot overflow the option name column.
	 *
	 * @param string $state State value.
	 */
	private static function state_key( string $state ): string {
		return 'mofoline_' . hash( 'sha256', $state );
	}

	/**
	 * PKCE verifier: 43-128 characters from the unreserved set.
	 */
	private static function random_verifier(): string {
		return rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
	}

	/**
	 * S256 challenge for a verifier.
	 *
	 * @param string $verifier PKCE verifier.
	 */
	private static function code_challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Constrain a stored redirect to this site.
	 *
	 * @param string $url Requested destination.
	 */
	private function safe_redirect( string $url ): string {
		return wp_validate_redirect( $url, home_url() );
	}

	/**
	 * Best guess at the page the visitor came from.
	 */
	private static function current_url(): string {
		$referer = wp_get_referer();

		return $referer ? $referer : home_url();
	}

	/**
	 * Abort with a message the visitor can act on, and a link back.
	 *
	 * @param string $message Reason.
	 */
	private function fail( string $message ): void {
		wp_die(
			esc_html( $message ),
			esc_html__( 'LINE Login', 'moksa-for-line' ),
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}
}
