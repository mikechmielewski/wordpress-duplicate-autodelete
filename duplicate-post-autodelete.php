<?php
/**
 * Plugin Name: Duplicate Post Auto-Delete
 * Description: When a post is published, automatically detects duplicates by title, removes the original, and updates the new post's publish date to the original's date.
 * Version: 1.0.0
 * Author: Mike Chmielewski
 * License: GPL-2.0-or-later
 * Network: true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle duplicate detection when a post transitions to 'publish' status.
 *
 * Hooks into transition_post_status so it fires on any publish event
 * (new publish, draft->publish, scheduled->publish, etc.).
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param WP_Post $post       The post object.
 */
function dpad_handle_publish( $new_status, $old_status, $post ) {
	// Only act when a post is being published.
	if ( 'publish' !== $new_status ) {
		return;
	}

	// Only handle standard posts (not pages, attachments, etc.).
	if ( 'post' !== $post->post_type ) {
		return;
	}

	// Prevent recursion when we update the new post's date.
	static $processing = array();
	if ( isset( $processing[ $post->ID ] ) ) {
		return;
	}
	$processing[ $post->ID ] = true;

	$title = $post->post_title;

	if ( empty( trim( $title ) ) ) {
		unset( $processing[ $post->ID ] );
		return;
	}

	global $wpdb;

	// Find the oldest published post with the exact same title, excluding the current post.
	$duplicate_id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_title = %s
			   AND post_type = 'post'
			   AND post_status = 'publish'
			   AND ID != %d
			 ORDER BY post_date ASC
			 LIMIT 1",
			$title,
			$post->ID
		)
	);

	if ( ! $duplicate_id ) {
		unset( $processing[ $post->ID ] );
		return;
	}

	$original_post = get_post( $duplicate_id );

	if ( ! $original_post ) {
		unset( $processing[ $post->ID ] );
		return;
	}

	// Capture the original post's dates before deletion.
	$original_date     = $original_post->post_date;
	$original_date_gmt = $original_post->post_date_gmt;

	// Delete the original (older) post. Use wp_delete_post with force_delete
	// to bypass trash — the duplicate is being replaced intentionally.
	wp_delete_post( $duplicate_id, true );

	// Update the new post's publish date to match the original's date.
	wp_update_post(
		array(
			'ID'            => $post->ID,
			'post_date'     => $original_date,
			'post_date_gmt' => $original_date_gmt,
			'edit_date'     => true,
		)
	);

	unset( $processing[ $post->ID ] );
}
add_action( 'transition_post_status', 'dpad_handle_publish', 10, 3 );
