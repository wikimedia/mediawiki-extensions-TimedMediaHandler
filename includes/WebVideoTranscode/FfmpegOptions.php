<?php

namespace MediaWiki\TimedMediaHandler\WebVideoTranscode;

use MediaWiki\Config\Config;
use MediaWiki\FileRepo\File\File;
use MediaWiki\TimedMediaHandler\TimedMediaHandler;

/**
 * Builds the ffmpeg options for one transcode, as the environment
 * variables that scripts/ffmpeg-encode.sh reads.
 */
class FfmpegOptions {

	/**
	 * @param Config $config
	 * @param File $file Source file
	 * @param RemuxSources|null $remux Copy the streams from these sources, instead of encoding
	 * @param bool $manualOverride Ignore the soft limit on the output file size
	 */
	public function __construct(
		private readonly Config $config,
		private readonly File $file,
		private readonly ?RemuxSources $remux = null,
		private readonly bool $manualOverride = false,
	) {
	}

	/**
	 * @param string $transcodeKey
	 * @param TranscodePreset $options
	 * @return array<string,string|int> TMH_* environment variables, without
	 *   TMH_OPTS_SOURCE and the output and binary paths
	 * @throws TranscodeError
	 */
	public function getEnvironment( string $transcodeKey, TranscodePreset $options ): array {
		// Environment variables for shellbox
		$optsEnv = [];
		$sourceFile = $this->file;

		$interval = $options->segmentDuration ?? 10;
		$fps = 0;
		$extension = pathinfo( $transcodeKey, PATHINFO_EXTENSION ) ?: $transcodeKey;

		if ( $options->type === 'application/dash+xml' ) {
			$duration = (float)$sourceFile->getLength();
			$durationLimit = $this->config->get( 'TmhMaxDuration' );
			if ( $durationLimit && $duration > (int)$durationLimit ) {
				throw new TranscodeError(
					"duration $duration seconds over limit $durationLimit seconds"
				);
			}
		}

		// Build video options as an array
		$videoOpts = [];

		// Set up all the video-related options
		if ( $options->novideo ) {
			$videoOpts[] = '-vn';
		} else {
			if ( $options->framerate ) {
				// $options->framerate is a float
				$videoOpts[] = "-r {$options->framerate}";
				$fps = $options->framerate;
			} else {
				$maxFps = (int)min( $this->frameRate(), self::MAX_FPS );
				$videoOpts[] = " -fpsmax " . (string)$maxFps;
				$fps = $maxFps;
			}

			if ( $this->remux ) {
				$videoOpts[] = '-vcodec copy';
				$optsEnv['TMH_REMUX'] = 'yes';
				if ( count( $options->videoRenditions ) > 0 ) {
					$videoOpts = array_merge( $videoOpts,
						$this->ffmpegAddMPEGDASHOptions( $transcodeKey, $options, $this->remux ) );
				}
			} else {
				$optsEnv['TMH_REMUX'] = 'no';
				$optsEnv['TMH_OPT_VIDEOCODEC'] = $options->videoCodec;
				if ( count( $options->videoRenditions ) > 0 ) {
					$videoOpts = array_merge( $videoOpts,
						$this->ffmpegAddMPEGDASHOptions( $transcodeKey, $options ) );
				} else {
					switch ( $options->videoCodec ) {
						case 'vp9':
							$videoOpts = array_merge( $videoOpts, $this->ffmpegAddWebmVideoOptions( $options ) );
							if ( $options->speed ) {
								$optsEnv['TMH_OPT_SPEED'] = (int)$options->speed;
							}
							break;
						case 'h264':
							$videoOpts = array_merge( $videoOpts, $this->ffmpegAddH264VideoOptions( $options ) );
							break;
						case 'mpeg4':
							$videoOpts = array_merge( $videoOpts, $this->ffmpegAddMPEG4VideoOptions( $options ) );
							break;
						default:
							$videoOpts = array_merge( $videoOpts, $this->ffmpegAddGenericVideoOptions( $options ) );
					}
				}
			}

			// needed for 2-pass & streaming to override file type detection
			switch ( $extension ) {
				case 'webm':
				case 'mp3':
				case 'mp4':
				case 'mov':
					$videoOpts[] = "-f $extension";
					break;
				case 'ogg':
				case 'ogv':
				case 'oga':
					$videoOpts[] = '-f ogg';
					break;
				case 'mpd':
					$videoOpts[] = '-f dash';
					break;
				default:
					// assume defaults work
			}

			if ( $options->segmentDuration !== null ) {
				// If an explicit segment duration was given, force keyframes at
				// those exact locations to allow bitstream switching.
				$videoOpts[] = "-force_key_frames expr:gte(t,n_forced*$interval)";
			} else {
				$keyframeInterval = round( $fps * $interval );
				$videoOpts[] = '-g ' . $keyframeInterval;
			}

			$videoOpts = array_merge( $videoOpts, $this->ffmpegAddVideoBitrateOptions( $options ) );
			if ( !$this->remux ) {
				$videoOpts = array_merge( $videoOpts, $this->ffmpegAddVideoFilterOptions( $options ) );
				// Add size options:
				if ( count( $options->videoRenditions ) == 0 ) {
					$videoOpts = array_merge(
						$videoOpts,
						$this->ffmpegAddVideoSizeOptions( $options )
					);
				}
			}
		}

		// Work around https://trac.ffmpeg.org/ticket/6375 in ffmpeg 3.4/4.0
		// Sometimes caused transcode failures saying things like:
		// "1 frames left in the queue on closing"
		$videoOpts[] = '-max_muxing_queue_size 1024';

		$movflagsOpts = [];
		if ( WebVideoTranscode::isBaseMediaFormat( $extension ) ) {
			$movflagsOpts[] = '-movflags +faststart';
		}

		// implode all the options arrays in preparation for passing to the command
		$optsEnv['TMH_MOVFLAGS'] = implode( ' ', $movflagsOpts );
		$optsEnv['TMH_OPTS_VIDEO'] = implode( ' ', $videoOpts );

		// For MPEG-DASH we need to tell ffmpeg that the video renditions are an "adaptation set"
		// i.e. a group of different renditions of the same video.
		// This has to be in a separate environment variable because adaptation sets are separated
		// with spaces.
		if ( $options->type === "application/dash+xml" && count( $options->videoRenditions ) > 0 ) {
			$handler = $sourceFile->getHandler();
			if ( $handler instanceof TimedMediaHandler && $handler->hasAudio( $sourceFile ) ) {
				$optsEnv['TMH_ADAPTATION_SETS'] = 'id=0,streams=a id=1,streams=v';
			} else {
				$optsEnv['TMH_ADAPTATION_SETS'] = 'id=0,streams=v';
			}
		}

		// Audio options
		if ( $options->noaudio !== null ) {
			$optsEnv['TMH_OPT_NOAUDIO'] = 'yes';
		} else {
			$optsEnv['TMH_OPT_NOAUDIO'] = 'no';
			if ( $this->remux && !$this->needsDownmix( $options ) ) {
				$optsEnv['TMH_OPTS_AUDIO'] = '-acodec copy';
			} else {
				$optsEnv['TMH_OPTS_AUDIO'] = implode( ' ', $this->ffmpegAddAudioOptions( $options ) );
			}
		}

		return $optsEnv;
	}

