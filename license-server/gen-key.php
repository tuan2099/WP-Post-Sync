<?php
/**
 * CLI: create a license key without the web UI.
 *
 * Usage:
 *   php gen-key.php [--customer="Name"] [--expires=lifetime|YYYY-MM-DD] [--max=1] [--note="..."]
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( "CLI only.\n" );
}
require __DIR__ . '/config.php';
require __DIR__ . '/db.php';

$opts = getopt( '', array( 'customer::', 'expires::', 'max::', 'note::' ) );
$cfg  = wpps_ls_config();

$key = strtoupper( bin2hex( random_bytes( 10 ) ) );
$key = implode( '-', str_split( $key, 5 ) );

$st = wpps_ls_db()->prepare(
	'INSERT INTO licenses ( license_key, product, customer, status, expires, max_activations, note )
	 VALUES ( :k, :p, :c, "active", :e, :m, :n )'
);
$st->execute(
	array(
		':k' => $key,
		':p' => $cfg['product'],
		':c' => $opts['customer'] ?? '',
		':e' => $opts['expires'] ?? 'lifetime',
		':m' => max( 1, (int) ( $opts['max'] ?? 1 ) ),
		':n' => $opts['note'] ?? '',
	)
);

echo "License key: {$key}\n";
echo "Product    : {$cfg['product']}\n";
echo "Expires    : " . ( $opts['expires'] ?? 'lifetime' ) . "\n";
echo "Max sites  : " . ( max( 1, (int) ( $opts['max'] ?? 1 ) ) ) . "\n";
