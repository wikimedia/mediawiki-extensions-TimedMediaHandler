<?php

namespace MediaWiki\TimedMediaHandler\WebVideoTranscode;

use Exception;
use InvalidArgumentException;
use LogicException;
use MediaWiki\Config\Config;
use MediaWiki\Deferred\CdnCacheUpdate;
use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\JobQueue\Job;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Shell\CommandFactory;
use MediaWiki\Shell\Shell;
use MediaWiki\TimedMediaHandler\HLS\DashManifest;
use MediaWiki\TimedMediaHandler\HLS\DashToHls;
use MediaWiki\Title\Title;
use Shellbox\Command\BoxedCommand;
use Shellbox\Command\BoxedResult;
use Wikimedia\FileBackend\FSFile\TempFSFile;
use Wikimedia\FileBackend\FSFile\TempFSFileFactory;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\ILBFactory;

/**
 * Job for web video transcode
 *
 * Support two modes
 * 1) non-free media transcode (delays the media file being inserted,
 *    adds note to talk page once ready)
 * 2) derivatives for video (makes new sources for the asset)
 *
 * @ingroup JobQueue
 */
class WebVideoTranscodeJob extends Job {

	public ?TempFSFile $targetEncodeFile = null;
	private ?string $targetEncodeChunksDir = null;
	public ?TempFSFile $targetPlaylistFile = null;
	/** @var File|false */
	public $file;
	private ?RemuxSources $remuxSources = null;

	/**
	 * @param Title $title
	 * @param array $params
	 * @param CommandFactory $commandFactory
	 * @param Config $config
	 * @param ILBFactory $lbFactory
	 * @param RepoGroup $repoGroup
	 * @param TranscodePresets $transcodePresets
	 */
	public function __construct( $title, $params,
		private readonly CommandFactory $commandFactory,
		protected readonly Config $config,
		private readonly ILBFactory $lbFactory,
		private readonly RepoGroup $repoGroup,
		private readonly TranscodePresets $transcodePresets,
	) {
		if ( isset( $params['prioritized'] ) && $params['prioritized'] ) {
			$command = 'webVideoTranscodePrioritized';
		} else {
			$command = 'webVideoTranscode';
		}
		parent::__construct( $command, $title, $params );
		$this->removeDuplicates = true;
	}

	/**
	 * Wrapper around debug logger
	 */
	private function output( string $msg ) {
		LoggerFactory::getInstance( 'WebVideoTranscodeJob' )->debug( $msg );
	}

	/**
	 * @return File|false
	 */
	private function getFile() {
		if ( !$this->file ) {
			$this->file = $this->repoGroup->getLocalRepo()
				->findFile( $this->title, [ 'latest' => true ] );
		}
		return $this->file;
	}

	private function getTargetEncodePath(): string {
		if ( !$this->targetEncodeFile ) {
			$this->targetEncodeFile = $this->fileTarget();
		}
		return $this->targetEncodeFile->getPath();
	}

	private function getTargetEncodeChunksDir(): string {
		if ( !$this->targetEncodeChunksDir ) {
			$this->targetEncodeChunksDir = TempFSFile::getUsableTempDirectory() . '/' .
				bin2hex( random_bytes( 5 ) ) . '/';
		}
		return $this->targetEncodeChunksDir;
	}

	private function getTargetPlaylistPath(): string {
		if ( !$this->targetPlaylistFile ) {
			$this->targetPlaylistFile = $this->fileTarget( '.m3u8' );
		}
		return $this->targetPlaylistFile->getPath();
	}

	private function fileTarget( string $suffix = '' ): TempFSFile {
		$base = $this->getFile();
		$transcodeKey = $this->params[ 'transcodeKey' ];
		$file = WebVideoTranscode::getTargetEncodeFile( $base, $transcodeKey, $suffix );
		if ( !$file ) {
			throw new LogicException( 'Internal state error' );
		}
		$file->bind( $this );
		return $file;
	}