	// Bitrates and keyframe distances are specified for this
	// common frame rate (30), and scaled accordingly to accomodate
	// higher frame rates.
	private const DEFAULT_FPS = 30;
	private const MAX_FPS = 60;
	private const MIN_FPS = 24;

	/**
	 * Scale a bitrate or frame count according to the frame rate
	 * of the file versus the default frame rate. This is not a
	 * straight linear multiplication; it's biased to reduce impact
	 * beyond 30 fps, to 1.5x base at 60 fps.
	 *
	 * @param TranscodePreset $options
	 * @param string|int|float $rate
	 * @return int
	 */
	private function scaleRate( TranscodePreset $options, $rate ): int {
		$fps = $this->effectiveFrameRate( $options );
		$base = $this->expandRate( $rate );

		$lofps = min( $fps, self::DEFAULT_FPS );
		$hifps = $fps - $lofps;
		$scaled = $base * $lofps / self::DEFAULT_FPS +
			0.5 * $base * $hifps / self::DEFAULT_FPS;
		return (int)$scaled;
	}

	/**
	 * Expand a bitrate that may have a k/m/g suffix
	 *
	 * @param string|int $rate
	 */
	private function expandRate( $rate ): int {
		return WebVideoTranscode::expandRate( $rate );
	}

	/**
	 * Grab the frame rate from the file, bounded by
	 * format-specific or generic limitations.
	 * Suitable for scaling linear parameters like the
	 * target bit rate.
	 *
	 * @param TranscodePreset $options
	 * @return float
	 */
	private function effectiveFrameRate( TranscodePreset $options ): float {
		if ( $options->framerate ) {
			// fixed framerate
			$fps = (float)$options->framerate;
		} else {
			// @todo getid3 gets this wrong on some WebM input files
			// consider reading from ffmpeg or ffprobe...
			// We cap it, but this can cause a 29.97fps file to use
			// the 60fps bitrate. Worst case it's a bloated file.
			$fps = $this->frameRate();
		}
		if ( $this->shouldFrameDouble( $options ) ) {
			$fps *= 2;
		}

		if ( $fps < self::MIN_FPS ) {
			return self::MIN_FPS;
		}
		if ( $options->fpsmax ) {
			$max = $this->fractionToFloat( $options->fpsmax );
		} else {
			$max = self::MAX_FPS;
		}
		return min( $fps, $max );
	}

