<?php
/**
 * Temporary directory helper for tests.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests;

/**
 * Creates and removes throw-away directories.
 */
final class Temp_Dir {

	/**
	 * Creates a new empty directory.
	 *
	 * @throws \RuntimeException When the directory cannot be created.
	 */
	public static function create(): string {
		$dir = sys_get_temp_dir() . '/dcz-test-' . bin2hex( random_bytes( 8 ) );
		if ( ! mkdir( $dir, 0700, true ) ) {
			throw new \RuntimeException( 'Cannot create ' . $dir );
		}
		return str_replace( '\\', '/', $dir );
	}

	/**
	 * Writes a file, creating parent directories.
	 *
	 * @param string $root     Base directory.
	 * @param string $relative Relative file path.
	 * @param string $content  Content.
	 */
	public static function put( string $root, string $relative, string $content = '' ): void {
		$path = $root . '/' . $relative;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0700, true );
		}
		file_put_contents( $path, $content );
	}

	/**
	 * Removes a directory recursively.
	 *
	 * @param string $dir Directory.
	 */
	public static function remove( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			/** @var \SplFileInfo $item */
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}
		rmdir( $dir );
	}
}
