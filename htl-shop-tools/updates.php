<?php

namespace HTL\Shop\Updates;

defined( 'ABSPATH' ) || exit;

const URI = 'https://updates.th-lod.org/htl-shop-tools/';
const SLUG = 'htl-shop-tools';
const MAX_PACKAGE_BYTES = 20 * 1024 * 1024;

function package_url( string $version ): string {
	return URI . SLUG . '-' . $version . '.zip';
}

function version_string( mixed $value, bool $release = false ): bool {
	$pattern = $release ? '/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/' : '/\A[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/';
	return is_string( $value ) && strlen( $value ) <= 24 && preg_match( $pattern, $value ) === 1;
}

function package_hash( mixed $value ): bool {
	return is_string( $value ) && preg_match( '/\A[a-f0-9]{64}\z/', $value ) === 1;
}

function read_manifest(): ?array {
	$response = wp_safe_remote_get( URI . 'manifest.json', [
		'timeout'             => 5,
		'redirection'         => 0,
		'limit_response_size' => 16384,
	] );
	if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
		return null;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true, 8 );
	if ( ! is_array( $data )
		|| ! version_string( $data['version'] ?? null, true )
		|| ( $data['package'] ?? null ) !== package_url( $data['version'] )
		|| ! package_hash( $data['sha256'] ?? null )
		|| ! version_string( $data['requires'] ?? null )
		|| ! version_string( $data['requires_php'] ?? null ) ) {
		return null;
	}
	return [
		'slug'         => SLUG,
		'version'      => $data['version'],
		'package'      => $data['package'],
		'sha256'       => $data['sha256'],
		'requires'     => $data['requires'],
		'requires_php' => $data['requires_php'],
		'url'          => 'https://th-lod.org/',
	];
}

add_filter( 'update_plugins_updates.th-lod.org', static function ( $update, array $headers, string $plugin_file ) {
	if ( $plugin_file !== SLUG . '/' . SLUG . '.php'
		|| $plugin_file !== plugin_basename( HTL_SHOP_TOOLS_FILE )
		|| ( $headers['UpdateURI'] ?? '' ) !== URI ) {
		return $update;
	}
	return read_manifest() ?? false;
}, 10, 3 );

add_filter( 'plugins_api', static function ( $result, string $action, object $args ) {
	if ( $action !== 'plugin_information' || ( $args->slug ?? '' ) !== SLUG ) {
		return $result;
	}
	$offer = read_manifest();
	if ( $offer === null ) {
		return new \WP_Error( 'htl_update_manifest', 'פרטי הגרסה לא זמינים כעת בשרת העדכונים של החנות.' );
	}
	return (object) [
		'name'          => 'כלי חנות – חיים של תורה',
		'slug'          => SLUG,
		'version'       => $offer['version'],
		'homepage'      => $offer['url'],
		'download_link' => $offer['package'],
		'requires'      => $offer['requires'],
		'requires_php'  => $offer['requires_php'],
		'sections'      => [ 'description' => 'תוסף ניהול החנות של חיים של תורה. העדכון מוגש משרת העדכונים של החנות.' ],
	];
}, 10, 3 );

function pending_offer(): ?object {
	$updates = get_site_transient( 'update_plugins' );
	$file = plugin_basename( HTL_SHOP_TOOLS_FILE );
	$offer = $updates->response[ $file ] ?? null;
	if ( ! is_object( $offer )
		|| ( $offer->id ?? null ) !== URI
		|| ! version_string( $offer->new_version ?? null, true )
		|| ! version_compare( $offer->new_version, HTL_SHOP_TOOLS_VERSION, '>' )
		|| ( $offer->package ?? null ) !== package_url( $offer->new_version )
		|| ! package_hash( $offer->sha256 ?? null )
		|| ! version_string( $offer->requires ?? null )
		|| ! version_string( $offer->requires_php ?? null ) ) {
		return null;
	}
	return $offer;
}