	/**
	 * Write the environment for ffmpeg-encode.sh to the debug log
	 *
	 * @param array<string,string> $env
	 */
	private function logEnvironment( array $env ) {
		$envString = '';
		foreach ( $env as $name => $value ) {
			if ( $envString !== '' ) {
				$envString .= ' ';
			}
			$envString .= $name . '=' . Shell::escape( $value );
		}
		$this->output( $envString );
	}

	/**
	 * purge temporary encode target
	 *
	 * @param BoxedResult|null $cmdResult
	 */
	private function purgeTargetEncodeFiles( ?BoxedResult $cmdResult ) {
		if ( $this->targetEncodeFile ) {
			// clear any chunked files for MPEG-DASH first before we purge the targetEncodeFile
			if ( $cmdResult ) {
				$chunksPath = $this->getTargetEncodeChunksDir();
				foreach ( $cmdResult->getFileNames() as $fileName ) {
					if ( preg_match( '/^(init|chunk)-/', $fileName ) ) {
						// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
						@unlink( $chunksPath . $fileName );
					}
				}
				// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
				@rmdir( $chunksPath );
			}
			$this->targetEncodeFile->purge();
			$this->targetEncodeFile = null;
		}
		if ( $this->targetPlaylistFile ) {
			$this->targetPlaylistFile->purge();
			$this->targetPlaylistFile = null;
		}
	}

	/**
	 * Update the transcode table with failure time and error
	 */
	private function setTranscodeError( string $transcodeKey, string $error ) {
		$dbw = $this->lbFactory->getPrimaryDatabase();
		$dbw->newUpdateQueryBuilder()
			->update( 'transcode' )
			->set( [
				'transcode_error' => $error,
				'transcode_state' => WebVideoTranscode::STATE_FAILED,
				'transcode_touched' => $dbw->timestamp(),
			] )
			->where( [
				// (T362830) Fall-back if there's no file, rather than create a PHP error
				'transcode_image_name' =>
					$this->getFile() !== false ?
					$this->getFile()->getName() :
					"<no file yet>: {$this->title->getPrefixedText()}",
				'transcode_key' => $transcodeKey
			] )
			->caller( __METHOD__ )
			->execute();
		$this->setLastError( $error );
	}

