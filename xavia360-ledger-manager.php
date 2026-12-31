<?php
/**
 * Plugin Name: Donation & Expense Ledger Manager
 * Plugin URI: https://github.com/shojil/Donation-Expense-Ledger-Manager
 * Description: Manage Types, date-wise Credited/Withdraw entries, Base Year settings, and map Types to WordPress pages with monthly opening/closing balances, CSV export, and pagination.
 * Version: 1.0.0
 * Author: Shoaib Jilani
 * Author URI: https://xavia360.org/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: donation-expense-ledger-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xavia360_Ledger_Manager_Plugin {

	const DB_VERSION        = '1.1.0';
	const DB_VERSION_OPTION = 'xavia360_lm_db_version';

	private $types_table;
	private $entries_table;
	private $rendered_pages = [];

	public function __construct() {
		global $wpdb;
		$this->types_table   = $wpdb->prefix . 'xavia360_lm_types';
		$this->entries_table = $wpdb->prefix . 'xavia360_lm_entries';

		register_activation_hook( __FILE__, [ $this, 'activate' ] );
		add_action( 'plugins_loaded', [ $this, 'maybe_upgrade_db' ] );
		add_action( 'admin_menu', [ $this, 'admin_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// Handle Admin Form Submissions.
		add_action( 'admin_post_xavia360_lm_save_type', [ $this, 'handle_save_type' ] );
		add_action( 'admin_post_xavia360_lm_delete_type', [ $this, 'handle_delete_type' ] );
		add_action( 'admin_post_xavia360_lm_save_entry', [ $this, 'handle_save_entry' ] );
		add_action( 'admin_post_xavia360_lm_delete_entry', [ $this, 'handle_delete_entry' ] );
		add_action( 'admin_post_xavia360_lm_save_settings', [ $this, 'handle_save_settings' ] );

		// Handle CSV Exports.
		add_action( 'admin_post_xavia360_lm_export_admin_csv', [ $this, 'handle_export_admin_csv' ] );
		add_action( 'admin_post_xavia360_lm_export_frontend_csv', [ $this, 'handle_export_frontend_csv' ] );
		add_action( 'admin_post_nopriv_xavia360_lm_export_frontend_csv', [ $this, 'handle_export_frontend_csv' ] );

		// Auto-inject ledger tables onto mapped pages + shortcode fallback.
		add_filter( 'the_content', [ $this, 'inject_frontend_ledgers' ] );
		add_shortcode( 'xavia360_ledger', [ $this, 'render_shortcode' ] );
	}

	/**
	 * Create or update custom database tables.
	 */
	private function create_tables() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		$sql_types = "CREATE TABLE {$this->types_table} (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		$sql_entries = "CREATE TABLE {$this->entries_table} (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			type_id mediumint(9) NOT NULL,
			entry_date date NOT NULL,
			description text NOT NULL,
			amount decimal(15,2) NOT NULL DEFAULT 0.00,
			transaction_type varchar(20) NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY type_id (type_id),
			KEY entry_date (entry_date)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_types );
		dbDelta( $sql_entries );
	}

	/**
	 * Ensure default options exist.
	 */
	private function ensure_default_options() {
		if ( false === get_option( 'xavia360_lm_page_mappings' ) ) {
			update_option( 'xavia360_lm_page_mappings', [] );
		}
		if ( false === get_option( 'xavia360_lm_base_year' ) ) {
			update_option( 'xavia360_lm_base_year', gmdate( 'Y' ) );
		}
		if ( false === get_option( 'xavia360_lm_enable_frontend_csv' ) ) {
			update_option( 'xavia360_lm_enable_frontend_csv', '1' );
		}
		if ( false === get_option( 'xavia360_lm_currency' ) ) {
			update_option( 'xavia360_lm_currency', 'Rs' );
		}
		if ( false === get_option( 'xavia360_lm_currency_position' ) ) {
			update_option( 'xavia360_lm_currency_position', 'before' );
		}
	}

	/**
	 * Activation hook: create tables, defaults, and record DB version.
	 */
	public function activate() {
		$this->create_tables();
		$this->ensure_default_options();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Run versioned schema upgrades when plugin updates bypass activation.
	 */
	public function maybe_upgrade_db() {
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$installed_version = get_option( self::DB_VERSION_OPTION, '0.0.0' );
		if ( version_compare( $installed_version, self::DB_VERSION, '>=' ) ) {
			$this->ensure_default_options();
			return;
		}

		if ( version_compare( $installed_version, '1.0.0', '<' ) ) {
			$this->create_tables();
		}

		if ( version_compare( $installed_version, '1.1.0', '<' ) ) {
			$this->create_tables();
			$this->migrate_legacy_lm_tables();
		}

		$this->ensure_default_options();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Copy rows and options from legacy lm_* tables/options to xavia360_lm_*.
	 */
	private function migrate_legacy_lm_tables() {
		global $wpdb;

		$old_types   = $wpdb->prefix . 'lm_types';
		$old_entries = $wpdb->prefix . 'lm_entries';

		$old_base_year = get_option( 'lm_base_year', false );
		if ( false !== $old_base_year && false === get_option( 'xavia360_lm_base_year', false ) ) {
			update_option( 'xavia360_lm_base_year', $old_base_year );
		}

		$old_mappings = get_option( 'lm_page_mappings', false );
		if ( false !== $old_mappings && false === get_option( 'xavia360_lm_page_mappings', false ) ) {
			update_option( 'xavia360_lm_page_mappings', $old_mappings );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$old_types_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_types ) );
		if ( $old_types_exists === $old_types ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "INSERT IGNORE INTO {$this->types_table} (id, name) SELECT id, name FROM {$old_types}" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$old_entries_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_entries ) );
		if ( $old_entries_exists === $old_entries ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "INSERT IGNORE INTO {$this->entries_table} (id, type_id, entry_date, description, amount, transaction_type, created_at) SELECT id, type_id, entry_date, description, amount, transaction_type, created_at FROM {$old_entries}" );
		}
	}

	public function enqueue_assets() {
		wp_enqueue_style( 'xavia360-lm-styles', plugin_dir_url( __FILE__ ) . 'style.css', [], '1.1.0' );
	}

	/**
	 * Format an amount with configured currency and position.
	 *
	 * @param float $amount Numeric amount.
	 * @return string
	 */
	private function format_currency( $amount ) {
		$formatted = number_format( (float) $amount, 2 );
		$currency  = get_option( 'xavia360_lm_currency', 'Rs' );
		$currency  = is_string( $currency ) ? trim( $currency ) : 'Rs';
		if ( '' === $currency ) {
			return $formatted;
		}

		$position = get_option( 'xavia360_lm_currency_position', 'before' );
		if ( 'after' === $position ) {
			return $formatted . ' ' . $currency;
		}

		return $currency . ' ' . $formatted;
	}

	/**
	 * Validate a YYYY-MM-DD date string.
	 *
	 * @param string $date Raw input.
	 * @return string Valid Y-m-d date or fallback to today (UTC).
	 */
	private function sanitize_entry_date( $date ) {
		$raw = sanitize_text_field( (string) $date );
		$dt  = DateTimeImmutable::createFromFormat( 'Y-m-d', $raw );
		if ( $dt && $dt->format( 'Y-m-d' ) === $raw ) {
			return $raw;
		}
		return gmdate( 'Y-m-d' );
	}

	/**
	 * Return translated transaction label.
	 *
	 * @param string $type Transaction type.
	 * @return string
	 */
	private function get_transaction_label( $type ) {
		if ( 'withdraw' === $type ) {
			return __( 'Withdraw', 'donation-expense-ledger-manager' );
		}
		return __( 'Credited', 'donation-expense-ledger-manager' );
	}

	/**
	 * Admin Navigation Menu.
	 */
	public function admin_menu() {
		add_menu_page(
			__( 'Ledger Manager', 'donation-expense-ledger-manager' ),
			__( 'Ledger Manager', 'donation-expense-ledger-manager' ),
			'manage_options',
			'xavia360-lm-entries',
			[ $this, 'page_entries' ],
			'dashicons-book-alt',
			26
		);
		add_submenu_page(
			'xavia360-lm-entries',
			__( 'Entries', 'donation-expense-ledger-manager' ),
			__( 'Entries', 'donation-expense-ledger-manager' ),
			'manage_options',
			'xavia360-lm-entries',
			[ $this, 'page_entries' ]
		);
		add_submenu_page(
			'xavia360-lm-entries',
			__( 'Manage Types', 'donation-expense-ledger-manager' ),
			__( 'Manage Types', 'donation-expense-ledger-manager' ),
			'manage_options',
			'xavia360-lm-types',
			[ $this, 'page_types' ]
		);
		add_submenu_page(
			'xavia360-lm-entries',
			__( 'Settings & Mapping', 'donation-expense-ledger-manager' ),
			__( 'Settings & Mapping', 'donation-expense-ledger-manager' ),
			'manage_options',
			'xavia360-lm-settings',
			[ $this, 'page_settings' ]
		);
	}

	/* ==========================================================================
	   ADMIN PAGE 1: MANAGE ENTRIES
	   ========================================================================== */
	public function page_entries() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$types = $wpdb->get_results( "SELECT * FROM {$this->types_table} ORDER BY name ASC" );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_id    = isset( $_GET['edit'] ) ? intval( $_GET['edit'] ) : 0;
		$edit_entry = null;
		if ( $edit_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$edit_entry = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->entries_table} WHERE id = %d", $edit_id ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_type = isset( $_GET['filter_type'] ) ? intval( $_GET['filter_type'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged       = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$per_page    = 50;
		$offset      = ( $paged - 1 ) * $per_page;

		$like = '%' . $wpdb->esc_like( $search ) . '%';

		if ( '' !== $search && $filter_type > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->entries_table} e WHERE (e.description LIKE %s OR e.entry_date LIKE %s OR e.amount LIKE %s) AND e.type_id = %d",
					$like,
					$like,
					$like,
					$filter_type
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$entries = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.*, t.name as type_name FROM {$this->entries_table} e LEFT JOIN {$this->types_table} t ON e.type_id = t.id WHERE (e.description LIKE %s OR e.entry_date LIKE %s OR e.amount LIKE %s) AND e.type_id = %d ORDER BY e.entry_date DESC, e.id DESC LIMIT %d OFFSET %d",
					$like,
					$like,
					$like,
					$filter_type,
					$per_page,
					$offset
				)
			);
		} elseif ( '' !== $search ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->entries_table} e WHERE (e.description LIKE %s OR e.entry_date LIKE %s OR e.amount LIKE %s)",
					$like,
					$like,
					$like
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$entries = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.*, t.name as type_name FROM {$this->entries_table} e LEFT JOIN {$this->types_table} t ON e.type_id = t.id WHERE (e.description LIKE %s OR e.entry_date LIKE %s OR e.amount LIKE %s) ORDER BY e.entry_date DESC, e.id DESC LIMIT %d OFFSET %d",
					$like,
					$like,
					$like,
					$per_page,
					$offset
				)
			);
		} elseif ( $filter_type > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->entries_table} e WHERE e.type_id = %d",
					$filter_type
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$entries = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.*, t.name as type_name FROM {$this->entries_table} e LEFT JOIN {$this->types_table} t ON e.type_id = t.id WHERE e.type_id = %d ORDER BY e.entry_date DESC, e.id DESC LIMIT %d OFFSET %d",
					$filter_type,
					$per_page,
					$offset
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->entries_table} e" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$entries = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.*, t.name as type_name FROM {$this->entries_table} e LEFT JOIN {$this->types_table} t ON e.type_id = t.id ORDER BY e.entry_date DESC, e.id DESC LIMIT %d OFFSET %d",
					$per_page,
					$offset
				)
			);
		}
		$total_pages = (int) ceil( $total_items / $per_page );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		?>
		<div class="wrap xavia360-lm-wrap">
			<h1><?php echo esc_html( $edit_entry ? __( 'Edit Ledger Entry', 'donation-expense-ledger-manager' ) : __( 'Add Ledger Entry', 'donation-expense-ledger-manager' ) ); ?></h1>

			<?php if ( 'saved' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Entry saved successfully.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php elseif ( 'deleted' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Entry deleted.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php elseif ( 'error' === $status ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Could not save entry. Please verify your inputs.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php endif; ?>

			<?php if ( empty( $types ) ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						printf(
							/* translators: %s: link to Manage Types screen */
							esc_html__( 'Please create at least one Type (e.g., Food Donations) in %s first.', 'donation-expense-ledger-manager' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=xavia360-lm-types' ) ) . '">' . esc_html__( 'Manage Types', 'donation-expense-ledger-manager' ) . '</a>'
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<div class="xavia360-lm-card">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="xavia360_lm_save_entry">
						<?php wp_nonce_field( 'xavia360_lm_save_entry_nonce' ); ?>
						<?php if ( $edit_entry ) : ?>
							<input type="hidden" name="entry_id" value="<?php echo esc_attr( $edit_entry->id ); ?>">
						<?php endif; ?>

						<div class="xavia360-lm-form-grid">
							<div>
								<label><strong><?php esc_html_e( 'Type', 'donation-expense-ledger-manager' ); ?></strong></label><br>
								<select name="type_id" required>
									<option value=""><?php esc_html_e( '-- Select Type --', 'donation-expense-ledger-manager' ); ?></option>
									<?php foreach ( $types as $t ) : ?>
										<option value="<?php echo esc_attr( $t->id ); ?>" <?php selected( $edit_entry ? $edit_entry->type_id : '', $t->id ); ?>>
											<?php echo esc_html( $t->name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div>
								<label><strong><?php esc_html_e( 'Date', 'donation-expense-ledger-manager' ); ?></strong></label><br>
								<input type="date" name="entry_date" value="<?php echo esc_attr( $edit_entry ? $edit_entry->entry_date : gmdate( 'Y-m-d' ) ); ?>" required>
							</div>
							<div>
								<label><strong><?php esc_html_e( 'Amount', 'donation-expense-ledger-manager' ); ?></strong></label><br>
								<input type="number" step="0.01" min="0" name="amount" value="<?php echo esc_attr( $edit_entry ? $edit_entry->amount : '' ); ?>" required placeholder="0.00">
							</div>
							<div>
								<label><strong><?php esc_html_e( 'Credited / Withdraw', 'donation-expense-ledger-manager' ); ?></strong></label><br>
								<select name="transaction_type" required>
									<option value="credited" <?php selected( $edit_entry ? $edit_entry->transaction_type : '', 'credited' ); ?>><?php esc_html_e( 'Credited', 'donation-expense-ledger-manager' ); ?></option>
									<option value="withdraw" <?php selected( $edit_entry ? $edit_entry->transaction_type : '', 'withdraw' ); ?>><?php esc_html_e( 'Withdraw', 'donation-expense-ledger-manager' ); ?></option>
								</select>
							</div>
							<div class="xavia360-lm-full-width">
								<label><strong><?php esc_html_e( 'Description', 'donation-expense-ledger-manager' ); ?></strong></label><br>
								<input type="text" name="description" value="<?php echo esc_attr( $edit_entry ? $edit_entry->description : '' ); ?>" required placeholder="<?php esc_attr_e( 'Enter details...', 'donation-expense-ledger-manager' ); ?>">
							</div>
						</div>
						<p>
							<button type="submit" class="button button-primary">
								<?php echo esc_html( $edit_entry ? __( 'Update Entry', 'donation-expense-ledger-manager' ) : __( 'Save Entry', 'donation-expense-ledger-manager' ) ); ?>
							</button>
							<?php if ( $edit_entry ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=xavia360-lm-entries' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'donation-expense-ledger-manager' ); ?></a>
							<?php endif; ?>
						</p>
					</form>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'All Entries', 'donation-expense-ledger-manager' ); ?></h2>
			<form method="get" class="xavia360-lm-search-bar">
				<input type="hidden" name="page" value="xavia360-lm-entries">
				<input type="text" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search description, date, amount...', 'donation-expense-ledger-manager' ); ?>">
				<select name="filter_type">
					<option value="0"><?php esc_html_e( 'All Types', 'donation-expense-ledger-manager' ); ?></option>
					<?php foreach ( $types as $t ) : ?>
						<option value="<?php echo esc_attr( $t->id ); ?>" <?php selected( $filter_type, $t->id ); ?>><?php echo esc_html( $t->name ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Search / Filter', 'donation-expense-ledger-manager' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=xavia360-lm-entries' ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'donation-expense-ledger-manager' ); ?></a>
				<?php
				$export_url = wp_nonce_url(
					add_query_arg(
						[
							'action'      => 'xavia360_lm_export_admin_csv',
							's'           => $search,
							'filter_type' => $filter_type,
						],
						admin_url( 'admin-post.php' )
					),
					'xavia360_lm_export_admin_csv'
				);
				?>
				<a href="<?php echo esc_url( $export_url ); ?>" class="button"><?php esc_html_e( 'Export CSV', 'donation-expense-ledger-manager' ); ?></a>
			</form>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th width="12%"><?php esc_html_e( 'Date', 'donation-expense-ledger-manager' ); ?></th>
						<th width="18%"><?php esc_html_e( 'Type', 'donation-expense-ledger-manager' ); ?></th>
						<th width="36%"><?php esc_html_e( 'Description', 'donation-expense-ledger-manager' ); ?></th>
						<th width="10%"><?php esc_html_e( 'Action', 'donation-expense-ledger-manager' ); ?></th>
						<th width="12%"><?php esc_html_e( 'Amount', 'donation-expense-ledger-manager' ); ?></th>
						<th width="12%"><?php esc_html_e( 'Manage', 'donation-expense-ledger-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( $entries ) : ?>
						<?php foreach ( $entries as $row ) : ?>
							<tr>
								<td><?php echo esc_html( $row->entry_date ); ?></td>
								<td><?php echo esc_html( $row->type_name ? $row->type_name : __( 'Deleted Type', 'donation-expense-ledger-manager' ) ); ?></td>
								<td><?php echo esc_html( $row->description ); ?></td>
								<td>
									<span class="xavia360-lm-badge <?php echo 'credited' === $row->transaction_type ? 'xavia360-lm-credit' : 'xavia360-lm-withdraw'; ?>">
										<?php echo esc_html( $this->get_transaction_label( $row->transaction_type ) ); ?>
									</span>
								</td>
								<td><strong><?php echo esc_html( $this->format_currency( $row->amount ) ); ?></strong></td>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=xavia360-lm-entries&edit=' . $row->id ) ); ?>"><?php esc_html_e( 'Edit', 'donation-expense-ledger-manager' ); ?></a> |
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=xavia360_lm_delete_entry&id=' . $row->id ), 'xavia360_lm_delete_entry_' . $row->id ) ); ?>"
									   onclick="return confirm('<?php echo esc_js( __( 'Delete this entry?', 'donation-expense-ledger-manager' ) ); ?>');" style="color:#b32d2e;"><?php esc_html_e( 'Delete', 'donation-expense-ledger-manager' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php else : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No entries found.', 'donation-expense-ledger-manager' ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					$base_url = remove_query_arg( [ 'paged', 'status', 'edit' ] );
					echo wp_kses_post(
						paginate_links(
							[
								'base'      => add_query_arg( 'paged', '%#%', $base_url ),
								'format'    => '',
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
								'total'     => $total_pages,
								'current'   => $paged,
							]
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ==========================================================================
	   ADMIN PAGE 2: MANAGE TYPES
	   ========================================================================== */
	public function page_types() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$types  = $wpdb->get_results( "SELECT * FROM {$this->types_table} ORDER BY id DESC" );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		?>
		<div class="wrap xavia360-lm-wrap">
			<h1><?php esc_html_e( 'Manage Types', 'donation-expense-ledger-manager' ); ?></h1>
			<?php if ( 'added' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Type added successfully.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php elseif ( 'deleted' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Type deleted.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php endif; ?>

			<div class="xavia360-lm-card">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="xavia360_lm_save_type">
					<?php wp_nonce_field( 'xavia360_lm_save_type_nonce' ); ?>
					<label><strong><?php esc_html_e( 'New Type Name', 'donation-expense-ledger-manager' ); ?></strong> <?php esc_html_e( '(e.g., Food Donations, Cloth Donations, Society Maintenance)', 'donation-expense-ledger-manager' ); ?></label><br>
					<input type="text" name="type_name" required style="width: 320px; margin-top:6px;">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Add Type', 'donation-expense-ledger-manager' ); ?></button>
				</form>
			</div>

			<table class="wp-list-table widefat fixed striped" style="max-width: 650px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'donation-expense-ledger-manager' ); ?></th>
						<th><?php esc_html_e( 'Type Name', 'donation-expense-ledger-manager' ); ?></th>
						<th><?php esc_html_e( 'Action', 'donation-expense-ledger-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( $types ) : ?>
						<?php foreach ( $types as $t ) : ?>
							<tr>
								<td><?php echo esc_html( $t->id ); ?></td>
								<td><strong><?php echo esc_html( $t->name ); ?></strong></td>
								<td>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=xavia360_lm_delete_type&id=' . $t->id ), 'xavia360_lm_delete_type_' . $t->id ) ); ?>"
									   onclick="return confirm('<?php echo esc_js( __( 'Deleting this type will also delete its entries. Continue?', 'donation-expense-ledger-manager' ) ); ?>');" style="color:#b32d2e;"><?php esc_html_e( 'Delete', 'donation-expense-ledger-manager' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php else : ?>
						<tr><td colspan="3"><?php esc_html_e( 'No types created yet.', 'donation-expense-ledger-manager' ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* ==========================================================================
	   ADMIN PAGE 3: SETTINGS
	   ========================================================================== */
	public function page_settings() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$types = $wpdb->get_results( "SELECT * FROM {$this->types_table} ORDER BY name ASC" );
		$pages = get_pages();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$years = $wpdb->get_col( "SELECT DISTINCT YEAR(entry_date) FROM {$this->entries_table} ORDER BY YEAR(entry_date) DESC" );
		if ( empty( $years ) ) {
			$years = [ gmdate( 'Y' ) ];
		}

		$base_year           = get_option( 'xavia360_lm_base_year', $years[0] );
		$mappings            = get_option( 'xavia360_lm_page_mappings', [] );
		$enable_frontend_csv = get_option( 'xavia360_lm_enable_frontend_csv', '1' );
		$currency            = get_option( 'xavia360_lm_currency', 'Rs' );
		$currency_position   = get_option( 'xavia360_lm_currency_position', 'before' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status              = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		?>
		<div class="wrap xavia360-lm-wrap">
			<h1><?php esc_html_e( 'Settings & Page Mapping', 'donation-expense-ledger-manager' ); ?></h1>
			<?php if ( 'saved' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings and page mappings saved.', 'donation-expense-ledger-manager' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="xavia360_lm_save_settings">
				<?php wp_nonce_field( 'xavia360_lm_save_settings_nonce' ); ?>

				<div class="xavia360-lm-card">
					<h3><?php esc_html_e( 'Base Year Setting', 'donation-expense-ledger-manager' ); ?></h3>
					<label for="xavia360_lm_base_year"><strong><?php esc_html_e( 'Base Year', 'donation-expense-ledger-manager' ); ?></strong></label><br>
					<select name="xavia360_lm_base_year" id="xavia360_lm_base_year" style="min-width: 180px; margin-top: 6px;">
						<?php foreach ( $years as $yr ) : ?>
							<option value="<?php echo esc_attr( $yr ); ?>" <?php selected( $base_year, $yr ); ?>><?php echo esc_html( $yr ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Unique years automatically pulled from all saved entry dates.', 'donation-expense-ledger-manager' ); ?></p>
				</div>

				<div class="xavia360-lm-card">
					<h3><?php esc_html_e( 'Currency Setting', 'donation-expense-ledger-manager' ); ?></h3>
					<div class="xavia360-lm-currency-row">
						<div>
							<label for="xavia360_lm_currency"><strong><?php esc_html_e( 'Currency Symbol / Code', 'donation-expense-ledger-manager' ); ?></strong></label><br>
							<input type="text" name="xavia360_lm_currency" id="xavia360_lm_currency" value="<?php echo esc_attr( $currency ); ?>" style="width: 180px; margin-top: 6px;" placeholder="Rs">
						</div>
						<div>
							<label><strong><?php esc_html_e( 'Currency Position', 'donation-expense-ledger-manager' ); ?></strong></label><br>
							<div class="xavia360-lm-radio-group" style="margin-top: 8px;">
								<label style="margin-right: 16px;">
									<input type="radio" name="xavia360_lm_currency_position" value="before" <?php checked( 'before', $currency_position ); ?>>
									<?php esc_html_e( 'Before amount (Left)', 'donation-expense-ledger-manager' ); ?>
								</label>
								<label>
									<input type="radio" name="xavia360_lm_currency_position" value="after" <?php checked( 'after', $currency_position ); ?>>
									<?php esc_html_e( 'After amount (Right)', 'donation-expense-ledger-manager' ); ?>
								</label>
							</div>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'Default is Rs shown before the amount (e.g., Rs 500.00).', 'donation-expense-ledger-manager' ); ?></p>
				</div>

				<div class="xavia360-lm-card">
					<h3><?php esc_html_e( 'Frontend Export', 'donation-expense-ledger-manager' ); ?></h3>
					<label for="xavia360_lm_enable_frontend_csv">
						<input type="checkbox" name="xavia360_lm_enable_frontend_csv" id="xavia360_lm_enable_frontend_csv" value="1" <?php checked( '1', $enable_frontend_csv ); ?>>
						<strong><?php esc_html_e( 'Enable public frontend CSV downloads', 'donation-expense-ledger-manager' ); ?></strong>
					</label>
					<p class="description"><?php esc_html_e( 'When unchecked, CSV export buttons are hidden on mapped pages and public frontend CSV export requests are blocked.', 'donation-expense-ledger-manager' ); ?></p>
				</div>

				<div class="xavia360-lm-card">
					<h3><?php esc_html_e( 'Map Types to Pages', 'donation-expense-ledger-manager' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Select a WordPress page for each Type. If you map multiple Types to the same page, all of them will display separately on that page with their own totals and pagination.', 'donation-expense-ledger-manager' ); ?></p>

					<table class="wp-list-table widefat fixed striped" style="margin-top: 15px;">
						<thead>
							<tr>
								<th width="45%"><?php esc_html_e( 'Type', 'donation-expense-ledger-manager' ); ?></th>
								<th width="55%"><?php esc_html_e( 'Select Page to Display', 'donation-expense-ledger-manager' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( $types ) : ?>
								<?php foreach ( $types as $t ) : ?>
									<?php $selected_page = isset( $mappings[ $t->id ] ) ? $mappings[ $t->id ] : 0; ?>
									<tr>
										<td>
											<select name="map_type[]" disabled style="width:100%;">
												<option value="<?php echo esc_attr( $t->id ); ?>" selected><?php echo esc_html( $t->name ); ?></option>
											</select>
											<input type="hidden" name="type_ids[]" value="<?php echo esc_attr( $t->id ); ?>">
										</td>
										<td>
											<select name="page_ids[]" style="width:100%;">
												<option value="0"><?php esc_html_e( '-- Do Not Show on Any Page --', 'donation-expense-ledger-manager' ); ?></option>
												<?php foreach ( $pages as $p ) : ?>
													<option value="<?php echo esc_attr( $p->ID ); ?>" <?php selected( $selected_page, $p->ID ); ?>>
														<?php echo esc_html( $p->post_title ); ?>
													</option>
												<?php endforeach; ?>
											</select>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php else : ?>
								<tr><td colspan="2"><?php esc_html_e( 'No Types found. Create Types first.', 'donation-expense-ledger-manager' ); ?></td></tr>
							<?php endif; ?>
						</tbody>
					</table>
				</div>

				<p><button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save Settings', 'donation-expense-ledger-manager' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/* ==========================================================================
	   ADMIN FORM HANDLERS
	   ========================================================================== */
	public function handle_save_type() {
		check_admin_referer( 'xavia360_lm_save_type_nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}
		global $wpdb;
		$name = isset( $_POST['type_name'] ) ? sanitize_text_field( wp_unslash( $_POST['type_name'] ) ) : '';
		if ( '' !== $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->insert( $this->types_table, [ 'name' => $name ], [ '%s' ] );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-types&status=added' ) );
		exit;
	}

	public function handle_delete_type() {
		$id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
		check_admin_referer( 'xavia360_lm_delete_type_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->delete( $this->types_table, [ 'id' => $id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->delete( $this->entries_table, [ 'type_id' => $id ], [ '%d' ] );
		wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-types&status=deleted' ) );
		exit;
	}

	public function handle_save_entry() {
		check_admin_referer( 'xavia360_lm_save_entry_nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}
		global $wpdb;

		$tx_type = isset( $_POST['transaction_type'] ) ? sanitize_text_field( wp_unslash( $_POST['transaction_type'] ) ) : 'credited';
		$type_id = isset( $_POST['type_id'] ) ? intval( $_POST['type_id'] ) : 0;
		$amount  = isset( $_POST['amount'] ) ? max( 0.0, floatval( $_POST['amount'] ) ) : 0.0;
		$desc    = isset( $_POST['description'] ) ? sanitize_text_field( wp_unslash( $_POST['description'] ) ) : '';
		$date    = $this->sanitize_entry_date( isset( $_POST['entry_date'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_date'] ) ) : '' );

		if ( $type_id <= 0 || '' === $desc ) {
			wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-entries&status=error' ) );
			exit;
		}

		$data = [
			'type_id'          => $type_id,
			'entry_date'       => $date,
			'description'      => $desc,
			'amount'           => $amount,
			'transaction_type' => in_array( $tx_type, [ 'credited', 'withdraw' ], true ) ? $tx_type : 'credited',
		];

		if ( ! empty( $_POST['entry_id'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->update( $this->entries_table, $data, [ 'id' => intval( $_POST['entry_id'] ) ] );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->insert( $this->entries_table, $data );
		}

		$status = ( false === $result ) ? 'error' : 'saved';
		wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-entries&status=' . $status ) );
		exit;
	}

	public function handle_delete_entry() {
		$id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
		check_admin_referer( 'xavia360_lm_delete_entry_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->delete( $this->entries_table, [ 'id' => $id ], [ '%d' ] );
		wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-entries&status=deleted' ) );
		exit;
	}

	public function handle_save_settings() {
		check_admin_referer( 'xavia360_lm_save_settings_nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}

		if ( isset( $_POST['xavia360_lm_base_year'] ) ) {
			update_option( 'xavia360_lm_base_year', intval( $_POST['xavia360_lm_base_year'] ) );
		}

		$currency = isset( $_POST['xavia360_lm_currency'] ) ? sanitize_text_field( wp_unslash( $_POST['xavia360_lm_currency'] ) ) : 'Rs';
		$currency = trim( $currency );
		update_option( 'xavia360_lm_currency', '' !== $currency ? $currency : 'Rs' );

		$currency_position = isset( $_POST['xavia360_lm_currency_position'] ) ? sanitize_key( wp_unslash( $_POST['xavia360_lm_currency_position'] ) ) : 'before';
		if ( ! in_array( $currency_position, [ 'before', 'after' ], true ) ) {
			$currency_position = 'before';
		}
		update_option( 'xavia360_lm_currency_position', $currency_position );

		$enable_frontend_csv = isset( $_POST['xavia360_lm_enable_frontend_csv'] ) ? '1' : '0';
		update_option( 'xavia360_lm_enable_frontend_csv', $enable_frontend_csv );

		$mappings = [];
		if ( isset( $_POST['type_ids'] ) && isset( $_POST['page_ids'] ) && is_array( $_POST['type_ids'] ) && is_array( $_POST['page_ids'] ) ) {
			$page_ids = array_map( 'intval', wp_unslash( $_POST['page_ids'] ) );
			foreach ( array_map( 'intval', wp_unslash( $_POST['type_ids'] ) ) as $index => $type_id ) {
				$mappings[ intval( $type_id ) ] = isset( $page_ids[ $index ] ) ? $page_ids[ $index ] : 0;
			}
		}
		update_option( 'xavia360_lm_page_mappings', $mappings );

		wp_safe_redirect( admin_url( 'admin.php?page=xavia360-lm-settings&status=saved' ) );
		exit;
	}

	/* ==========================================================================
	   CSV EXPORT HANDLERS
	   ========================================================================== */
	private function output_csv( $filename, array $headers, array $rows ) {
		if ( headers_sent() ) {
			wp_die( esc_html__( 'Headers already sent; unable to stream CSV.', 'donation-expense-ledger-manager' ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sanitize_file_name( $filename ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			wp_die( esc_html__( 'Unable to open output stream for CSV export.', 'donation-expense-ledger-manager' ) );
		}

		// UTF-8 BOM so spreadsheet tools render non-ASCII descriptions properly.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $out, "ï»¿" );

		fputcsv( $out, array_map( [ $this, 'sanitize_csv_cell' ], $headers ) );
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( [ $this, 'sanitize_csv_cell' ], $row ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		exit;
	}

	private function sanitize_csv_cell( $value ) {
		$str = (string) $value;
		if ( '' !== $str && in_array( $str[0], [ '=', '+', '-', '@', "	", "
" ], true ) ) {
			return "'" . $str;
		}
		return $str;
	}

	public function handle_export_admin_csv() {
		check_admin_referer( 'xavia360_lm_export_admin_csv' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'donation-expense-ledger-manager' ) );
		}

		global $wpdb;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_type = isset( $_GET['filter_type'] ) ? intval( $_GET['filter_type'] ) : 0;

		$where  = 'WHERE 1=1';
		$params = [];
		if ( '' !== $search ) {
			$where .= ' AND (e.description LIKE %s OR e.entry_date LIKE %s OR e.amount LIKE %s)';
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			array_push( $params, $like, $like, $like );
		}
		if ( $filter_type > 0 ) {
			$where   .= ' AND e.type_id = %d';
			$params[] = $filter_type;
		}

		$sql = "SELECT e.entry_date, t.name AS type_name, e.description, e.transaction_type, e.amount
				FROM {$this->entries_table} e
				LEFT JOIN {$this->types_table} t ON e.type_id = t.id
				$where ORDER BY e.entry_date DESC, e.id DESC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$entries = ! empty( $params ) ? $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_results( $sql );

		$headers = [
			__( 'Date', 'donation-expense-ledger-manager' ),
			__( 'Type', 'donation-expense-ledger-manager' ),
			__( 'Description', 'donation-expense-ledger-manager' ),
			__( 'Action', 'donation-expense-ledger-manager' ),
			__( 'Amount', 'donation-expense-ledger-manager' ),
		];
		$rows = [];
		foreach ( $entries as $row ) {
			$rows[] = [
				$row->entry_date,
				$row->type_name ? $row->type_name : __( 'Deleted Type', 'donation-expense-ledger-manager' ),
				$row->description,
				$this->get_transaction_label( $row->transaction_type ),
				number_format( (float) $row->amount, 2, '.', '' ),
			];
		}

		$this->output_csv(
			'xavia360-ledger-entries-' . gmdate( 'Y-m-d' ) . '.csv',
			$headers,
			$rows
		);
	}

	public function handle_export_frontend_csv() {
		if ( '1' !== get_option( 'xavia360_lm_enable_frontend_csv', '1' ) ) {
			wp_die( esc_html__( 'Frontend CSV downloads are disabled.', 'donation-expense-ledger-manager' ) );
		}

		global $wpdb;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page_id = isset( $_GET['page_id'] ) ? intval( $_GET['page_id'] ) : 0;
		if ( $page_id <= 0 || 'page' !== get_post_type( $page_id ) || 'publish' !== get_post_status( $page_id ) ) {
			wp_die( esc_html__( 'Invalid page.', 'donation-expense-ledger-manager' ) );
		}
		if ( post_password_required( $page_id ) ) {
			wp_die( esc_html__( 'This page is password protected.', 'donation-expense-ledger-manager' ) );
		}

		$mappings       = get_option( 'xavia360_lm_page_mappings', [] );
		$assigned_types = [];
		foreach ( $mappings as $type_id => $mapped_page_id ) {
			if ( intval( $mapped_page_id ) === $page_id ) {
				$assigned_types[] = intval( $type_id );
			}
		}

		if ( empty( $assigned_types ) ) {
			wp_die( esc_html__( 'No ledgers mapped to this page.', 'donation-expense-ledger-manager' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_type = isset( $_GET['type_id'] ) ? intval( $_GET['type_id'] ) : 0;
		if ( $requested_type > 0 ) {
			if ( ! in_array( $requested_type, $assigned_types, true ) ) {
				wp_die( esc_html__( 'Type is not mapped to this page.', 'donation-expense-ledger-manager' ) );
			}
			$target_types = [ $requested_type ];
		} else {
			$target_types = $assigned_types;
		}

		$default_year   = (int) get_option( 'xavia360_lm_base_year', gmdate( 'Y' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_year  = isset( $_GET['xavia360_lm_year'] ) ? intval( $_GET['xavia360_lm_year'] ) : $default_year;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_month = isset( $_GET['xavia360_lm_month'] ) ? max( 1, min( 12, intval( $_GET['xavia360_lm_month'] ) ) ) : (int) gmdate( 'm' );

		$start_of_month = sprintf( '%04d-%02d-01', $selected_year, $selected_month );
		$end_of_month   = gmdate( 'Y-m-t', strtotime( $start_of_month ) );

		$headers = [
			__( 'Type', 'donation-expense-ledger-manager' ),
			__( 'Date', 'donation-expense-ledger-manager' ),
			__( 'Description', 'donation-expense-ledger-manager' ),
			__( 'Credited', 'donation-expense-ledger-manager' ),
			__( 'Withdraw', 'donation-expense-ledger-manager' ),
		];
		$rows = [];

		foreach ( $target_types as $type_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$type_name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$this->types_table} WHERE id = %d", $type_id ) );
			if ( ! $type_name ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$prev_credit = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'credited' AND entry_date < %s",
					$type_id,
					$start_of_month
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$prev_withdraw = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'withdraw' AND entry_date < %s",
					$type_id,
					$start_of_month
				)
			);
			$starting_balance = $prev_credit - $prev_withdraw;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$month_credit = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'credited' AND entry_date BETWEEN %s AND %s",
					$type_id,
					$start_of_month,
					$end_of_month
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$month_withdraw = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'withdraw' AND entry_date BETWEEN %s AND %s",
					$type_id,
					$start_of_month,
					$end_of_month
				)
			);
			$closing_balance = $starting_balance + $month_credit - $month_withdraw;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$ledger_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT entry_date, description, transaction_type, amount
					 FROM {$this->entries_table}
					 WHERE type_id = %d AND entry_date BETWEEN %s AND %s
					 ORDER BY entry_date ASC, id ASC",
					$type_id,
					$start_of_month,
					$end_of_month
				)
			);

			$rows[] = [ $type_name, $start_of_month, __( 'Month Starting Balance', 'donation-expense-ledger-manager' ), number_format( $starting_balance, 2, '.', '' ), '' ];
			foreach ( $ledger_rows as $r ) {
				$rows[] = [
					$type_name,
					$r->entry_date,
					$r->description,
					'credited' === $r->transaction_type ? number_format( (float) $r->amount, 2, '.', '' ) : '',
					'withdraw' === $r->transaction_type ? number_format( (float) $r->amount, 2, '.', '' ) : '',
				];
			}
			$rows[] = [ $type_name, $end_of_month, __( 'Total Credited', 'donation-expense-ledger-manager' ), number_format( $month_credit, 2, '.', '' ), '' ];
			$rows[] = [ $type_name, $end_of_month, __( 'Total Withdrawal', 'donation-expense-ledger-manager' ), '', number_format( $month_withdraw, 2, '.', '' ) ];
			$rows[] = [ $type_name, $end_of_month, __( 'Closing Balance', 'donation-expense-ledger-manager' ), number_format( $closing_balance, 2, '.', '' ), '' ];
		}

		$slug_part = $requested_type > 0 ? 'type-' . $requested_type : 'page-' . $page_id;
		$filename  = sprintf( 'xavia360-ledger-%s-%04d-%02d.csv', $slug_part, $selected_year, $selected_month );

		$this->output_csv( $filename, $headers, $rows );
	}

	/* ==========================================================================
	   FRONTEND DISPLAY (AUTO-INJECTION + SHORTCODE FALLBACK)
	   ========================================================================== */
	public function render_shortcode( $atts = [] ) {
		if ( is_admin() ) {
			return '';
		}

		$atts = shortcode_atts(
			[
				'page_id' => 0,
				'type_id' => 0,
			],
			$atts,
			'xavia360_ledger'
		);

		$page_id = intval( $atts['page_id'] );
		if ( $page_id <= 0 ) {
			$page_id = (int) get_the_ID();
		}

		$type_id = intval( $atts['type_id'] );

		return $this->build_frontend_ledgers_html( $page_id, $type_id, true );
	}

	public function inject_frontend_ledgers( $content ) {
		if ( ! is_page() || is_admin() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$current_page_id = (int) get_the_ID();
		if ( $current_page_id <= 0 ) {
			return $content;
		}

		if ( has_shortcode( $content, 'xavia360_ledger' ) ) {
			return $content;
		}

		$ledger_html = $this->build_frontend_ledgers_html( $current_page_id, 0, false );
		if ( '' === $ledger_html ) {
			return $content;
		}

		return $content . $ledger_html;
	}

	private function build_frontend_ledgers_html( $page_id, $forced_type_id = 0, $allow_duplicate = false ) {
		if ( $page_id <= 0 || post_password_required( $page_id ) ) {
			return '';
		}

		$dedupe_key = $page_id . ':' . $forced_type_id;
		if ( ! $allow_duplicate && isset( $this->rendered_pages[ $dedupe_key ] ) ) {
			return '';
		}

		$mappings = get_option( 'xavia360_lm_page_mappings', [] );

		$assigned_types = [];
		foreach ( $mappings as $type_id => $mapped_page_id ) {
			if ( intval( $mapped_page_id ) === $page_id ) {
				$assigned_types[] = intval( $type_id );
			}
		}

		if ( $forced_type_id > 0 ) {
			if ( ! in_array( $forced_type_id, $assigned_types, true ) ) {
				return '';
			}
			$assigned_types = [ $forced_type_id ];
		}

		if ( empty( $assigned_types ) ) {
			return '';
		}

		$this->rendered_pages[ $dedupe_key ] = true;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$years = $wpdb->get_col( "SELECT DISTINCT YEAR(entry_date) FROM {$this->entries_table} ORDER BY YEAR(entry_date) DESC" );
		if ( empty( $years ) ) {
			$years = [ gmdate( 'Y' ) ];
		}

		$default_year        = get_option( 'xavia360_lm_base_year', $years[0] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_year       = isset( $_GET['xavia360_lm_year'] ) ? intval( $_GET['xavia360_lm_year'] ) : intval( $default_year );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_month      = isset( $_GET['xavia360_lm_month'] ) ? max( 1, min( 12, intval( $_GET['xavia360_lm_month'] ) ) ) : intval( gmdate( 'm' ) );
		$enable_frontend_csv = '1' === get_option( 'xavia360_lm_enable_frontend_csv', '1' );

		$months = [
			1  => __( 'January', 'donation-expense-ledger-manager' ),
			2  => __( 'February', 'donation-expense-ledger-manager' ),
			3  => __( 'March', 'donation-expense-ledger-manager' ),
			4  => __( 'April', 'donation-expense-ledger-manager' ),
			5  => __( 'May', 'donation-expense-ledger-manager' ),
			6  => __( 'June', 'donation-expense-ledger-manager' ),
			7  => __( 'July', 'donation-expense-ledger-manager' ),
			8  => __( 'August', 'donation-expense-ledger-manager' ),
			9  => __( 'September', 'donation-expense-ledger-manager' ),
			10 => __( 'October', 'donation-expense-ledger-manager' ),
			11 => __( 'November', 'donation-expense-ledger-manager' ),
			12 => __( 'December', 'donation-expense-ledger-manager' ),
		];

		ob_start();
		?>
		<div class="xavia360-lm-frontend-wrapper">
			<form method="get" class="xavia360-lm-frontend-filter">
				<div class="xavia360-lm-filter-group">
					<label><strong><?php esc_html_e( 'Year:', 'donation-expense-ledger-manager' ); ?></strong></label>
					<select name="xavia360_lm_year">
						<?php foreach ( $years as $yr ) : ?>
							<option value="<?php echo esc_attr( $yr ); ?>" <?php selected( $selected_year, $yr ); ?>><?php echo esc_html( $yr ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="xavia360-lm-filter-group">
					<label><strong><?php esc_html_e( 'Month:', 'donation-expense-ledger-manager' ); ?></strong></label>
					<select name="xavia360_lm_month">
						<?php foreach ( $months as $num => $name ) : ?>
							<option value="<?php echo esc_attr( $num ); ?>" <?php selected( $selected_month, $num ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<button type="submit" class="xavia360-lm-btn"><?php esc_html_e( 'Filter', 'donation-expense-ledger-manager' ); ?></button>
				<?php if ( $enable_frontend_csv ) : ?>
					<?php
					$export_all_args = [
						'action'            => 'xavia360_lm_export_frontend_csv',
						'page_id'           => $page_id,
						'xavia360_lm_year'  => $selected_year,
						'xavia360_lm_month' => $selected_month,
					];
					if ( $forced_type_id > 0 ) {
						$export_all_args['type_id'] = $forced_type_id;
					}
					$export_all_url = add_query_arg( $export_all_args, admin_url( 'admin-post.php' ) );
					?>
					<a href="<?php echo esc_url( $export_all_url ); ?>" class="xavia360-lm-btn xavia360-lm-btn-secondary"><?php esc_html_e( 'Export All CSV', 'donation-expense-ledger-manager' ); ?></a>
				<?php endif; ?>
			</form>

			<?php
			$start_of_month = sprintf( '%04d-%02d-01', $selected_year, $selected_month );
			$end_of_month   = gmdate( 'Y-m-t', strtotime( $start_of_month ) );
			$per_page       = 50;

			foreach ( $assigned_types as $type_id ) :
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$type_name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$this->types_table} WHERE id = %d", $type_id ) );
				if ( ! $type_name ) {
					continue;
				}

				$page_param    = 'xavia360_lm_page_' . $type_id;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$current_paged = isset( $_GET[ $page_param ] ) ? max( 1, intval( $_GET[ $page_param ] ) ) : 1;
				$offset        = ( $current_paged - 1 ) * $per_page;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$prev_credit = (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'credited' AND entry_date < %s",
						$type_id,
						$start_of_month
					)
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$prev_withdraw = (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'withdraw' AND entry_date < %s",
						$type_id,
						$start_of_month
					)
				);
				$starting_balance = $prev_credit - $prev_withdraw;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$month_credit = (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'credited' AND entry_date BETWEEN %s AND %s",
						$type_id,
						$start_of_month,
						$end_of_month
					)
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$month_withdraw = (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT SUM(amount) FROM {$this->entries_table} WHERE type_id = %d AND transaction_type = 'withdraw' AND entry_date BETWEEN %s AND %s",
						$type_id,
						$start_of_month,
						$end_of_month
					)
				);
				$closing_balance = $starting_balance + $month_credit - $month_withdraw;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$total_items = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$this->entries_table} WHERE type_id = %d AND entry_date BETWEEN %s AND %s",
						$type_id,
						$start_of_month,
						$end_of_month
					)
				);
				$total_pages = (int) ceil( $total_items / $per_page );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM {$this->entries_table} WHERE type_id = %d AND entry_date BETWEEN %s AND %s ORDER BY entry_date ASC, id ASC LIMIT %d OFFSET %d",
						$type_id,
						$start_of_month,
						$end_of_month,
						$per_page,
						$offset
					)
				);
				?>
				<div class="xavia360-lm-ledger-section">
					<div class="xavia360-lm-section-header">
						<h3><?php echo esc_html( $type_name . ' — ' . $months[ $selected_month ] . ' ' . $selected_year ); ?></h3>
						<?php if ( $enable_frontend_csv ) : ?>
							<?php
							$export_type_url = add_query_arg(
								[
									'action'            => 'xavia360_lm_export_frontend_csv',
									'page_id'           => $page_id,
									'type_id'           => $type_id,
									'xavia360_lm_year'  => $selected_year,
									'xavia360_lm_month' => $selected_month,
								],
								admin_url( 'admin-post.php' )
							);
							?>
							<a href="<?php echo esc_url( $export_type_url ); ?>" class="xavia360-lm-export-link"><?php esc_html_e( 'Export CSV', 'donation-expense-ledger-manager' ); ?></a>
						<?php endif; ?>
					</div>

					<table class="xavia360-lm-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date', 'donation-expense-ledger-manager' ); ?></th>
								<th><?php esc_html_e( 'Description', 'donation-expense-ledger-manager' ); ?></th>
								<th><?php esc_html_e( 'Credited', 'donation-expense-ledger-manager' ); ?></th>
								<th><?php esc_html_e( 'Withdraw', 'donation-expense-ledger-manager' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( $rows ) : ?>
								<?php foreach ( $rows as $r ) : ?>
									<tr>
										<td><?php echo esc_html( $r->entry_date ); ?></td>
										<td><?php echo esc_html( $r->description ); ?></td>
										<td class="xavia360-lm-text-credit"><?php echo 'credited' === $r->transaction_type ? esc_html( $this->format_currency( $r->amount ) ) : '-'; ?></td>
										<td class="xavia360-lm-text-withdraw"><?php echo 'withdraw' === $r->transaction_type ? esc_html( $this->format_currency( $r->amount ) ) : '-'; ?></td>
									</tr>
								<?php endforeach; ?>
							<?php else : ?>
								<tr><td colspan="4" style="text-align:center;"><?php esc_html_e( 'No entries found for this month.', 'donation-expense-ledger-manager' ); ?></td></tr>
							<?php endif; ?>
						</tbody>
					</table>

					<div class="xavia360-lm-summary-grid">
						<div class="xavia360-lm-summary-box">
							<span><?php esc_html_e( 'Month Starting Balance', 'donation-expense-ledger-manager' ); ?></span>
							<strong><?php echo esc_html( $this->format_currency( $starting_balance ) ); ?></strong>
						</div>
						<div class="xavia360-lm-summary-box">
							<span><?php esc_html_e( 'Total Credited', 'donation-expense-ledger-manager' ); ?></span>
							<strong class="xavia360-lm-text-credit"><?php echo esc_html( $this->format_currency( $month_credit ) ); ?></strong>
						</div>
						<div class="xavia360-lm-summary-box">
							<span><?php esc_html_e( 'Total Withdrawal', 'donation-expense-ledger-manager' ); ?></span>
							<strong class="xavia360-lm-text-withdraw"><?php echo esc_html( $this->format_currency( $month_withdraw ) ); ?></strong>
						</div>
						<div class="xavia360-lm-summary-box xavia360-lm-closing">
							<span><?php esc_html_e( 'Closing Balance', 'donation-expense-ledger-manager' ); ?></span>
							<strong><?php echo esc_html( $this->format_currency( $closing_balance ) ); ?></strong>
						</div>
					</div>

					<?php if ( $total_pages > 1 ) : ?>
						<div class="xavia360-lm-pagination">
							<?php
							echo wp_kses_post(
								paginate_links(
									[
										'base'      => add_query_arg( $page_param, '%#%' ),
										'format'    => '',
										'prev_text' => '&laquo; ' . __( 'Prev', 'donation-expense-ledger-manager' ),
										'next_text' => __( 'Next', 'donation-expense-ledger-manager' ) . ' &raquo;',
										'total'     => $total_pages,
										'current'   => $current_paged,
									]
								)
							);
							?>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}

new Xavia360_Ledger_Manager_Plugin();
