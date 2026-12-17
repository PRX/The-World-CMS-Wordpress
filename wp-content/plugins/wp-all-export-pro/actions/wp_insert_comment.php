<?php

function pmxe_wp_insert_comment($comment_id, $comment) {

    // WooCommerce keeps these types out of every WP_Comment_Query, so no comment or review export can contain them.
    $skip_types = apply_filters('wp_all_export_real_time_skip_comment_types', array('order_note', 'webhook_delivery', 'action_log'));

    if (is_object($comment) && in_array($comment->comment_type, (array) $skip_types, true)) {
        return;
    }

    $exportList = \Wpae\App\Service\RealTimeExports::running();

    if (empty($exportList)) {
        return;
    }

    $post_parent = get_post($comment->comment_post_ID);

    foreach($exportList as $export) {
        if(isset($export['options']['enable_real_time_exports']) && $export['options']['enable_real_time_exports'] && $export['options']['enable_real_time_exports_running']) {


            // Run comment exports
            if(in_array('comments', $export['options']['cpt'])) {
                wpae_run_comment_export($comment_id, $export);
            }

            // Run shop review exports
            if($post_parent && $post_parent->post_type === 'product' && in_array('shop_review', $export['options']['cpt'])) {
                wpae_defer_review_export($comment_id, $export);
            }
        }
    }
}

/**
 * @param $comment_id
 * @param $export
 */
function wpae_run_comment_export($comment_id, $export)
{
    if ($comment_id) {
        $exportRecord = new PMXE_Export_Record();
        $exportRecord->getById($export['id']);
        $exportRecord->execute(false, true, $comment_id);
    }
}

// WooCommerce saves the review rating and verified meta after wp_insert_comment fires.
function wpae_defer_review_export($comment_id, $export)
{
    $pending = &wpae_pending_review_exports();
    $pending[(int) $comment_id][$export['id']] = $export;

    add_action('comment_post', 'wpae_run_deferred_review_exports', 20);
    add_action('woocommerce_rest_insert_product_review', 'wpae_run_deferred_review_export_for_review');
    add_action('shutdown', 'wpae_run_deferred_review_exports', 0);
}

function &wpae_pending_review_exports()
{
    static $pending = array();

    return $pending;
}

function wpae_run_deferred_review_exports($comment_id = 0)
{
    $pending = &wpae_pending_review_exports();
    $comment_ids = $comment_id ? array((int) $comment_id) : array_keys($pending);

    foreach ($comment_ids as $id) {
        if (empty($pending[$id])) {
            continue;
        }

        $exports = $pending[$id];
        unset($pending[$id]);

        foreach ($exports as $export) {
            wpae_run_comment_export($id, $export);
        }
    }
}

function wpae_run_deferred_review_export_for_review($review)
{
    if ($review instanceof WP_Comment) {
        wpae_run_deferred_review_exports($review->comment_ID);
    }
}