	/**
	 * Run the transcode request
	 * @return bool success
	 */
	public function run() {
		$transcodeKey = $this->params['transcodeKey'];

		try {
			// get a local pointer to the file
			$file = $this->getFile();

			// Validate the file exists:
			if ( !$file ) {
				$error = $this->title . ': File not found';
				$this->output( $error );
				$this->setTranscodeError( $transcodeKey, $error );
				return false;
			}

			// Validate the transcode key param:
			$options = $this->transcodePresets->findByKey( $transcodeKey );
			if ( !$options ) {
				$error = "Transcode key $transcodeKey not found, skipping";
				$this->output( $error );
				$this->setTranscodeError( $transcodeKey, $error );
				return false;
			}

			if ( $options->novideo ) {
				if ( !$options->audioCodec ) {
					throw new LogicException( 'Invalid audio track options' );
				}
				$this->output( "Encoding to audio codec: " . $options->audioCodec );
			} else {
				if ( !$options->videoCodec ) {
					throw new LogicException( 'Invalid video track options' );
				}
				$this->output( "Encoding to video codec: " . $options->videoCodec );
			}
			$dbw = $this->lbFactory->getPrimaryDatabase();

			// Claim the transcode atomically: the same job can be delivered to
			// more than one consumer, only the one that moves it out of
			// STATE_QUEUED may run it.
			$jobTouchedCache = $dbw->timestamp();
			$dbw->newUpdateQueryBuilder()
				->update( 'transcode' )
				->set( [
					'transcode_time_startwork' => $jobTouchedCache,
					'transcode_state' => WebVideoTranscode::STATE_ACTIVE,
					'transcode_touched' => $jobTouchedCache,
				] )
				->where( [
					'transcode_image_name' => $this->getFile()->getName(),
					'transcode_key' => $transcodeKey,
					'transcode_state' => WebVideoTranscode::STATE_QUEUED,
				] )
				->caller( __METHOD__ )
				->execute();

			if ( !$dbw->affectedRows() ) {
				$error = $this->title . ': Possible Error, transcode task removed or already started';
				$this->output( $error );
				return true;
			}

			// Avoid contention and "server has gone away" errors as
			// the transcode will take a very long time in some cases
			$this->lbFactory->commitPrimaryChanges( __METHOD__ );
			$this->lbFactory->flushPrimarySessions( __METHOD__ );
			$this->lbFactory->flushReplicaSnapshots( __METHOD__ );
			// We can't just leave the connection open either or it will
			// eat up resources and block new connections, so make sure
			// everything is dead and gone.
			$this->lbFactory->closeAll( __METHOD__ );

			// Check the codec see which encode method to call;
			$videoCodec = $options->videoCodec ?? '';
			$codecs = [ 'vp9', 'h264', 'h263', 'mpeg4' ];
			$twopass = (bool)$options->twopass;

			if ( ( $this->params['remux'] ?? false ) ) {
				$this->remuxSources = RemuxSources::find( $this->getFile(), $this->transcodePresets, $options );
				if ( $this->remuxSources ) {
					$twopass = false;
				}
			}
			$cmdResult = null;
			if ( $options->novideo && $file->getMimeType() === 'audio/midi' ) {
				$cmdResult = $this->midiToAudioEncode( $options );
				if ( $cmdResult->getExitCode() !== 0 ) {
					$status = 'midi-encode.sh' .
						"\n\nExitcode: " . $cmdResult->getExitCode() . "\nMemory: " .
						$this->config->get( 'TranscodeBackgroundMemoryLimit' ) * 1024 .
						"\n\n" . $cmdResult->getStdout();
				} else {
					$status = true;
				}
			} elseif ( $options->novideo || in_array( $videoCodec, $codecs ) ) {
				try {
					$cmdResult = $this->ffmpegEncode(
						$options,
						$twopass ? 2 : 1
					);
					if ( $cmdResult->getExitCode() !== 0 ) {
						$host = wfHostname();
						$status = 'ffmpeg-encode.sh' .
							"\n\nExitcode: " . $cmdResult->getExitCode() .
							"\nMemory: " .
							$this->config->get( 'TranscodeBackgroundMemoryLimit' ) * 1024 .
							"\nHost: $host\n\n"
							. $cmdResult->getStdout();
					} else {
						$status = true;
					}
				} catch ( TranscodeError $e ) {
					$status = $e->getMessage();
				}
			} else {
				$this->output( 'Error unknown codec:' . $videoCodec );
				$status = 'Error unknown target encode codec:' . $videoCodec;
			}

			// Reconnect to the database...
			$dbw = $this->lbFactory->getPrimaryDatabase();

			// Do a quick check to confirm the job was not restarted or removed while we were transcoding
			// Confirm that we are still the active job and state is STATE_ACTIVE
			$dbActive = $dbw->newSelectQueryBuilder()
				->from( 'transcode' )
				->where( [
					'transcode_image_name' => $this->getFile()->getName(),
					'transcode_key' => $transcodeKey,
					'transcode_touched' => $jobTouchedCache,
					'transcode_state' => WebVideoTranscode::STATE_ACTIVE,
				] )
				->caller( __METHOD__ )
				->fetchRowCount();

			// Check for (hopefully rare) issue of job restarted while transcode in progress
			if ( !$dbActive ) {
				$this->output(
					'Possible Error,
						transcode task restarted, removed, or completed while transcode was in progress'
				);
				// if it was restarted, we should just stop and not update anything
				// because the new job may be doing stuff.
				return false;
			}

			// If status is ok and target does not exist, reset status
			if ( $status === true && !is_file( $this->getTargetEncodePath() ) ) {
				$status = 'Target does not exist: ' . $this->getTargetEncodePath();
			}

			$filesize = filesize( $this->getTargetEncodePath() );
			// If status is ok and target is larger than 0 bytes
			if ( $status === true && $filesize > 0 ) {

				$file = $this->getFile();
				$mediaPath = WebVideoTranscode::getDerivativeFilePath( $file, $transcodeKey );
				$storeOptions = null;
				$playlistStoreOptions = [ 'headers' => [ 'Content-Type' => WebVideoTranscode::HLS_CONTENT_TYPE ] ];
				$hlsMediaPlaylists = [];

				if ( $options->hlsPlaylist ) {
					$playlistTemp = $this->getTargetPlaylistPath();
					$playlistPath = preg_replace( '/\.mpd$/', '.m3u8', $mediaPath );
					$hlsMediaPlaylists = $this->writeHlsPlaylists( $transcodeKey, $playlistTemp );
				} else {
					$playlistTemp = null;
					$playlistPath = null;
				}

				if (
					strpos( $options->type, '/ogg' ) !== false &&
					$file->getLength()
				) {
					$storeOptions = [];
					// Ogg files need a duration header for firefox
					$storeOptions['headers']['X-Content-Duration'] = (float)$file->getLength();
				}

				// Avoid "server has gone away" errors as copying can be slow
				$this->lbFactory->commitPrimaryChanges( __METHOD__ );
				$this->lbFactory->flushPrimarySessions( __METHOD__ );
				$this->lbFactory->flushReplicaSnapshots( __METHOD__ );
				$this->lbFactory->closeAll( __METHOD__ );

				// Copy derivative from the FS into storage at $finalDerivativeFilePath
				$result = $file->getRepo()->quickImport(
					// temp file
					$this->getTargetEncodePath(),
					// storage
					$mediaPath,
					$storeOptions
				);
				if ( $result->isOK() && $options->type == 'application/dash+xml' && $cmdResult ) {
					// Copy chunked video renditions for mpeg-dash from the FS into storage too
					$tempPath = $this->getTargetEncodeChunksDir();
					$destPath = $file->getTranscodedPath() . '/';
					$batch = [];
					foreach ( $cmdResult->getFileNames() as $fileName ) {
						if ( preg_match( '/^(init|chunk)-/', $fileName ) ) {
							$batch[] = [ $tempPath . $fileName, $destPath . $fileName ];
						}
					}
					foreach ( $hlsMediaPlaylists as $name => $tempFile ) {
						$batch[] = [ $tempFile, $destPath . $name, $playlistStoreOptions ];
					}
					$result->merge( $file->getRepo()->quickImportBatch( $batch ) );
				}
				if ( $result->isOK() && $playlistTemp && $playlistPath ) {
					$result = $file->getRepo()->quickImport(
						// temp file
						$playlistTemp,
						// storage
						$playlistPath,
						$playlistStoreOptions
					);
				}

				if ( !$result->isOK() ) {
					// no need to invalidate all pages with video.
					// Because all pages remain valid ( no $transcodeKey derivative )
					// just clear the file page ( so that the transcode table shows the error )
					$this->title->invalidateCache();
					$this->setTranscodeError( $transcodeKey, $result->getWikiText() );
					$status = false;
				} else {
					if ( $options->type == 'application/dash+xml' ) {
						$bitrate = WebVideoTranscode::VARIABLE_BITRATE;
					} elseif ( $file->getLength() > 0 ) {
						$bitrate = round(
							(int)( $filesize / $file->getLength() ) * 8
						);
					} else {
						$bitrate = 0;
						$this->output(
							"Warning: unknown duration of file: {$this->getFile()->getName()}"
						);
					}
					// Reconnect to the database...
					$dbw = $this->lbFactory->getPrimaryDatabase();
					// Update the transcode table with success time:
					$dbw->newUpdateQueryBuilder()
						->update( 'transcode' )
						->set( [
							'transcode_error' => '',
							'transcode_time_success' => $dbw->timestamp(),
							'transcode_final_bitrate' => $bitrate,
							'transcode_state' => WebVideoTranscode::STATE_SUCCESS,
							'transcode_touched' => $dbw->timestamp(),
							'transcode_size' => $filesize,
						] )
						->where( [
							'transcode_image_name' => $this->getFile()->getName(),
							'transcode_key' => $transcodeKey,
						] )
						->caller( __METHOD__ )
						->execute();
					// Commit to reduce contention
					$dbw->commit( __METHOD__, 'flush' );
					WebVideoTranscode::invalidatePagesWithFile( $this->title );
				}
			} else {
				// Update the transcode table with failure time and error
				$this->setTranscodeError( $transcodeKey, $status );
				// no need to invalidate all pages with video.
				// Because all pages remain valid ( no $transcodeKey derivative )
				// just clear the file page ( so that the transcode table shows the error )
				$this->title->invalidateCache();
			}
			// done with encoding target, clean up
			$this->purgeTargetEncodeFiles( $cmdResult );

			// Clear the webVideoTranscode cache ( so we don't keep out dated table cache around )
			WebVideoTranscode::clearTranscodeCache( $this->title->getDBkey() );

			$url = WebVideoTranscode::getTranscodedUrlForFile( $file, $transcodeKey );
			$urls = [ $url ];
			if ( $options->hlsPlaylist ) {
				$urls[] = preg_replace( '/\.mpd$/', '.m3u8', $url );
			}
			$update = new CdnCacheUpdate( $urls );
			$update->doUpdate();

			if ( $status !== true ) {
				$this->setLastError( $status );
			}
			return $status === true;
		} catch ( DBError $e ) {
			throw $e;
		} catch ( Exception $e ) {
			$error = "Exception: " . $e->getMessage();
			$trace = $e->getTraceAsString();
			$this->output( "$error\n$trace\n" );
			$this->setTranscodeError( $transcodeKey, $error );
			throw $e;
		}
	}

