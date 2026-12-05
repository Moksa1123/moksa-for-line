<?php
/**
 * Features a site can switch on or off.
 *
 * LINE Login, the LINE member list, the webhook, settings, logs and the
 * privacy tools are always on. Everything else is a feature: switched off,
 * its menu entries, settings tab, hooks and AJAX actions are not registered.
 * Its data stays where it is, so switching it back on brings everything back.
 *
 * Each feature is one boolean setting. Three of them are settings the plugin
 * already had (inbox_enabled, ai_enabled, member_card); the rest are named
 * feature_<key>. Sites can force a feature with the mofoline_feature_enabled
 * filter.
 *
 * @package Mofoline
 */

namespace Mofoline\Support;

defined( 'ABSPATH' ) || exit;

final class Features {

	/**
	 * Feature key => setting that holds it, in the order the settings screen
	 * lists them.
	 */
	const OPTIONS = array(
		'inbox'       => 'inbox_enabled',
		'autoreply'   => 'feature_autoreply',
		'ai'          => 'ai_enabled',
		'broadcast'   => 'feature_broadcast',
		'richmenu'    => 'feature_richmenu',
		'ordernotify' => 'feature_ordernotify',
		'pay'         => 'feature_pay',
		'membercard'  => 'member_card',
		'liff'        => 'feature_liff',
		'connectors'  => 'feature_connectors',
	);

	/**
	 * Features that only exist with WooCommerce.
	 */
	const NEEDS_WOO = array( 'ordernotify', 'pay', 'membercard' );

	/**
	 * Whether there are LINE Pay records, per request.
	 *
	 * @var bool|null
	 */
	private static $payments = null;

	/**
	 * Whether a feature is on.
	 *
	 * @param string $key Feature key (see OPTIONS).
	 */
	public static function on( string $key ): bool {
		if ( ! isset( self::OPTIONS[ $key ] ) ) {
			return false;
		}

		$on = (bool) Options::get( self::OPTIONS[ $key ] );

		if ( $on && in_array( $key, self::NEEDS_WOO, true ) && ! class_exists( 'WooCommerce' ) ) {
			$on = false;
		}

		// AI replies answer in place of a person or a keyword rule, so they need one of those.
		if ( $on && 'ai' === $key && ! self::on( 'autoreply' ) && ! self::on( 'inbox' ) ) {
			$on = false;
		}

		/**
		 * Filter whether a feature is on.
		 *
		 * @param bool   $on  Whether the feature is on.
		 * @param string $key Feature key: inbox, autoreply, ai, broadcast, richmenu,
		 *                    ordernotify, pay, membercard, liff or connectors.
		 */
		return (bool) apply_filters( 'mofoline_feature_enabled', $on, $key );
	}

	/**
	 * Features this site can offer: the WooCommerce ones need WooCommerce.
	 *
	 * @return string[]
	 */
	public static function available(): array {
		$keys = array_keys( self::OPTIONS );

		if ( ! class_exists( 'WooCommerce' ) ) {
			$keys = array_values( array_diff( $keys, self::NEEDS_WOO ) );
		}

		return $keys;
	}

	/**
	 * Whether the message content editors (Flex, template messages,
	 * imagemaps) are needed: every feature that sends messages uses them.
	 */
	public static function content(): bool {
		return self::on( 'autoreply' ) || self::on( 'broadcast' ) || self::on( 'richmenu' ) || self::on( 'ordernotify' );
	}

	/**
	 * Whether the site has LINE Pay records. The payments page stays
	 * readable while LINE Pay is off, for reconciling and refunds.
	 */
	public static function has_payments(): bool {
		if ( null === self::$payments ) {
			self::$payments = (bool) Db::get_var( Db::prepare( 'SELECT 1 FROM %i LIMIT 1', Migrator::table( 'payments' ) ) );
		}

		return self::$payments;
	}

	/**
	 * Name and one-line description of each feature, for the settings screen
	 * and notices.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function labels(): array {
		return array(
			'inbox'       => array( __( 'Inbox', 'moksa-for-line' ), __( 'Read and answer messages from LINE friends one to one.', 'moksa-for-line' ) ),
			'autoreply'   => array( __( 'Auto replies and flows', 'moksa-for-line' ), __( 'Keyword replies, quick replies and step-by-step conversation flows.', 'moksa-for-line' ) ),
			'ai'          => array( __( 'AI replies', 'moksa-for-line' ), __( 'Let an AI Engine chatbot answer. Needs the inbox or auto replies.', 'moksa-for-line' ) ),
			'broadcast'   => array( __( 'Broadcast', 'moksa-for-line' ), __( 'Send a message to all friends or to chosen ones.', 'moksa-for-line' ) ),
			'richmenu'    => array( __( 'Rich menus', 'moksa-for-line' ), __( 'The menu under the chat, with tabs.', 'moksa-for-line' ) ),
			'ordernotify' => array( __( 'Order notifications', 'moksa-for-line' ), __( 'Tell customers on LINE when their order status changes.', 'moksa-for-line' ) ),
			'pay'         => array( __( 'LINE Pay', 'moksa-for-line' ), __( 'LINE Pay as a payment method, with payment records.', 'moksa-for-line' ) ),
			'membercard'  => array( __( 'Membership card', 'moksa-for-line' ), __( 'A membership QR code on the My Account page.', 'moksa-for-line' ) ),
			'liff'        => array( __( 'LIFF', 'moksa-for-line' ), __( 'Pages that open inside LINE (LIFF), including the payment page.', 'moksa-for-line' ) ),
			'connectors'  => array( __( 'Connectors', 'moksa-for-line' ), __( 'Let another system, such as an ERP, read LINE bindings with an API key.', 'moksa-for-line' ) ),
		);
	}

	/**
	 * Forget per-request answers, after the settings change.
	 */
	public static function flush(): void {
		self::$payments = null;
	}
}
