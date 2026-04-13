<?php
/**
 * WordPress & Elementor integration.
 *
 * 1. Virtual thumbnail — lightweight WP attachment whose guid points to
 *    YouTube CDN so get_the_post_thumbnail() resolves without a local file.
 * 2. wp_get_attachment_image_src filter — resolves those virtual attachments.
 * 3. One-time migration — backfills thumbnails on pre-existing fc_videos posts.
 * 4. Excerpt fallback — reads fc_description when post_excerpt is empty.
 * 5. Permalink override — links to youtube.com/watch?v=…
 * 6. CSS classes — .fc-item on video cards, .fc-post-item on regular posts.
 * 7. Elementor mixed-query — fc_mixed_feed query source for Loop Grid.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

// ---------------------------------------------------------------------------
// 1. VIRTUAL THUMBNAIL
// ---------------------------------------------------------------------------

function fc_set_thumbnail( int $post_id ): void {
    if ( has_post_thumbnail( $post_id ) ) return;

    $video_id = get_post_meta( $post_id, 'fc_video_id', true );
    if ( empty( $video_id ) ) return;

    $url = 'https://img.youtube.com/vi/' . rawurlencode( $video_id ) . '/maxresdefault.jpg';

    $attachment_id = wp_insert_attachment( [
        'post_mime_type' => 'image/jpeg',
        'post_title'     => get_the_title( $post_id ),
        'post_status'    => 'inherit',
        'guid'           => $url,
    ], false, $post_id );

    if ( ! is_wp_error( $attachment_id ) ) {
        set_post_thumbnail( $post_id, $attachment_id );
    }
}

// ---------------------------------------------------------------------------
// 2. IMAGE SRC RESOLUTION
// ---------------------------------------------------------------------------

add_filter( 'wp_get_attachment_image_src', function ( $image, int $attachment_id, $size, bool $icon ) {
    if ( $image ) return $image;

    $post = get_post( $attachment_id );
    if ( ! $post || $post->post_type !== 'attachment' ) return $image;
    if ( strpos( $post->guid, 'img.youtube.com/vi/' ) === false ) return $image;

    return [ $post->guid, 1280, 720, false ];
}, 10, 4 );

// ---------------------------------------------------------------------------
// 3. ONE-TIME MIGRATION
// ---------------------------------------------------------------------------

add_action( 'admin_init', function () {
    if ( get_option( 'fc_thumb_migration_v1' ) ) return;

    $ids = get_posts( [
        'post_type'      => FC_CPT,
        'post_status'    => 'any',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => [ [ 'key' => '_thumbnail_id', 'compare' => 'NOT EXISTS' ] ],
    ] );

    foreach ( $ids as $id ) fc_set_thumbnail( $id );

    update_option( 'fc_thumb_migration_v1', true, false );
}, 99 );

// ---------------------------------------------------------------------------
// 4. EXCERPT FALLBACK
// ---------------------------------------------------------------------------

add_filter( 'get_the_excerpt', function ( string $excerpt, WP_Post $post ): string {
    if ( $post->post_type !== FC_CPT || ! empty( $excerpt ) ) return $excerpt;

    $desc = get_post_meta( $post->ID, 'fc_description', true );
    return ! empty( $desc ) ? wp_trim_words( $desc, 20, '&hellip;' ) : $excerpt;
}, 10, 2 );

// ---------------------------------------------------------------------------
// 5. PERMALINK OVERRIDE
// ---------------------------------------------------------------------------

add_filter( 'post_type_link', function ( string $url, WP_Post $post ): string {
    if ( $post->post_type !== FC_CPT ) return $url;

    $video_id = get_post_meta( $post->ID, 'fc_video_id', true );
    return ! empty( $video_id )
        ? 'https://www.youtube.com/watch?v=' . rawurlencode( $video_id )
        : $url;
}, 10, 2 );

// ---------------------------------------------------------------------------
// 6. CSS CLASSES
// ---------------------------------------------------------------------------

add_filter( 'post_class', function ( array $classes, $class, int $post_id ): array {
    $type = get_post_type( $post_id );
    if ( $type === FC_CPT )  $classes[] = 'fc-item';
    if ( $type === 'post' )  $classes[] = 'fc-post-item';
    return $classes;
}, 10, 3 );

// ---------------------------------------------------------------------------
// 7. ELEMENTOR LOOP GRID — MIXED QUERY
//    Use query source ID "fc_mixed_feed" in your Loop Grid widget to combine
//    regular posts and YouTube videos in one chronological stream.
// ---------------------------------------------------------------------------

add_action( 'elementor/query/fc_mixed_feed', function ( WP_Query $query ) {
    $query->set( 'post_type',   [ 'post', FC_CPT ] );
    $query->set( 'orderby',     'date' );
    $query->set( 'order',       'DESC' );
    $query->set( 'post_status', 'publish' );
} );