	/**
	 * Write the HLS playlists for the fragmented MP4 chunks of an mpeg-dash
	 * transcode, generated from its manifest.
	 *
	 * @param string $transcodeKey
	 * @param string $multivariantPath Local path for the multivariant playlist
	 * @return array<string,TempFSFile> Media playlists, by file name
	 * @throws TranscodeError
	 */
	private function writeHlsPlaylists( string $transcodeKey, string $multivariantPath ): array {
		$representations = DashManifest::parse( file_get_contents( $this->getTargetEncodePath() ) );
		$chunksDir = $this->getTargetEncodeChunksDir();
		$sizes = [];
		foreach ( $representations as $rep ) {
			foreach ( $rep->getFileNames() as $name ) {
				$size = is_file( $chunksDir . $name ) ? filesize( $chunksDir . $name ) : false;
				if ( $size === false ) {
					throw new TranscodeError( "Missing mpeg-dash segment: $name" );
				}
				$sizes[$name] = $size;
			}
		}
		$hls = new DashToHls(
			$representations,
			static fn ( $rep ) => WebVideoTranscode::getHlsMediaPlaylistName( $transcodeKey, $rep->id ),
			$sizes
		);
		file_put_contents( $multivariantPath, $hls->multivariantPlaylist() );

		$files = [];
		$tempFactory = new TempFSFileFactory();
		foreach ( $hls->mediaPlaylists() as $name => $playlist ) {
			$tempFile = $tempFactory->newTempFSFile( 'transcode_hls_', 'm3u8' );
			if ( !$tempFile || file_put_contents( $tempFile->getPath(), $playlist ) === false ) {
				throw new TranscodeError( 'Failed to write HLS media playlist' );
			}
			$files[$name] = $tempFile;
		}
		return $files;
	}

