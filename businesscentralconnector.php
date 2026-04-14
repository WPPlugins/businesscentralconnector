<?php 
/**
 * Plugin Name: Business Central Connector
 * Plugin URI: https://help.synfynal.com/articles/index.html
 * Description: Extends WooCommerce API for Business Central integration via Synfynal Connector. Requires Business Central/WooCommerce Connector from AppSource.
 * Version: 1.2.0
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
 * ELEX Role-Based Pricing — discount eligibility
 *
 * Exposes `elex_discount_eligible` (boolean) on every WooCommerce
 * customer REST response. Reads/writes directly from the ELEX option
 * so it is always in sync with the ELEX plugin settings.
 *
 * IMPORTANT: Verify the option name before deploying.
 * Run this SQL in phpMyAdmin to confirm:
 *   SELECT option_name FROM wp_options WHERE option_name LIKE '%elex%'
 * =====================================================================
 */

// Option name ELEX uses to store its eligible users list.
define('BCCENTRALCONNECTOR_ELEX_OPTION', 'eh_pricing_discount_product_on_users');
define('BCCENTRALCONNECTOR_ELEX_ROLE_OPTION', 'eh_pricing_discount_product_price_user_role');

/**
 * Returns true if the given user ID is in the ELEX eligible users list.
 */
function bccentralconnector_elex_is_eligible($user_id) {
    $settings = get_option(BCCENTRALCONNECTOR_ELEX_OPTION, array());
    $stored   = isset($settings['users']) ? array_map('intval', (array) $settings['users']) : array();
    return in_array((int) $user_id, $stored, true);
}

/**
 * Adds or removes a user from the ELEX eligible users list.
 */
function bccentralconnector_elex_set_eligible($user_id, $eligible) {
    $settings   = get_option(BCCENTRALCONNECTOR_ELEX_OPTION, array());
    $stored     = isset($settings['users']) ? array_map('intval', (array) $settings['users']) : array();
    $user_id    = (int) $user_id;
    $already_in = in_array($user_id, $stored, true);

    if ($eligible && !$already_in) {
        $stored[]          = $user_id;
        $settings['users'] = $stored;
        update_option(BCCENTRALCONNECTOR_ELEX_OPTION, $settings);
    } elseif (!$eligible && $already_in) {
        $settings['users'] = array_values(
            array_filter($stored, fn($id) => $id !== $user_id)
        );
        update_option(BCCENTRALCONNECTOR_ELEX_OPTION, $settings);
    }
}

/**
 * Inject `elex_discount_eligible` into the meta_data array of every
 * WooCommerce customer REST response, matching the same key/value
 * format used by user_role.
 *
 * GET /wp-json/wc/v3/customers/{id}
 *     → meta_data will contain: { "key": "elex_discount_eligible", "value": true|false }
 */
add_filter('woocommerce_rest_prepare_customer', function($response, $customer, $request) {
    $data      = $response->get_data();
    $meta_data = isset($data['meta_data']) ? (array) $data['meta_data'] : array();

    // Remove any raw stored meta entries for this key (WooCommerce saves it as
    // real user meta when sent in meta_data, producing a duplicate with value "1"/"").
    $meta_data = array_values(array_filter($meta_data, function($m) {
        $key = is_array($m) ? ($m['key'] ?? null) : (method_exists($m, 'get_data') ? $m->get_data()['key'] ?? null : null);
        return $key !== 'elex_discount_eligible';
    }));

    $meta_data[] = array(
        'id'    => null,
        'key'   => 'elex_discount_eligible',
        'value' => bccentralconnector_elex_is_eligible($data['id']),
    );

    $data['meta_data'] = $meta_data;
    $response->set_data($data);

    return $response;
}, 10, 3);

/**
 * Sync ELEX eligibility when BC connector sends `elex_discount_eligible`
 * inside meta_data on customer create/update.
 *
 * Example meta_data payload from BC:
 *   { "key": "elex_discount_eligible", "value": "true" }
 */
function bccentralconnector_sync_elex_pricing($user, $request, $creating) {

    // Only process Synfynal requests
    $user_agent = $request->get_header('user_agent');
    if (empty($user_agent) || stripos($user_agent, 'Synfynal') === false) {
        return;
    }

    $meta_data = $request->get_param('meta_data');
    if (!is_array($meta_data)) {
        return;
    }

    foreach ($meta_data as $meta) {
        if (isset($meta['key'], $meta['value']) && $meta['key'] === 'elex_discount_eligible') {
            $eligible = filter_var($meta['value'], FILTER_VALIDATE_BOOLEAN);
            bccentralconnector_elex_set_eligible($user->ID, $eligible);
            return;
        }
    }
}
add_action('woocommerce_rest_insert_customer', 'bccentralconnector_sync_elex_pricing', 20, 3);

add_action('woocommerce_rest_insert_customer', 'bccentralconnector_sync_elex_pricing', 20, 3);

