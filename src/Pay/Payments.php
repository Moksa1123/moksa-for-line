<?php
/**
 * Payment records.
 *
 * The amount to confirm is read back from this table, never recomputed from
 * the cart or order at confirm time: LINE Pay rejects a confirm whose amount
 * differs from the reservation, and a cart that changed in another tab would
 * otherwise break checkout in a way that is very hard to diagnose.
 *
 * @package Mofoline
 */

namespace Mofoline\Pay;

use Mofoline\Support\Db;
use Mofoline\Support\Migrator;

defined( 'ABSPATH' ) || exit;

class Payments {

	public static function table(): string {
		return Migrator::table( 'payments' );
	}

	/**
	 * Create a payment row.
	 *
	 * @param array $fields order_ref, wc_order_id, source, amount, currency,
	 *                      line_user_id.
	 * @return int Row id.
	 */
	public static function create( array $fields ): int {
		$now = current_time( 'mysql', true );

		Db::insert(
			self::table(),
			array(
				'order_ref'    => (string) ( $fields['order_ref'] ?? '' ),
				'wc_order_id'  => (int) ( $fields['wc_order_id'] ?? 0 ),
				'source'       => (string) ( $fields['source'] ?? 'woocommerce' ),
				'amount'       => (float) ( $fields['amount'] ?? 0 ),
				'currency'     => (string) ( $fields['currency'] ?? 'TWD' ),
				'status'       => 'created',
				'line_user_id' => (string) ( $fields['line_user_id'] ?? '' ),
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%d', '%s', '%f', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) Db::insert_id();
	}

	/**
	 * Update a payment row.
	 *
	 * @param int   $id     Row id.
	 * @param array $fields Columns to change.
	 */
	public static function update( int $id, array $fields ): void {
		$writable = array(
			'transaction_id' => '%s',
			'status'         => '%s',
			'payment_url'    => '%s',
			'reg_key'        => '%s',
			'refunded'       => '%f',
			'raw'            => '%s',
			'line_user_id'   => '%s',
		);

		$data   = array();
		$format = array();

		foreach ( $writable as $column => $spec ) {
			if ( array_key_exists( $column, $fields ) ) {
				$data[ $column ] = 'raw' === $column && is_array( $fields[ $column ] )
					? wp_json_encode( self::slim( $fields[ $column ] ) )
					: $fields[ $column ];
				$format[]        = $spec;
			}
		}

		if ( empty( $data ) ) {
			return;
		}

		$data['updated_at'] = current_time( 'mysql', true );
		$format[]           = '%s';

		Db::update( self::table(), $data, array( 'id' => $id ), $format, array( '%d' ) );
	}

	/**
	 * Keep only the parts of a LINE Pay response the shop needs to audit a
	 * payment. The reservation's paymentAccessToken and the card details in
	 * payInfo (masked number, nickname) are never stored.
	 *
	 * @param array $info LINE Pay `info` object.
	 * @return array
	 */
	public static function slim( array $info ): array {
		$keep = array( 'transactionId', 'orderId', 'payStatus', 'transactionDate', 'transactionType', 'refundTransactionId', 'refundTransactionDate', 'currency' );
		$out  = array();

		foreach ( $keep as $key ) {
			if ( isset( $info[ $key ] ) && is_scalar( $info[ $key ] ) ) {
				$out[ $key ] = $info[ $key ];
			}
		}

		if ( isset( $info['payInfo'] ) && is_array( $info['payInfo'] ) ) {
			$out['payInfo'] = array();

			foreach ( $info['payInfo'] as $part ) {
				if ( is_array( $part ) ) {
					$out['payInfo'][] = array(
						'method' => isset( $part['method'] ) ? (string) $part['method'] : '',
						'amount' => isset( $part['amount'] ) ? $part['amount'] : 0,
					);
				}
			}
		}

		// Never empty: suspicious_rows() reads an empty raw on a captured row
		// as a record with no stored response.
		if ( empty( $out ) ) {
			$out['stored'] = 'slim';
		}

		return $out;
	}

	/**
	 * Rows whose stored response still carries fields slim() leaves out.
	 *
	 * @return int
	 */
	public static function count_unslimmed(): int {
		return (int) Db::get_var(
			Db::prepare(
				'SELECT COUNT(*) FROM %i WHERE raw LIKE %s OR raw LIKE %s OR raw LIKE %s',
				self::table(),
				'%' . Db::esc_like( 'paymentAccessToken' ) . '%',
				'%' . Db::esc_like( 'maskedCreditCardNumber' ) . '%',
				'%' . Db::esc_like( 'creditCardNickname' ) . '%'
			)
		);
	}

	/**
	 * Rewrite stored responses to the slim() shape, in batches.
	 *
	 * Only the raw column changes. A row whose raw is not readable JSON is
	 * left as it is and not retried within this run.
	 *
	 * @return int Rows rewritten.
	 */
	public static function slim_stored(): int {
		$table   = self::table();
		$done    = 0;
		$last_id = 0;

		for ( $round = 0; $round < 200; $round++ ) {
			$rows = Db::get_results(
				Db::prepare(
					'SELECT id, raw FROM %i WHERE id > %d AND ( raw LIKE %s OR raw LIKE %s OR raw LIKE %s ) ORDER BY id ASC LIMIT 100',
					$table,
					$last_id,
					'%' . Db::esc_like( 'paymentAccessToken' ) . '%',
					'%' . Db::esc_like( 'maskedCreditCardNumber' ) . '%',
					'%' . Db::esc_like( 'creditCardNickname' ) . '%'
				)
			);

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last_id = (int) $row->id;
				$decoded = json_decode( (string) $row->raw, true );

				if ( ! is_array( $decoded ) ) {
					continue;
				}

				Db::update(
					$table,
					array( 'raw' => wp_json_encode( self::slim( $decoded ) ) ),
					array( 'id' => $last_id ),
					array( '%s' ),
					array( '%d' )
				);

				++$done;
			}
		}

		return $done;
	}

	/**
	 * Find by merchant order reference.
	 *
	 * @param string $order_ref Order reference.
	 * @return object|null
	 */
	public static function by_order_ref( string $order_ref ) {
		$table = self::table();

		return Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE order_ref = %s', $table, $order_ref ) );
	}

	/**
	 * Find by WooCommerce order id, newest attempt first.
	 *
	 * @param int      $order_id WooCommerce order id.
	 * @param string[] $statuses Only rows in one of these states; empty for any.
	 * @return object|null
	 */
	public static function by_wc_order( int $order_id, array $statuses = array() ) {
		$table = self::table();

		if ( empty( $statuses ) ) {
			return Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE wc_order_id = %d ORDER BY id DESC LIMIT 1', $table, $order_id ) );
		}

		$statuses     = array_values( array_map( 'strval', $statuses ) );
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		return Db::get_row(
			Db::prepare(
				"SELECT * FROM %i WHERE wc_order_id = %d AND status IN ($placeholders) ORDER BY id DESC LIMIT 1",
				$table,
				$order_id,
				...$statuses
			)
		);
	}

	/**
	 * Retire the other unfinished reservations for an order when a new one is
	 * started, so an old payment page left open cannot be confirmed as well.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @param int $keep_id  The reservation just made.
	 */
	public static function supersede_others( int $order_id, int $keep_id ): void {
		$table = self::table();

		Db::query(
			Db::prepare(
				"UPDATE %i SET status = 'superseded', updated_at = %s
				 WHERE wc_order_id = %d AND id <> %d AND status IN ('created','pending')",
				$table,
				current_time( 'mysql', true ),
				$order_id,
				$keep_id
			)
		);
	}

	/**
	 * Rows the shop should check by hand: held but never captured, or marked
	 * captured with no LINE Pay reply stored.
	 *
	 * @return object[]
	 */
	public static function suspicious_rows(): array {
		$table = self::table();

		return (array) Db::get_results(
			Db::prepare(
				"SELECT * FROM %i
				 WHERE wc_order_id > 0
				   AND ( status = 'authorized' OR ( status = 'captured' AND ( raw IS NULL OR raw = '' ) ) )
				 ORDER BY id DESC LIMIT 100",
				$table
			)
		);
	}
	/**
	 * Claim a payment for confirmation.
	 *
	 * The customer's browser and a background status check can arrive at the
	 * same moment; whichever gets the row from 'created'/'pending' to
	 * 'confirming' does the work, and the other waits.
	 *
	 * @param int $id Row id.
	 * @return bool True when this caller owns the confirmation.
	 */
	public static function claim_for_confirm( int $id ): bool {
		$table = self::table();

		$claimed = Db::query(
			Db::prepare(
				"UPDATE %i SET status = 'confirming', updated_at = %s
				 WHERE id = %d AND status IN ('created','pending')",
				$table,
				current_time( 'mysql', true ),
				$id
			)
		);

		return (bool) $claimed;
	}

	/**
	 * Release a claim that could not be completed, so a retry is possible.
	 *
	 * @param int $id Row id.
	 */
	public static function release( int $id ): void {
		self::update( $id, array( 'status' => 'pending' ) );
	}

	/**
	 * Generate a unique merchant order reference.
	 *
	 * LINE Pay refuses a second reservation for an order id that already
	 * exists, so a retried checkout needs a fresh reference while remaining
	 * traceable to the same order.
	 *
	 * @param string $prefix Short prefix, e.g. the order number.
	 */
	public static function new_reference( string $prefix ): string {
		$prefix = preg_replace( '/[^A-Za-z0-9_-]/', '', $prefix );

		return substr( $prefix, 0, 32 ) . '-' . strtoupper( wp_generate_password( 8, false, false ) );
	}

	/**
	 * Recent payments for the admin list.
	 *
	 * @param int $limit Rows to return.
	 * @return array
	 */
	public static function recent( int $limit = 50 ): array {
		$table = self::table();

		return (array) Db::get_results( Db::prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ) );
	}

	/**
	 * Reservations that were never completed, for the reconciliation sweep.
	 *
	 * @param int $older_than_minutes Only rows untouched for this long.
	 * @return array
	 */
	public static function stale( int $older_than_minutes = 15 ): array {
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $older_than_minutes * MINUTE_IN_SECONDS ) );

		return (array) Db::get_results(
			Db::prepare(
				"SELECT * FROM %i
				 WHERE status IN ('created','pending','confirming')
				   AND updated_at < %s
				 ORDER BY id ASC LIMIT 50",
				$table,
				$cutoff
			)
		);
	}
}
