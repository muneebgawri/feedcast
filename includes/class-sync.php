<?php
/**
 * Sync logic — fetches YouTube videos and creates/updates fc_videos posts.
 *
 * Supports two sources:
 *   - Channel uploads playlist (resolved automatically from channel ID/handle)
 *   - Any explicit playlist ID (PLxxxxxxxxx)
 *
 * Meta keys written (fc_ prefix):
 *   fc_video_id, fc_channel_id, fc_channel_title, fc_description,
 *   fc_thumbnails, fc_published_at, fc_synced_at, fc_api_data,
 *   fc_view_count, fc_like_count, fc_comment_count,
 *   fc_playlist_id  (only for videos synced via a playlist source)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Feedcast_Sync {

    public function __construct( private Feedcast_API $api ) {}

    // -----------------------------------------------------------------------
    // Public: sync all channels
    // -----------------------------------------------------------------------

    /** @param string[] $channels */
    public function sync_all( array $channels, int $max_per_channel = 50 ): array {
        $results = [];
        foreach ( $channels as $raw ) {
            $id = trim( $raw );
            if ( $id !== '' ) {
                $results[ $id ] = $this->sync_channel( $id, $max_per_channel );
            }
        }
        return $results;
    }

    // -----------------------------------------------------------------------
    // Public: sync all playlists
    // -----------------------------------------------------------------------

    /** @param string[] $playlists */
    public function sync_all_playlists( array $playlists, int $max_per_playlist = 0 ): array {
        $results = [];
        foreach ( $playlists as $raw ) {
            $id = trim( $raw );
            if ( $id !== '' ) {
                $results[ $id ] = $this->sync_playlist( $id, $max_per_playlist );
            }
        }
        return $results;
    }

    // -----------------------------------------------------------------------
    // Public: sync a single channel
    // -----------------------------------------------------------------------

    public function sync_channel( string $channel_id, int $max = 50 ): array {
        $ch = $this->api->get_channel( $channel_id );
        if ( is_wp_error( $ch ) )      return $this->err( $ch->get_error_message() );
        if ( empty( $ch['items'] ) )   return $this->err( "Channel not found: {$channel_id}" );

        $channel    = $ch['items'][0];
        $uploads_pl = $channel['contentDetails']['relatedPlaylists']['uploads'] ?? '';
        $label      = $channel['snippet']['title'];

        if ( $uploads_pl === '' ) return $this->err( "No uploads playlist for: {$label}" );

        [ $video_ids, $err ] = $this->collect_playlist_video_ids( $uploads_pl, $max );
        if ( $err ) return $this->err( $err );

        return $this->fetch_and_upsert( $video_ids, $label, null );
    }

    // -----------------------------------------------------------------------
    // Public: sync a single playlist
    // -----------------------------------------------------------------------

    public function sync_playlist( string $playlist_id, int $max = 0 ): array {
        [ $video_ids, $err ] = $this->collect_playlist_video_ids( $playlist_id, $max );
        if ( $err ) return $this->err( $err );

        if ( empty( $video_ids ) ) {
            return [ 'label' => $playlist_id, 'synced' => 0, 'skipped' => 0, 'errors' => [] ];
        }

        return $this->fetch_and_upsert( $video_ids, $playlist_id, $playlist_id );
    }

    // -----------------------------------------------------------------------
    // Internal: paginate a playlist and collect all video IDs
    //
    // Returns [ string[] $video_ids, string|null $error ]
    // -----------------------------------------------------------------------

    private function collect_playlist_video_ids( string $playlist_id, int $max ): array {
        $video_ids  = [];
        $page_token = null;
        $unlimited  = ( $max === 0 );

        do {
            $per_page = $unlimited ? 50 : min( 50, $max - count( $video_ids ) );
            $pl = $this->api->get_playlist_items( $playlist_id, $per_page, $page_token );

            if ( is_wp_error( $pl ) ) return [ [], $pl->get_error_message() ];

            foreach ( $pl['items'] as $item ) {
                $vid = $item['contentDetails']['videoId'] ?? '';
                if ( $vid !== '' ) $video_ids[] = $vid;
            }

            $page_token = $pl['nextPageToken'] ?? null;

        } while ( $page_token !== null && ( $unlimited || count( $video_ids ) < $max ) );

        return [ $video_ids, null ];
    }

    // -----------------------------------------------------------------------
    // Internal: fetch video details in batches and upsert posts
    // -----------------------------------------------------------------------

    private function fetch_and_upsert( array $video_ids, string $label, ?string $playlist_id ): array {
        if ( empty( $video_ids ) ) {
            return [ 'label' => $label, 'synced' => 0, 'skipped' => 0, 'errors' => [] ];
        }

        $synced          = $skipped = 0;
        $errors          = [];
        $exclude_shorts  = (bool) get_option( 'fc_exclude_shorts', true );

        foreach ( array_chunk( $video_ids, 50 ) as $batch ) {
            $vids = $this->api->get_videos( $batch );

            if ( is_wp_error( $vids ) ) {
                $errors[] = $vids->get_error_message();
                continue;
            }

            foreach ( $vids['items'] as $video ) {
                if ( $exclude_shorts && $this->is_short( $video ) ) {
                    $skipped++;
                    continue;
                }

                $result = $this->upsert( $video, $playlist_id );
                if ( is_wp_error( $result ) ) {
                    $errors[] = $result->get_error_message();
                    $skipped++;
                } else {
                    $synced++;
                }
            }
        }

        return compact( 'label', 'synced', 'skipped', 'errors' );
    }

    /**
     * Returns true if the video is a YouTube Short (duration ≤ 60 seconds).
     * The contentDetails.duration field is ISO 8601, e.g. "PT45S", "PT1M30S".
     */
    private function is_short( array $video ): bool {
        $iso = $video['contentDetails']['duration'] ?? '';
        return $iso !== '' && $this->parse_duration( $iso ) <= 60;
    }

    private function parse_duration( string $iso ): int {
        preg_match( '/PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?/', $iso, $m );
        return (int) ( $m[1] ?? 0 ) * 3600
             + (int) ( $m[2] ?? 0 ) * 60
             + (int) ( $m[3] ?? 0 );
    }

    // -----------------------------------------------------------------------
    // Internal: create or update a single fc_videos post
    // -----------------------------------------------------------------------

    private function upsert( array $video, ?string $playlist_id ): int|WP_Error {
        global $wpdb;

        $video_id   = $video['id'];
        $snippet    = $video['snippet'];
        $publish_ts = strtotime( $snippet['publishedAt'] ?? '' ) ?: time();

        $existing = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = 'fc_video_id' AND meta_value = %s LIMIT 1",
            $video_id
        ) );

        if ( $existing === 0 ) {
            $post_id = wp_insert_post( [
                'post_title'    => sanitize_text_field( $snippet['title'] ?? '' ),
                'post_content'  => wp_kses_post( $snippet['description'] ?? '' ),
                'post_type'     => FC_CPT,
                'post_status'   => 'publish',
                'post_date'     => gmdate( 'Y-m-d H:i:s', $publish_ts ),
                'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $publish_ts ),
            ], true );

            if ( is_wp_error( $post_id ) ) return $post_id;

            $this->write_meta( $post_id, $video, $playlist_id );
            fc_set_thumbnail( $post_id );
            do_action( 'fc_after_video_insert', $post_id, $video );

            return $post_id;
        }

        $this->write_meta( $existing, $video, $playlist_id );
        fc_set_thumbnail( $existing );
        do_action( 'fc_after_video_update', $existing, $video );

        return $existing;
    }

    // -----------------------------------------------------------------------
    // Internal: write all meta fields
    //
    // Channel ID and title come from the video's own snippet — consistent
    // whether the video was found via a channel upload or an explicit playlist.
    // -----------------------------------------------------------------------

    private function write_meta( int $post_id, array $video, ?string $playlist_id ): void {
        $snippet       = $video['snippet'];
        $stats         = $video['statistics'] ?? [];
        $video_id      = $video['id'];
        $channel_id    = $snippet['channelId']    ?? '';
        $channel_title = $snippet['channelTitle'] ?? '';

        $thumbs = [];
        foreach ( $snippet['thumbnails'] ?? [] as $size => $t ) {
            $thumbs[ $size ] = $t['url'];
        }
        if ( empty( $thumbs ) ) {
            $thumbs = [
                'default'       => "https://img.youtube.com/vi/{$video_id}/default.jpg",
                'hqdefault'     => "https://img.youtube.com/vi/{$video_id}/hqdefault.jpg",
                'maxresdefault' => "https://img.youtube.com/vi/{$video_id}/maxresdefault.jpg",
            ];
        }

        $publish_ts = strtotime( $snippet['publishedAt'] ?? '' ) ?: time();

        update_post_meta( $post_id, 'fc_video_id',      $video_id );
        update_post_meta( $post_id, 'fc_channel_id',    $channel_id );
        update_post_meta( $post_id, 'fc_channel_title', $channel_title );
        update_post_meta( $post_id, 'fc_description',   $snippet['description'] ?? '' );
        update_post_meta( $post_id, 'fc_thumbnails',    wp_json_encode( $thumbs ) );
        update_post_meta( $post_id, 'fc_published_at',  gmdate( 'Y-m-d H:i:s', $publish_ts ) );
        update_post_meta( $post_id, 'fc_synced_at',     gmdate( 'Y-m-d H:i:s' ) );
        update_post_meta( $post_id, 'fc_api_data',      wp_json_encode( $video ) );

        if ( $playlist_id !== null ) {
            update_post_meta( $post_id, 'fc_playlist_id', $playlist_id );
        }

        if ( ! empty( $stats ) ) {
            update_post_meta( $post_id, 'fc_view_count',    (int) ( $stats['viewCount']    ?? 0 ) );
            update_post_meta( $post_id, 'fc_like_count',    (int) ( $stats['likeCount']    ?? 0 ) );
            update_post_meta( $post_id, 'fc_comment_count', (int) ( $stats['commentCount'] ?? 0 ) );
        }
    }

    private function err( string $msg ): array {
        return [ 'label' => '', 'synced' => 0, 'skipped' => 0, 'errors' => [ $msg ] ];
    }
}