	private function fractionToFloat( string $str ): float {
		$fraction = explode( '/', $str, 2 );
		if ( count( $fraction ) > 1 ) {
			return (float)$fraction[0] / (float)$fraction[1];
		}
		return (float)$str;
	}

	/**
	 * Return the actual frame rate of the file, or the default
	 * if can't retrieve it.
	 */
	private function frameRate(): float {
		$file = $this->file;
		$handler = $file->getHandler();
		if ( $handler instanceof TimedMediaHandler ) {
			$fps = $handler->getFrameRate( $file );
			if ( $fps ) {
				return $fps;
			}
		}
		return self::DEFAULT_FPS;
	}

	/**
	 * Adds ffmpeg shell options for h264
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	public function ffmpegAddH264VideoOptions( TranscodePreset $options ): array {
		// Set the codec:
		return [
			'-threads ' . (int)$this->config->get( 'FFmpegThreads' ),
			'-vcodec libx264',
			'-pix_fmt yuv420p',
			'-rc-lookahead 16',
		];
	}

	/**
	 * Adds ffmpeg shell options for mpeg4
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	public function ffmpegAddMPEG4VideoOptions( TranscodePreset $options ): array {
		return [
			'-vcodec mpeg4',
			// Force to 4:2:0 chroma subsampling.
			'-pix_fmt yuv420p',
		];
	}

	/**
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	private function ffmpegAddGenericVideoOptions( TranscodePreset $options ): array {
		return [
			'-vcodec ' . $options->videoCodec,
			// Force to 4:2:0 chroma subsampling.
			'-pix_fmt yuv420p',
		];
	}

	/**
	 * @param TranscodePreset $options
	 * @param ?int $renditionNumber Used if we're adding multiple video renditions
	 * @return string[]
	 */
	private function ffmpegAddVideoSizeOptions( TranscodePreset $options, ?int $renditionNumber = null ): array {
		$renditionIdentifier = $renditionNumber !== null ? ':v:' . $renditionNumber : '';
		$opts = [];
		$sizeString = $this->getAdjustedSizeString( $options );
		if ( $sizeString ) {
			$opts[] = "-s" . $renditionIdentifier . " " . $sizeString;
		}
		return $opts;
	}

	/**
	 * Get the requested size string, but if it's greater than the size of the existing video return the existing size
	 *
	 * @param TranscodePreset $options
	 * @return string
	 */
	private function getAdjustedSizeString( TranscodePreset $options ): string {
		$file = $this->file;
		if ( $options->maxSize ) {
			// Get size transform (if maxSize is > file, file size is used):
			[ $width, $height ] = WebVideoTranscode::getMaxSizeTransform( $file, $options->maxSize );
			return "{$width}x{$height}";
		} else {
			return $file->getWidth() . 'x' . $file->getHeight();
		}
	}