	/**
	 * @throws TranscodeError
	 */
	private function addRemuxInputFile( BoxedCommand $cmd, string $boxedName, string $path ): void {
		if ( !$this->getFile()->getRepo()->addShellboxInputFile( $cmd, $boxedName, $path )->isOK() ) {
			throw new TranscodeError( 'source file is missing. Encoding failed.' );
		}
	}

	/**
	 * Gets a boxedCommand executor
	 * @param string $name The route name for the BoxedCommand
	 */
	private function getCommand( string $name ): BoxedCommand {
		$fullName = 'tmh-' . strtolower( $name );
		return $this->commandFactory
			->createBoxed(
				'timedmediahandler',
				(int)$this->config->get( 'TranscodeBackgroundTimeLimit' )
			)
			->disableNetwork()
			->firejailDefaultSeccomp()
			->routeName( $fullName );
	}

	/**
	 * Adds an input file from the scripts directory, sets the command to execute it
	 */
	private function useScript( BoxedCommand $command, string $script ) {
		$file = __DIR__ . "/../../scripts/$script";
		if ( !is_file( $file ) ) {
			throw new InvalidArgumentException( "File '$file' not found" );
		}
		$command->inputFileFromFile( "scripts/$script", $file )
			->params( $this->config->get( MainConfigNames::ShellboxShell ), 'scripts/' . $script );
	}

