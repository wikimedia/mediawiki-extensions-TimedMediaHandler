<?php

namespace MediaWiki\TimedMediaHandler\Handlers\MIDIHandler;

use MediaWiki\FileRepo\File\File;
use MediaWiki\Status\Status;
use MediaWiki\TimedMediaHandler\Handlers\ID3Handler\ID3Handler;

/**
 * MIDI handler
 */
class MIDIHandler extends ID3Handler {

	/** @inheritDoc */
	public function getMetadataType( $file ) {
		return 'midi';
	}

	/**
	 * @param File $file
	 * @return string
	 */
	public function getWebType( $file ) {
		return 'audio/midi';
	}

	/** @inheritDoc */
	public function verifyUpload( $fileName ) {
		$metadata = $this->getID3( $fileName );

		$audioFormat = $metadata[ 'audio' ][ 'dataformat' ] ?? false;
		if ( $audioFormat === 'midi' ) {
			return Status::newGood();
		}
	}

	/** @inheritDoc */
	protected function getID3( $path ) {
		$id3 = parent::getID3( $path );

		// T446404: Workaround for decoding errors in the upstream james-heinrich/getid3
		$playtime = $id3['playtime_seconds'] ?? 0;
		if ( !is_finite( $playtime ) || $playtime < 0 || $playtime >= PHP_INT_MAX ) {
			unset( $id3['playtime_seconds'] );
			unset( $id3['bitrate'] );
		}

		return $id3;
	}

	/**
	 * @param File $file
	 * @return string[]|false
	 */
	public function getStreamTypes( $file ) {
		$streamTypes = [];
		$metadata = $file->getMetadataArray();

		$audioFormat = $metadata[ 'audio' ][ 'dataformat' ] ?? false;
		if ( $audioFormat === 'midi' ) {
			$streamTypes[] = 'MIDI';
		}

		return $streamTypes;
	}

	/** @inheritDoc */
	public function getShortDesc( $file ) {
		$streamTypes = $this->getStreamTypes( $file );
		if ( !$streamTypes ) {
			return parent::getShortDesc( $file );
		}
		return wfMessage( 'timedmedia-midi-short-audio' )
			->timeperiodParams( $this->getLength( $file ) )
			->escaped();
	}

	/** @inheritDoc */
	public function getLongDesc( $file ) {
		$streamTypes = $this->getStreamTypes( $file );
		if ( !$streamTypes ) {
			return parent::getLongDesc( $file );
		}
		return wfMessage( 'timedmedia-midi-long-audio' )
			->timeperiodParams( $this->getLength( $file ) )
			->bitrateParams( $this->getBitRate( $file ) )
			->sizeParams( $file->getSize() )
			->escaped();
	}

	/** @inheritDoc */
	public function getLength( $file ) {
		$length = parent::getLength( $file );
		// T446404: Workaround for decoding errors in the upstream james-heinrich/getid3
		return $length >= PHP_INT_MAX ? 0 : $length;
	}

	/** @inheritDoc */
	public function hasAudio( $file ) {
		$metadata = $file->getMetadataArray();
		return ( $metadata['audio'] ?? null ) !== null || ( $metadata['midi'] ?? null ) !== null;
	}

	/** @inheritDoc */
	public function getAudioChannels( $file ) {
		$metadata = $file->getMetadataArray();
		if ( isset( $metadata['midi']['raw']['tracks'] ) ) {
			return (int)$metadata['midi']['raw']['tracks'];
		}
		return parent::getAudioChannels( $file );
	}

}