	/**
	 * @param TranscodePreset $options
	 * @param int|null $renditionNumber
	 * @param int|null $segmentDuration
	 * @return string[]
	 * @throws TranscodeError
	 */
	private function ffmpegAddVideoBitrateOptions(
		TranscodePreset $options,
		?int $renditionNumber = null,
		?int $segmentDuration = null
	): array {
		$renditionIdentifier = $renditionNumber !== null ? ':' . $renditionNumber : '';
		if ( $options->videoBitrate === null ) {
			return [];
		}
		$videoOpts = [];
		$base = $this->expandRate( $options->videoBitrate );
		$bitrate = $this->scaleRate( $options, $base );
		$videoOpts[] = "-b:v" . $renditionIdentifier . " $bitrate";

		// DASH renditions are split into chunks, so the per-file size limits do not
		// apply. Their length is capped by TmhMaxDuration instead.
		if ( $renditionNumber === null ) {
			// Estimate the output file size in KiB and bail out early
			// if it's potentially very large. Could be a denial of
			// service, or just a large file that probably is poorly
			// compressed.
			$duration = (float)$this->file->getLength();
			$estimatedSize = round( ( $bitrate / 8 ) * $duration / 1024 );
			$backgroundSizeLimit = $this->config->get( 'TranscodeBackgroundSizeLimit' );
			if ( $backgroundSizeLimit > 0 && $estimatedSize > $backgroundSizeLimit ) {
				// This hard limit cannot be overridden by admins, except by raising the limit in config.
				throw new TranscodeError(
				"estimated file size $estimatedSize KiB over hard limit $backgroundSizeLimit KiB"
				);
			}

			$transcodeSoftSizeLimit = $this->config->get( 'TranscodeSoftSizeLimit' );
			if ( $transcodeSoftSizeLimit > 0 && $estimatedSize > $transcodeSoftSizeLimit ) {
				// This soft limit can be overridden when a transcode is reset by hand via the web UI
				// or API, or requeueTranscodes.php with --manual-override option.
				if ( !$this->manualOverride ) {
					throw new TranscodeError(
						"estimated file size $estimatedSize KiB over soft limit $transcodeSoftSizeLimit KiB"
					);
				}
			}
		}

		if ( $options->minrate ) {
			$minrate = $this->scaleRate( $options, $options->minrate );
			$videoOpts[] = "-minrate:v" . $renditionIdentifier . " $minrate";
		}
		if ( $options->maxrate ) {
			$maxrate = $this->scaleRate( $options, $options->maxrate );
			$videoOpts[] = "-maxrate:v" . $renditionIdentifier . " $maxrate";
			$bufsize = $this->getBufsize( $options, $segmentDuration ?? $options->segmentDuration );
			if ( $bufsize ) {
				$videoOpts[] = "-bufsize:v" . $renditionIdentifier . " $bufsize";
			}
		}
		return $videoOpts;
	}

	/**
	 * Get value for 'bufsize' ffmpeg param
	 *
	 * @param TranscodePreset $options
	 * @param int|null $segmentDuration
	 * @return int
	 */
	private function getBufsize( TranscodePreset $options, ?int $segmentDuration = null ): int {
		$bufsize = 0;
		if ( $options->maxrate ) {
			$maxrate = $this->scaleRate( $options, $options->maxrate );
			if ( $segmentDuration ) {
				$bufsize = $maxrate * $segmentDuration;
			}
		}
		return $bufsize;
	}