function valid_archive( string $file, string $version ): bool {
	require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
	$archive = new \PclZip( $file );
	$entries = $archive->listContent();
	if ( ! is_array( $entries ) ) {
		return false;
	}

	$entry_name = SLUG . '/' . SLUG . '.php';
	$entry_index = null;
	foreach ( $entries as $entry ) {
		$name = $entry['stored_filename'];
		if ( ! str_starts_with( $name, SLUG . '/' ) || validate_file( $name ) !== 0 ) {
			return false;
		}
		if ( $name === $entry_name ) {
			if ( $entry_index !== null || $entry['folder'] || $entry['size'] > 16384 ) {
				return false;
			}
			$entry_index = $entry['index'];
		}
	}
	if ( $entry_index === null ) {
		return false;
	}

	$files = $archive->extract( PCLZIP_OPT_BY_INDEX, $entry_index, PCLZIP_OPT_EXTRACT_AS_STRING );
	$contents = $files[0]['content'] ?? null;
	return is_string( $contents )
		&& preg_match( '/^[\s\/*#@]*Version:[\t ]*([0-9.]+)[\t ]*\r?$/mi', substr( $contents, 0, 8192 ), $matches ) === 1
		&& $matches[1] === $version;
}

add_filter( 'upgrader_pre_download', static function ( $reply, string $package, $upgrader, array $context ) {
	if ( ( $context['plugin'] ?? '' ) !== plugin_basename( HTL_SHOP_TOOLS_FILE ) || is_wp_error( $reply ) ) {
		return $reply;
	}
	$offer = pending_offer();
	if ( $offer === null || $offer->package !== $package ) {
		return new \WP_Error( 'htl_update_package', 'כתובת חבילת העדכון אינה תואמת לפרטי הגרסה. רעננו את רשימת העדכונים.' );
	}
	if ( ! is_wp_version_compatible( $offer->requires ) || ! is_php_version_compatible( $offer->requires_php ) ) {
		return new \WP_Error( 'htl_update_compatibility', 'גרסת WordPress או PHP באתר אינה עומדת בדרישות העדכון.' );
	}

	$file = $reply === false ? wp_tempnam( SLUG . '.zip' ) : $reply;
	if ( ! is_string( $file ) || $file === '' ) {
		return new \WP_Error( 'htl_update_temp', 'לא ניתן ליצור קובץ זמני לחבילת העדכון.' );
	}
	if ( $reply === false ) {
		$response = wp_safe_remote_get( $package, [
			'timeout'             => 60,
			'redirection'         => 0,
			'limit_response_size' => MAX_PACKAGE_BYTES,
			'stream'              => true,
			'filename'            => $file,
		] );
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			wp_delete_file( $file );
			return new \WP_Error( 'htl_update_download', 'הורדת חבילת העדכון נכשלה. נסו שוב לאחר בדיקת שרת העדכונים.' );
		}
	}

	clearstatcache( true, $file );
	$size = is_readable( $file ) ? filesize( $file ) : false;
	$hash = $size > 0 && $size < MAX_PACKAGE_BYTES ? hash_file( 'sha256', $file ) : false;
	if ( ! is_string( $hash ) || ! hash_equals( $offer->sha256, $hash ) ) {
		if ( $reply === false ) {
			wp_delete_file( $file );
		}
		return new \WP_Error( 'htl_update_checksum', 'בדיקת השלמות של חבילת העדכון נכשלה. יש לבדוק את קובץ ה־ZIP ואת פרטי הגרסה.' );
	}
	// Check the folder and version before WordPress can deactivate or replace the plugin.
	if ( ! valid_archive( $file, $offer->new_version ) ) {
		if ( $reply === false ) {
			wp_delete_file( $file );
		}
		return new \WP_Error( 'htl_update_source', 'תיקיית התוסף או מספר הגרסה בחבילה אינם תואמים לעדכון.' );
	}
	return $file;
}, 10, 4 );
