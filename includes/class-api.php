<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Feedcast_API {

    private const BASE = 'https://www.googleapis.com/youtube/v3/';

    public function __construct( private string $api_key ) {}

    /**
     * Fetch channel snippet + contentDetails (uploads playlist ID).
     * Accepts: UC-prefixed ID, @handle, or legacy username.
     */
    public function get_channel( string $channel_id ): array|WP_Error {
        $params = [ 'part' => 'snippet,contentDetails' ];

        if ( strpos( $channel_id, 'UC' ) === 0 ) {
            $params['id'] = $channel_id;
        } elseif ( strpos( $channel_id, '@' ) === 0 ) {
            $params['forHandle'] = ltrim( $channel_id, '@' );
        } else {
            $params['forUsername'] = $channel_id;
        }

        return $this->get( 'channels', $params );
    }

    /**
     * Fetch one page of playlist items (max 50 per request).
     */
    public function get_playlist_items( string $playlist_id, int $max = 50, ?string $page_token = null ): array|WP_Error {
        $params = [
            'part'       => 'snippet,contentDetails',
            'playlistId' => $playlist_id,
            'maxResults' => min( $max, 50 ),
        ];
        if ( $page_token !== null ) {
            $params['pageToken'] = $page_token;
        }
        return $this->get( 'playlistItems', $params );
    }

    /**
     * Fetch full video details for up to 50 IDs.
     *
     * @param string[] $video_ids
     */
    public function get_videos( array $video_ids ): array|WP_Error {
        return $this->get( 'videos', [
            'part' => 'snippet,statistics,contentDetails',
            'id'   => implode( ',', $video_ids ),
        ] );
    }

    private function get( string $endpoint, array $params ): array|WP_Error {
        $params['key'] = $this->api_key;
        $response = wp_remote_get(
            self::BASE . $endpoint . '?' . http_build_query( $params ),
            [ 'timeout' => 20 ]
        );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code !== 200 ) {
            $msg = $body['error']['message'] ?? "YouTube API returned HTTP {$code}";
            return new WP_Error( 'fc_api_error', $msg, [ 'status' => $code ] );
        }

        return $body;
    }
}
