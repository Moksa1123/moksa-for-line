<?php
/**
 * LINE Pay wiring: WooCommerce gateway, standalone payment links, and the
 * return endpoints both share.
 *
 * The return endpoint is the only place a payment is completed, and it is
 * written to be safe when the customer double-clicks, refreshes, or never
 * comes back at all -- in which case the reconciliation sweep finishes the
 * job from LINE Pay's own record.
 *
 * @package Mofoline
 */

namespace Mofoline\Pay;

use Mofoline\Support\Db;
use Mofoline\Api\MessagingClient;
use Mofoline\Support\Logger;
use Mofoline\Support\Options;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use Mofoline\Admin\AdminModule;
use Mofoline\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

class PayModule {

	const NAMESPACE_V1 = 'mofoline/v1';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_block_method' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'void_on_cancel' ) );
		add_filter( 'woocommerce_order_actions', array( $this, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_mofoline_pay_capture', array( $this, 'capture_from_order' ) );
		add_action( 'admin_notices', array( $this, 'suspicious_notice' ) );

		// The order screen, and the customer's own view of an unfinished payment.
		add_action( 'add_meta_boxes', array( $this, 'add_order_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_order_screen' ) );
		add_filter( 'woocommerce_thankyou_order_received_text', array( $this, 'thankyou_text' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details_note' ) );

		add_action( 'wp_ajax_mofoline_pay_link', array( $this, 'ajax_create_link' ) );

		add_action( 'mofoline_reconcile_payments', array( $this, 'reconcile' ) );

		if ( ! wp_next_scheduled( 'mofoline_reconcile_payments' ) ) {
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'hourly', 'mofoline_reconcile_payments' );
		}
	}

	/**
	 * Add the gateway to WooCommerce.
	 *
	 * @param array $gateways Registered gateways.
	 * @return array
	 */
	public function register_gateway( $gateways ) {
		if ( ! class_exists( '\WC_Payment_Gateway' ) ) {
			return $gateways;
		}

		$gateways[] = WooGateway::class;

		return $gateways;
	}

	/**
	 * Add the gateway to the block checkout's registry.
	 *
	 * Without this the gateway exists, is enabled, and never appears on a
	 * block-based checkout page -- which every new WooCommerce store has.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Block registry.
	 */
	public function register_block_method( $registry ): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}

		$registry->register( new BlocksSupport() );
	}

	// --- The order screen ------------------------------------------------------------

