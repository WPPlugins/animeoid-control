<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Animeoid_Control_Admin {
	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private string $new_key = '';
	private string $pairing_code = '';
	private int $pairing_expires = 0;

	public function __construct( Animeoid_Control_Auth $auth, Animeoid_Control_Audit_Log $audit ) {
		$this->auth  = $auth;
		$this->audit = $audit;

		add_action( 'admin_menu', array( $this, 'add_page' ) );
	}

	public function add_page(): void {
		add_management_page(
			'Animeoid Control',
			'Animeoid Control',
			'manage_options',
			'animeoid-control',
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->handle_post();
		$new_key = $this->new_key;
		$pairing_code = $this->pairing_code;
		$pairing_expires = $this->pairing_expires;
		$logs = $this->audit->recent( 20 );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Animeoid Control', 'animeoid-control' ); ?></h1>
			<p><?php esc_html_e( 'Private, restricted WordPress tools for your Animeoid Control MCP server.', 'animeoid-control' ); ?></p>
			<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'tools.php?page=animeoid-connect-ai' ) ); ?>">Connect ChatGPT or Claude</a> <a class="button" href="<?php echo esc_url( admin_url( 'tools.php?page=animeoid-control-security' ) ); ?>">Connections, revocation and operation approvals</a></p>
			<p>Legacy static-key REST authentication is disabled unless explicitly enabled in wp-config.php. AI apps connect through your Animeoid account (Animeoid AI page).</p>
			<table class="widefat striped" style="max-width: 900px; margin: 20px 0;">
				<tbody>
					<tr>
						<th scope="row" style="width: 220px;"><?php esc_html_e( 'REST base URL', 'animeoid-control' ); ?></th>
						<td><code><?php echo esc_html( rest_url( 'animeoid-control/v1' ) ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'AI connections', 'animeoid-control' ); ?></th>
						<td><?php esc_html_e( 'Through your Animeoid account only (Animeoid AI page).', 'animeoid-control' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection status', 'animeoid-control' ); ?></th>
						<td><?php echo $this->auth->has_key() ? esc_html__( 'REST key configured', 'animeoid-control' ) : esc_html__( 'No REST key configured', 'animeoid-control' ); ?></td>
					</tr>
				</tbody>
			</table>

			<div class="card"><h2><?php esc_html_e( 'Connect your AI', 'animeoid-control' ); ?></h2><p><?php esc_html_e( 'ChatGPT, Claude and other AI apps connect through your Animeoid account.', 'animeoid-control' ); ?></p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=animeoid-ai' ) ); ?>"><?php esc_html_e( 'Open Animeoid AI', 'animeoid-control' ); ?></a></div>

			<?php if ( '' !== $new_key ) : ?>
				<div class="notice notice-warning inline" style="max-width: 860px; padding: 12px;">
					<p><strong><?php esc_html_e( 'Copy this connection key now. It will not be shown again.', 'animeoid-control' ); ?></strong></p>
					<p><input type="text" readonly value="<?php echo esc_attr( $new_key ); ?>" style="width: 100%; font-family: monospace;" onclick="this.select();"></p>
				</div>
			<?php endif; ?>

			<div style="display: flex; gap: 12px; margin: 20px 0; align-items: center;">
				<form method="post" action="">
					<input type="hidden" name="animeoid_control_action" value="rotate_key">
					<?php wp_nonce_field( 'animeoid_control_rotate_key' ); ?>
					<?php submit_button( $this->auth->has_key() ? __( 'Rotate connection key', 'animeoid-control' ) : __( 'Generate connection key', 'animeoid-control' ), 'primary', 'submit', false ); ?>
				</form>
				<?php if ( $this->auth->has_key() ) : ?>
					<form method="post" action="" onsubmit="return confirm('Revoke the Animeoid Control connection key?');">
						<input type="hidden" name="animeoid_control_action" value="revoke_key">
						<?php wp_nonce_field( 'animeoid_control_revoke_key' ); ?>
						<?php submit_button( __( 'Revoke key', 'animeoid-control' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			</div>

			<h2><?php esc_html_e( 'Recent activity', 'animeoid-control' ); ?></h2>
			<table class="widefat striped" style="max-width: 1100px;">
				<thead><tr><th><?php esc_html_e( 'UTC time', 'animeoid-control' ); ?></th><th><?php esc_html_e( 'Action', 'animeoid-control' ); ?></th><th><?php esc_html_e( 'Object', 'animeoid-control' ); ?></th><th><?php esc_html_e( 'Status', 'animeoid-control' ); ?></th><th><?php esc_html_e( 'Message', 'animeoid-control' ); ?></th></tr></thead>
				<tbody>
				<?php if ( empty( $logs ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No Animeoid Control activity yet.', 'animeoid-control' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $logs as $log ) : ?>
						<tr>
							<td><?php echo esc_html( $log['created_at'] ); ?></td>
							<td><code><?php echo esc_html( $log['action'] ); ?></code></td>
							<td><?php echo esc_html( $log['object_type'] . ( $log['object_id'] ? ' #' . $log['object_id'] : '' ) ); ?></td>
							<td><?php echo esc_html( $log['status'] ); ?></td>
							<td><?php echo esc_html( $log['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private function handle_post(): void {
		if ( 'POST' !== Animeoid_Control_Request::method() ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['animeoid_control_action'] ?? '' ) );
		if ( 'generate_pairing_code' === $action ) { return; }

		if ( 'rotate_key' === $action ) {
			check_admin_referer( 'animeoid_control_rotate_key' );
			$this->new_key = $this->auth->rotate_key( get_current_user_id() );
			$this->audit->record( 'key_rotated', 'connection', 0, 'success', 'The connection key was generated or rotated.' );
		}

		if ( 'revoke_key' === $action ) {
			check_admin_referer( 'animeoid_control_revoke_key' );
			$this->auth->revoke_key();
			$this->audit->record( 'key_revoked', 'connection', 0, 'success', 'The connection key was revoked.' );
		}
	}
}
