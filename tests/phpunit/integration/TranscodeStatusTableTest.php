<?php

namespace MediaWiki\TimedMediaHandler\Test\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\FileRepo\File\File;
use MediaWiki\TimedMediaHandler\TranscodeStatusTable;
use MediaWiki\TimedMediaHandler\WebVideoTranscode\WebVideoTranscode;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\TimedMediaHandler\TranscodeStatusTable
 * @group Database
 */
class TranscodeStatusTableTest extends MediaWikiIntegrationTestCase {

	protected function tearDown(): void {
		WebVideoTranscode::clearTranscodeCache();
		parent::tearDown();
	}

	public function testDownloadLinks() {
		$file = $this->createMock( File::class );
		$file->method( 'getName' )->willReturn( 'Foo.webm' );
		$file->method( 'getTranscodedUrl' )->willReturnCallback(
			static fn ( $name ) => "https://upload.test/transcoded/Foo.webm/$name"
		);

		$state = [
			'state' => WebVideoTranscode::STATE_SUCCESS,
			'final_bitrate' => 1000,
			'touched' => '20260101000000',
			'time_startwork' => '20260101000000',
			'time_success' => '20260101000100',
		];
		WebVideoTranscode::$transcodeState['Foo.webm'] = [
			'240p.vp9.webm' => $state,
			'3x1080p.vp9.mpd' => $state,
		];

		$context = new RequestContext();
		$context->setUser( $this->getTestUser()->getUser() );
		$table = new TranscodeStatusTable( $context, $this->getServiceContainer()->getLinkRenderer() );
		$html = $table->getTranscodesTable( $file );

		$this->assertStringContainsString(
			'href="https://upload.test/transcoded/Foo.webm/Foo.webm.240p.vp9.webm?download"',
			$html
		);
		$this->assertStringNotContainsString( 'href=""', $html );
		// DASH manifests are not downloadable
		$this->assertStringNotContainsString( '.mpd?download', $html );
	}
}