	/**
	 * A box on the order edit screen showing what LINE Pay did with this order.
	 *
	 * Works with orders stored as posts and with HPOS: the screen id comes
	 * from WooCommerce rather than being assumed to be shop_order.
	 */
	public function add_order_meta_box(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'mofoline-pay',
			__( 'LINE Pay', 'moksa-for-line' ),
			array( $this, 'render_order_meta_box' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * The box's stylesheet, on the order screen only.
	 */
	public function enqueue_order_screen(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$orders = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		if ( ! $screen || $screen->id !== $orders ) {
			return;
		}

		wp_enqueue_style(
			'mofoline-pay-box',
			MOFOLINE_URL . 'assets/css/pay-box.css',
			array(),
			AdminModule::asset_version( 'assets/css/pay-box.css' )
		);
	}

	/**
	 * @param \WP_Post|\WC_Order $post_or_order Whatever the screen hands over.
	 */
	public function render_order_meta_box( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );

		if ( ! $order ) {
			return;
		}

		if ( 'mofoline_pay' !== $order->get_payment_method() ) {
			echo '<p class="description">' . esc_html__( 'This order was not paid with LINE Pay.', 'moksa-for-line' ) . '</p>';

			return;
		}

		$payment = Payments::by_wc_order( $order->get_id() );

		if ( ! $payment ) {
			echo '<p class="description">' . esc_html__( 'No LINE Pay record exists for this order. The payment may never have been started.', 'moksa-for-line' ) . '</p>';

			return;
		}

		$statuses = array(
			'created'            => __( 'Created', 'moksa-for-line' ),
			'pending'            => __( 'Waiting for the customer', 'moksa-for-line' ),
			'authorized'         => __( 'Authorised, not yet captured', 'moksa-for-line' ),
			'captured'           => __( 'Paid', 'moksa-for-line' ),
			'partially_refunded' => __( 'Partly refunded', 'moksa-for-line' ),
			'refunded'           => __( 'Refunded', 'moksa-for-line' ),
			'void'               => __( 'Voided', 'moksa-for-line' ),
			'cancelled'          => __( 'Cancelled by the customer', 'moksa-for-line' ),
			'expired'            => __( 'Expired unpaid', 'moksa-for-line' ),
			'failed'             => __( 'Failed', 'moksa-for-line' ),
		);

		$status   = (string) $payment->status;
		$label    = isset( $statuses[ $status ] ) ? $statuses[ $status ] : $status;
		$paid     = in_array( $status, array( 'captured', 'partially_refunded', 'refunded' ), true );
		$refunded = (float) $payment->refunded;
		$currency = (string) $payment->currency;
		?>
		<div class="moksa-pay-box">
			<p class="moksa-pay-box__status moksa-pay-box__status--<?php echo esc_attr( $paid ? 'paid' : 'open' ); ?>">
				<strong><?php echo esc_html( $label ); ?></strong>
				<?php if ( Options::get( 'pay_sandbox' ) ) : ?>
					<span class="moksa-pay-box__sandbox"><?php esc_html_e( 'Sandbox', 'moksa-for-line' ); ?></span>
				<?php endif; ?>
			</p>

			<dl class="moksa-pay-box__facts">
				<dt><?php esc_html_e( 'Amount', 'moksa-for-line' ); ?></dt>
				<dd><?php echo esc_html( self::money( (float) $payment->amount, $currency ) ); ?></dd>

				<?php if ( $refunded > 0 ) : ?>
					<dt><?php esc_html_e( 'Refunded', 'moksa-for-line' ); ?></dt>
					<dd><?php echo esc_html( self::money( $refunded, $currency ) ); ?></dd>
				<?php endif; ?>

				<dt><?php esc_html_e( 'Transaction', 'moksa-for-line' ); ?></dt>
				<dd>
					<?php if ( '' !== (string) $payment->transaction_id ) : ?>
						<code><?php echo esc_html( (string) $payment->transaction_id ); ?></code>
					<?php else : ?>
						<span class="description"><?php esc_html_e( 'None yet', 'moksa-for-line' ); ?></span>
					<?php endif; ?>
				</dd>

				<dt><?php esc_html_e( 'Reference', 'moksa-for-line' ); ?></dt>
				<dd><code><?php echo esc_html( (string) $payment->order_ref ); ?></code></dd>
			</dl>

			<?php if ( 'pending' === $status ) : ?>
				<p class="description">
					<?php esc_html_e( 'The customer was sent to LINE Pay and has not come back. Unfinished payments are checked hourly and expire on their own.', 'moksa-for-line' ); ?>
				</p>
			<?php elseif ( 'authorized' === $status ) : ?>
				<p class="description">
					<?php esc_html_e( 'The money is held, not taken. Capture it with the order action "Capture LINE Pay payment" before shipping, or it is released when the order is cancelled. An expired authorisation can no longer be captured.', 'moksa-for-line' ); ?>
				</p>
			<?php endif; ?>

			<p>
				<a href="<?php echo esc_url( Options::get( 'pay_sandbox' ) ? 'https://sandbox-web-pay.line.me/web/' : 'https://pay.line.me/portal/' ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Open the LINE Pay merchant centre', 'moksa-for-line' ); ?> &rarr;
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * An amount with its currency, without WooCommerce's markup.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency ISO code.
	 */
	private static function money( float $amount, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
		}

		return number_format( $amount, 0 ) . ' ' . $currency;
	}

	// --- What the customer is told -------------------------------------------------------

	/**
	 * The thank-you page, for an order whose payment did not finish.
	 *
	 * WooCommerce says "Thank you. Your order has been received." for every
	 * order that reaches this page, including one the customer abandoned at
	 * LINE Pay. Saying so is kinder than letting them find out later.
	 *
	 * @param string    $text  WooCommerce's line.
	 * @param \WC_Order $order The order, when there is one.
	 * @return string
	 */
	public function thankyou_text( $text, $order ) {
		if ( ! $order instanceof \WC_Order || 'mofoline_pay' !== $order->get_payment_method() ) {
			return $text;
		}

		$note = self::unfinished_note( $order );

		return '' !== $note ? $note : $text;
	}

	/**
	 * The same note on the order's own page under My Account.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function order_details_note( $order ): void {
		if ( ! $order instanceof \WC_Order || 'mofoline_pay' !== $order->get_payment_method() ) {
			return;
		}

		$note = self::unfinished_note( $order );

		if ( '' !== $note ) {
			echo '<p class="mofoline-notice">' . esc_html( $note ) . '</p>';
		}
	}

	/**
	 * A plain sentence about a payment that has not completed, or '' when it has.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function unfinished_note( \WC_Order $order ): string {
		switch ( $order->get_status() ) {
			case 'pending':
				return __( 'Your order is in, but the LINE Pay payment did not go through. You can pay for it again from your account.', 'moksa-for-line' );
			case 'on-hold':
				return __( 'Your order is in and we are waiting for LINE Pay to confirm the payment. This usually takes a moment.', 'moksa-for-line' );
			default:
				return '';
		}
	}

	// --- Return endpoints ---------------------------------------------------------

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/pay/return',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( $this, 'handle_return' ),
				// The order reference -- the order number plus eight random
				// characters, issued when the payment was reserved -- is the
				// credential, and the result is then verified against LINE
				// Pay. No site session is required, which matters because the
				// customer may return inside the LINE in-app browser without
				// cookies.
				'permission_callback' => array( $this, 'verify_order_ref' ),
				'args'                => array(
					'order_ref' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/pay/cancel',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( $this, 'handle_cancel' ),
				'permission_callback' => array( $this, 'verify_order_ref' ),
				'args'                => array(
					'order_ref' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Whether the request names a payment this site reserved.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function verify_order_ref( WP_REST_Request $request ) {
		$order_ref = (string) $request->get_param( 'order_ref' );

		if ( '' === $order_ref || ! Payments::by_order_ref( $order_ref ) ) {
			return new WP_Error( 'mofoline_pay_unknown', __( 'That payment could not be found.', 'moksa-for-line' ), array( 'status' => 404 ) );
		}

		return true;
	}

	/**
	 * The customer came back from LINE Pay.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function handle_return( WP_REST_Request $request ) {
		$order_ref      = (string) $request->get_param( 'order_ref' );
		$transaction_id = (string) $request->get_param( 'transactionId' );

		$payment = Payments::by_order_ref( $order_ref );

		if ( ! $payment ) {
			return $this->redirect( home_url(), __( 'That payment could not be found.', 'moksa-for-line' ) );
		}

		$result = self::complete( (int) $payment->id, $transaction_id );

		$payment = Payments::by_order_ref( $order_ref );

		if ( is_wp_error( $result ) ) {
			return $this->redirect( self::failure_url( $payment ), $result->get_error_message() );
		}

		return $this->redirect( self::success_url( $payment ) );
	}

	/**
	 * The customer backed out on LINE Pay's side.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function handle_cancel( WP_REST_Request $request ) {
		$payment = Payments::by_order_ref( (string) $request->get_param( 'order_ref' ) );

		// Only a payment that has not been taken can be cancelled from the
		// browser; a paid or held one is settled through the order.
		// 'confirming' is left alone: LINE Pay may already have taken the
		// money, and a cancelled row is never looked at again by reconcile().
		if ( $payment && in_array( (string) $payment->status, array( 'created', 'pending' ), true ) ) {
			Payments::update( (int) $payment->id, array( 'status' => 'cancelled' ) );

			if ( (int) $payment->wc_order_id && function_exists( 'wc_get_order' ) ) {
				$order = wc_get_order( (int) $payment->wc_order_id );

				if ( $order ) {
					$order->add_order_note( __( 'The customer cancelled the LINE Pay payment.', 'moksa-for-line' ) );
				}
			}
		}

		return $this->redirect( self::failure_url( $payment ), __( 'The payment was cancelled.', 'moksa-for-line' ) );
	}

	// --- Completion ---------------------------------------------------------------

	/**
	 * Confirm a reserved payment and settle whatever it belongs to.
	 *
	 * Safe to call more than once: an already-completed payment returns
	 * success without contacting LINE Pay again.
	 *
	 * @param int    $payment_id     Local payment row id.
	 * @param string $transaction_id Transaction id from LINE Pay, if supplied.
	 * @return true|WP_Error
	 */
	public static function complete( int $payment_id, string $transaction_id = '' ) {
		$payment = self::row( $payment_id );

		if ( ! $payment ) {
			return new WP_Error( 'mofoline_pay_missing', __( 'That payment could not be found.', 'moksa-for-line' ) );
		}

		if ( in_array( $payment->status, array( 'captured', 'authorized' ), true ) ) {
			return true;
		}

		$order_id = (int) $payment->wc_order_id;

		// One confirmation per order at a time: two tabs, or a tab and the
		// hourly reconcile, must not both take money for the same order.
		if ( $order_id > 0 && ! self::lock_order( $order_id ) ) {
			return new WP_Error(
				'mofoline_pay_in_progress',
				__( 'This payment is already being confirmed. Please wait a moment and refresh.', 'moksa-for-line' )
			);
		}

		try {
			return self::confirm_locked( $payment, $transaction_id );
		} finally {
			if ( $order_id > 0 ) {
				self::unlock_order( $order_id );
			}
		}
	}

	/**
	 * The body of complete(), run while the order lock is held.
	 *
	 * @param object $payment        Payment row.
	 * @param string $transaction_id Transaction id from LINE Pay, if supplied.
	 * @return true|WP_Error
	 */
	private static function confirm_locked( $payment, string $transaction_id ) {
		$payment_id = (int) $payment->id;
		$order_id   = (int) $payment->wc_order_id;

		if ( '' === $transaction_id ) {
			$transaction_id = (string) $payment->transaction_id;
		}

		if ( '' === $transaction_id ) {
			return new WP_Error(
				'mofoline_pay_no_transaction',
				__( 'LINE Pay did not identify this transaction.', 'moksa-for-line' )
			);
		}

		// The transaction was named when the payment was reserved; the one in
		// the return URL has to be that one.
		if ( '' !== (string) $payment->transaction_id && $transaction_id !== (string) $payment->transaction_id ) {
			Logger::warning(
				'A LINE Pay return named a different transaction from the one reserved',
				array(
					'payment'   => $payment_id,
					'reserved'  => (string) $payment->transaction_id,
					'presented' => $transaction_id,
				),
				'pay'
			);

			return new WP_Error(
				'mofoline_pay_transaction_mismatch',
				__( 'This return does not belong to that payment.', 'moksa-for-line' )
			);
		}

		// Read the order fresh, under the lock: a payment for an order that is
		// already paid is never confirmed. An unconfirmed reservation is not a
		// charge, so leaving it is enough -- LINE Pay lets it lapse.
		if ( $order_id > 0 ) {
			$order = self::fresh_order( $order_id );

			if ( $order && $order->is_paid() ) {
				Payments::update( $payment_id, array( 'status' => 'superseded' ) );

				$order->add_order_note(
					sprintf(
						/* translators: %s: LINE Pay order reference. */
						__( 'A second LINE Pay payment (%s) was started for this order after it was already paid. It was not confirmed, so the customer was not charged twice.', 'moksa-for-line' ),
						(string) $payment->order_ref
					)
				);

				Logger::warning( 'Skipped confirming a LINE Pay payment for an order that is already paid', array( 'order_ref' => (string) $payment->order_ref ), 'pay' );

				return new WP_Error(
					'mofoline_pay_already_paid',
					__( 'This order has already been paid. This payment was not taken.', 'moksa-for-line' )
				);
			}
		}

		if ( ! Payments::claim_for_confirm( $payment_id ) ) {
			// Someone else is confirming, or already has.
			$fresh = self::row( $payment_id );

			if ( $fresh && in_array( $fresh->status, array( 'captured', 'authorized' ), true ) ) {
				return true;
			}

			return new WP_Error(
				'mofoline_pay_in_progress',
				__( 'This payment is already being confirmed. Please wait a moment and refresh.', 'moksa-for-line' )
			);
		}

		$result = LinePayClient::confirm(
			$transaction_id,
			(float) $payment->amount,
			(string) $payment->currency
		);

		if ( is_wp_error( $result ) ) {
			// 1165 is "already refunded": the money went back, so the order
			// must not be marked paid.
			if ( 'mofoline_pay_1165' === $result->get_error_code() ) {
				Payments::update(
					$payment_id,
					array(
						'status'         => 'refunded',
						'transaction_id' => $transaction_id,
					)
				);

				if ( $order_id > 0 ) {
					$order = self::fresh_order( $order_id );

					if ( $order ) {
						$order->add_order_note( __( 'LINE Pay reports this payment as already refunded, so the order was not marked as paid.', 'moksa-for-line' ) );
					}
				}

				return $result;
			}

			Payments::release( $payment_id );

			return $result;
		}

		// Payments are always captured on confirm (1.0.1): a reservation that
		// is only authorised needs a capture step 1.0.0 never provided.
		Payments::update(
			$payment_id,
			array(
				'transaction_id' => $transaction_id,
				'status'         => 'captured',
				'raw'            => $result,
			)
		);

		self::settle( $payment_id );

		return true;
	}

	/**
	 * Take the per-order lock.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	private static function lock_order( int $order_id ): bool {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		return \WP_Upgrader::create_lock( 'mofoline_pay_order_' . $order_id, 120 );
	}

	/**
	 * Release the per-order lock.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	private static function unlock_order( int $order_id ): void {
		\WP_Upgrader::release_lock( 'mofoline_pay_order_' . $order_id );
	}

	/**
	 * Load an order bypassing the object cache, so a status another request
	 * wrote a moment ago is seen.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return \WC_Order|null
	 */
	private static function fresh_order( int $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		clean_post_cache( $order_id );
		wp_cache_delete( $order_id, 'orders' );

		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) && function_exists( 'wc_get_container' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}

		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Mark whatever the payment belongs to as paid.
	 *
	 * Only an order still waiting for payment (pending or on-hold) is moved
	 * on. Money that arrives for an order in any other state -- cancelled,
	 * refunded, failed, or already paid by another payment -- is handed back
	 * automatically, because stock and coupon use were already released when
	 * the order left the waiting states, and reviving it would oversell.
	 *
	 * @param int $payment_id Payment row id.
	 */
	private static function settle( int $payment_id ): void {
		$payment = self::row( $payment_id );

		if ( ! $payment ) {
			return;
		}

		if ( (int) $payment->wc_order_id > 0 && function_exists( 'wc_get_order' ) ) {
			$order = self::fresh_order( (int) $payment->wc_order_id );

			if ( ! $order ) {
				return;
			}

			$waiting = in_array( $order->get_status(), array( 'pending', 'on-hold' ), true );

			if ( ! $waiting || $order->is_paid() ) {
				self::give_back( $payment, $order );

				return;
			}

			if ( 'authorized' === $payment->status ) {
				// Left over from 1.0.0 with capture turned off: the money is
				// only held. Keep the order on hold until it is captured.
				$order->update_status( 'on-hold', __( 'LINE Pay authorised the payment but it has not been captured. Use the order action "Capture LINE Pay payment" before shipping.', 'moksa-for-line' ) );

				return;
			}

			$order->payment_complete( (string) $payment->transaction_id );
			$order->add_order_note(
				sprintf(
					/* translators: %s: LINE Pay transaction id. */
					__( 'LINE Pay confirmed. Transaction %s.', 'moksa-for-line' ),
					(string) $payment->transaction_id
				)
			);
		}

		self::announce( $payment );
	}

	/**
	 * Hand back money that arrived for an order no longer waiting for it.
	 *
	 * @param object    $payment Payment row.
	 * @param \WC_Order $order   The order.
	 */
	private static function give_back( $payment, \WC_Order $order ): void {
		$status = $order->get_status();

		if ( 'authorized' === $payment->status ) {
			$result = LinePayClient::void( (string) $payment->transaction_id );
			$done   = 'void';
		} else {
			$result = LinePayClient::refund( (string) $payment->transaction_id, null, (string) $payment->currency );
			$done   = 'refunded';
		}

		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: order status, 2: amount and currency, 3: error message. */
					__( 'LINE Pay took %2$s for this order while it was %1$s, and the automatic refund failed: %3$s Refund it by hand in the LINE Pay merchant centre.', 'moksa-for-line' ),
					wc_get_order_status_name( $status ),
					self::money( (float) $payment->amount, (string) $payment->currency ),
					$result->get_error_message()
				)
			);

