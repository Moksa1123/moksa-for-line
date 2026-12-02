<?php
/**
 * Accounts created from LINE without a usable email address.
 *
 * WordPress needs a unique email for every account, and LINE gives one only
 * when the channel has the email permission and the person agrees to share
 * it. Without one the account gets an address on a subdomain of this site
 * that receives nothing. Such an account can sign in only through LINE: it has
 * no password its owner knows and no inbox for a reset link. Everything here
 * follows from that:
 *
 * - The owner is asked to add a real address wherever they manage the account.
 * - The placeholder is never offered as a billing address, so order mail is
 *   not sent into nowhere.
 * - WordPress does not mail the placeholder when the address is replaced.
 * - The owner cannot unlink LINE until a real address is on the account,
 *   since unlinking would leave no way back in.
 *
 * @package Mofoline
 */

namespace Mofoline\Login;

use Mofoline\Data\Users;

defined( 'ABSPATH' ) || exit;

class PlaceholderEmail {

	/**
	 * Every placeholder is <username>@line-user.<site host>, the username
	 * being line_ and the first 24 characters of the LINE user id (U and 23
	 * hex digits), with _N added when that name was taken.
	 *
	 * The site host is not part of the test: a site restored on another
	 * domain still recognises the addresses it made before. The rest of the
	 * shape is, so a real mailbox on a line-user.* domain is not mistaken
	 * for one.
	 */
	const MARKER  = '@line-user.';
	const PATTERN = '/^line_U[0-9a-f]{23}(?:_\d+)?@line-user\.[^@\s]+$/i';

	/**
	 * User meta recording that the account's placeholder was replaced, so
	 * the announcement is made once per account.
	 */
	const COMPLETED_META = '_mofoline_email_completed';

	/**
	 * Hook the behaviour that depends on the placeholder.
	 */
	public static function register(): void {
		add_filter( 'send_email_change_email', array( __CLASS__, 'skip_change_mail' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'profile_notice' ) );

		add_filter( 'woocommerce_customer_get_billing_email', array( __CLASS__, 'hide_from_billing' ) );
		add_filter( 'default_checkout_billing_email', array( __CLASS__, 'hide_from_billing' ) );
		add_action( 'woocommerce_account_content', array( __CLASS__, 'account_notice' ), 5 );
		add_action( 'woocommerce_edit_account_form_start', array( __CLASS__, 'clear_edit_field' ) );
	}

	/**
	 * The address for a new account that LINE gave no usable email for.
	 *
	 * @param string $username The new account's login name.
	 */
	public static function make( string $username ): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return $username . self::MARKER . ( $host ? $host : 'invalid' );
	}

	/**
	 * Whether an address is one of the placeholders.
	 *
	 * @param string $email Address to test.
	 */
	public static function is_placeholder( string $email ): bool {
		return 1 === preg_match( self::PATTERN, $email );
	}

	/**
	 * Whether a user's account still carries a placeholder.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function user_needs_email( int $user_id ): bool {
		$user = get_userdata( $user_id );

		return $user && self::is_placeholder( (string) $user->user_email );
	}

	/**
	 * Where a signed-in customer changes their email address.
	 */
	public static function edit_url(): string {
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return (string) wc_get_account_endpoint_url( 'edit-account' );
		}

		return admin_url( 'profile.php' );
	}

	/**
	 * Do not tell the placeholder that the address changed: nobody reads it.
	 *
	 * @param bool  $send Whether WordPress would send the notice.
	 * @param array $user The user as it was before the change.
	 */
	public static function skip_change_mail( $send, $user ) {
		if ( is_array( $user ) && self::is_placeholder( (string) ( $user['user_email'] ?? '' ) ) ) {
			return false;
		}

		return $send;
	}

	/**
	 * Announce the moment a placeholder is replaced with a real address.
	 *
	 * @param int      $user_id  WordPress user id.
	 * @param \WP_User $previous The user as it was before the update.
	 */
	public static function on_profile_update( $user_id, $previous ): void {
		if ( ! $previous instanceof \WP_User || ! self::is_placeholder( (string) $previous->user_email ) ) {
			return;
		}

		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );

		if ( ! $user || self::is_placeholder( (string) $user->user_email ) ) {
			return;
		}

		// Only for an account that is linked to LINE, and only the first
		// time: switching an address back and forth is not a new event.
		if ( ! Users::by_wp_id( $user_id ) || '' !== (string) get_user_meta( $user_id, self::COMPLETED_META, true ) ) {
			return;
		}

		update_user_meta( $user_id, self::COMPLETED_META, (string) time() );

		/**
		 * Fires once when an account made from LINE without an email address
		 * gets a real one. The address is whatever the customer typed: it has
		 * not been confirmed by mail.
		 *
		 * @param int    $user_id WordPress user id.
		 * @param string $email   The new address.
		 */
		do_action( 'mofoline_email_completed', $user_id, (string) $user->user_email );
	}

	/**
	 * Ask for a real address on the profile screen, for sites where the
	 * customer manages the account there rather than in WooCommerce.
	 */
	public static function profile_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'profile' !== $screen->id || ! self::user_needs_email( get_current_user_id() ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Your account has no email address yet. Add one below so you can reset your password and receive mail from this site.', 'moksa-for-line' )
		);
	}

	/**
	 * A placeholder is not an address for order mail: neither the customer's
	 * billing email nor the value the classic checkout fills in.
	 *
	 * @param mixed $email Billing email on the customer.
	 * @return mixed
	 */
	public static function hide_from_billing( $email ) {
		return is_string( $email ) && self::is_placeholder( $email ) ? '' : $email;
	}

	/**
	 * Ask for a real address at the top of every account page.
	 */
	public static function account_notice(): void {
		if ( ! self::user_needs_email( get_current_user_id() ) ) {
			return;
		}

		$on_edit = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-account' );

		$message = $on_edit
			? esc_html__( 'Your account has no email address yet. Add one below so you can receive order emails and reset your password.', 'moksa-for-line' )
			: sprintf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'Your account has no email address yet, so order emails and password resets cannot reach you.', 'moksa-for-line' ),
				esc_url( self::edit_url() ),
				esc_html__( 'Add your email', 'moksa-for-line' )
			);

		wc_print_notice( $message, 'notice' );
	}

	/**
	 * Empty the email field on the account form instead of showing the
	 * placeholder as if it were the customer's address. WooCommerce requires
	 * the field, so the form cannot be saved until a real one is entered.
	 */
	public static function clear_edit_field(): void {
		if ( ! self::user_needs_email( get_current_user_id() ) ) {
			return;
		}

		wp_print_inline_script_tag(
			"document.addEventListener('DOMContentLoaded',function(){var f=document.getElementById('account_email');if(f&&f.value.toLowerCase().indexOf('" . esc_js( self::MARKER ) . "')!==-1){f.value='';}});"
		);
	}
}
