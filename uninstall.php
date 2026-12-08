<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$techatelier_infracheck_options = ['techatelier_infracheck_api_key', 'techatelier_infracheck_scan'];

if (!is_multisite()) {
    foreach ($techatelier_infracheck_options as $techatelier_infracheck_option) {
        delete_option($techatelier_infracheck_option);
    }
    delete_transient('ta_infracheck_pending_connection');
    return;
}

// WordPress removes the plugin files for the entire installation.
$techatelier_infracheck_batch_size = 100;
$techatelier_infracheck_offset = 0;
do {
    $techatelier_infracheck_site_ids = get_sites([
        'fields' => 'ids',
        'number' => $techatelier_infracheck_batch_size,
        'offset' => $techatelier_infracheck_offset,
        'orderby' => 'id',
        'order' => 'ASC',
    ]);
    foreach ($techatelier_infracheck_site_ids as $techatelier_infracheck_site_id) {
        foreach ($techatelier_infracheck_options as $techatelier_infracheck_option) {
            delete_blog_option((int) $techatelier_infracheck_site_id, $techatelier_infracheck_option);
        }
        switch_to_blog((int) $techatelier_infracheck_site_id);
        delete_transient('ta_infracheck_pending_connection');
        restore_current_blog();
    }
    $techatelier_infracheck_offset += $techatelier_infracheck_batch_size;
} while (count($techatelier_infracheck_site_ids) === $techatelier_infracheck_batch_size);
