<?php

namespace MediaWiki\TimedMediaHandler\WebVideoTranscode;

use MediaWiki\FileRepo\File\File;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\TimedMediaHandler\HLS\DashManifest;
use RuntimeException;

/**
 * Existing transcodes to copy the streams of a new transcode from, instead
 * of encoding them again (requeueTranscodes.php --remux)
 */
class RemuxSources {

	/**
	 * @param array<int,string|string[]> $sources In ffmpeg input order: the virtual
	 *   URL of a flat file, or the storage paths of the mpeg-dash chunks of one
	 *   track, to join in order
	 * @param int|null $audioInput Index of the source that carries the audio, null
	 *   if there is no audio
	 * @param int|null $audioChannels Number of audio channels, null if the same as the source file
	 */
	public function __construct(
		public readonly array $sources,
		public readonly ?int $audioInput = 0,
		public readonly ?int $audioChannels = null,
	) {
	}

	private static function log( string $msg ): void {
		LoggerFactory::getInstance( 'WebVideoTranscodeJob' )->debug( $msg );
	}

	/**
	 * Find the sources to copy the streams of a transcode from
	 *
	 * @param File $file
	 * @param TranscodePresets $presets
	 * @param TranscodePreset $options Preset of the transcode to make
	 * @return self|null Null if there are no usable sources
	 */
	public static function find( File $file, TranscodePresets $presets, TranscodePreset $options ): ?self {
		if ( !$options->videoRenditions ) {
			$source = self::findFlatSource( $file, $options->remuxFrom );
			return $source ? new self( [ $source ] ) : null;
		}
		// An mpeg-dash transcode copies all its tracks from another
		// mpeg-dash transcode, e.g. WebM chunks to fragmented MP4 chunks
		foreach ( $options->remuxFrom ?? [] as $key ) {
			$sources = self::findDashSources( $file, $presets, $key, $options );
			if ( $sources ) {
				return $sources;
			}
		}
		$sources = [];
		$renditions = WebVideoTranscode::getRenditions( $options, $file );
		foreach ( $renditions as $rendition ) {
			$source = self::findFlatSource( $file, $rendition->remuxFrom );
			if ( $source !== null ) {
				$sources[] = $source;
			}
		}
		// Flat files of each rendition, all or nothing
		if ( count( $sources ) == count( $renditions ) ) {
			return new self( $sources );
		}
		return null;
	}

	/**
	 * Find the init segment and chunks of each track of an existing mpeg-dash
	 * transcode. ffmpeg-encode.sh joins them into one file per track, so
	 * ffmpeg can copy the tracks. Video tracks come first, in rendition order,
	 * then the audio track.
	 *
	 * @param File $file
	 * @param TranscodePresets $presets
	 * @param string $sourceKey Transcode key of the existing mpeg-dash transcode
	 * @param TranscodePreset $options Preset of the transcode to make
	 * @return self|null Null if the source is missing or does not match
	 */
	private static function findDashSources(
		File $file,
		TranscodePresets $presets,
		string $sourceKey,
		TranscodePreset $options
	): ?self {
		if ( $presets->findByKey( $sourceKey )?->segmentDuration !== $options->segmentDuration ) {
			// The keyframes of the source are at the wrong places
			self::log( "Remux source has another segment duration: $sourceKey" );
			return null;
		}
		$manifestPath = WebVideoTranscode::getDerivativeFilePath( $file, $sourceKey );
		$backend = $file->getRepo()->getBackend();
		$manifest = $backend->getFileContents( [ 'src' => $manifestPath ] );
		if ( $manifest === false ) {
			self::log( "Remux source not found: $manifestPath" );
			return null;
		}
		try {
			$representations = DashManifest::parse( $manifest );
		} catch ( RuntimeException $e ) {
			self::log( "Remux source $manifestPath: " . $e->getMessage() );
			return null;
		}
		$video = array_values( array_filter( $representations, static fn ( $rep ) => $rep->isVideo() ) );
		$audio = array_values( array_filter( $representations, static fn ( $rep ) => $rep->isAudio() ) );
		if ( count( $video ) !== count( WebVideoTranscode::getRenditions( $options, $file ) )
			|| count( $audio ) > 1
		) {
			self::log( "Remux source tracks don't match the renditions: $manifestPath" );
			return null;
		}

		// One listing instead of a stat for each chunk
		$dir = dirname( $manifestPath );
		$existing = $backend->getFileList( [ 'dir' => $dir, 'topOnly' => true ] );
		$existingNames = [];
		foreach ( $existing ?? [] as $name ) {
			$existingNames[$name] = true;
		}
		$sources = [];
		foreach ( array_merge( $video, $audio ) as $rep ) {
			$paths = [];
			foreach ( $rep->getFileNames() as $name ) {
				if ( !isset( $existingNames[$name] ) ) {
					self::log( "Remux source chunk not found: $dir/$name" );
					return null;
				}
				$paths[] = "$dir/$name";
			}
			$sources[] = $paths;
		}
		return new self( $sources, $audio ? count( $video ) : null, $audio[0]->channels ?? null );
	}

	/**
	 * Find the first existing virtual URL for a given list of transcode keys
	 *
	 * @param File $file
	 * @param string[]|null $keys
	 * @return string|null
	 */
	private static function findFlatSource( File $file, ?array $keys ): ?string {
		foreach ( $keys ?? [] as $key ) {
			$url = WebVideoTranscode::getDerivativeFilePath( $file, $key );
			if ( $file->getRepo()->fileExists( $url ) ) {
				return $url;
			} else {
				self::log( "Remux source not found: $url" );
			}
		}
		return null;
	}
}