	/**
	 * Utility helper for ffmpeg mapping
	 * @param TranscodePreset $options
	 * @param int $passes the number of encoding passes to perform
	 * @throws TranscodeError
	 * @return BoxedResult
	 */
	private function ffmpegEncode( TranscodePreset $options, int $passes = 0 ): BoxedResult {
		$sourceFile = $this->getFile();
		$optsEnv = ( new FfmpegOptions(
			$this->config,
			$sourceFile,
			$this->remuxSources,
			$this->params['manualOverride'] ?? false
		) )->getEnvironment( $this->params['transcodeKey'], $options );

		$cmd = $this->getCommand( 'ffmpegencode' );
		$this->useScript( $cmd, 'ffmpeg-encode.sh' );
		// set up options that don't need mangling

		if ( $this->remuxSources ) {
			$sourceOpts = [];
			$joinSources = [];
			foreach ( $this->remuxSources->sources as $i => $source ) {
				$name = "source$i.video";
				if ( is_array( $source ) ) {
					// By URL, so Shellbox fetches the chunks from storage. The
					// zero-padded names keep the order for the script's glob.
					foreach ( $source as $j => $path ) {
						$this->addRemuxInputFile( $cmd, sprintf( '%s.parts/%06d', $name, $j ), $path );
					}
					$joinSources[] = $name;
				} else {
					$this->addRemuxInputFile( $cmd, $name, $source );
				}
				$sourceOpts[] = "-i $name";
			}
			$optsEnv['TMH_OPTS_SOURCE'] = implode( ' ', $sourceOpts );
			$optsEnv['TMH_JOIN_SOURCES'] = implode( ' ', $joinSources );
		} else {
			$addStatus = $sourceFile->addToShellboxCommand( $cmd, 'original.video' );
			if ( !$addStatus->isOK() ) {
				throw new TranscodeError( 'source file is missing. Encoding failed.' );
			}
			$optsEnv['TMH_OPTS_SOURCE'] = '-i original.video';
		}

		$backgroundMemoryLimit = $this->config->get( 'TranscodeBackgroundMemoryLimit' ) * 1024;
		$wallTimeLimit = (int)$this->config->get( 'TranscodeBackgroundTimeLimit' );
		$cpuTimeLimit = (int)$this->config->get( 'FFmpegThreads' ) * $wallTimeLimit;
		// cast to string to make phan happy
		$ffmpegLocation = (string)$this->config->get( 'FFmpegLocation' );
		// Create an output file name with the correct extension
		$target = $this->getTargetEncodePath();
		$outputFile = 'transcoded.' . pathinfo( $target, PATHINFO_EXTENSION );

		$env = [
				'TMH_OUTPUT_FILE'      => $outputFile,
				'TMH_FFMPEG_PASSES'    => (string)$passes,
				'TMH_FFMPEG_PATH'      => $ffmpegLocation,
			] + $optsEnv;
		$this->logEnvironment( $env );

		// Execute the conversion
		$cmd = $cmd->outputFileToFile( $outputFile, $target )
			->includeStderr()
			->environment( $env );
		if ( $options->type == 'application/dash+xml' ) {
			$chunksDir = $this->getTargetEncodeChunksDir();
			if ( !mkdir( $chunksDir ) ) {
				throw new TranscodeError( 'Failed to create FS dir for chunked transcode output' );
			}
			$ext = $options->getChunkExtension();
			$cmd = $cmd->outputGlobToFile( 'init', $ext, $chunksDir );
			$cmd = $cmd->outputGlobToFile( 'chunk', $ext, $chunksDir );
		}
		return $cmd->memoryLimit( $backgroundMemoryLimit )
			->wallTimeLimit( $wallTimeLimit )
			->cpuTimeLimit( $cpuTimeLimit )
			->execute();
	}

