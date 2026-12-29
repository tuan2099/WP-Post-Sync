<?php
/**
 * Copy this file to config.php and edit the values.
 * config.php is git-ignored so your secrets never get committed.
 */

declare(strict_types=1);

function wpps_ls_config(): array {
	return array(
		// Where the SQLite file lives. Keep it OUTSIDE the public web root if you can.
		'db_path'     => __DIR__ . '/data/licenses.sqlite',

		// Admin token for the management UI (admin.php). Make it long & random.
		// Generate one:  php -r "echo bin2hex(random_bytes(24)).PHP_EOL;"
		'admin_token' => 'CHANGE_ME_to_a_long_random_string',

		// Product slug this server issues keys for (must match the plugin).
		'product'     => 'wp-post-sync',

		// Optional: restrict which origins may call the API (empty = allow all).
		'allowed_referrer_hosts' => array(),
	);
}
