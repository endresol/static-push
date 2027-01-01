<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

final class Zip {
	const BATCH = 300;

	public function __construct( private array &$state ) {}

	public static function file(): string {
		return Settings::dir() . '/site.zip';
	}

	public function warnings(): array {
		return array();
	}

	public function step(): bool {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new \RuntimeException( 'PHP on this server has no zip support (ZipArchive).' );
		}
		$at    = $this->state['pub']['at'] ?? 0;
		$files = Crawler::files();
		$zip   = new \ZipArchive();
		if ( true !== $zip->open( self::file(), $at ? 0 : \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			throw new \RuntimeException( 'Could not write the zip file.' );
		}
		foreach ( array_slice( $files, $at, self::BATCH, true ) as $name => $file ) {
			$zip->addFile( $file, $name );
		}
		if ( ! $zip->close() ) {
			throw new \RuntimeException( 'Could not write the zip file. Is the disk full?' );
		}
		$this->state['pub']['at'] = min( $at + self::BATCH, count( $files ) );
		$this->state['message']   = 'Packing ' . $this->state['pub']['at'] . ' of ' . count( $files ) . ' files';
		return $this->state['pub']['at'] < count( $files );
	}
}
