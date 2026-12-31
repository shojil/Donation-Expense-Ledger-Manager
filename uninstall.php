<?php
/**
 * Uninstall handler for Donation & Expense Ledger Manager.
 *
 * Drops custom database tables and deletes saved plugin options
 * when the plugin is deleted from WordPress.
 *
 * @package Xavia360_Ledger_Manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

delete_option( 'xavia360_lm_base_year' );
delete_option( 'xavia360_lm_page_mappings' );
delete_option( 'xavia360_lm_db_version' );
delete_option( 'xavia360_lm_enable_frontend_csv' );
delete_option( 'xavia360_lm_currency' );
delete_option( 'xavia360_lm_currency_position' );

$xavia360_lm_types_table   = $wpdb->prefix . 'xavia360_lm_types';
$xavia360_lm_entries_table = $wpdb->prefix . 'xavia360_lm_entries';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS {$xavia360_lm_entries_table}" );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS {$xavia360_lm_types_table}" );