	/**
	 * Adds ffmpeg shell options for webm
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	private function ffmpegAddWebmVideoOptions( TranscodePreset $options ): array {
		$opts = [
			'-threads ' . (int)$this->config->get( 'FFmpegThreads' ),
		];
		if ( $this->config->get( 'FFmpegVP9RowMT' ) && $options->videoCodec === 'vp9' ) {
			// Macroblock row multithreading allows using more CPU cores
			// for VP9 encoding. This is not yet the default, and the option
			// will fail on a version of ffmpeg that is too old or is built
			// against a libvpx that is too old, so we have to enable it
			// conditionally for now.
			//
			// Requires libvpx 1.7 and ffmpeg 3.3.
			$opts[] = '-row-mt 1';
		}

		// Force to 4:2:0 chroma subsampling. Others are supported in Theora
		// and in VP9 profile 1, but Chrome and Edge don't grok them.
		$opts[] = '-pix_fmt yuv420p';

		// libvpx-specific constant quality or constrained quality
		// Also an integer.
		if ( $options->crf ) {
			$opts[] = "-crf " . (int)$options->crf;
		}

		// Set the codec:
		$opts[] = '-vcodec libvpx-vp9';
		if ( $options->tileColumns ) {
			$opts[] = '-tile-columns ' . (int)$options->tileColumns;
		}

		$opts[] = '-quality good';
		return $opts;
	}

	/**
	 * Adds ffmpeg shell options for mpeg-dash
	 *
	 * NOTE: chunks are all in webm format
	 *
	 * @param string $transcodeKey
	 * @param TranscodePreset $options
	 * @param RemuxSources|null $remux Copy the streams from these sources, instead of encoding
	 * @return array
	 */
	private function ffmpegAddMPEGDASHOptions(
		string $transcodeKey,
		TranscodePreset $options,
		?RemuxSources $remux = null
	): array {
		if ( $remux ) {
			// No need for libvpx options when copying
			$opts = [];
		} else {
			$opts = $this->ffmpegAddWebmVideoOptions( $options );
		}

		$opts[] = '-use_template 1';
		$opts[] = '-use_timeline 1';
		// make sure the first frame is at time zero
		$opts[] = '-ss 0';
		$opts[] = '-avoid_negative_ts make_zero';
		// don't copy metadata
		$opts[] = '-map_metadata -1';

		// Keep in sync with WebVideoTranscode::getDashChunkNames()
		$key = preg_replace( '/\.mpd$/', '', $transcodeKey );
		$ext = $options->getChunkExtension();
		$opts[] = "-init_seg_name init-\$RepresentationID\$.$key.$ext";
		$opts[] = "-media_seg_name chunk-\$RepresentationID\$-\$Number%05d\$.$key.$ext";
		if ( $options->hlsPlaylist ) {
			// HLS can't carry WebM. The HLS playlists are written by writeHlsPlaylists().
			$opts[] = '-dash_segment_type mp4';
		}

		if ( $options->segmentDuration ) {
			$opts[] = '-seg_duration ' . (int)$options->segmentDuration;
		}
		// Remuxed mpeg-dash sources carry the audio in their own input, if any
		$audioInput = $remux ? $remux->audioInput : 0;
		if ( $options->noaudio === null && $audioInput !== null ) {
			$opts[] = "-map $audioInput:a?";
		}

		if ( $remux ) {
			// Force the aspect ratio to avoid a DAR mismatch error in the muxer
			$opts[] = "-aspect " . $this->file->getWidth() . ':' . $this->file->getHeight();
		}

		$renditionNumber = 0;
		// create a separate array for the renditions opts, because they should come after all the '-map' opts
		$renditionsOpts = [];
		$renditions = WebVideoTranscode::getRenditions( $options, $this->file );
		foreach ( $renditions as $videoRendition ) {
			if ( $remux ) {
				// Get the nth video rendition from the nth input file
				$opts[] = "-map $renditionNumber:v";
			} else {
				$opts[] = '-map 0:v';

				$renditionsOpts = array_merge(
					$renditionsOpts,
					$this->ffmpegAddVideoSizeOptions( $videoRendition, $renditionNumber )
				);
				$renditionsOpts = array_merge(
					$renditionsOpts,
					$this->ffmpegAddVideoBitrateOptions(
						$videoRendition, $renditionNumber, $options->segmentDuration
					)
				);
				if ( $videoRendition->speed ) {
					$renditionsOpts[] = "-speed:v:" . $renditionNumber . " " . (int)$videoRendition->speed;
				}
				if ( $videoRendition->crf ) {
					$renditionsOpts[] = "-crf:v:" . $renditionNumber . " " . (int)$videoRendition->crf;
				}
				if ( $options->videoCodec === 'vp9' ) {
					if ( $videoRendition->tileColumns ) {
						$renditionsOpts[] = "-tile-columns:v:" . $renditionNumber . " " .
							(int)$videoRendition->tileColumns;
					}
				} else {
					if ( $videoRendition->slices ) {
						$renditionsOpts[] = "-slices:v:" . $renditionNumber . " " . (int)$videoRendition->slices;
					}
				}
			}
			$renditionNumber++;
		}

		return array_merge( $opts, $renditionsOpts );
	}

