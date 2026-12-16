<?php

namespace MediaWiki\TimedMediaHandler\Tests\Unit\WebVideoTranscode;

use MediaWiki\Config\Config;
use MediaWiki\FileRepo\File\File;
use MediaWiki\TimedMediaHandler\TimedMediaHandler;
use MediaWiki\TimedMediaHandler\WebVideoTranscode\FfmpegOptions;
use MediaWiki\TimedMediaHandler\WebVideoTranscode\RemuxSources;
use MediaWiki\TimedMediaHandler\WebVideoTranscode\TranscodePreset;
use PHPUnit\Framework\TestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\TimedMediaHandler\WebVideoTranscode\FfmpegOptions
 */
class FfmpegOptionsTest extends TestCase {

	/**
	 * @param int $sourceWidth
	 * @param int $sourceHeight
	 * @param RemuxSources|null $remux
	 * @param TimedMediaHandler|false $handler
	 * @return TestingAccessWrapper
	 */
	private function createOptions(
		int $sourceWidth,
		int $sourceHeight,
		?RemuxSources $remux = null,
		$handler = false
	): TestingAccessWrapper {
		$mockFile = $this->createMock( File::class );
		$mockFile->method( 'getWidth' )
			->willReturn( $sourceWidth );
		$mockFile->method( 'getHeight' )
			->willReturn( $sourceHeight );
		$mockFile->method( 'getHandler' )
			->willReturn( $handler );
		$mockFile->method( 'getLength' )
			->willReturn( 256 );
		$mockFile->method( 'getName' )
			->willReturn( 'Some_file_name' );

		$config = $this->createMock( Config::class );
		$config->method( 'get' )
			->willReturn( 0 );
		return TestingAccessWrapper::newFromObject( new FfmpegOptions( $config, $mockFile, $remux ) );
	}

	private function getBasicOpts( $transcodePreset, $numberOfRenditions ): array {
		$basic = [ '-threads 0', '-pix_fmt yuv420p',
			$transcodePreset->videoCodec == 'vp9' ? '-vcodec libvpx-vp9' : '-vcodec libvpx',
			'-quality good', '-use_template 1', '-use_timeline 1',
			'-ss 0', '-avoid_negative_ts make_zero', '-map_metadata -1',
			'-init_seg_name init-$RepresentationID$.7x2160p.vp9.webm',
			'-media_seg_name chunk-$RepresentationID$-$Number%05d$.7x2160p.vp9.webm'
		];
		if ( $transcodePreset->segmentDuration ) {
			$basic[] = '-seg_duration ' . (int)$transcodePreset->segmentDuration;
		}
		$basic[] = '-map 0:a?';
		for ( $i = 0; $i < $numberOfRenditions; $i++ ) {
			$basic[] = '-map 0:v';
		}
		return $basic;
	}