	/**
	 * Utility helper for midi to an audio format conversion
	 * @param TranscodePreset $options
	 * @throws TranscodeError
	 * @return BoxedResult
	 */
	private function midiToAudioEncode( TranscodePreset $options ): BoxedResult {
		$cmd = $this->getCommand( 'miditoaudio' );
		$this->useScript( $cmd, 'midi-encode.sh' );
		// set up options
		$optsEnv = [];
		$optToEnv = [
			'audioQuality' => 'QUALITY',
			'audioBitrate' => 'BITRATE',
			'samplerate' => 'SAMPLERATE',
			'maxChannels' => 'CHANNELS'
		];
		foreach ( $optToEnv as $opt => $label ) {
			# Here we're passing the argument directly to the shell, so we want it escaped
			if ( $options->$opt ) {
				$optsEnv['TMH_OPT_' . $label] = Shell::escape( $options->$opt );
			}
		}
		if ( !$this->getFile()->addToShellboxCommand( $cmd, 'input.mid' )->isOK() ) {
			throw new TranscodeError( __METHOD__ .
				' source file is missing. Encoding failed.' );
		}
		$outputFile = 'output_audio.' . pathinfo( $this->getTargetEncodePath(), PATHINFO_EXTENSION );
		// Execute the conversion
		$backgroundMemoryLimit = $this->config->get( 'TranscodeBackgroundMemoryLimit' ) * 1024;
		$wallTimeLimit = (int)$this->config->get( 'TranscodeBackgroundTimeLimit' );
		$cpuTimeLimit = (int)$this->config->get( 'FFmpegThreads' ) * $wallTimeLimit;
		$cmd->outputFileToFile( $outputFile, $this->getTargetEncodePath() )
			->includeStderr()
			->environment( [
				'TMH_FLUIDSYNTH_PATH' => $this->config->get( 'TmhFluidsynthLocation' ),
				'TMH_FFMPEG_PATH'     => $this->config->get( 'FFmpegLocation' ),
				'TMH_SOUNDFONT_PATH'  => $this->config->get( 'TmhSoundfontLocation' ),
				'TMH_AUDIO_CODEC'     => $options->audioCodec,
				'TMH_OUTPUT_FILE'     => $outputFile,
			] + $optToEnv );
		return $cmd->memoryLimit( $backgroundMemoryLimit )
			->wallTimeLimit( $wallTimeLimit )
			->cpuTimeLimit( $cpuTimeLimit )
			->execute();
	}
}
