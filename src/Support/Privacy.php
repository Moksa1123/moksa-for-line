<?php
/**
 * WordPress personal data export and erasure, and the privacy policy text.
 *
 * Everything this plugin stores about a person hangs off their LINE user id,
 * which is found from the WordPress account that owns the email address the
 * request was made for. A LINE user who never linked a WordPress account
 * cannot be found by email -- LINE does not give us one -- and the policy
 * text says so.
 *
 * @package Mofoline
 */

namespace Mofoline\Support;

use Mofoline\Data\Users;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	/** Messages exported or erased per page. */
	const BATCH = 100;

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ) {
		$exporters['moksa-for-line'] = array(
			'exporter_friendly_name' => __( 'Moksa for LINE', 'moksa-for-line' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ) {
		$erasers['moksa-for-line'] = array(
			'eraser_friendly_name' => __( 'Moksa for LINE', 'moksa-for-line' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * The LINE user ids tied to the WordPress account with this email.
	 *
	 * @param string $email Email address.
	 * @return array{0:int,1:string[]} WordPress user id, LINE user ids.
	 */
	private static function identities( string $email ): array {
		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			return array( 0, array() );
		}

		$ids = Db::get_col(
			Db::prepare( 'SELECT line_user_id FROM %i WHERE wp_user_id = %d', Migrator::table( 'users' ), $user->ID )
		);

		$meta = (string) get_user_meta( $user->ID, 'mofoline_user_id', true );

		if ( '' !== $meta ) {
			$ids[] = $meta;
		}

		return array( (int) $user->ID, array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) ) );
	}

	/**
	 * Export one page.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data:array,done:bool}
	 */
	public function export( $email, $page = 1 ) {
		list( $wp_user_id, $line_ids ) = self::identities( (string) $email );

		$data = array();
		$page = max( 1, (int) $page );

		if ( empty( $line_ids ) ) {
			return array(
				'data' => $data,
				'done' => true,
			);
		}

		if ( 1 === $page ) {
			foreach ( $line_ids as $line_id ) {
				$row = Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE line_user_id = %s', Migrator::table( 'users' ), $line_id ) );

				if ( $row ) {
					$data[] = array(
						'group_id'    => 'mofoline-account',
						'group_label' => __( 'LINE account', 'moksa-for-line' ),
						'item_id'     => 'mofoline-account-' . $line_id,
						'data'        => array(
							array(
								'name'  => __( 'LINE user id', 'moksa-for-line' ),
								'value' => $line_id,
							),
							array(
								'name'  => __( 'Display name', 'moksa-for-line' ),
								'value' => (string) $row->display_name,
							),
							array(
								'name'  => __( 'Picture URL', 'moksa-for-line' ),
								'value' => (string) $row->picture_url,
							),
							array(
								'name'  => __( 'Status message', 'moksa-for-line' ),
								'value' => (string) $row->status_message,
							),
							array(
								'name'  => __( 'Email from LINE', 'moksa-for-line' ),
								'value' => (string) $row->email,
							),
						),
					);
				}

				$submissions = Db::get_results(
					Db::prepare( 'SELECT id, answers, created_at FROM %i WHERE line_user_id = %s ORDER BY id ASC LIMIT 500', Migrator::table( 'flow_submissions' ), $line_id )
				);

				foreach ( $submissions as $submission ) {
					$data[] = array(
						'group_id'    => 'mofoline-forms',
						'group_label' => __( 'LINE form answers', 'moksa-for-line' ),
						'item_id'     => 'mofoline-form-' . (int) $submission->id,
						'data'        => array(
							array(
								'name'  => __( 'Date', 'moksa-for-line' ),
								'value' => (string) $submission->created_at,
							),
							array(
								'name'  => __( 'Answers', 'moksa-for-line' ),
								'value' => (string) $submission->answers,
							),
						),
					);
				}

				$payments = Db::get_results(
					Db::prepare( 'SELECT id, order_ref, amount, currency, status, created_at FROM %i WHERE line_user_id = %s ORDER BY id ASC LIMIT 500', Migrator::table( 'payments' ), $line_id )
				);

				foreach ( $payments as $payment ) {
					$data[] = array(
						'group_id'    => 'mofoline-payments',
						'group_label' => __( 'LINE Pay payments', 'moksa-for-line' ),
						'item_id'     => 'mofoline-payment-' . (int) $payment->id,
						'data'        => array(
							array(
								'name'  => __( 'Reference', 'moksa-for-line' ),
								'value' => (string) $payment->order_ref,
							),
							array(
								'name'  => __( 'Amount', 'moksa-for-line' ),
								'value' => (string) $payment->amount . ' ' . (string) $payment->currency,
							),
							array(
								'name'  => __( 'Status', 'moksa-for-line' ),
								'value' => (string) $payment->status,
							),
							array(
								'name'  => __( 'Date', 'moksa-for-line' ),
								'value' => (string) $payment->created_at,
							),
						),
					);
				}
			}
		}

		$placeholders = implode( ',', array_fill( 0, count( $line_ids ), '%s' ) );
		$messages     = Db::get_results(
			Db::prepare(
				"SELECT id, direction, body, created_at FROM %i WHERE line_user_id IN ($placeholders) ORDER BY id ASC LIMIT %d OFFSET %d",
				Migrator::table( 'messages' ),
				...array_merge( $line_ids, array( self::BATCH, ( $page - 1 ) * self::BATCH ) )
			)
		);

		foreach ( $messages as $message ) {
			$data[] = array(
				'group_id'    => 'mofoline-messages',
				'group_label' => __( 'LINE messages', 'moksa-for-line' ),
				'item_id'     => 'mofoline-message-' . (int) $message->id,
				'data'        => array(
					array(
						'name'  => __( 'Date', 'moksa-for-line' ),
						'value' => (string) $message->created_at,
					),
					array(
						'name'  => __( 'Direction', 'moksa-for-line' ),
						'value' => 'in' === $message->direction ? __( 'From you', 'moksa-for-line' ) : __( 'To you', 'moksa-for-line' ),
					),
					array(
						'name'  => __( 'Message', 'moksa-for-line' ),
						'value' => (string) $message->body,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $messages ) < self::BATCH,
		);
	}

	/**
	 * Erase one page.
	 *
	 * Messages go first, in batches; once none are left, everything else is
	 * removed in one step. Payment records are kept, with the LINE id
	 * removed, because the shop needs them for its accounts.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed:bool,items_retained:bool,messages:array,done:bool}
	 */
	public function erase( $email, $page = 1 ) {
		list( $wp_user_id, $line_ids ) = self::identities( (string) $email );

		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		if ( empty( $line_ids ) ) {
			return $result;
		}

		$placeholders = implode( ',', array_fill( 0, count( $line_ids ), '%s' ) );

		$deleted = (int) Db::query(
			Db::prepare(
				"DELETE FROM %i WHERE line_user_id IN ($placeholders) LIMIT %d",
				Migrator::table( 'messages' ),
				...array_merge( $line_ids, array( self::BATCH * 5 ) )
			)
		);

		if ( $deleted > 0 ) {
			$result['items_removed'] = true;
			$result['done']          = false;

			return $result;
		}

		foreach ( array( 'conversations', 'flow_sessions', 'flow_submissions', 'notify_history' ) as $key ) {
			$count = (int) Db::query(
				Db::prepare( "DELETE FROM %i WHERE line_user_id IN ($placeholders)", Migrator::table( $key ), ...$line_ids )
			);

			$result['items_removed'] = $result['items_removed'] || $count > 0;
		}

		$count = (int) Db::query(
			Db::prepare( "DELETE FROM %i WHERE source_id IN ($placeholders)", Migrator::table( 'events' ), ...$line_ids )
		);

		$result['items_removed'] = $result['items_removed'] || $count > 0;

		// The LINE record itself: emptied and unlinked, not deleted, so a
		// later message from the same person does not resurrect old data.
		$count = (int) Db::query(
			Db::prepare(
				"UPDATE %i SET wp_user_id = 0, display_name = '', picture_url = '', status_message = '', email = '' WHERE line_user_id IN ($placeholders)",
				Migrator::table( 'users' ),
				...$line_ids
			)
		);

		$result['items_removed'] = $result['items_removed'] || $count > 0;

		$kept = (int) Db::query(
			Db::prepare( "UPDATE %i SET line_user_id = '' WHERE line_user_id IN ($placeholders)", Migrator::table( 'payments' ), ...$line_ids )
		);

		if ( $kept > 0 ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'LINE Pay payment records were kept for the shop\'s accounts, with the LINE user id removed.', 'moksa-for-line' );
		}

		if ( $wp_user_id > 0 ) {
			$bound = (string) get_user_meta( $wp_user_id, Users::META_KEY, true );

			delete_user_meta( $wp_user_id, Users::META_KEY );
			delete_user_meta( $wp_user_id, 'mofoline_avatar' );
			delete_user_meta( $wp_user_id, '_mofoline_member_code' );
			delete_user_meta( $wp_user_id, '_mofoline_email_completed' );
			delete_user_meta( $wp_user_id, Users::LINKED_AT_KEY );

			if ( '' !== $bound ) {
				Users::fire_unlinked( $wp_user_id, $bound, Users::REASON_PRIVACY_ERASURE );
			}
		}

		$result['items_removed'] = \Mofoline\Integration\EventLog::forget( $line_ids ) > 0 || $result['items_removed'];

		/**
		 * Fires after this plugin erased a person's data, so the member card
		 * index and anything else keyed on the LINE id can follow.
		 *
		 * @param int      $wp_user_id WordPress user id, or 0.
		 * @param string[] $line_ids   LINE user ids erased.
		 */
		do_action( 'mofoline_personal_data_erased', $wp_user_id, $line_ids );

		return $result;
	}

	/**
	 * Suggested text for the site's privacy policy.
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$text = '<p>' . esc_html__( 'When you sign in with LINE, message our LINE Official Account, or pay with LINE Pay, this site stores your LINE user id, display name, profile picture address and status message, and your email address if you allowed LINE to share it.', 'moksa-for-line' ) . '</p>'
			. '<p>' . esc_html__( 'Messages you send to our LINE Official Account, and our replies, are stored so our staff can answer you. Answers you give in LINE forms are stored as submissions. LINE Pay payments are recorded with their amount and status.', 'moksa-for-line' ) . '</p>'
			. '<p>' . esc_html__( 'Messages are sent to and received from LINE (LY Corporation). If AI replies are switched on, your message text is passed to the AI service the site has configured. If webhook forwarding is set up, every message is also passed to the address the site owner chose.', 'moksa-for-line' ) . '</p>'
			. '<p>' . esc_html__( 'Messages and logs are deleted automatically after the retention period set by the site owner. You can ask for an export or erasure of this data through the site\'s privacy tools, which work for LINE accounts linked to a site account.', 'moksa-for-line' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Moksa for LINE', 'moksa-for-line' ), wp_kses_post( $text ) );
	}
}
