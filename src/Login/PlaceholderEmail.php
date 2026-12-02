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

defined( 'ABSPATH' ) || exit;

class PlaceholderEmail {

	/**
	 * Every placeholder is <username>@line-user.<site host>.
	 *
	 * The site host is not part of the test: a site restored on another
	 * domain still recognises the addresses it made before.
	 */
	const MARKER = '@line-user.';

	/**
	 * Hook the behaviour that depends on the placeholder.
	 */
	public static function register(): void {
		add_filter( 'send_email_change_email', array( __CLASS__, 'skip_change_mail' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );

		add_filter( 'woocommerce_customer_get_billing_email', array( __CLASS__, 'hide_from_billing' ) );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'hide_from_checkout' ), 10, 2 );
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
		return false !== stripos( $email, self::MARKER );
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

		$user = get_userdata( (int) $user_id );

		if ( ! $user || self::is_placeholder( (string) $user->user_email ) ) {
			return;
		}

		/**
		 * Fires when an account made from LINE without an email address gets
		 * a real one.
		 *
		 * @param int    $user_id WordPress user id.
		 * @param string $email   The new address.
		 */
		do_action( 'mofoline_email_completed', (int) $user_id, (string) $user->user_email );
	}

	/**
	 * A placeholder is not an address for order mail.
	 *
	 * @param mixed $email Billing email on the customer.
	 * @return mixed
	 */
	public static function hide_from_billing( $email ) {
		return is_string( $email ) && self::is_placeholder( $email ) ? '' : $email;
	}

	/**
	 * Leave the checkout email empty rather than fill in a placeholder.
	 *
	 * @param mixed  $value Value the checkout would show.
	 * @param string $input Field name.
	 * @return mixed
	 */
	public static function hide_from_checkout( $value, $input ) {
		if ( 'billing_email' === $input && is_string( $value ) && self::is_placeholder( $value ) ) {
			return '';
		}

		return $value;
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
