<?php
/**
 * Admin settings page — Settings → Feedcast
 *
 * Options:
 *   fc_api_key       — YouTube Data API v3 key
 *   fc_channels      — Newline-separated channel IDs / handles
 *   fc_max_videos    — Max videos per channel per sync (default 50)
 *   fc_sync_interval — hourly | twicedaily | daily
 *   fc_last_sync     — Unix timestamp of last sync
 *   fc_sync_log      — Per-channel results from last sync
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', 'fc_add_menu' );
add_action( 'admin_init', 'fc_handle_form' );

function fc_add_menu(): void {
    add_options_page( 'Feedcast', 'Feedcast', 'manage_options', 'feedcast', 'fc_settings_page' );
}

// ---------------------------------------------------------------------------
// Form handler
// ---------------------------------------------------------------------------

function fc_handle_form(): void {
    if ( empty( $_POST['fc_nonce'] ) ) return;
    if ( ! check_admin_referer( 'fc_save', 'fc_nonce' ) ) wp_die( 'Security check failed.' );
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Insufficient permissions.' );

    $action = sanitize_key( $_POST['fc_action'] ?? 'save' );

    if ( $action === 'save' ) {
        fc_save_settings();
        wp_safe_redirect( add_query_arg( [ 'page' => 'feedcast', 'saved' => 1 ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    if ( $action === 'sync' ) {
        fc_run_sync();
        wp_safe_redirect( add_query_arg( [ 'page' => 'feedcast', 'synced' => 1 ], admin_url( 'options-general.php' ) ) );
        exit;
    }
}

function fc_save_settings(): void {
    $old_interval = get_option( 'fc_sync_interval', 'twicedaily' );

    update_option( 'fc_api_key',       sanitize_text_field( $_POST['fc_api_key'] ?? '' ) );
    update_option( 'fc_channels',      sanitize_textarea_field( $_POST['fc_channels'] ?? '' ) );
    update_option( 'fc_playlists',      sanitize_textarea_field( $_POST['fc_playlists'] ?? '' ) );
    update_option( 'fc_exclude_shorts', isset( $_POST['fc_exclude_shorts'] ) ? true : false );
    update_option( 'fc_max_videos',    max( 0, (int) ( $_POST['fc_max_videos'] ?? 50 ) ) );

    $interval = sanitize_key( $_POST['fc_sync_interval'] ?? 'twicedaily' );
    if ( ! in_array( $interval, [ 'hourly', 'twicedaily', 'daily' ], true ) ) $interval = 'twicedaily';
    update_option( 'fc_sync_interval', $interval );

    if ( $interval !== $old_interval ) {
        wp_clear_scheduled_hook( 'fc_sync' );
        wp_schedule_event( time(), $interval, 'fc_sync' );
    }
}

// ---------------------------------------------------------------------------
// Settings page
// ---------------------------------------------------------------------------

function fc_settings_page(): void {
    $api_key   = get_option( 'fc_api_key', '' );
    $channels  = get_option( 'fc_channels', '' );
    $max       = (int) get_option( 'fc_max_videos', 50 );
    $interval  = get_option( 'fc_sync_interval', 'twicedaily' );
    $last_sync = (int) get_option( 'fc_last_sync', 0 );
    $sync_log  = get_option( 'fc_sync_log', [] );
    $next_sync = wp_next_scheduled( 'fc_sync' );
    $df        = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
    ?>
    <div class="wrap">
        <h1>Feedcast <span style="font-size:13px;font-weight:400;color:#666;">by <a href="https://muneebgawri.com" target="_blank">Muneeb Gawri</a></span></h1>

        <?php if ( isset( $_GET['saved'] ) ) : ?>
            <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
        <?php endif; ?>

        <?php if ( isset( $_GET['synced'] ) ) : ?>
            <div class="notice notice-success is-dismissible"><p>Sync complete.</p></div>
            <?php
            $all_errors = array_merge( ...array_map( fn( $r ) => $r['errors'] ?? [], array_values( $sync_log ) ) );
            if ( $all_errors ) :
            ?>
            <div class="notice notice-warning is-dismissible">
                <p><strong>Errors:</strong> <?php echo esc_html( implode( ' · ', $all_errors ) ); ?></p>
            </div>
            <?php endif; ?>
        <?php endif; ?>

        <form method="post">
            <?php wp_nonce_field( 'fc_save', 'fc_nonce' ); ?>
            <input type="hidden" name="fc_action" value="save">

            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="fc_api_key">YouTube API Key</label></th>
                    <td>
                        <input type="text" id="fc_api_key" name="fc_api_key"
                               value="<?php echo esc_attr( $api_key ); ?>"
                               class="regular-text" autocomplete="off">
                        <p class="description">
                            Generate at <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console</a> with <strong>YouTube Data API v3</strong> enabled.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="fc_channels">Channels</label></th>
                    <td>
                        <textarea id="fc_channels" name="fc_channels"
                                  rows="5" class="large-text code"><?php echo esc_textarea( $channels ); ?></textarea>
                        <p class="description">
                            One per line. &nbsp;
                            <code>UCxxxxxxxxxxxxxxxxxxxxxx</code> channel ID &nbsp;|&nbsp;
                            <code>@handle</code> &nbsp;|&nbsp;
                            <code>LegacyUsername</code><br>
                            Syncs the channel's full uploads playlist.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="fc_playlists">Playlists</label></th>
                    <td>
                        <textarea id="fc_playlists" name="fc_playlists"
                                  rows="5" class="large-text code"><?php echo esc_textarea( get_option( 'fc_playlists', '' ) ); ?></textarea>
                        <p class="description">
                            One per line. &nbsp;<code>PLxxxxxxxxxxxxxxxxxxxxxx</code> playlist ID.<br>
                            Use this to sync curated playlists — from any channel, including channels you don't own.<br>
                            Videos already pulled via a channel will not be duplicated.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th>Shorts</th>
                    <td>
                        <label>
                            <input type="checkbox" name="fc_exclude_shorts" value="1"
                                   <?php checked( get_option( 'fc_exclude_shorts', true ) ); ?>>
                            Exclude Shorts (videos 60 seconds or under)
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="fc_max_videos">Max videos per channel</label></th>
                    <td>
                        <input type="number" id="fc_max_videos" name="fc_max_videos"
                               value="<?php echo esc_attr( $max ); ?>" min="0" class="small-text">
                        <p class="description">0 = no limit (syncs entire channel history).</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="fc_sync_interval">Auto-sync interval</label></th>
                    <td>
                        <select id="fc_sync_interval" name="fc_sync_interval">
                            <?php foreach ( [ 'hourly' => 'Every hour', 'twicedaily' => 'Twice daily', 'daily' => 'Once daily' ] as $v => $l ) : ?>
                                <option value="<?php echo esc_attr( $v ); ?>" <?php selected( $interval, $v ); ?>><?php echo esc_html( $l ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            </table>

            <?php submit_button( 'Save Settings' ); ?>
        </form>

        <hr>
        <h2>Sync Now</h2>
        <form method="post">
            <?php wp_nonce_field( 'fc_save', 'fc_nonce' ); ?>
            <input type="hidden" name="fc_action" value="sync">
            <?php submit_button( 'Run Sync', 'secondary' ); ?>
        </form>

        <hr>
        <h2>Status</h2>
        <table class="widefat striped" style="max-width:700px">
            <tbody>
                <tr><td><strong>Last sync</strong></td>
                    <td><?php echo $last_sync ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $last_sync ), $df ) ) : 'Never'; ?></td></tr>
                <tr><td><strong>Next sync</strong></td>
                    <td><?php echo $next_sync
                        ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_sync ), $df ) )
                        : '<span style="color:#c00">Not scheduled — save settings or reactivate plugin.</span>'; ?></td></tr>
                <tr><td><strong>Total videos</strong></td>
                    <td><?php echo esc_html( number_format_i18n( (int) wp_count_posts( FC_CPT )->publish ) ); ?> published</td></tr>
            </tbody>
        </table>

        <?php if ( ! empty( $sync_log ) ) : ?>
        <h3 style="margin-top:1.5em">Last Sync Results</h3>
        <table class="widefat striped" style="max-width:700px">
            <thead><tr><th>Channel</th><th>Synced</th><th>Skipped</th><th>Errors</th></tr></thead>
            <tbody>
                <?php foreach ( $sync_log as $ch_id => $r ) : ?>
                <tr>
                    <td><strong><?php echo esc_html( $r['label'] ?? $r['channel'] ?? $ch_id ); ?></strong><br>
                        <small style="color:#666"><?php echo esc_html( $ch_id ); ?></small></td>
                    <td><?php echo (int) ( $r['synced'] ?? 0 ); ?></td>
                    <td><?php echo (int) ( $r['skipped'] ?? 0 ); ?></td>
                    <td><?php
                        $errs = $r['errors'] ?? [];
                        echo $errs ? '<span style="color:#c00">' . esc_html( implode( '<br>', $errs ) ) . '</span>' : '&mdash;';
                    ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php
}