/**
 * =====================================================================
 * Polylang translation sync via REST API
 *
 * When a PUT/POST to /wp-json/wc/v3/products/{id} includes
 *   { "key": "should_update", "value": "true" }
 * in meta_data, two sync steps run:
 *
 * 1. wp_update_post in admin context (with wp_is_rest_endpoint returning
 *    false) so Polylang's save_post handler fires and propagates price,
 *    stock, and other meta to translated variants.
 *
 * 2. Direct Polylang API call (pll_get_post_translations + pll_get_term +
 *    wp_set_object_terms) to sync product_cat because Polylang's taxonomy
 *    sync still checks the REST_REQUEST PHP constant, which is defined for
 *    the entire request and cannot be unset at runtime.
 * =====================================================================
 */
function bccentralconnector_handle_product_update(WC_Product $product, WP_REST_Request $request, bool $creating) {
    $user_agent = $request->get_header('user_agent');
    if (empty($user_agent) || stripos($user_agent, 'Synfynal') === false) {
        return;
    }

    $meta_data = $request->get_param('meta_data');
    if (!is_array($meta_data)) {
        return;
    }

    foreach ($meta_data as $meta) {
        if (isset($meta['key'], $meta['value']) && $meta['key'] === 'should_update') {
            if (filter_var($meta['value'], FILTER_VALIDATE_BOOLEAN)) {
                $product_id = $product->get_id();

                // 1. Sync price, stock, and other meta to translated variants by
                //    triggering Polylang's save_post handler in admin context.
                //    We temporarily hide REST_REQUEST so Polylang does not bail early.
                $_POST['pll_nonce'] = wp_create_nonce('pll_language');
                add_filter('is_admin', '__return_true');
                add_filter('wp_is_rest_endpoint', '__return_false');
                wp_update_post(array('ID' => $product_id));
                remove_filter('wp_is_rest_endpoint', '__return_false');
                remove_filter('is_admin', '__return_true');
                unset($_POST['pll_nonce']);

                // 2. Sync product_cat directly via Polylang API because Polylang's
                //    save_post taxonomy sync still skips when REST_REQUEST is defined
                //    as a constant (which cannot be overridden at runtime).
                bccentralconnector_sync_product_categories_to_translations($product_id);
            }
            return;
        }
    }
}
add_action('woocommerce_rest_insert_product_object', 'bccentralconnector_handle_product_update', 10, 3);

/**
 * Syncs product_cat terms from a source product to all its Polylang
 * translations using the Polylang public API.
 *
 * For each translated product, the source category IDs are mapped to
 * their equivalents in the target language via pll_get_term(). If a
 * translated term does not exist for a given category, the original
 * term ID is used as a fallback so the category always lands somewhere.
 *
 * @param int $product_id Source WooCommerce product post ID.
 */
function bccentralconnector_sync_product_categories_to_translations(int $product_id): void {
    if (!function_exists('pll_get_post_translations') || !function_exists('pll_get_term')) {
        return;
    }

    $translations = pll_get_post_translations($product_id);
    if (count($translations) <= 1) {
        return;
    }

    $cat_ids = wp_get_object_terms($product_id, 'product_cat', array('fields' => 'ids'));
    if (is_wp_error($cat_ids) || empty($cat_ids)) {
        // Still propagate an empty set so stale categories are cleared on translations.
        $cat_ids = array();
    }

    foreach ($translations as $lang => $tr_id) {
        if ((int) $tr_id === $product_id) {
            continue;
        }

        $translated_ids = array();
        foreach ($cat_ids as $cat_id) {
            $tr_cat          = pll_get_term((int) $cat_id, $lang);
            $translated_ids[] = $tr_cat ? (int) $tr_cat : (int) $cat_id;
        }

        wp_set_object_terms((int) $tr_id, $translated_ids, 'product_cat');
    }
}

/**
 * =====================================================================
 * Custom REST endpoint: GET /wp-json/wc/v3/bccentralconnector/user-roles
 *
 * Returns all registered WordPress user roles and their slugs.
 * Authentication is handled by WooCommerce's built-in consumer key /
 * secret middleware (routes registered under wc/v3 are protected
 * automatically). The permission callback additionally requires the
 * authenticated user to hold the `list_users` capability, and rejects
 * any request whose User-Agent does not contain "Synfynal".
 * =====================================================================
 */
add_action('rest_api_init', 'bccentralconnector_register_user_roles_endpoint');
add_action('rest_api_init', 'bccentralconnector_register_ping_endpoint');
add_action('rest_api_init', 'bccentralconnector_register_eligible_roles_endpoint');

function bccentralconnector_register_user_roles_endpoint() {
    register_rest_route(
        'wc/v3',
        '/bccentralconnector/user-roles',
        array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'bccentralconnector_get_user_roles',
            'permission_callback' => 'bccentralconnector_user_roles_permission_check',
        )
    );
}