	private function isInterlaced(): bool {
		$handler = $this->file->getHandler();
		return $handler instanceof TimedMediaHandler && $handler->isInterlaced( $this->file );
	}

	/**
	 * Whether to produce one frame per field when deinterlacing.
	 * This will double the output frame rate.
	 */

	/**
	 * @param TranscodePreset $options
	 * @return bool
	 */
	private function shouldFrameDouble( TranscodePreset $options ): bool {
		if ( $this->isInterlaced() ) {
			if ( $options->framerate ) {
				// Fixed framerate, don't mess with it.
				return false;
			}
			if ( $options->fpsmax && $this->fractionToFloat( $options->fpsmax ) < 60 ) {
				return false;
			}
			return true;
		}
		return false;
	}

	/**
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	private function ffmpegAddVideoFilterOptions( TranscodePreset $options ): array {
		$filters = [];
		if ( $this->isInterlaced() ) {
			if ( $this->shouldFrameDouble( $options ) ) {
				// Send one frame per field for full motion smoothness.
				$filters[] = 'yadif=1';
			} else {
				// Send one frame per field
				$filters[] = 'yadif=0';
			}
		}
		if ( count( $options->videoRenditions ) > 0 ) {
			// missing sample aspect ratio causes dash muxer to fail (T449973)
			// sar keeps a known sample aspect ratio and sets an unknown one to 1:1
			// increase max from its default of 100, which would round ratios like 427:426 to 1:1
			$filters[] = 'setsar=sar:max=1000000';
		}
		return $filters ? [ '-vf ' . implode( ',', $filters ) ] : [];
	}

	/**
	 * @param TranscodePreset $options
	 * @return bool True if the audio has more channels than the preset allows, or an unknown number
	 */
	private function needsDownmix( TranscodePreset $options ): bool {
		if ( !$options->maxChannels ) {
			return false;
		}
		$channels = $this->remux?->audioChannels ?? $this->sourceAudioChannels();
		return $channels === 0 || $channels > (int)$options->maxChannels;
	}

	private function sourceAudioChannels(): int {
		$handler = $this->file->getHandler();
		return $handler instanceof TimedMediaHandler ? $handler->getAudioChannels( $this->file ) : 0;
	}

	/**
	 * @param TranscodePreset $options
	 * @return string[]
	 */
	private function ffmpegAddAudioOptions( TranscodePreset $options ): array {
		$opts = [];
		if ( $options->audioQuality ) {
			$opts[] = '-aq ' . (int)$options->audioQuality;
		}
		if ( $options->audioBitrate ) {
			$opts[] = '-ab ' . $this->expandRate( $options->audioBitrate );
		}
		if ( $options->samplerate ) {
			$opts[] = '-ar ' . (int)$options->samplerate;
		}
		if ( $this->needsDownmix( $options ) ) {
			$opts[] = '-ac ' . (int)$options->maxChannels;
		}

		if ( $options->audioCodec ) {
			$encoders = [
				'vorbis'	=> 'libvorbis',
				'opus'		=> 'libopus',
				'mp3'		=> 'libmp3lame',
			];
			$codec = $encoders[$options->audioCodec] ?? $options->audioCodec;
			$opts[] = "-acodec $codec";
			if ( $codec === 'aac' ) {
				// the aac encoder is currently "experimental" in libav 9? :P
				$opts[] = '-strict experimental';
			}
		} else {
			// if no audio codec set use vorbis :
			$opts[] = '-acodec libvorbis';
		}
		return $opts;
	}
}
