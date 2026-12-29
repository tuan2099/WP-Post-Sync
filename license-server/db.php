<?php
/**
 * SQLite data layer for the WP Post Sync license server.
 */

declare(strict_types=1);

function wpps_ls_db(): PDO {
	static $pdo = null;
	if ( $pdo instanceof PDO ) {
		return $pdo;
	}
	$cfg  = wpps_ls_config();
	$path = $cfg['db_path'];
	$dir  = dirname( $path );
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0750, true );
	}
	$pdo = new PDO( 'sqlite:' . $path );
	$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	$pdo->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
	$pdo->exec( 'PRAGMA journal_mode = WAL;' );
	$pdo->exec( 'PRAGMA foreign_keys = ON;' );
	wpps_ls_migrate( $pdo );
	return $pdo;
}

function wpps_ls_migrate( PDO $pdo ): void {
	$pdo->exec(
		<<<SQL
		CREATE TABLE IF NOT EXISTS licenses (
			id              INTEGER PRIMARY KEY AUTOINCREMENT,
			license_key     TEXT NOT NULL UNIQUE,
			product         TEXT NOT NULL DEFAULT 'wp-post-sync',
			customer        TEXT DEFAULT '',
			status          TEXT NOT NULL DEFAULT 'active',
			expires         TEXT DEFAULT 'lifetime',
			max_activations INTEGER NOT NULL DEFAULT 1,
			note            TEXT DEFAULT '',
			created_at      TEXT NOT NULL DEFAULT (datetime('now'))
		);
		SQL
	);
	$pdo->exec(
		<<<SQL
		CREATE TABLE IF NOT EXISTS activations (
			id          INTEGER PRIMARY KEY AUTOINCREMENT,
			license_key TEXT NOT NULL,
			domain      TEXT NOT NULL,
			product     TEXT NOT NULL,
			created_at  TEXT NOT NULL DEFAULT (datetime('now')),
			last_seen   TEXT NOT NULL DEFAULT (datetime('now')),
			UNIQUE ( license_key, domain )
		);
		SQL
	);
}

/** Fetch a license row by key (+product), or null. */
function wpps_ls_find( string $key, string $product ): ?array {
	$st = wpps_ls_db()->prepare( 'SELECT * FROM licenses WHERE license_key = ? AND product = ? LIMIT 1' );
	$st->execute( array( $key, $product ) );
	$row = $st->fetch();
	return $row ?: null;
}

function wpps_ls_active_count( string $key ): int {
	$st = wpps_ls_db()->prepare( 'SELECT COUNT(*) AS c FROM activations WHERE license_key = ?' );
	$st->execute( array( $key ) );
	return (int) $st->fetch()['c'];
}

function wpps_ls_has_domain( string $key, string $domain ): bool {
	$st = wpps_ls_db()->prepare( 'SELECT 1 FROM activations WHERE license_key = ? AND domain = ? LIMIT 1' );
	$st->execute( array( $key, $domain ) );
	return (bool) $st->fetch();
}

function wpps_ls_add_activation( string $key, string $domain, string $product ): void {
	$st = wpps_ls_db()->prepare(
		"INSERT INTO activations ( license_key, domain, product )
		 VALUES ( :k, :d, :p )
		 ON CONFLICT ( license_key, domain )
		 DO UPDATE SET last_seen = datetime('now')"
	);
	$st->execute( array( ':k' => $key, ':d' => $domain, ':p' => $product ) );
}

function wpps_ls_touch( string $key, string $domain ): void {
	$st = wpps_ls_db()->prepare( "UPDATE activations SET last_seen = datetime('now') WHERE license_key = ? AND domain = ?" );
	$st->execute( array( $key, $domain ) );
}

function wpps_ls_remove_activation( string $key, string $domain ): void {
	$st = wpps_ls_db()->prepare( 'DELETE FROM activations WHERE license_key = ? AND domain = ?' );
	$st->execute( array( $key, $domain ) );
}

/** Is the license expired? 'lifetime' or empty => never. */
function wpps_ls_is_expired( ?string $expires ): bool {
	if ( empty( $expires ) || 'lifetime' === $expires ) {
		return false;
	}
	$ts = strtotime( $expires . ' 23:59:59' );
	return false !== $ts && $ts < time();
}