function bccentralconnector_register_ping_endpoint() {
    register_rest_route(
        'wc/v3',
        '/bccentralconnector/ping',
        array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'bccentralconnector_ping',
            'permission_callback' => 'bccentralconnector_user_roles_permission_check',
        )
    );
}

function bccentralconnector_ping() {
    return array();
}

/**
 * Permission callback for the user-roles endpoint.
 *
 * Validates:
 *  1. User-Agent header contains "Synfynal" (same guard used by other handlers).
 *  2. The WooCommerce-authenticated user has the `list_users` capability,
 *     which is satisfied by any administrator or shop manager API key.
 *
 * @param WP_REST_Request $request
 * @return true|WP_Error
 */
function bccentralconnector_user_roles_permission_check(WP_REST_Request $request) {
    // 1. Validate User-Agent
    $user_agent = $request->get_header('user_agent');
    if (empty($user_agent) || stripos($user_agent, 'Synfynal') === false) {
        return new WP_Error(
            'rest_forbidden_user_agent',
            __('Invalid User-Agent.', 'businesscentralconnector'),
            array('status' => 403)
        );
    }

    // 2. Require an authenticated user with sufficient capability.
    //    WooCommerce consumer key / secret authentication runs before this
    //    callback and sets the current user; unauthenticated requests will
    //    have no user and therefore fail the capability check.
    if (!current_user_can('list_users')) {
        return new WP_Error(
            'rest_forbidden',
            __('You do not have permission to access this resource.', 'businesscentralconnector'),
            array('status' => 401)
        );
    }

    return true;
}

/**
 * Callback for GET /wp-json/wc/v3/bccentralconnector/user-roles.
 *
 * Returns a JSON array of objects, each with:
 *   - slug : the role key used internally by WordPress (e.g. "shop_manager")
 *   - name : the human-readable, translated role label (e.g. "Shop manager")
 *
 * Example response:
 * [
 *   { "slug": "administrator", "name": "Administrator" },
 *   { "slug": "editor",        "name": "Editor" },
 *   { "slug": "shop_manager",  "name": "Shop manager" },
 *   ...
 * ]
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function bccentralconnector_get_user_roles(WP_REST_Request $request) {
    $roles = array();

    foreach (wp_roles()->roles as $slug => $role_data) {
        $roles[] = array(
            'slug' => $slug,
            'name' => translate_user_role($role_data['name']),
        );
    }

    return rest_ensure_response($roles);
}

/**
 * =====================================================================
 * Custom REST endpoint: POST /wp-json/wc/v3/bccentralconnector/eligible-roles
 *
 * Adds the supplied role slugs to the ELEX eligible roles list without
 * removing any roles that are already stored. Unknown slugs (not
 * registered in this WordPress installation) are silently discarded.
 * Resending an already-stored slug has no effect (deduplication).
 *
 * Request body (JSON):
 *   { "roles": ["Company_D", "Company_E"] }
 *
 * Response:
 *   { "eligible_roles": ["Company_A", "Company_B", "Company_D", "Company_E"] }
 * =====================================================================
 */
function bccentralconnector_register_eligible_roles_endpoint() {
    register_rest_route(
        'wc/v3',
        '/bccentralconnector/eligible-roles',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'bccentralconnector_set_eligible_roles',
            'permission_callback' => 'bccentralconnector_user_roles_permission_check',
            'args'                => array(
                'roles' => array(
                    'required'          => true,
                    'type'              => 'array',
                    'items'             => array('type' => 'string'),
                    'sanitize_callback' => function($value) {
                        return array_map('sanitize_text_field', (array) $value);
                    },
                    'description'       => __('Array of role slugs to add to the ELEX discount-eligible list.', 'businesscentralconnector'),
                ),
            ),
        )
    );
}

/**
 * Callback for POST /wp-json/wc/v3/bccentralconnector/eligible-roles.
 *
 * Validates each incoming slug against the registered WordPress roles,
 * then merges them into the existing `eh_pricing_discount_product_price_user_role`
 * option — existing roles are never removed.
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function bccentralconnector_set_eligible_roles(WP_REST_Request $request) {
    $allowed_roles = array_keys(wp_roles()->roles);
    $requested     = (array) $request->get_param('roles');

    // Keep only slugs that actually exist in this WordPress installation.
    $valid = array_filter($requested, function($slug) use ($allowed_roles) {
        return in_array($slug, $allowed_roles, true);
    });

    // Merge with the existing list — do not remove roles that are already stored.
    $existing = get_option(BCCENTRALCONNECTOR_ELEX_ROLE_OPTION, array());
    if (!is_array($existing)) {
        $existing = array();
    }
    $merged = array_values(array_unique(array_merge($existing, $valid)));

    update_option(BCCENTRALCONNECTOR_ELEX_ROLE_OPTION, $merged);

    return rest_ensure_response(array(
        'eligible_roles' => $merged,
    ));
}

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

