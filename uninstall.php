<?php
/**
 * Uninstall routine for the PaperTrail WordPress Agent.
 *
 * Runs when the plugin is deleted from the WordPress admin. Removes the stored
 * connection token, the version marker, the update audit log, and any legacy credential options left
 * behind by older versions, so nothing this plugin wrote lingers in the database.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

$papertrail_options = [
    'papertrail_wordpress_agent_token',
    'papertrail_wordpress_agent_version',
    // Update endpoint: core's upgrader lock and the audit log.
    'papertrail_wordpress_agent_update.lock',
    'papertrail_wordpress_agent_update_log',
    // Legacy options from older versions (Bitbucket / GitHub credentials).
    'papertrail_wordpress_agent_bitbucket_username',
    'papertrail_wordpress_agent_bitbucket_password',
    'papertrail_wordpress_agent_github_token',
];

foreach ($papertrail_options as $papertrail_option) {
    delete_option($papertrail_option);

    if (is_multisite()) {
        delete_site_option($papertrail_option);
    }
}