			Logger::error(
				'Could not hand back a LINE Pay payment for an order that was not waiting for payment',
				array(
					'order_ref' => (string) $payment->order_ref,
					'status'    => $status,
				),
				'pay'
			);

			return;
		}

		Payments::update(
			(int) $payment->id,
			array(
				'status'   => $done,
				'refunded' => 'refunded' === $done ? (float) $payment->amount : 0,
			)
		);

		$order->add_order_note(
			sprintf(
				/* translators: 1: order status, 2: amount and currency. */
				__( 'LINE Pay took %2$s for this order while it was %1$s. The order was left as it was and the money was returned to the customer automatically.', 'moksa-for-line' ),
				wc_get_order_status_name( $status ),
				self::money( (float) $payment->amount, (string) $payment->currency )
			)
		);

		Logger::warning(
			'Returned a LINE Pay payment for an order that was not waiting for payment',
			array(
				'order_ref' => (string) $payment->order_ref,
				'status'    => $status,
			),
			'pay'
		);
	}

	/**
	 * Send the receipt and fire the completion hook.
	 *
	 * @param object $payment Payment row.
	 */
	private static function announce( $payment ): void {
		// Tell the customer in LINE when we know who they are.
		if ( '' !== (string) $payment->line_user_id ) {
			$receipt = MessagingClient::text(
				sprintf(
					/* translators: 1: amount, 2: currency, 3: order reference. */
					__( 'Payment received: %1$s %2$s (order %3$s). Thank you!', 'moksa-for-line' ),
					number_format_i18n( (float) $payment->amount, in_array( $payment->currency, array( 'TWD', 'JPY', 'KRW' ), true ) ? 0 : 2 ),
					(string) $payment->currency,
					(string) $payment->order_ref
				)
			);

			$sent = MessagingClient::push(
				(string) $payment->line_user_id,
				array( $receipt ),
				array( 'retry_key' => MessagingClient::retry_key( 'receipt-' . $payment->order_ref ) )
			);

			Logger::capture( $sent, 'Could not send the LINE Pay receipt', 'pay' );
		}

		/**
		 * Fires when a LINE Pay payment is settled.
		 *
		 * @param object $payment Payment row.
		 */
		do_action( 'mofoline_payment_completed', $payment );
	}

	/**
	 * Reload a payment row.
	 *
	 * @param int $payment_id Row id.
	 * @return object|null
	 */
	private static function row( int $payment_id ) {
		$table = Payments::table();

		return Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE id = %d', $table, $payment_id ) );
	}

	// --- Reconciliation --------------------------------------------------------------

	/**
	 * Ask LINE Pay about reservations that never came back.
	 *
	 * Customers close the tab, lose signal, or get interrupted mid-payment.
	 * Without this, money is taken and the order stays unpaid.
	 */
	public function reconcile(): void {
		foreach ( Payments::stale() as $payment ) {
			// A customer who approved the payment on LINE Pay but never came
			// back is not visible to the payments lookup until it is
			// confirmed; the request-status check is what sees it.
			if ( in_array( (string) $payment->status, array( 'created', 'pending' ), true ) && '' !== (string) $payment->transaction_id ) {
				$check = LinePayClient::check_status( (string) $payment->transaction_id );

				if ( ! is_wp_error( $check ) ) {
					$done = self::complete( (int) $payment->id, (string) $payment->transaction_id );

					Logger::info(
						'Confirmed a payment the customer approved but never returned from',
						array(
							'order_ref' => (string) $payment->order_ref,
							'result'    => is_wp_error( $done ) ? $done->get_error_code() : 'ok',
						),
						'pay'
					);

					continue;
				}
			}

			$details = LinePayClient::details( (string) $payment->transaction_id, (string) $payment->order_ref );

			if ( is_wp_error( $details ) ) {
				// 1150 means LINE Pay has no such transaction: the customer
				// never paid, so the reservation can be retired.
				if ( 'mofoline_pay_1150' === $details->get_error_code() ) {
					Payments::update( (int) $payment->id, array( 'status' => 'expired' ) );
				}

				continue;
			}

			// details returns a list; the first entry is this order.
			$entry = isset( $details[0] ) && is_array( $details[0] ) ? $details[0] : $details;

			$transaction_id = isset( $entry['transactionId'] ) ? (string) $entry['transactionId'] : (string) $payment->transaction_id;
			$status         = isset( $entry['payStatus'] ) ? (string) $entry['payStatus'] : '';

			if ( in_array( $status, array( 'CAPTURE', 'AUTHORIZATION' ), true ) ) {
				$order_id = (int) $payment->wc_order_id;

				if ( $order_id > 0 && ! self::lock_order( $order_id ) ) {
					continue;
				}

				try {
					Payments::update(
						(int) $payment->id,
						array(
							'transaction_id' => $transaction_id,
							'status'         => 'CAPTURE' === $status ? 'captured' : 'authorized',
							'raw'            => $entry,
						)
					);

					self::settle( (int) $payment->id );
				} finally {
					if ( $order_id > 0 ) {
						self::unlock_order( $order_id );
					}
				}

				Logger::info(
					'Recovered a payment the customer never returned from',
					array( 'order_ref' => (string) $payment->order_ref ),
					'pay'
				);

				continue;
			}

			if ( 'VOID' === $status || 'EXPIRED' === $status ) {
				Payments::update( (int) $payment->id, array( 'status' => strtolower( $status ) ) );
			}
		}
	}

	/**
	 * Release the authorisation when an unpaid order is cancelled.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function void_on_cancel( $order_id ): void {
		$payment = Payments::by_wc_order( (int) $order_id, array( 'authorized' ) );

		if ( ! $payment || '' === (string) $payment->transaction_id ) {
			return;
		}

		$result = LinePayClient::void( (string) $payment->transaction_id );

		if ( is_wp_error( $result ) ) {
			Logger::capture( $result, 'Could not void a LINE Pay authorisation', 'pay' );

			return;
		}

		Payments::update( (int) $payment->id, array( 'status' => 'void' ) );
	}

	// --- Authorisations left over from 1.0.0 -------------------------------------

	/**
	 * Offer "Capture LINE Pay payment" on an order whose payment is only held.
	 *
	 * @param array          $actions Order actions.
	 * @param \WC_Order|null $order   The order (WC 8.1+ passes it).
	 * @return array
	 */
	public function order_actions( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			global $theorder;
			$order = $theorder instanceof \WC_Order ? $theorder : null;
		}

		if ( $order && Payments::by_wc_order( (int) $order->get_id(), array( 'authorized' ) ) ) {
			$actions['mofoline_pay_capture'] = __( 'Capture LINE Pay payment', 'moksa-for-line' );
		}

		return $actions;
	}

	/**
	 * Capture a held payment from the order screen.
	 *
	 * The order action runs inside the order save, which has already checked
	 * the nonce and the edit capability for this order.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function capture_from_order( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$order_id = (int) $order->get_id();
		$payment  = Payments::by_wc_order( $order_id, array( 'authorized' ) );

		if ( ! $payment ) {
			return;
		}

		if ( ! self::lock_order( $order_id ) ) {
			return;
		}

		try {
			$result = LinePayClient::capture( (string) $payment->transaction_id, (float) $payment->amount, (string) $payment->currency );

			if ( is_wp_error( $result ) ) {
				$message = sprintf(
					/* translators: %s: error message from LINE Pay. */
					__( 'LINE Pay could not capture this payment: %s If the authorisation has expired, the money can no longer be taken -- collect payment from the customer again.', 'moksa-for-line' ),
					$result->get_error_message()
				);

				$order->add_order_note( $message );

				if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
					\WC_Admin_Meta_Boxes::add_error( $message );
				}

				return;
			}

			Payments::update(
				(int) $payment->id,
				array(
					'status' => 'captured',
					'raw'    => $result,
				)
			);

			$fresh = self::fresh_order( $order_id );

			if ( $fresh && ! $fresh->is_paid() && in_array( $fresh->get_status(), array( 'pending', 'on-hold' ), true ) ) {
				$fresh->payment_complete( (string) $payment->transaction_id );
			}

			( $fresh ? $fresh : $order )->add_order_note( __( 'LINE Pay payment captured.', 'moksa-for-line' ) );
		} finally {
			self::unlock_order( $order_id );
		}
	}

	/**
	 * Payments 1.0.0 may have recorded wrongly. Listed for the shop to check;
	 * nothing is changed automatically.
	 *
	 * - Held, not captured, on an order marked paid (capture was turned off,
	 *   and 1.0.0 had no way to capture).
	 * - Marked captured with no LINE Pay response stored: 1.0.0 took return
	 *   code 1165 to mean "already captured" when it means "already refunded",
	 *   and that path saved no response.
	 *
	 * @return array<int,array{order_id:int,order_ref:string,reason:string}>
	 */
	public static function suspicious(): array {
		$found = array();

		if ( ! function_exists( 'wc_get_order' ) ) {
			return $found;
		}

		foreach ( Payments::suspicious_rows() as $row ) {
			$order = wc_get_order( (int) $row->wc_order_id );

			if ( ! $order || ! $order->is_paid() ) {
				continue;
			}

			$found[] = array(
				'order_id'  => (int) $row->wc_order_id,
				'order_ref' => (string) $row->order_ref,
				'reason'    => 'authorized' === $row->status
					? __( 'Authorised but never captured -- the money may never have been taken.', 'moksa-for-line' )
					: __( 'Recorded as paid from a LINE Pay reply that actually means "already refunded".', 'moksa-for-line' ),
			);
		}

		return $found;
	}

	/**
	 * Tell the shop about those payments on the WooCommerce and LINE screens.
	 */
	public function suspicious_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || false === strpos( (string) $screen->id, 'moksa-for-line' ) ) {
			return;
		}

		$found = get_transient( 'mofoline_pay_suspicious' );

		if ( false === $found ) {
			$found = self::suspicious();
			set_transient( 'mofoline_pay_suspicious', $found, HOUR_IN_SECONDS );
		}

		if ( empty( $found ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Moksa for LINE: please check these LINE Pay orders', 'moksa-for-line' ) . '</strong></p><p>'
			. esc_html__( 'Version 1.0.0 could mark some LINE Pay orders as paid when the money was not taken. Compare each one with the LINE Pay merchant centre. Nothing has been changed.', 'moksa-for-line' )
			. '</p><ul>';

		foreach ( $found as $item ) {
			$order = wc_get_order( (int) $item['order_id'] );
			$link  = $order ? $order->get_edit_order_url() : '';

			printf(
				'<li><a href="%1$s">#%2$s</a> (%3$s) &mdash; %4$s</li>',
				esc_url( $link ),
				esc_html( $order ? $order->get_order_number() : (string) $item['order_id'] ),
				esc_html( $item['order_ref'] ),
				esc_html( $item['reason'] )
			);
		}

		echo '</ul></div>';
	}

	// --- Standalone payment links ------------------------------------------------

	/**
	 * Reserve a payment that is not attached to a WooCommerce order, and
	 * return a URL that can be pasted into a chat, a rich menu or a Flex button.
	 *
	 * @param float  $amount       Amount to charge.
	 * @param string $title        What the customer is paying for.
	 * @param string $line_user_id Optional: who to send the receipt to.
	 * @return array{url:string,order_ref:string}|WP_Error
	 */
	public static function create_link( float $amount, string $title, string $line_user_id = '' ) {
		$currency = (string) Options::get( 'pay_currency' );
		$amount_i = LinePayClient::format_amount( $amount, $currency );

		if ( $amount_i <= 0 ) {
			return new WP_Error( 'mofoline_pay_bad_amount', __( 'Enter an amount greater than zero.', 'moksa-for-line' ) );
		}

		$order_ref  = Payments::new_reference( 'LINK' );
		$payment_id = Payments::create(
			array(
				'order_ref'    => $order_ref,
				'source'       => 'link',
				'amount'       => (float) $amount_i,
				'currency'     => $currency,
				'line_user_id' => $line_user_id,
			)
		);

		if ( ! $payment_id ) {
			return new WP_Error( 'mofoline_pay_store_failed', __( 'The payment could not be recorded.', 'moksa-for-line' ) );
		}

		$title = '' !== trim( $title ) ? $title : get_bloginfo( 'name' );

		$result = LinePayClient::request_payment(
			array(
				'amount'       => $amount_i,
				'currency'     => $currency,
				'orderId'      => $order_ref,
				'packages'     => array(
					array(
						'id'       => 'link',
						'amount'   => $amount_i,
						'name'     => mb_substr( $title, 0, 100 ),
						'products' => array(
							array(
								'name'     => mb_substr( $title, 0, 100 ),
								'quantity' => 1,
								'price'    => $amount_i,
							),
						),
					),
				),
				'redirectUrls' => array(
					'confirmUrl' => self::return_url( $order_ref ),
					'cancelUrl'  => self::cancel_url( $order_ref ),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			Payments::update( $payment_id, array( 'status' => 'failed' ) );

			return $result;
		}

		$url = isset( $result['paymentUrl']['web'] ) ? (string) $result['paymentUrl']['web'] : '';

		Payments::update(
			$payment_id,
			array(
				'transaction_id' => isset( $result['transactionId'] ) ? (string) $result['transactionId'] : '',
				'payment_url'    => $url,
				'status'         => 'pending',
				'raw'            => $result,
			)
		);

		if ( '' === $url ) {
			return new WP_Error( 'mofoline_pay_no_url', __( 'LINE Pay did not return a payment URL.', 'moksa-for-line' ) );
		}

		return array(
			'url'       => $url,
			'order_ref' => $order_ref,
		);
	}

	/**
	 * Create a payment link from the admin screen, optionally pushing it to a
	 * customer as a Flex message.
	 */
	public function ajax_create_link(): void {
		check_ajax_referer( 'mofoline_admin', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot create payment links.', 'moksa-for-line' ) ), 403 );
		}

		$amount  = Ajax::number( 'amount' );
		$title   = Ajax::text( 'title' );
		$send_to = Ajax::text( 'line_user_id' );

		$link = self::create_link( $amount, $title, $send_to );

		Ajax::bail( $link );

		if ( '' !== $send_to ) {
			$sent = MessagingClient::push( $send_to, array( self::payment_bubble( $title, $amount, $link['url'] ) ) );

			if ( is_wp_error( $sent ) ) {
				wp_send_json_success(
					array(
						'url'     => $link['url'],
						'message' => sprintf(
							/* translators: %s: error detail. */
							__( 'The link was created, but LINE would not deliver it: %s', 'moksa-for-line' ),
							$sent->get_error_message()
						),
					)
				);
			}
		}

		wp_send_json_success(
			array(
				'url'     => $link['url'],
				'message' => __( 'Payment link created.', 'moksa-for-line' ),
			)
		);
	}

	/**
	 * A small Flex bubble carrying a payment button.
	 *
	 * @param string $title  What is being paid for.
	 * @param float  $amount Amount.
	 * @param string $url    Payment URL.
	 * @return array
	 */
	public static function payment_bubble( string $title, float $amount, string $url ): array {
		$currency = (string) Options::get( 'pay_currency' );
		$display  = sprintf(
			'%s %s',
			$currency,
			number_format_i18n( $amount, in_array( $currency, array( 'TWD', 'JPY', 'KRW' ), true ) ? 0 : 2 )
		);

		return MessagingClient::flex(
			sprintf(
				/* translators: 1: item title, 2: formatted amount. */
				__( 'Payment request: %1$s %2$s', 'moksa-for-line' ),
				$title,
				$display
			),
			array(
				'type'   => 'bubble',
				'body'   => array(
					'type'     => 'box',
					'layout'   => 'vertical',
					'spacing'  => 'md',
					'contents' => array(
						array(
							'type'  => 'text',
							'text'  => __( 'Payment request', 'moksa-for-line' ),
							'size'  => 'sm',
							'color' => '#888888',
						),
						array(
							'type'   => 'text',
							'text'   => mb_substr( '' !== $title ? $title : get_bloginfo( 'name' ), 0, 60 ),
							'weight' => 'bold',
							'size'   => 'lg',
							'wrap'   => true,
						),
						array(
							'type'   => 'text',
							'text'   => $display,
							'size'   => 'xl',
							'weight' => 'bold',
						),
					),
				),
				'footer' => array(
					'type'     => 'box',
					'layout'   => 'vertical',
					'contents' => array(
						array(
							'type'   => 'button',
							'style'  => 'primary',
							'color'  => '#06C755',
							'action' => array(
								'type'  => 'uri',
								'label' => __( 'Pay with LINE Pay', 'moksa-for-line' ),
								'uri'   => $url,
							),
						),
					),
				),
			)
		);
	}

	// --- URLs ------------------------------------------------------------------------

	/**
	 * Where LINE Pay sends a customer who paid.
	 *
	 * @param string $order_ref Order reference.
	 */
	public static function return_url( string $order_ref ): string {
		return add_query_arg( 'order_ref', rawurlencode( $order_ref ), rest_url( self::NAMESPACE_V1 . '/pay/return' ) );
	}

	/**
	 * Where LINE Pay sends a customer who cancelled.
	 *
	 * @param string $order_ref Order reference.
	 */
	public static function cancel_url( string $order_ref ): string {
		return add_query_arg( 'order_ref', rawurlencode( $order_ref ), rest_url( self::NAMESPACE_V1 . '/pay/cancel' ) );
	}

	/**
	 * Where to land a customer after a successful payment.
	 *
	 * @param object|null $payment Payment row.
	 */
	private static function success_url( $payment ): string {
		if ( $payment && (int) $payment->wc_order_id > 0 && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $payment->wc_order_id );

			if ( $order ) {
				return $order->get_checkout_order_received_url();
			}
		}

		/**
		 * Filter where a standalone payment link lands after success.
		 *
		 * @param string      $url     Destination.
		 * @param object|null $payment Payment row.
		 */
		return apply_filters( 'mofoline_pay_success_url', home_url(), $payment );
	}

	/**
	 * Where to land a customer whose payment failed or was cancelled.
	 *
	 * @param object|null $payment Payment row.
	 */
	private static function failure_url( $payment ): string {
		if ( $payment && (int) $payment->wc_order_id > 0 && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $payment->wc_order_id );

			if ( $order ) {
				return $order->get_checkout_payment_url();
			}
		}

		/**
		 * Filter where a standalone payment link lands after failure.
		 *
		 * @param string      $url     Destination.
		 * @param object|null $payment Payment row.
		 */
		return apply_filters( 'mofoline_pay_failure_url', home_url(), $payment );
	}

	/**
	 * Redirect out of a REST callback.
	 *
	 * @param string $url     Destination.
	 * @param string $message Optional notice to carry through.
	 * @return WP_REST_Response
	 */
	private function redirect( string $url, string $message = '' ): WP_REST_Response {
		if ( '' !== $message ) {
			$url = add_query_arg( 'moksa_pay_message', rawurlencode( $message ), $url );
		}

		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', wp_sanitize_redirect( $url ) );

		return $response;
	}
}
