<?php
// Exit if uninstall is not called by WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove custom user meta "user_role"
$users = get_users(array('fields' => 'ID'));
foreach ($users as $user_id) {
    delete_user_meta($user_id, 'user_role');
}
