<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'init', 'fc_register_cpt' );

function fc_register_cpt(): void {
    if ( post_type_exists( FC_CPT ) ) {
        return;
    }

    register_post_type( FC_CPT, [
        'labels' => [
            'name'               => 'YouTube Videos',
            'singular_name'      => 'YouTube Video',
            'menu_name'          => 'YouTube Videos',
            'all_items'          => 'All Videos',
            'edit_item'          => 'Edit Video',
            'view_item'          => 'View Video',
            'search_items'       => 'Search Videos',
            'not_found'          => 'No videos found.',
            'not_found_in_trash' => 'No videos found in trash.',
        ],
        'public'       => true,
        'show_ui'      => true,
        'show_in_menu' => true,
        'menu_icon'    => 'dashicons-video-alt3',
        'supports'     => [ 'title', 'editor', 'thumbnail', 'excerpt' ],
        'rewrite'      => [ 'slug' => 'videos' ],
        'has_archive'  => false,
        'show_in_rest' => true,
    ] );
}
