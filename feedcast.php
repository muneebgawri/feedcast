<?php
/**
 * Plugin Name: Feedcast — YouTube Sync
 * Plugin URI:  https://muneebgawri.com/feedcast
 * Description: Syncs YouTube channel videos into WordPress as custom posts. Built for Elementor Loop Grid.
 * Version:     1.0.0
 * Author:      Muneeb Gawri
 * Author URI:  https://muneebgawri.com
 * Requires PHP: 7.4
 * Text Domain: feedcast
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'FC_CPT',        'fc_videos' );
define( 'FC_VERSION',    '1.0.0' );
define( 'FC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once FC_PLUGIN_DIR . 'includes/cpt.php';
require_once FC_PLUGIN_DIR . 'includes/class-api.php';
require_once FC_PLUGIN_DIR . 'includes/class-sync.php';
require_once FC_PLUGIN_DIR . 'includes/integration.php';
require_once FC_PLUGIN_DIR . 'includes/admin.php';

// ---------------------------------------------------------------------------
// Activation / Deactivation
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, 'fc_activate' );
register_deactivation_hook( __FILE__, 'fc_deactivate' );

function fc_activate(): void {
    fc_register_cpt();
    flush_rewrite_rules();
    fc_schedule_cron();
}

function fc_deactivate(): void {
    wp_clear_scheduled_hook( 'fc_sync' );
    flush_rewrite_rules();
}

// ---------------------------------------------------------------------------
// Cron
// ---------------------------------------------------------------------------

add_filter( 'cron_schedules', 'fc_add_cron_schedules' );

function fc_add_cron_schedules( array $schedules ): array {
    if ( ! isset( $schedules['twicedaily'] ) ) {
        $schedules['twicedaily'] = [
            'interval' => 12 * HOUR_IN_SECONDS,
            'display'  => 'Twice Daily',
        ];
    }
    return $schedules;
}

function fc_schedule_cron(): void {
    if ( wp_next_scheduled( 'fc_sync' ) ) {
        return;
    }
    wp_schedule_event( time(), get_option( 'fc_sync_interval', 'twicedaily' ), 'fc_sync' );
}

add_action( 'fc_sync', 'fc_run_sync' );

function fc_run_sync(): void {
    $api_key   = get_option( 'fc_api_key', '' );
    $channels  = fc_get_channels();
    $playlists = fc_get_playlists();

    if ( empty( $api_key ) || ( empty( $channels ) && empty( $playlists ) ) ) {
        return;
    }

    $sync    = new Feedcast_Sync( new Feedcast_API( $api_key ) );
    $max     = (int) get_option( 'fc_max_videos', 50 );
    $results = [];

    if ( ! empty( $channels ) ) {
        $results = array_merge( $results, $sync->sync_all( $channels, $max ) );
    }

    if ( ! empty( $playlists ) ) {
        $results = array_merge( $results, $sync->sync_all_playlists( $playlists, $max ) );
    }

    update_option( 'fc_last_sync', time(),    false );
    update_option( 'fc_sync_log',  $results,  false );
}

// ---------------------------------------------------------------------------
// Helper
// ---------------------------------------------------------------------------

function fc_get_channels(): array {
    $raw = get_option( 'fc_channels', '' );
    return $raw ? array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) : [];
}

function fc_get_playlists(): array {
    $raw = get_option( 'fc_playlists', '' );
    return $raw ? array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) : [];
}
