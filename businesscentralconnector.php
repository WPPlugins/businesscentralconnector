<?php 
/**
 * Plugin Name: Business Central Connector
 * Plugin URI: https://help.synfynal.com/articles/index.html
 * Description: Extends WooCommerce API for Business Central integration via Synfynal Connector. Requires Business Central/WooCommerce Connector from AppSource.
 * Version: 1.0.2
 * Author: Synfynal
 * Author URI: https://www.synfynal.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: businesscentralconnector
 * Domain Path: /languages
 * Requires PHP: 7.0
 * Requires at least: 5.0
 * Tested up to: 6.8
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * =====================================================================
 * Sync user role on customer insert via WooCommerce REST API
 * =====================================================================
 */
function bccentralconnector_sync_user_role($user, $request, $creating) {

    // Only process requests with correct User-Agent
    $required_substring = 'Synfynal';
    $user_agent = $request->get_header('user_agent');
    if (empty($user_agent) || stripos($user_agent, $required_substring) === false) {
        update_user_meta($user->ID, 'user_role', $user->roles[0] ?? 'customer');
        return;
    }

    // Do not allow changing role of administrators
    if (in_array('administrator', (array)$user->roles, true)) {
        update_user_meta($user->ID, 'user_role', 'administrator');
        return;
    }

    $meta_data = $request->get_param('meta_data');
    $allowed_roles = array_keys(wp_roles()->roles);
    $role_updated = false;

    if (is_array($meta_data)) {
        foreach ($meta_data as $meta) {
            if (isset($meta['key'], $meta['value']) && $meta['key'] === 'user_role') {
                $requested_role = sanitize_text_field($meta['value']);
                if (in_array($requested_role, $allowed_roles, true) && $requested_role !== 'administrator') {
                    $user->set_role($requested_role);
                    update_user_meta($user->ID, 'user_role', $requested_role);
                    $role_updated = true;
                }
                break; // handle only the first user_role
            }
        }
    }

    // If no valid role was updated, sync meta to actual WP role
    if (!$role_updated) {
        update_user_meta($user->ID, 'user_role', $user->roles[0] ?? 'customer');
    }
}
add_action('woocommerce_rest_insert_customer', 'bccentralconnector_sync_user_role', 10, 3);

/**
 * =======================================================
 * Lifecycle Hooks: Activate / Deactivate
 * =======================================================
 */

// On activation → add user_role meta for all users if missing
register_activation_hook(__FILE__, 'bccentralconnector_activate');

function bccentralconnector_activate() {
    $users = get_users(); // Get all users

    foreach ($users as $user) {
        $userdata = get_userdata($user->ID);
        $roles = (array) $userdata->roles; // Ensure roles is an array

        // Take the first role, or fallback to customer
        $role = !empty($roles) ? $roles[0] : 'customer';

        // Add user_role meta only if missing
        if (!get_user_meta($user->ID, 'user_role', true)) {
            update_user_meta($user->ID, 'user_role', $role);
        }
    }
};

// On deactivation → cleanup
register_deactivation_hook(__FILE__, 'bccentralconnector_deactivate');

function bccentralconnector_deactivate() {
    $users = get_users(array('fields' => 'ID'));
    foreach ($users as $user_id) {
        delete_user_meta($user_id, 'user_role');
    }
};

/**
 * =====================================================================
 * Add a "WooCommerce Connector" download link in the Plugins list
 * =====================================================================
 */
function bccentralconnector_plugin_links($links) {
    $links[] = sprintf(
        '<a href="%s" target="_blank">%s</a>',
        esc_url('https://appsource.microsoft.com/en-us/product/dynamics-365-business-central/pubid.synfynal%7Caid.woocommerce-connector%7Cpappid.91445282-543f-41e8-825c-a1186639bb82?tab=overview'),
        __('WooCommerce Connector', 'businesscentralconnector')
    );
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'bccentralconnector_plugin_links');

