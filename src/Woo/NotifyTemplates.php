<?php
/**
 * Order notification templates, stored as a custom post type.
 *
 * The post type slug and meta keys are inherited unchanged from the plugin
 * this replaces, so templates a shop has already written keep working: they
 * live in wp_posts, which this plugin never rewrites.
 *
 * @package Mofoline
 */

namespace Mofoline\Woo;

use Mofoline\Support\Db;
use Mofoline\Api\MessagingClient;
use Mofoline\Support\Options;
use Mofoline\Flex\Validator;
use Mofoline\Support\Logger;
use Mofoline\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

class NotifyTemplates {

	const POST_TYPE = 'moksa-order-notify';

	const META_STATUSES = '_moksa_notify_trigger_statuses';
	const META_RULES    = '_moksa_notify_trigger_rules';
	const META_CONTENT  = '_moksa_notify_content';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ), 10, 2 );

		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'column' ), 10, 2 );

		add_action( 'wp_ajax_mofoline_notify_test', array( $this, 'ajax_test' ) );
		add_action( 'wp_ajax_mofoline_notify_preview', array( $this, 'ajax_preview' ) );
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Order notifications', 'moksa-for-line' ),
					'singular_name' => __( 'Order notification', 'moksa-for-line' ),
					'add_new_item'  => __( 'Add order notification', 'moksa-for-line' ),
					'edit_item'     => __( 'Edit order notification', 'moksa-for-line' ),
					'search_items'  => __( 'Search notifications', 'moksa-for-line' ),
					'not_found'     => __( 'No notification templates yet.', 'moksa-for-line' ),
				),
				'public'          => false,
				'show_ui'         => true,
				// Not attached to the LINE menu here: WordPress would insert it
				// wherever registration happens to land, which put it above the
				// dashboard and produced a second entry with the same name as
				// the history screen. AdminModule places it explicitly instead.
				'show_in_menu'    => false,
				// Messages sent to customers in the shop's name: only people
				// who can manage WooCommerce may write, change or delete them,
				// not every editor.
				'capability_type' => 'post',
				'capabilities'    => array(
					'create_posts'           => 'manage_woocommerce',
					'edit_posts'             => 'manage_woocommerce',
					'edit_others_posts'      => 'manage_woocommerce',
					'edit_published_posts'   => 'manage_woocommerce',
					'edit_private_posts'     => 'manage_woocommerce',
					'publish_posts'          => 'manage_woocommerce',
					'read_private_posts'     => 'manage_woocommerce',
					'delete_posts'           => 'manage_woocommerce',
					'delete_others_posts'    => 'manage_woocommerce',
					'delete_published_posts' => 'manage_woocommerce',
					'delete_private_posts'   => 'manage_woocommerce',
				),
				'map_meta_cap'    => true,
				'supports'        => array( 'title' ),
				'has_archive'     => false,
				'rewrite'         => false,
				'show_in_rest'    => false,
			)
		);
	}

	// --- Editing ---------------------------------------------------------------

	public function add_meta_boxes(): void {
		add_meta_box(
			'moksa-notify-trigger',
			__( 'When to send', 'moksa-for-line' ),
			array( $this, 'render_trigger' ),
			self::POST_TYPE,
			'normal',
			'high'
		);

		add_meta_box(
			'moksa-notify-content',
			__( 'Message', 'moksa-for-line' ),
			array( $this, 'render_content' ),
			self::POST_TYPE,
			'normal',
			'high'
		);

		add_meta_box(
			'moksa-notify-preview',
			__( 'Preview', 'moksa-for-line' ),
			array( $this, 'render_preview' ),
			self::POST_TYPE,
			'normal',
			'high'
		);

		// Not in the sidebar. Twenty-six rows of name, description and value do
		// not fit 279px: the descriptions were clipped mid-word and every entry
		// took three lines inside a box that then had to scroll.
		add_meta_box(
			'moksa-notify-params',
			__( 'Available values', 'moksa-for-line' ),
			array( $this, 'render_params' ),
			self::POST_TYPE,
			'normal',
			'low'
		);
	}

	/**
	 * Status checkboxes and the rule rows.
	 *
	 * @param \WP_Post $post Template being edited.
	 */
	public function render_trigger( $post ): void {
		wp_nonce_field( 'mofoline_notify_save', 'mofoline_notify_nonce' );

		$statuses = (array) get_post_meta( $post->ID, self::META_STATUSES, true );
		$rules    = (array) get_post_meta( $post->ID, self::META_RULES, true );
		?>
		<p><strong><?php esc_html_e( 'Order statuses', 'moksa-for-line' ); ?></strong></p>
		<p class="description">
			<?php esc_html_e( 'The customer is messaged when the order enters any of these statuses. Each notification is billed as a push message.', 'moksa-for-line' ); ?>
		</p>

		<?php foreach ( self::order_statuses() as $slug => $label ) : ?>
			<label class="moksa-inline-check">
				<input type="checkbox" name="moksa_notify_statuses[]" value="<?php echo esc_attr( $slug ); ?>"
					<?php checked( in_array( $slug, $statuses, true ) ); ?> />
				<?php echo esc_html( $label ); ?>
			</label>
		<?php endforeach; ?>

		<hr />

		<p><strong><?php esc_html_e( 'Only when', 'moksa-for-line' ); ?></strong></p>
		<p class="description">
			<?php esc_html_e( 'Every condition must hold. Leave empty to send for every order that reaches those statuses.', 'moksa-for-line' ); ?>
		</p>

		<table class="widefat moksa-rules" data-moksa-rules>
			<tbody>
				<?php
				$rows = ! empty( $rules ) ? $rules : array( array() );

				foreach ( $rows as $index => $rule ) :
					$this->render_rule_row( (int) $index, is_array( $rule ) ? $rule : array() );
				endforeach;
				?>
			</tbody>
		</table>
		<p><button type="button" class="button" data-moksa-add-rule><?php esc_html_e( 'Add condition', 'moksa-for-line' ); ?></button></p>
		<?php
	}

	/**
	 * One rule row.
	 *
	 * @param int   $index Row index.
	 * @param array $rule  Stored rule.
	 */
	private function render_rule_row( int $index, array $rule ): void {
		$type      = isset( $rule['type'] ) ? (string) $rule['type'] : '';
		$operator  = isset( $rule['operator'] ) ? (string) $rule['operator'] : '';
		$value     = isset( $rule['value'] ) ? (string) $rule['value'] : '';
		$operators = TriggerRules::operators();
		?>
		<tr>
			<td>
				<select name="moksa_notify_rules[<?php echo esc_attr( (string) $index ); ?>][type]">
					<option value=""><?php esc_html_e( '-- choose --', 'moksa-for-line' ); ?></option>
					<?php foreach ( TriggerRules::types() as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $type, $slug ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="moksa_notify_rules[<?php echo esc_attr( (string) $index ); ?>][operator]">
					<?php
					foreach ( $operators as $rule_type => $choices ) :
						foreach ( $choices as $slug => $label ) :
							?>
							<option value="<?php echo esc_attr( $slug ); ?>"
								data-for="<?php echo esc_attr( $rule_type ); ?>"
								<?php selected( $operator, $slug ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
							<?php
						endforeach;
					endforeach;
					?>
				</select>
			</td>
			<td>
				<input type="text" name="moksa_notify_rules[<?php echo esc_attr( (string) $index ); ?>][value]"
					value="<?php echo esc_attr( $value ); ?>" class="regular-text"
					placeholder="<?php esc_attr_e( 'e.g. cod, flat_rate, 1000', 'moksa-for-line' ); ?>" />
			</td>
			<td><button type="button" class="button-link delete" data-moksa-remove-rule><?php esc_html_e( 'Remove', 'moksa-for-line' ); ?></button></td>
		</tr>
		<?php
	}

	/**
	 * The Flex JSON for this notification.
	 *
	 * @param \WP_Post $post Template being edited.
	 */
	public function render_content( $post ): void {
		$content = (string) get_post_meta( $post->ID, self::META_CONTENT, true );

		if ( '' === $content ) {
			$content = (string) wp_json_encode( self::starter_template(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		?>
		<p class="description">
			<?php esc_html_e( 'A Flex Message bubble or carousel, as JSON. Values in braces are replaced with the order\'s details before sending.', 'moksa-for-line' ); ?>
		</p>
		<textarea name="moksa_notify_content" rows="20" class="widefat code" spellcheck="false"
			data-moksa-notify-json><?php echo esc_textarea( $content ); ?></textarea>

		<p>
			<label for="moksa-notify-test-to"><?php esc_html_e( 'Send a test to', 'moksa-for-line' ); ?></label>
			<input type="text" id="moksa-notify-test-to" class="regular-text" placeholder="U1234..." data-moksa-notify-test-to />
			<button type="button" class="button" data-moksa-notify-test="<?php echo esc_attr( (string) $post->ID ); ?>">
				<?php esc_html_e( 'Send test', 'moksa-for-line' ); ?>
			</button>
			<span class="description"><?php esc_html_e( 'Uses the most recent order to fill in the values. Save first.', 'moksa-for-line' ); ?></span>
		</p>

		<div class="moksa-feedback" data-moksa-feedback></div>
		<?php
	}

	/**
	 * The message as the customer will receive it.
	 *
	 * Built from a real order, because the whole point of this screen is the
	 * placeholders, and a preview showing {order_number} rather than an order
	 * number tells you nothing about whether the message reads well.
	 */
	public function render_preview(): void {
		$basic_id = ltrim( trim( (string) Options::get( 'bot_basic_id' ) ), '@' );
		?>
		<div class="moksa-notify-preview" data-moksa-notify-preview>
			<p class="description">
				<?php esc_html_e( 'Drawn from your most recent order, so the values are real ones.', 'moksa-for-line' ); ?>
			</p>

			<?php // data-line-preview marks a deliberate imitation of another product's UI. ?>
			<div class="moksa-phone-chat" data-line-preview>
				<div class="moksa-phone-chat__bar">
					<span class="moksa-phone-chat__dot"></span>
					<?php echo esc_html( '' !== $basic_id ? '@' . $basic_id : __( 'Your official account', 'moksa-for-line' ) ); ?>
				</div>
				<div class="moksa-phone-chat__body">
					<span class="moksa-phone-chat__avatar" aria-hidden="true"></span>
					<div class="moksa-flex-preview" data-moksa-notify-preview-body></div>
				</div>
			</div>

			<p>
				<button type="button" class="button" data-moksa-notify-refresh><?php esc_html_e( 'Refresh the preview', 'moksa-for-line' ); ?></button>
				<span class="description" data-moksa-notify-preview-note></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Placeholder reference.
	 */
	public function render_params(): void {
		?>
		<p class="description">
			<?php esc_html_e( 'Click a name to copy it. The last column is what it resolves to for your most recent order, so a blank one is a value your shop does not fill in.', 'moksa-for-line' ); ?>
		</p>

		<table class="widefat striped moksa-params" data-moksa-params>
			<thead>
				<tr>
					<th scope="col" class="moksa-params__col-key"><?php esc_html_e( 'Name', 'moksa-for-line' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What it is', 'moksa-for-line' ); ?></th>
					<th scope="col" class="moksa-params__col-value"><?php esc_html_e( 'On your latest order', 'moksa-for-line' ); ?></th>
				</tr>
			</thead>
			<?php foreach ( OrderContext::documented_groups() as $group => $placeholders ) : ?>
				<tbody>
					<tr class="moksa-params__group">
						<th colspan="3" scope="colgroup"><?php echo esc_html( $group ); ?></th>
					</tr>
					<?php foreach ( $placeholders as $placeholder => $description ) : ?>
						<tr>
							<td>
								<?php // A button, not a <code>: the old one could not be reached by keyboard. ?>
								<button type="button" class="moksa-copyable moksa-param__key"
									data-moksa-copy="<?php echo esc_attr( $placeholder ); ?>"
									title="<?php esc_attr_e( 'Copy', 'moksa-for-line' ); ?>">
									<code><?php echo esc_html( $placeholder ); ?></code>
									<span class="moksa-param__copy" aria-hidden="true">⧉</span>
								</button>
							</td>
							<td class="moksa-param__desc"><?php echo esc_html( $description ); ?></td>
							<td class="moksa-param__value" data-moksa-param-value="<?php echo esc_attr( $placeholder ); ?>"></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php endforeach; ?>
		</table>
		<?php
	}

	/**
	 * Persist the meta boxes.
	 *
	 * @param int      $post_id Template id.
	 * @param \WP_Post $post    Template.
	 */
	public function save( $post_id, $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$nonce = Ajax::text( 'mofoline_notify_nonce' );

		if ( ! wp_verify_nonce( $nonce, 'mofoline_notify_save' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$allowed  = array_keys( self::order_statuses() );
		$statuses = array_values( array_intersect( Ajax::texts( 'moksa_notify_statuses' ), $allowed ) );

		update_post_meta( $post_id, self::META_STATUSES, $statuses );

		update_post_meta( $post_id, self::META_RULES, TriggerRules::sanitize( Ajax::fields( 'moksa_notify_rules' ) ) );

		// The content is Flex JSON and must survive intact, so it is validated
		// rather than sanitised into something that no longer parses.
		$decoded = Ajax::json_verbatim( 'moksa_notify_content' );
		$content = Ajax::textarea( 'moksa_notify_content' );

		if ( is_array( $decoded ) ) {
			update_post_meta(
				$post_id,
				self::META_CONTENT,
				(string) wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			);
		} elseif ( '' !== trim( $content ) ) {
			// Keep what the author typed so their work is not destroyed, and
			// tell them on the next screen why it will not send.
			update_post_meta( $post_id, self::META_CONTENT, $content );

			set_transient(
				'mofoline_notify_json_error_' . $post_id,
				sprintf(
					/* translators: %s: JSON parser message. */
					__( 'The message is not valid JSON, so this notification will not send: %s', 'moksa-for-line' ),
					json_last_error_msg()
				),
				60
			);
		}
	}

	// --- Listing ---------------------------------------------------------------

	/**
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function columns( $columns ) {
		$out = array();

		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;

			if ( 'title' === $key ) {
				$out['moksa_statuses'] = __( 'Statuses', 'moksa-for-line' );
				$out['moksa_rules']    = __( 'Conditions', 'moksa-for-line' );
				$out['moksa_sent']     = __( 'Sent (30 days)', 'moksa-for-line' );
			}
		}

		return $out;
	}

	/**
	 * @param string $column  Column key.
	 * @param int    $post_id Template id.
	 */
	public function column( $column, $post_id ): void {
		if ( 'moksa_statuses' === $column ) {
			$statuses = (array) get_post_meta( $post_id, self::META_STATUSES, true );
			$labels   = self::order_statuses();
			$names    = array();

			foreach ( $statuses as $slug ) {
				$names[] = isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug;
			}

			echo $names
				? esc_html( implode( ', ', $names ) )
				: '<span class="moksa-pill moksa-pill--warn">' . esc_html__( 'never fires', 'moksa-for-line' ) . '</span>';

			return;
		}

		if ( 'moksa_rules' === $column ) {
			$rules = (array) get_post_meta( $post_id, self::META_RULES, true );

			echo esc_html(
				$rules
					? sprintf(
						/* translators: %d: number of conditions. */
						_n( '%d condition', '%d conditions', count( $rules ), 'moksa-for-line' ),
						count( $rules )
					)
					: __( 'Any order', 'moksa-for-line' )
			);

			return;
		}

		if ( 'moksa_sent' === $column ) {
			$table = NotifyHistory::table();

			$count = (int) Db::get_var(
				Db::prepare(
					"SELECT COUNT(*) FROM %i WHERE template_id = %d AND status = 'sent' AND created_at >= %s",
					$table,
					$post_id,
					gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) )
				)
			);

			echo esc_html( number_format_i18n( $count ) );
		}
	}

	// --- Selection ---------------------------------------------------------------

	/**
	 * Templates that should fire for an order entering a status.
	 *
	 * Statuses are filtered in PHP rather than with a serialized LIKE query:
	 * matching a serialized array by substring is fragile, and a shop has few
	 * enough templates that loading them is cheaper than getting it wrong.
	 *
	 * @param string         $status Status slug, without the wc- prefix.
	 * @param \WC_Order|null $order  Order, for rule evaluation.
	 * @return int[] Template ids.
	 */
	public static function for_status( string $status, $order = null ): array {
		$templates = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$matched = array();

		foreach ( (array) $templates as $template_id ) {
			$statuses = (array) get_post_meta( $template_id, self::META_STATUSES, true );

			// Accept both the bare slug and the wc- prefixed form, because the
			// previous plugin stored the prefixed one.
			if ( ! in_array( $status, $statuses, true ) && ! in_array( 'wc-' . $status, $statuses, true ) ) {
				continue;
			}

			if ( $order ) {
				$rules = get_post_meta( $template_id, self::META_RULES, true );

				if ( ! TriggerRules::match( $rules, $order ) ) {
					continue;
				}
			}

			$matched[] = (int) $template_id;
		}

		return $matched;
	}

	/**
	 * Render a template against an order.
	 *
	 * @param int       $template_id Template id.
	 * @param \WC_Order $order       Order.
	 * @param string    $status      Status slug.
	 * @return array|null A flex message object, or null when it cannot be built.
	 */
	public static function render( int $template_id, $order, string $status ): ?array {
		$template_json = (string) get_post_meta( $template_id, self::META_CONTENT, true );

		if ( '' === trim( $template_json ) ) {
			return null;
		}

		$contents = OrderContext::render( $template_json, $order, $status );

		if ( null === $contents ) {
			Logger::warning(
				'An order notification template did not produce valid JSON after substitution',
				array(
					'template_id' => $template_id,
					'order_id'    => $order->get_id(),
				),
				'woo'
			);

			return null;
		}

		// A template may hold a whole flex message or just the container.
		if ( isset( $contents['type'] ) && 'flex' === $contents['type'] ) {
			$message = $contents;
		} else {
			$message = MessagingClient::flex(
				sprintf(
					/* translators: 1: order number, 2: status label. */
					__( 'Order %1$s: %2$s', 'moksa-for-line' ),
					(string) $order->get_order_number(),
					wc_get_order_status_name( $status )
				),
				$contents
			);
		}

		$problems = Validator::check_message( $message );

		if ( ! empty( $problems ) ) {
			Logger::warning(
				'An order notification template would be rejected by LINE',
				array(
					'template_id' => $template_id,
					'order_id'    => $order->get_id(),
					'problems'    => array_slice( $problems, 0, 3 ),
				),
				'woo'
			);

			return null;
		}

		return $message;
	}

	// --- Test send -------------------------------------------------------------

	/**
	 * Build the message for a real order and hand it back unsent.
	 *
	 * Sends nothing and costs nothing, which is the difference between this and
	 * the test button. Until now the only way to see what a template produced
	 * was to push it to a phone, so every rewording cost a message.
	 */
	public function ajax_preview(): void {
		check_ajax_referer( 'mofoline_admin', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot preview notifications.', 'moksa-for-line' ) ), 403 );
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'moksa-for-line' ) ) );
		}

		$orders = wc_get_orders(
			array(
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		if ( empty( $orders ) ) {
			wp_send_json_error( array( 'message' => __( 'There are no orders yet to build a preview from.', 'moksa-for-line' ) ) );
		}

		$order       = $orders[0];
		$template_id = Ajax::int( 'template_id' );
		$message     = self::render( $template_id, $order, (string) $order->get_status() );

		// Every documented placeholder as it resolves for this order, so the
		// reference can show real values rather than descriptions alone.
		$context = OrderContext::placeholders( $order, (string) $order->get_status() );
		$values  = array();

		// placeholders() is already keyed with the braces on, the same way the
		// documented list is.
		foreach ( array_keys( OrderContext::documented() ) as $placeholder ) {
			$value                  = isset( $context[ $placeholder ] ) ? $context[ $placeholder ] : '';
			$values[ $placeholder ] = is_scalar( $value ) ? (string) $value : '';
		}

		wp_send_json_success(
			array(
				'message'      => $message,
				'values'       => $values,
				'order_number' => (string) $order->get_order_number(),
				'note'         => null === $message
					? __( 'This template does not produce a valid message yet.', 'moksa-for-line' )
					: sprintf(
						/* translators: %s: order number the preview was built from. */
						__( 'Using order %s.', 'moksa-for-line' ),
						(string) $order->get_order_number()
					),
			)
		);
	}

	/**
	 * Send a template to one LINE user, filled in from the most recent order.
	 */
	public function ajax_test(): void {
		check_ajax_referer( 'mofoline_admin', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot send test notifications.', 'moksa-for-line' ) ), 403 );
		}

		if ( ! \Mofoline\Support\Features::on( 'ordernotify' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order notifications are switched off. Turn them on under Settings > Features.', 'moksa-for-line' ) ) );
		}

		$template_id  = Ajax::int( 'template_id' );
		$line_user_id = Ajax::text( 'line_user_id' );

		if ( '' === $line_user_id ) {
			wp_send_json_error( array( 'message' => __( 'Enter a LINE user id to send the test to.', 'moksa-for-line' ) ) );
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'moksa-for-line' ) ) );
		}

		$orders = wc_get_orders(
			array(
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		if ( empty( $orders ) ) {
			wp_send_json_error( array( 'message' => __( 'There are no orders yet to build a preview from.', 'moksa-for-line' ) ) );
		}

		$order   = $orders[0];
		$message = self::render( $template_id, $order, (string) $order->get_status() );

		if ( null === $message ) {
			wp_send_json_error(
				array( 'message' => __( 'This template did not produce a valid message. Check the JSON and the placeholders.', 'moksa-for-line' ) )
			);
		}

		$result = MessagingClient::push( $line_user_id, array( $message ) );

		Ajax::bail( $result );

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: order number used for the preview. */
					__( 'Sent, using order %s for the values.', 'moksa-for-line' ),
					(string) $order->get_order_number()
				),
			)
		);
	}

	// --- Helpers ---------------------------------------------------------------

	/**
	 * Order statuses without the wc- prefix.
	 *
	 * @return array<string,string>
	 */
	public static function order_statuses(): array {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			return array();
		}

		$statuses = array();

		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$statuses[ str_replace( 'wc-', '', $slug ) ] = $label;
		}

		return $statuses;
	}

	/**
	 * A usable starting point for a new template.
	 *
	 * @return array
	 */
	public static function starter_template(): array {
		return array(
			'type' => 'bubble',
			'body' => array(
				'type'     => 'box',
				'layout'   => 'vertical',
				'spacing'  => 'md',
				'contents' => array(
					array(
						'type'   => 'text',
						'text'   => '{status_label}',
						'size'   => 'sm',
						'weight' => 'bold',
						'color'  => '{status_color}',
					),
					array(
						'type'   => 'text',
						'text'   => 'Order {order_number}',
						'weight' => 'bold',
						'size'   => 'lg',
						'wrap'   => true,
					),
					array( 'type' => 'separator' ),
					array(
						'type'  => 'text',
						'text'  => '{order_items}',
						'size'  => 'sm',
						'color' => '#666666',
						'wrap'  => true,
					),
					array(
						'type'     => 'box',
						'layout'   => 'horizontal',
						'contents' => array(
							array(
								'type'  => 'text',
								'text'  => 'Total',
								'size'  => 'sm',
								'color' => '#888888',
							),
							array(
								'type'   => 'text',
								'text'   => '{total}',
								'size'   => 'sm',
								'align'  => 'end',
								'weight' => 'bold',
							),
						),
					),
				),
			),
		);
	}
}
