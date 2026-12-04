<?php
/**
 * Connectors screen.
 *
 * @package Mofoline
 */

use Mofoline\Admin\Ajax;
use Mofoline\Integration\CallLog;
use Mofoline\Integration\Connectors;
use Mofoline\Integration\ConnectorsAdmin;
use Mofoline\Integration\LinksController;
use Mofoline\Integration\Webhooks;

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$page_url = admin_url( 'admin.php?page=' . ConnectorsAdmin::PAGE );
	$all      = Connectors::all();
	$id       = Ajax::query_key( 'connector' );
	$editing  = '' !== $id && isset( $all[ $id ] ) ? $all[ $id ] : null;
	$is_new   = Ajax::query_flag( 'new' ) && null === $editing;
	$secret   = $editing ? ConnectorsAdmin::take_secret( $id ) : '';

	$scope_labels = array(
		'line:links:read' => __( 'Look up LINE bindings', 'moksa-for-line' ),
	);
	$event_labels = array(
		'mofoline.link.created' => __( 'A LINE account was linked', 'moksa-for-line' ),
		'mofoline.link.removed' => __( 'A LINE account was unlinked', 'moksa-for-line' ),
	);
	$errors       = array(
		'mofoline_invalid_name'        => __( 'Give the connector a name.', 'moksa-for-line' ),
		'mofoline_invalid_account'     => __( 'Choose an account with no role that cannot manage the site.', 'moksa-for-line' ),
		'mofoline_account_taken'       => __( 'That account is already used by another connector. Each connector needs its own account.', 'moksa-for-line' ),
		'mofoline_invalid_webhook_url' => __( 'The webhook address must start with https://.', 'moksa-for-line' ),
		'mofoline_not_found'           => __( 'That connector no longer exists.', 'moksa-for-line' ),
		'mofoline_no_webhook'          => __( 'Enter a webhook address for this connector first.', 'moksa-for-line' ),
		'mofoline_connector_disabled'  => __( 'Switch the connector on first.', 'moksa-for-line' ),
		'mofoline_queue_full'          => __( 'This connector already has too many events waiting.', 'moksa-for-line' ),
		'mofoline_not_scheduled'       => __( 'The test event could not be scheduled. Another plugin may be blocking scheduled tasks.', 'moksa-for-line' ),
		'mofoline_no_crypto'           => __( 'This server cannot encrypt the signing secret (the OpenSSL extension is missing), so a connector cannot be added. Ask your host to enable OpenSSL.', 'moksa-for-line' ),
	);
	$done_notes   = array(
		'created' => __( 'Connector added.', 'moksa-for-line' ),
		'saved'   => __( 'Connector saved.', 'moksa-for-line' ),
		'deleted' => __( 'Connector deleted.', 'moksa-for-line' ),
		'rotated' => __( 'New signing secret issued.', 'moksa-for-line' ),
		'pinged'  => __( 'Test event queued. It is sent within a minute; failures show below.', 'moksa-for-line' ),
	);
	$error        = Ajax::query_key( 'error' );
	$done         = Ajax::query_key( 'done' );
	$overflowed   = Webhooks::overflowed();
	$when         = static function ( int $time ): string {
		return $time > 0 ? wp_date( 'Y-m-d H:i:s', $time ) : '—';
	};

	if ( null !== $editing ) {
		Webhooks::clear_overflowed( $id );
	}
	?>
	<div class="wrap mofoline-wrap mofoline-connectors">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Connectors', 'moksa-for-line' ); ?></h1>
		<?php if ( ! $is_new ) : ?>
			<a class="page-title-action" href="<?php echo esc_url( add_query_arg( 'new', '1', $page_url ) ); ?>"><?php esc_html_e( 'Add connector', 'moksa-for-line' ); ?></a>
		<?php endif; ?>
		<hr class="wp-header-end" />

		<p class="description">
			<?php esc_html_e( 'A connector is an outside system, such as an ERP or POS, that may look up LINE bindings on this site and be told when they change. Nothing is reachable and nothing is sent until you add one.', 'moksa-for-line' ); ?>
		</p>

		<?php if ( '' !== $error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $errors[ $error ] ?? __( 'That did not work. Try again.', 'moksa-for-line' ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $done_notes[ $done ] ) ) : ?>
			<div class="notice notice-success"><p><?php echo esc_html( $done_notes[ $done ] ); ?></p></div>
		<?php endif; ?>
		<?php if ( array() !== $overflowed ) : ?>
			<div class="notice notice-warning">
				<p><?php esc_html_e( 'A connector had 200 events waiting, so newer events were not queued. Check that its webhook address answers, then open the connector to clear this message.', 'moksa-for-line' ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( '' !== $secret ) : ?>
			<div class="notice notice-warning mofoline-secret-once">
				<p><strong><?php esc_html_e( 'Signing secret — copy it now. It is not shown again.', 'moksa-for-line' ); ?></strong></p>
				<p><button type="button" class="moksa-copyable" data-moksa-copy="<?php echo esc_attr( $secret ); ?>"><code><?php echo esc_html( $secret ); ?></code></button></p>
			</div>
		<?php endif; ?>

		<?php if ( ! $is_new && null === $editing ) : ?>
			<table class="widefat striped mofoline-connectors-list">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'moksa-for-line' ); ?></th>
						<th><?php esc_html_e( 'Status', 'moksa-for-line' ); ?></th>
						<th><?php esc_html_e( 'Account', 'moksa-for-line' ); ?></th>
						<th><?php esc_html_e( 'Allowed', 'moksa-for-line' ); ?></th>
						<th><?php esc_html_e( 'Webhook', 'moksa-for-line' ); ?></th>
						<th><?php esc_html_e( 'Last call', 'moksa-for-line' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( array() === $all ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No connectors yet.', 'moksa-for-line' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $all as $row ) : ?>
						<?php
						$account = $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
						$calls   = CallLog::calls( (string) $row['id'] );
						?>
						<tr>
							<td><a href="<?php echo esc_url( add_query_arg( 'connector', $row['id'], $page_url ) ); ?>"><strong><?php echo esc_html( (string) $row['name'] ); ?></strong></a></td>
							<td>
								<span class="moksa-pill moksa-pill--<?php echo esc_attr( $row['enabled'] ? 'ok' : 'warn' ); ?>">
									<?php echo esc_html( $row['enabled'] ? __( 'On', 'moksa-for-line' ) : __( 'Off', 'moksa-for-line' ) ); ?>
								</span>
							</td>
							<td>
								<?php echo esc_html( $account ? $account->user_login : __( 'None — choose one', 'moksa-for-line' ) ); ?>
								<?php if ( $account && ! Connectors::account_allowed( $account->ID ) ) : ?>
									<br /><span class="moksa-pill moksa-pill--bad"><?php esc_html_e( 'Too many rights: calls refused', 'moksa-for-line' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( implode( ', ', array_map( static fn( $s ) => $scope_labels[ $s ] ?? $s, (array) $row['scopes'] ) ) ); ?></td>
							<td><?php echo esc_html( '' !== (string) $row['webhook_url'] ? (string) wp_parse_url( (string) $row['webhook_url'], PHP_URL_HOST ) : '—' ); ?></td>
							<td>
								<?php if ( $calls ) : ?>
									<?php echo esc_html( $when( (int) $calls[0][0] ) . ' · ' . $calls[0][3] ); ?>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
			<?php
			return;
		endif;

		$c       = $editing ?? array(
			'id'             => '',
			'name'           => '',
			'enabled'        => true,
			'user_id'        => 0,
			'scopes'         => Connectors::DEFAULT_SCOPES,
			'webhook_url'    => '',
			'events'         => Connectors::EVENTS,
			'previous_hours' => Connectors::PREVIOUS_HOURS_DEFAULT,
		);
		$choices = ConnectorsAdmin::account_choices( (int) $c['user_id'] );
		$hours   = array( 1, 6, 12, 24, 48, 72, 168 );
		$base    = rest_url( LinksController::NAMESPACE_V1 );
	?>
		<p><a href="<?php echo esc_url( $page_url ); ?>">&larr; <?php esc_html_e( 'All connectors', 'moksa-for-line' ); ?></a></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mofoline-connector-form">
			<?php wp_nonce_field( 'mofoline_connector_save' ); ?>
			<input type="hidden" name="action" value="mofoline_connector_save" />
			<input type="hidden" name="connector" value="<?php echo esc_attr( (string) $c['id'] ); ?>" />

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="mofoline-connector-name"><?php esc_html_e( 'Name', 'moksa-for-line' ); ?></label></th>
					<td><input type="text" id="mofoline-connector-name" name="name" class="regular-text" maxlength="60" required value="<?php echo esc_attr( (string) $c['name'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'moksa-for-line' ); ?></th>
					<td>
						<label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $c['enabled'] ) ); ?> /> <?php esc_html_e( 'On', 'moksa-for-line' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: calls are refused and waiting events are dropped.', 'moksa-for-line' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mofoline-connector-user"><?php esc_html_e( 'Account', 'moksa-for-line' ); ?></label></th>
					<td>
						<select id="mofoline-connector-user" name="user_id">
							<option value="0"><?php esc_html_e( 'Choose an account', 'moksa-for-line' ); ?></option>
							<?php foreach ( $choices as $choice ) : ?>
								<option value="<?php echo esc_attr( (string) $choice->ID ); ?>" <?php selected( (int) $c['user_id'], $choice->ID ); ?>><?php echo esc_html( Connectors::account_allowed( $choice->ID ) ? $choice->user_login : sprintf( /* translators: %s: user login. */ __( '%s (has more rights than a connector may have)', 'moksa-for-line' ), $choice->user_login ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Create a separate account for each connector with the role "No role for this site", then make an application password on its profile and give it to the outside system. Only accounts with no other access are listed.', 'moksa-for-line' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Allowed', 'moksa-for-line' ); ?></th>
					<td>
						<?php foreach ( $scope_labels as $scope => $label ) : ?>
							<label><input type="checkbox" name="scopes[]" value="<?php echo esc_attr( $scope ); ?>" <?php checked( in_array( $scope, (array) $c['scopes'], true ) ); ?> /> <?php echo esc_html( $label ); ?></label><br />
						<?php endforeach; ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: REST address for a LINE user id, 2: REST address for a WordPress user id. */
								esc_html__( 'Lookups: %1$s and %2$s. The answer holds the two ids and when they were linked, nothing else.', 'moksa-for-line' ),
								'<code>' . esc_html( $base . '/links/by-line/{line_user_id}' ) . '</code>',
								'<code>' . esc_html( $base . '/links/by-user/{wp_user_id}' ) . '</code>'
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mofoline-connector-url"><?php esc_html_e( 'Webhook address', 'moksa-for-line' ); ?></label></th>
					<td>
						<input type="url" id="mofoline-connector-url" name="webhook_url" class="large-text" placeholder="https://" value="<?php echo esc_attr( (string) $c['webhook_url'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional. Leave empty to send nothing. Events carry only the WordPress user id, the LINE user id and, when unlinked, the reason.', 'moksa-for-line' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Events', 'moksa-for-line' ); ?></th>
					<td>
						<?php foreach ( $event_labels as $event => $label ) : ?>
							<label><input type="checkbox" name="events[]" value="<?php echo esc_attr( $event ); ?>" <?php checked( in_array( $event, (array) $c['events'], true ) ); ?> /> <?php echo esc_html( $label ); ?> <code><?php echo esc_html( $event ); ?></code></label><br />
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mofoline-connector-hours"><?php esc_html_e( 'Old secret valid for', 'moksa-for-line' ); ?></label></th>
					<td>
						<select id="mofoline-connector-hours" name="previous_hours">
							<?php foreach ( $hours as $h ) : ?>
								<option value="<?php echo esc_attr( (string) $h ); ?>" <?php selected( (int) $c['previous_hours'], $h ); ?>>
									<?php
									echo esc_html(
										$h < 24
											/* translators: %d: number of hours. */
											? sprintf( _n( '%d hour', '%d hours', $h, 'moksa-for-line' ), $h )
											/* translators: %d: number of days. */
											: sprintf( _n( '%d day', '%d days', (int) ( $h / 24 ), 'moksa-for-line' ), (int) ( $h / 24 ) )
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'After you issue a new secret, events are signed with both until this time is up, so the outside system can switch over without missing any.', 'moksa-for-line' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( $is_new ? __( 'Add connector', 'moksa-for-line' ) : __( 'Save connector', 'moksa-for-line' ) ); ?>
		</form>

		<?php
		if ( $is_new ) {
			echo '</div>';
			return;
		}

		$calls    = CallLog::calls( $id );
		$failures = CallLog::failures( $id );
		$active   = '' !== (string) $c['previous_secret'] && (int) $c['previous_expires'] > time();
		?>

		<h2><?php esc_html_e( 'Signing secret', 'moksa-for-line' ); ?></h2>
		<p>
			<?php
			/* translators: %s: last four characters of the secret. */
			echo esc_html( sprintf( __( 'Current secret ends in %s.', 'moksa-for-line' ), (string) $c['secret_last4'] ) );

			if ( $active ) {
				echo ' ';
				/* translators: %s: date and time. */
				echo esc_html( sprintf( __( 'The previous secret also signs until %s.', 'moksa-for-line' ), $when( (int) $c['previous_expires'] ) ) );
			}
			?>
		</p>
		<div class="mofoline-connector-actions">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mofoline_connector_rotate' ); ?>
				<input type="hidden" name="action" value="mofoline_connector_rotate" />
				<input type="hidden" name="connector" value="<?php echo esc_attr( $id ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Issue a new secret', 'moksa-for-line' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				data-mofoline-confirm="<?php esc_attr_e( 'Issue a new secret and stop the old one now? Until the outside system has the new secret, every event fails its signature check and is retried.', 'moksa-for-line' ); ?>"
				data-mofoline-confirm-label="<?php esc_attr_e( 'Replace now', 'moksa-for-line' ); ?>">
				<?php wp_nonce_field( 'mofoline_connector_rotate' ); ?>
				<input type="hidden" name="action" value="mofoline_connector_rotate" />
				<input type="hidden" name="connector" value="<?php echo esc_attr( $id ); ?>" />
				<input type="hidden" name="immediate" value="1" />
				<button type="submit" class="button"><?php esc_html_e( 'Replace now (secret leaked)', 'moksa-for-line' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mofoline_connector_ping' ); ?>
				<input type="hidden" name="action" value="mofoline_connector_ping" />
				<input type="hidden" name="connector" value="<?php echo esc_attr( $id ); ?>" />
				<button type="submit" class="button" <?php disabled( '' === (string) $c['webhook_url'] || empty( $c['enabled'] ) ); ?>><?php esc_html_e( 'Send test event', 'moksa-for-line' ); ?></button>
			</form>
		</div>

		<h2>
			<?php
			/* translators: %d: number of entries kept. */
			echo esc_html( sprintf( __( 'Failed deliveries (last %d)', 'moksa-for-line' ), CallLog::FAILURES_KEEP ) );
			?>
		</h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Event', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Result', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Attempt', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Next try', 'moksa-for-line' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $failures ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'None.', 'moksa-for-line' ); ?></td></tr>
				<?php endif; ?>
				<?php
				$results = array(
					'network'       => __( 'Could not connect', 'moksa-for-line' ),
					'disabled'      => __( 'Connector off', 'moksa-for-line' ),
					'queue_full'    => __( 'Too many waiting', 'moksa-for-line' ),
					'no_secret'     => __( 'Secret unreadable — issue a new one', 'moksa-for-line' ),
					'not_scheduled' => __( 'Could not be scheduled', 'moksa-for-line' ),
				);
				foreach ( $failures as $f ) :
					?>
					<tr>
						<td><?php echo esc_html( $when( (int) $f[0] ) ); ?></td>
						<td><code><?php echo esc_html( (string) $f[2] ); ?></code><br /><small><?php echo esc_html( (string) $f[1] ); ?></small></td>
						<td><?php echo esc_html( is_int( $f[3] ) ? 'HTTP ' . $f[3] : ( $results[ $f[3] ] ?? (string) $f[3] ) ); ?></td>
						<td><?php echo esc_html( (string) $f[4] ); ?></td>
						<td><?php echo esc_html( $f[5] ? $when( (int) $f[5] ) : __( 'Not retried', 'moksa-for-line' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2>
			<?php
			/* translators: %d: number of entries kept. */
			echo esc_html( sprintf( __( 'Recent calls (last %d)', 'moksa-for-line' ), CallLog::CALLS_KEEP ) );
			?>
		</h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Request', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Status', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Error', 'moksa-for-line' ); ?></th>
					<th><?php esc_html_e( 'Time taken', 'moksa-for-line' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $calls ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'None yet.', 'moksa-for-line' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $calls as $call ) : ?>
					<tr>
						<td><?php echo esc_html( $when( (int) $call[0] ) ); ?></td>
						<td><code><?php echo esc_html( $call[1] . ' ' . $call[2] ); ?></code></td>
						<td><?php echo esc_html( (string) $call[3] ); ?></td>
						<td><?php echo esc_html( '' !== (string) $call[4] ? (string) $call[4] : '—' ); ?></td>
						<td><?php echo esc_html( $call[5] . ' ms' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Delete', 'moksa-for-line' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-mofoline-confirm="<?php esc_attr_e( 'Delete this connector? Its account loses the access this connector gave it, waiting events are dropped, and its logs are deleted.', 'moksa-for-line' ); ?>"
			data-mofoline-confirm-label="<?php esc_attr_e( 'Delete', 'moksa-for-line' ); ?>">
			<?php wp_nonce_field( 'mofoline_connector_delete' ); ?>
			<input type="hidden" name="action" value="mofoline_connector_delete" />
			<input type="hidden" name="connector" value="<?php echo esc_attr( $id ); ?>" />
			<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Delete connector', 'moksa-for-line' ); ?></button>
		</form>
	</div>
	<?php
} )();
