<?php
/**
 * Build script: produce a distributable plugin zip with PHP sources stripped
 * (comments + whitespace removed via php_strip_whitespace), excluding all dev
 * files. This is the "build" artifact shipped to customers — not the raw repo.
 *
 * Usage:  php build/build.php
 * Output: build/dist/wp-post-sync-<version>.zip
 *
 * NOTE: php_strip_whitespace removes comments and formatting so the shipped code
 * is not casually readable, but it is NOT true encryption. For strong source
 * protection, run the stripped output through ionCube / SourceGuardian
 * (commercial) — hook that in at the STRIP step below.
 */

error_reporting( E_ALL );

$root     = dirname( __DIR__ );
$slug     = 'wp-post-sync';
$dist     = __DIR__ . '/dist';
$staging  = $dist . '/' . $slug;

// Files/dirs that must NEVER be shipped.
$exclude = array(
	'.git', '.github', '.gitignore', '.distignore', '.editorconfig',
	'build', 'dist', 'node_modules', 'tests', 'test', 'license-server',
	'.DS_Store', 'Thumbs.db', 'composer.json', 'composer.lock',
	'package.json', 'package-lock.json', 'phpcs.xml', 'phpcs.xml.dist',
	'README.md', // keep readme.txt for WP, drop the GitHub one
);

/** Read version from the main plugin header. */
function wpps_version( $file ) {
	$h = file_get_contents( $file );
	if ( preg_match( '/^\s*\*\s*Version:\s*(.+)$/mi', $h, $m ) ) {
		return trim( $m[1] );
	}
	return '0.0.0';
}

/** Recursively collect files to ship. */
function wpps_collect( $dir, $base, array $exclude ) {
	$out = array();
	foreach ( scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		if ( in_array( $entry, $exclude, true ) ) {
			continue;
		}
		$path = $dir . '/' . $entry;
		$rel  = ltrim( substr( $path, strlen( $base ) ), '/\\' );
		if ( is_dir( $path ) ) {
			$out = array_merge( $out, wpps_collect( $path, $base, $exclude ) );
		} else {
			$out[] = $rel;
		}
	}
	return $out;
}

function wpps_rrmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $e ) {
		if ( '.' === $e || '..' === $e ) {
			continue;
		}
		$p = $dir . '/' . $e;
		is_dir( $p ) ? wpps_rrmdir( $p ) : unlink( $p );
	}
	rmdir( $dir );
}

$version = wpps_version( $root . '/wp-post-sync.php' );
echo "Building {$slug} v{$version}\n";

// Fresh staging dir.
wpps_rrmdir( $staging );
if ( ! is_dir( $dist ) ) {
	mkdir( $dist, 0755, true );
}
mkdir( $staging, 0755, true );

$files   = wpps_collect( $root, $root, $exclude );
$stripped = 0;
$copied   = 0;

foreach ( $files as $rel ) {
	$src  = $root . '/' . $rel;
	$dest = $staging . '/' . $rel;
	$ddir = dirname( $dest );
	if ( ! is_dir( $ddir ) ) {
		mkdir( $ddir, 0755, true );
	}

	if ( substr( $rel, -4 ) === '.php' ) {
		// --- STRIP step: remove comments + whitespace. Swap for ionCube here. ---
		$code = php_strip_whitespace( $src );
		// Keep the plugin header comment on the main file (WP needs it to detect the plugin).
		if ( 'wp-post-sync.php' === $rel ) {
			$header = file_get_contents( $src );
			if ( preg_match( '/\/\*\*.*?Plugin Name:.*?\*\//s', $header, $hm ) ) {
				$code = preg_replace( '/^<\?php\s*/', "<?php\n" . $hm[0] . "\n", $code, 1 );
			}
		}
		file_put_contents( $dest, $code );
		$stripped++;
	} else {
		copy( $src, $dest );
		$copied++;
	}
}

echo "Stripped {$stripped} PHP file(s), copied {$copied} other file(s).\n";

// Zip it.
$zip_path = $dist . "/{$slug}-{$version}.zip";
@unlink( $zip_path );

if ( class_exists( 'ZipArchive' ) ) {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_path, ZipArchive::CREATE ) ) {
		fwrite( STDERR, "Cannot create zip.\n" );
		exit( 1 );
	}
	$all = wpps_collect( $staging, $dist, array() ); // paths relative to dist, prefixed with slug/
	foreach ( $all as $rel ) {
		$zip->addFile( $dist . '/' . $rel, $rel );
	}
	$zip->close();
	echo "Created: {$zip_path}\n";
} else {
	echo "ZipArchive not available. Staged files are in: {$staging}\n";
	echo "Zip manually:  cd build/dist && zip -r {$slug}-{$version}.zip {$slug}\n";
}

echo "Done.\n";
