<?php

function pmxe_wp_initialize_site($new_site, $args = array())
{
	// create/update required database tables
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	switch_to_blog($new_site->blog_id);
	require PMXE_Plugin::ROOT_DIR . '/schema.php';
	dbDelta($plugin_queries);
	restore_current_blog();
}
