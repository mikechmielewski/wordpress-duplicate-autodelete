<?php
/**
 * Plugin Name: Optygraf - Duplicate Post Auto-Delete
 * Plugin URI: https://optygraf.com
 * Description: When a post is published, automatically detects duplicates by title, removes the original, and updates the new post's publish date to the original's date.
 * Version: 1.0.0
 * Author: Michael Chmielewski
 * License: GPL-2.0-or-later
 * Network: true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the plugin under an "Optygraf" top-level admin menu (per-site).
 */
function dpad_admin_menu() {
	global $menu;

	$menu_slug = 'optygraf';
	$menu_exists = false;
	if ( is_array( $menu ) ) {
		foreach ( $menu as $item ) {
			if ( isset( $item[2] ) && $item[2] === $menu_slug ) {
				$menu_exists = true;
				break;
			}
		}
	}

	if ( ! $menu_exists ) {
		add_menu_page(
			'Optygraf',
			'Optygraf',
			'manage_options',
			$menu_slug,
			'dpad_site_settings_page',
			'dashicons-visibility',
			80
		);
	}

	add_submenu_page(
		$menu_slug,
		'Duplicate Auto-Delete',
		'Duplicate Auto-Delete',
		'manage_options',
		'dpad-settings',
		'dpad_site_settings_page'
	);
}
add_action( 'admin_menu', 'dpad_admin_menu' );

/**
 * Render the per-site plugin settings / info page.
 */
function dpad_site_settings_page() {
	$count = (int) get_option( 'dpad_duplicates_removed', 0 );
	?>
	<div class="wrap">
		<h1>Optygraf - Duplicate Post Auto-Delete</h1>
		<p>This plugin is active. When a post is published, it automatically:</p>
		<ol>
			<li>Checks for an existing published post with the same title.</li>
			<li>If found, deletes the original (older) post.</li>
			<li>Updates the new post's publish date to match the original's date.</li>
		</ol>

		<h2>Statistics</h2>
		<table class="widefat fixed striped" style="max-width: 400px;">
			<tbody>
				<tr>
					<td><strong>Duplicates removed on this site</strong></td>
					<td><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
				</tr>
			</tbody>
		</table>

		<br>
		<p><strong>Author:</strong> Michael Chmielewski</p>
		<p><strong>Version:</strong> 1.0.0</p>
		<p>No configuration is required — the plugin works automatically on publish.</p>
	</div>
	<?php
}

/**
 * On multisite, add the menu to the network admin.
 */
function dpad_network_admin_menu() {
	add_menu_page(
		'Optygraf',
		'Optygraf',
		'manage_network',
		'optygraf',
		'dpad_network_settings_page',
		'dashicons-visibility',
		80
	);

	add_submenu_page(
		'optygraf',
		'Duplicate Auto-Delete',
		'Duplicate Auto-Delete',
		'manage_network',
		'dpad-settings',
		'dpad_network_settings_page'
	);
}
add_action( 'network_admin_menu', 'dpad_network_admin_menu' );

/**
 * Render the network admin page with a table of all sites and their removal counts.
 */
function dpad_network_settings_page() {
	?>
	<div class="wrap">
		<h1>Optygraf - Duplicate Post Auto-Delete (Network)</h1>
		<p>This plugin is network-activated. Below is a summary of duplicate removals across all sites.</p>

		<h2>Duplicates Removed Per Site</h2>
		<table class="widefat fixed striped">
			<thead>
				<tr>
					<th>Site ID</th>
					<th>Site Name</th>
					<th>URL</th>
					<th>Duplicates Removed</th>
				</tr>
			</thead>
			<tbody>
				<?php
				$sites       = get_sites( array( 'number' => 0 ) );
				$total_count = 0;

				foreach ( $sites as $site ) {
					switch_to_blog( $site->blog_id );

					$site_name = get_bloginfo( 'name' );
					$site_url  = home_url();
					$count     = (int) get_option( 'dpad_duplicates_removed', 0 );
					$total_count += $count;

					restore_current_blog();
					?>
					<tr>
						<td><?php echo esc_html( $site->blog_id ); ?></td>
						<td><?php echo esc_html( $site_name ); ?></td>
						<td><a href="<?php echo esc_url( $site_url ); ?>"><?php echo esc_html( $site_url ); ?></a></td>
						<td><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
					</tr>
					<?php
				}
				?>
			</tbody>
			<tfoot>
				<tr>
					<th colspan="3"><strong>Total</strong></th>
					<th><strong><?php echo esc_html( number_format_i18n( $total_count ) ); ?></strong></th>
				</tr>
			</tfoot>
		</table>

		<br>
		<p><strong>Author:</strong> Michael Chmielewski</p>
		<p><strong>Version:</strong> 1.0.0</p>
	</div>
	<?php
}

/**
 * Handle duplicate detection when a post transitions to 'publish' status.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param WP_Post $post       The post object.
 */
function dpad_handle_publish( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status ) {
		return;
	}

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

	// Delete the original (older) post permanently.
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

	// Increment the per-site removal counter.
	$count = (int) get_option( 'dpad_duplicates_removed', 0 );
	update_option( 'dpad_duplicates_removed', $count + 1 );

	unset( $processing[ $post->ID ] );
}
add_action( 'transition_post_status', 'dpad_handle_publish', 10, 3 );