	public function testFfmpegAddMPEGDASHOptions_allSizesLargerThanOriginal() {
		$ffmpeg = $this->createOptions( 100, 100 );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'twopass' => false,
			'segmentDuration' => '4',
			'videoRenditions' => [
				[
					'maxSize' => '213x120',
					'videoBitrate' => '95k',
					'maxrate' => '137k',
					'crf' => '37',
					'speed' => '3',
				],
				[
					'maxSize' => '320x180',
					'videoBitrate' => '189k',
					'maxrate' => '274k',
					'crf' => '37',
					'speed' => '3',
				],
			]
		] );
		$this->assertEquals(
			array_merge( $this->getBasicOpts( $transcodePreset, 1 ), [
				// if all sizes are larger than the original just do a rendition at the original size
				'-s:v:0 100x100',
				// we still need codec parameters
				'-b:v:0 95000',
				'-maxrate:v:0 137000',
				'-bufsize:v:0 548000',
				'-speed:v:0 3',
				'-crf:v:0 37',
			] ),
			$ffmpeg->ffmpegAddMPEGDASHOptions( '7x2160p.vp9.mpd', $transcodePreset )
		);
	}

	public function testFfmpegAddMPEGDASHOptions() {
		$ffmpeg = $this->createOptions( 3840, 2160 );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'twopass' => false,
			'audioCodec' => 'opus',
			'audioBitrate' => '96k',
			'segmentDuration' => '4',
			'videoRenditions' => [
				[
					'maxSize' => '213x120',
					'videoBitrate' => '95k',
					'maxrate' => '137k',
					'crf' => '37',
					'speed' => '3',
				],
				[
					'maxSize' => '320x180',
					'videoBitrate' => '189k',
					'maxrate' => '274k',
					'crf' => '37',
					'speed' => '3',
				],
				[
					'maxSize' => '426x240',
					'videoBitrate' => '308k',
					'maxrate' => '447k',
					'crf' => '37',
					'speed' => '3',
					'tileColumns' => '2',
				],
			]
		] );
		$this->assertEquals(
			array_merge( $this->getBasicOpts( $transcodePreset, 3 ), [
				// note that for the size param we round odd numbers up to the nearest even number
				'-s:v:0 214x120',
				'-b:v:0 95000',
				'-maxrate:v:0 137000',
				'-bufsize:v:0 548000',
				'-speed:v:0 3',
				'-crf:v:0 37',
				'-s:v:1 320x180',
				'-b:v:1 189000',
				'-maxrate:v:1 274000',
				'-bufsize:v:1 1096000',
				'-speed:v:1 3',
				'-crf:v:1 37',
				'-s:v:2 426x240',
				'-b:v:2 308000',
				'-maxrate:v:2 447000',
				'-bufsize:v:2 1788000',
				'-speed:v:2 3',
				'-crf:v:2 37',
				'-tile-columns:v:2 2',
			] ),
			$ffmpeg->ffmpegAddMPEGDASHOptions( '7x2160p.vp9.mpd', $transcodePreset )
		);
	}

	public function testFfmpegAddMPEGDASHOptions_sizeLimit() {
		$ffmpeg = $this->createOptions( 320, 180 );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'twopass' => false,
			'audioCodec' => 'opus',
			'audioBitrate' => '96k',
			'segmentDuration' => '4',
			'videoRenditions' => [
				[
					'maxSize' => '213x120',
					'videoBitrate' => '95k',
					'maxrate' => '137k',
					'crf' => '37',
					'speed' => '3',
				],
				// This is larger than the original filesize, so will be ignored
				[
					'maxSize' => '426x240',
					'videoBitrate' => '308k',
					'maxrate' => '447k',
					'crf' => '37',
					'speed' => '3',
				],
			]
		] );
		$this->assertEquals(
			array_merge( $this->getBasicOpts( $transcodePreset, 1 ), [
				// note that for the size param we round odd numbers up to the nearest even number
				'-s:v:0 214x120',
				'-b:v:0 95000',
				'-maxrate:v:0 137000',
				'-bufsize:v:0 548000',
				'-speed:v:0 3',
				'-crf:v:0 37',
			] ),
			$ffmpeg->ffmpegAddMPEGDASHOptions( '7x2160p.vp9.mpd', $transcodePreset )
		);
	}

	public function testFfmpegAddMPEGDASHOptions_adjustAspect() {
		$ffmpeg = $this->createOptions( 320, 320 );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'twopass' => false,
			'audioCodec' => 'opus',
			'audioBitrate' => '96k',
			'segmentDuration' => '4',
			'videoRenditions' => [
				[
					'maxSize' => '213x120',
					'videoBitrate' => '95k',
					'maxrate' => '137k',
					'crf' => '37',
					'speed' => '3',
				],
			]
		] );
		$this->assertEquals(
			array_merge( $this->getBasicOpts( $transcodePreset, 1 ), [
				'-s:v:0 120x120',
				'-b:v:0 95000',
				'-maxrate:v:0 137000',
				'-bufsize:v:0 548000',
				'-speed:v:0 3',
				'-crf:v:0 37',
			] ),
			$ffmpeg->ffmpegAddMPEGDASHOptions( '7x2160p.vp9.mpd', $transcodePreset )
		);
	}

	public function testFfmpegAddMPEGDashOptions_remux() {
		$remux = new RemuxSources( [ 'v0', 'v1', 'v2' ] );
		$ffmpeg = $this->createOptions( 1906, 1046, $remux );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'twopass' => false,
			'audioCodec' => 'opus',
			'audioBitrate' => '96k',
			'segmentDuration' => '4',
			'videoRenditions' => [
				[
					'maxSize' => '213x120',
					'videoBitrate' => '95k',
					'maxrate' => '137k',
					'crf' => '37',
					'speed' => '3',
				],
				[
					'maxSize' => '320x180',
					'videoBitrate' => '189k',
					'maxrate' => '274k',
					'crf' => '37',
					'speed' => '3',
				],
				[
					'maxSize' => '426x240',
					'videoBitrate' => '308k',
					'maxrate' => '447k',
					'crf' => '37',
					'speed' => '3',
					'tileColumns' => '2',
				],
			]
		] );
		$this->assertEquals(
			[
				'-use_template 1',
				'-use_timeline 1',
				'-ss 0',
				'-avoid_negative_ts make_zero',
				'-map_metadata -1',
				'-init_seg_name init-$RepresentationID$.7x2160p.vp9.webm',
				'-media_seg_name chunk-$RepresentationID$-$Number%05d$.7x2160p.vp9.webm',
				'-seg_duration 4',
				'-map 0:a?',
				'-aspect 1906:1046',
				'-map 0:v',
				'-map 1:v',
				'-map 2:v',
			],
			$ffmpeg->ffmpegAddMPEGDASHOptions( '7x2160p.vp9.mpd', $transcodePreset, $remux )
		);
	}

	public function testFfmpegAddMPEGDashOptions_hlsPlaylist() {
		$remux = new RemuxSources( [ 'v0' ] );
		$ffmpeg = $this->createOptions( 426, 240, $remux );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'segmentDuration' => '4',
			'hlsPlaylist' => 'true',
			'videoRenditions' => [
				[ 'maxSize' => '426x240' ],
			]
		] );
		$this->assertEquals(
			[
				'-use_template 1',
				'-use_timeline 1',
				'-ss 0',
				'-avoid_negative_ts make_zero',
				'-map_metadata -1',
				'-init_seg_name init-$RepresentationID$.3x1080p.vp9.fmp4.mp4',
				'-media_seg_name chunk-$RepresentationID$-$Number%05d$.3x1080p.vp9.fmp4.mp4',
				'-dash_segment_type mp4',
				'-seg_duration 4',
				'-map 0:a?',
				'-aspect 426:240',
				'-map 0:v',
			],
			$ffmpeg->ffmpegAddMPEGDASHOptions( '3x1080p.vp9.fmp4.mpd', $transcodePreset, $remux )
		);
	}

	public function testFfmpegAddMPEGDashOptions_remuxFromDash() {
		// Tracks joined from mpeg-dash chunks: video first, then audio
		$remux = new RemuxSources( [ 'v0', 'v1', 'a' ], 2 );
		$ffmpeg = $this->createOptions( 1280, 720, $remux );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'segmentDuration' => '4',
			'hlsPlaylist' => 'true',
			'videoRenditions' => [
				[ 'maxSize' => '426x240' ],
				[ 'maxSize' => '854x480' ],
			]
		] );
		$this->assertEquals(
			[
				'-use_template 1',
				'-use_timeline 1',
				'-ss 0',
				'-avoid_negative_ts make_zero',
				'-map_metadata -1',
				'-init_seg_name init-$RepresentationID$.3x1080p.vp9.fmp4.mp4',
				'-media_seg_name chunk-$RepresentationID$-$Number%05d$.3x1080p.vp9.fmp4.mp4',
				'-dash_segment_type mp4',
				'-seg_duration 4',
				'-map 2:a?',
				'-aspect 1280:720',
				'-map 0:v',
				'-map 1:v',
			],
			$ffmpeg->ffmpegAddMPEGDASHOptions( '3x1080p.vp9.fmp4.mpd', $transcodePreset, $remux )
		);
	}

	public function testFfmpegAddMPEGDashOptions_remuxFromDashWithoutAudio() {
		$remux = new RemuxSources( [ [ 'v0' ] ], null );
		$ffmpeg = $this->createOptions( 426, 240, $remux );
		$transcodePreset = new TranscodePreset( [
			'type' => 'application/dash+xml',
			'videoCodec' => 'vp9',
			'segmentDuration' => '4',
			'hlsPlaylist' => 'true',
			'videoRenditions' => [
				[ 'maxSize' => '426x240' ],
			]
		] );
		$this->assertNotContains(
			'-map 0:a?',
			$ffmpeg->ffmpegAddMPEGDASHOptions( '3x1080p.vp9.fmp4.mpd', $transcodePreset, $remux )
		);
	}

	public static function provideMaxChannels() {
		return [
			'no channel limit' => [ null, 6, '-acodec libopus' ],
			'5.1 source' => [ '2', 6, '-ac 2 -acodec libopus' ],
			'stereo source' => [ '2', 2, '-acodec libopus' ],
			'mono source' => [ '2', 1, '-acodec libopus' ],
			'unknown channels' => [ '2', 0, '-ac 2 -acodec libopus' ],
		];
	}

	/**
	 * @dataProvider provideMaxChannels
	 */
	public function testMaxChannels( ?string $maxChannels, int $fileChannels, string $expected ) {
		$handler = $this->createMock( TimedMediaHandler::class );
		$handler->method( 'getAudioChannels' )
			->willReturn( $fileChannels );
		$ffmpeg = $this->createOptions( 426, 240, null, $handler );
		$transcodePreset = new TranscodePreset( [
			'audioCodec' => 'opus',
			'maxChannels' => $maxChannels,
		] );
		$this->assertSame( $expected, implode( ' ', $ffmpeg->ffmpegAddAudioOptions( $transcodePreset ) ) );
	}

	public static function provideNeedsDownmixForRemux() {
		return [
			'stereo MPEG-DASH source' => [ 2, 6, false ],
			'5.1 MPEG-DASH source' => [ 6, 6, true ],
			'5.1 WebM transcode source' => [ null, 6, true ],
			'stereo WebM transcode source' => [ null, 2, false ],
			'mono WebM transcode source' => [ null, 1, false ],
			'WebM transcode source with unknown channels' => [ null, 0, true ],
		];
	}

	/**
	 * @dataProvider provideNeedsDownmixForRemux
	 */
	public function testNeedsDownmixForRemux( ?int $remuxChannels, int $fileChannels, bool $expected ) {
		$handler = $this->createMock( TimedMediaHandler::class );
		$handler->method( 'getAudioChannels' )
			->willReturn( $fileChannels );
		$ffmpeg = $this->createOptions( 426, 240, new RemuxSources( [ 'v0' ], 0, $remuxChannels ), $handler );
		$transcodePreset = new TranscodePreset( [
			'audioCodec' => 'opus',
			'maxChannels' => '2',
		] );
		$this->assertSame( $expected, $ffmpeg->needsDownmix( $transcodePreset ) );
	}
}
