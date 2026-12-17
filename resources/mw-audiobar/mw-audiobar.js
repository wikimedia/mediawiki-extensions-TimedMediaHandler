'use strict';

const { MediaElement } = require( 'ext.tmh.player' );
const codexIcons = require( './icons.json' );

const SEEK_SECONDS = 10;
const ARROW_KEY_SECONDS = 5;
const RATES = [ 0.5, 0.7, 1, 1.2, 1.5, 1.7, 2 ];

// Codex has no seek icons
const SEEK_LABEL = `<text x="10" y="13.2" font-size="6.5" font-weight="bold" text-anchor="middle">${ SEEK_SECONDS }</text>`;
const ICONS = {
	// Playback controls are not mirrored in RTL
	previous: codexIcons.cdxIconMoveFirst.ltr,
	next: codexIcons.cdxIconMoveLast.ltr,
	play: codexIcons.cdxIconPlay,
	pause: codexIcons.cdxIconPause,
	close: codexIcons.cdxIconClose,
	subtitles: codexIcons.cdxIconSubtitle,
	back: '<path d="M5.5 16A7.5 7.5 0 1 0 4 5.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M2.3 2v6h6z"/>' + SEEK_LABEL,
	forward: '<path d="M14.5 16A7.5 7.5 0 1 1 16 5.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M17.7 2v6h-6z"/>' + SEEK_LABEL
};

/**
 * Bar at the bottom of the page that plays the audio files of the page.
 * It plays the original <audio> elements, which stay detached from the document.
 */
class AudioBar {
	constructor() {
		/**
		 * The media element that is loaded in the bar, if it is open
		 *
		 * @type {MediaElement|null}
		 */
		this.current = null;
		/**
		 * The <track> that is shown, if the file has a suitable one
		 *
		 * @type {HTMLTrackElement|null}
		 */
		this.trackElement = null;
		this.captionsEnabled = true;
		// The bar plays detached elements, so this is other media, such as a video or MediaViewer
		this.onOtherMediaPlay = () => this.close();

		this.$captions = $( '<div>' ).addClass( 'mw-tmh-audiobar-captions' );
		this.$progress = $( '<input>' )
			.addClass( 'mw-tmh-audiobar-progress' )
			.attr( {
				type: 'range',
				min: 0,
				step: 'any',
				'aria-label': mw.msg( 'timedmedia-audiobar-position' )
			} )
			.on( 'input', () => {
				this.current.element.currentTime = this.$progress.val();
			} )
			.on( 'keydown', ( event ) => this.onProgressKeydown( event ) );
		this.$title = $( '<a>' )
			.addClass( 'mw-tmh-audiobar-title' )
			// Navigation here would stop the audio
			.attr( { id: 'mw-tmh-audiobar-title', target: '_blank', rel: 'noopener' } );
		this.$position = this.createTime();
		this.$duration = this.createTime();

		this.$previous = this.createButton( 'previous', mw.msg( 'timedmedia-audiobar-previous' ), () => this.open( this.previous ) );
		this.$play = this.createButton( 'play', mw.msg( 'timedmedia-play-audio' ), () => this.togglePlay() )
			.removeClass( 'cdx-button--weight-quiet' )
			.addClass( 'cdx-button--weight-primary cdx-button--action-progressive cdx-button--size-large' )
			// Gets the focus on open, so screen readers also read the file name
			.attr( 'aria-describedby', 'mw-tmh-audiobar-title' );
		this.$next = this.createButton( 'next', mw.msg( 'timedmedia-audiobar-next' ), () => this.open( this.next ) );
		this.$rate = $( '<select>' )
			.addClass( 'mw-tmh-audiobar-rate cdx-button cdx-button--weight-quiet' )
			.attr( {
				title: mw.msg( 'timedmedia-audiobar-rate' ),
				'aria-label': mw.msg( 'timedmedia-audiobar-rate' )
			} )
			.append( RATES.map( ( rate ) => $( '<option>' )
				.val( rate )
				.text( mw.msg( 'videojs-rate-change', mw.language.convertNumber( rate ) ) )
			) )
			.val( 1 )
			.on( 'change', () => this.applyRate() );
		this.$subtitles = this.createButton( 'subtitles', mw.msg( 'timedmedia-audiobar-subtitles' ), () => {
			this.captionsEnabled = !this.captionsEnabled;
			this.updateCaptionsVisibility();
		} )
			.removeClass( 'cdx-button cdx-button--weight-quiet cdx-button--icon-only' )
			.addClass( 'cdx-toggle-button cdx-toggle-button--quiet cdx-toggle-button--icon-only' );

		const seekSeconds = mw.language.convertNumber( SEEK_SECONDS );
		this.$element = $( '<div>' )
			.addClass( 'mw-tmh-audiobar' )
			.attr( {
				role: 'region',
				'aria-label': mw.msg( 'timedmedia-audiobar-label' )
			} )
			.append(
				this.$captions,
				this.$progress,
				// Announce the new file after Previous or Next
				$( '<div>' ).addClass( 'mw-tmh-audiobar-info' ).attr( 'aria-live', 'polite' ).append(
					$( '<div>' ).addClass( 'mw-tmh-audiobar-type' ).text( mw.msg( 'timedmedia-audiobar-type' ) ),
					this.$title
				),
				$( '<div>' ).addClass( 'mw-tmh-audiobar-controls' ).append(
					this.$previous,
					this.createButton( 'back', mw.msg( 'videojs-a11y-seek-backward', seekSeconds ), () => this.seekBy( -SEEK_SECONDS ) ),
					this.$play,
					this.createButton( 'forward', mw.msg( 'videojs-a11y-seek-forward', seekSeconds ), () => this.seekBy( SEEK_SECONDS ) ),
					this.$next,
					$( '<div>' ).addClass( 'mw-tmh-audiobar-extra' ).append( this.$rate, this.$subtitles )
				),
				$( '<div>' ).addClass( 'mw-tmh-audiobar-time' ).append(
					this.$position,
					$( '<span>' ).attr( 'aria-hidden', true ).text( ' / ' ),
					this.$duration
				),
				this.createButton( 'close', mw.msg( 'timedmedia-dialog-close' ), () => this.close() )
					.addClass( 'mw-tmh-audiobar-close' )
			);
	}

	/**
	 * @param {string} icon Key of ICONS
	 * @param {string} label
	 * @param {Function} onClick
	 * @return {jQuery}
	 */
	createButton( icon, label, onClick ) {
		const $button = $( '<button>' )
			.addClass( 'cdx-button cdx-button--weight-quiet cdx-button--icon-only' )
			.attr( 'type', 'button' )
			.on( 'click', onClick );
		this.setButton( $button, icon, label );
		return $button;
	}

	setButton( $button, icon, label ) {
		$button
			.attr( { title: label, 'aria-label': label } )
			.html( `<span class="cdx-icon cdx-icon--medium"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><g>${ ICONS[ icon ] }</g></svg></span>` );
	}

	/**
	 * @return {jQuery} A visible time, and a text for screen readers
	 */
	createTime() {
		return $( '<span>' ).append(
			$( '<span>' ).addClass( 'mw-tmh-audiobar-sr-only' ),
			$( '<span>' ).attr( 'aria-hidden', true )
		);
	}

	setTime( $time, seconds, label ) {
		$time.children().first().text( label )
			.next().text( MediaElement.secondsToDurationString( seconds ) );
	}

	/**
	 * Show the bar and play a media element from the start. Call this during a user
	 * gesture, or after the element played during one, because of autoplay restrictions.
	 *
	 * @param {MediaElement} mediaElement
	 */
	open( mediaElement ) {
		if ( this.current ) {
			this.unload();
		} else {
			this.$element.appendTo( document.body );
			document.documentElement.classList.add( 'mw-tmh-audiobar-open' );
			$( document ).on( 'keydown.audiobar', ( event ) => this.onDocumentKeydown( event ) );
			// The play event does not bubble
			document.addEventListener( 'play', this.onOtherMediaPlay, true );
		}

		this.current = mediaElement;
		const audio = mediaElement.element;
		// There is no volume control to undo this
		audio.muted = false;
		this.loadCaptions( audio );
		$( audio )
			.on( 'play.audiobar playing.audiobar waiting.audiobar pause.audiobar', () => this.updatePlaying() )
			.on( 'timeupdate.audiobar durationchange.audiobar progress.audiobar seeking.audiobar', ( event ) => this.updateTime( event.type === 'seeking' ) );
		// play() does not reject when every <source> fails
		$( audio ).children( 'source' ).last().add( audio ).on( 'error.audiobar', () => audio.pause() );

		const title = mediaElement.getTitle();
		this.$title
			.text( title && title.getPrefixedText() )
			.attr( 'href', mediaElement.getUrl() );

		const playlist = MediaElement.getAudioElements();
		const index = playlist.indexOf( mediaElement );
		this.previous = playlist[ index - 1 ];
		this.next = playlist[ index + 1 ];
		this.$previous.prop( 'disabled', !this.previous );
		this.$next.prop( 'disabled', !this.next );

		this.updateTime( true );
		this.play();

		// Keep the focus on Previous or Next, unless it was just disabled
		if ( !this.$element.find( ':focus:enabled' ).length ) {
			this.$play.trigger( 'focus' );
		}
	}

	close() {
		const { $placeholder } = this.current;
		const hadFocus = this.$element[ 0 ].contains( document.activeElement );
		$( document ).off( 'keydown.audiobar' );
		document.removeEventListener( 'play', this.onOtherMediaPlay, true );
		this.unload();
		this.current = null;
		// Keep the event handlers for the next time
		this.$element.detach();
		document.documentElement.classList.remove( 'mw-tmh-audiobar-open', 'mw-tmh-audiobar-has-captions' );
		// Esc also works from the page, then leave the focus there
		if ( hadFocus ) {
			$placeholder.find( '.mw-tmh-play' ).trigger( 'focus' );
		}
	}

	onDocumentKeydown( event ) {
		if ( event.key !== 'Escape' || event.isDefaultPrevented() ) {
			return;
		}
		// Esc has another function in these
		const isUsedByPage = !this.$element[ 0 ].contains( event.target ) &&
			$( event.target ).closest( 'input, textarea, select, [contenteditable], dialog, [role="dialog"]' ).length;
		if ( !isUsedByPage ) {
			this.close();
		}
	}

	onProgressKeydown( event ) {
		const direction = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[ event.key ];
		if ( direction && !event.altKey && !event.ctrlKey && !event.metaKey ) {
			// The native step is 1% of the duration
			event.preventDefault();
			this.seekBy( direction * ARROW_KEY_SECONDS );
		}
	}

	unload() {
		const audio = this.current.element;
		audio.pause();
		$( audio ).children( 'source, track' ).add( audio ).off( '.audiobar' );
		for ( const track of Array.from( audio.textTracks ) ) {
			$( track ).off( '.audiobar' );
			// Else there is no cuechange event for the first cue the next time
			track.mode = 'disabled';
		}
		// Back to the start, and stop the download
		audio.load();
		this.$captions.empty();
		this.current.setAudioState( null );
	}

	/**
	 * Audio elements do not render captions, so do that here.
	 *
	 * @param {HTMLAudioElement} audio
	 */
	loadCaptions( audio ) {
		// A <track> uses the CORS mode of its media element (T434172)
		if ( $( audio ).children( 'track' ).get().some(
			( { src } ) => new URL( src ).origin !== location.origin
		) ) {
			audio.crossOrigin = 'anonymous';
		}

		const userLanguage = mw.config.get( 'wgUserLanguage' );
		const trackElements = $( audio ).children( 'track' ).get()
			.filter( ( { readyState } ) => readyState !== HTMLTrackElement.ERROR );
		this.trackElement = [ userLanguage, userLanguage.split( '-' )[ 0 ], mw.config.get( 'wgContentLanguage' ) ]
			.map( ( language ) => trackElements.find(
				( { track } ) => track.language.toLowerCase() === language.toLowerCase()
			) )
			.find( Boolean ) || null;
		if ( this.trackElement ) {
			const { track } = this.trackElement;
			track.mode = 'hidden';
			$( track ).on( 'cuechange.audiobar', () => this.updateCaptions() );
			// There is no cuechange event for a seek from one pause to another
			$( audio ).on( 'seeked.audiobar', () => this.updateCaptions() );
			$( this.trackElement ).on( 'error.audiobar', () => {
				$( audio ).off( 'seeked.audiobar' );
				this.trackElement = null;
				this.updateCaptionsVisibility();
			} );
		}
		this.updateCaptionsVisibility();
	}

	updateCaptions() {
		const { track } = this.trackElement;
		const { currentTime } = this.current.element;
		const activeCues = Array.from( track.activeCues || [] );
		// Keep the last cue during a pause
		const cues = activeCues.length ?
			activeCues :
			Array.from( track.cues || [] )
				.filter( ( { endTime } ) => endTime <= currentTime )
				.slice( -1 );
		this.$captions
			.toggleClass( 'mw-tmh-audiobar-captions-past', !activeCues.length )
			.empty()
			.append( cues.map(
				( cue ) => $( '<div>' ).attr( { lang: track.language, dir: 'auto' } ).append( cue.getCueAsHTML() )
			) );
	}

	updateCaptionsVisibility() {
		const hasTrack = !!this.trackElement;
		const visible = hasTrack && this.captionsEnabled;
		this.$subtitles
			.toggle( hasTrack )
			.toggleClass( 'cdx-toggle-button--toggled-on', this.captionsEnabled )
			.attr( 'aria-pressed', String( this.captionsEnabled ) );
		this.$captions.toggle( visible );
		document.documentElement.classList.toggle( 'mw-tmh-audiobar-has-captions', visible );
	}

	play() {
		const audio = this.current.element;
		if ( audio.readyState === audio.HAVE_NOTHING ) {
			// Retry failed sources. Without this, Chromium can also miss the error event.
			audio.load();
		}
		// load() resets the rate
		this.applyRate();
		// The error event handles failures
		audio.play().catch( () => {} );
		this.updatePlaying();
	}

	togglePlay() {
		if ( this.current.element.paused ) {
			this.play();
		} else {
			this.current.element.pause();
		}
	}

	seekBy( seconds ) {
		const audio = this.current.element;
		audio.currentTime = Math.max( 0, audio.currentTime + seconds );
	}

	applyRate() {
		this.current.element.playbackRate = this.$rate.val();
	}

	updatePlaying() {
		const { paused, readyState, HAVE_FUTURE_DATA } = this.current.element;
		const loading = !paused && readyState < HAVE_FUTURE_DATA;
		this.$element.toggleClass( 'mw-tmh-audiobar-loading', loading );
		this.current.setAudioState( loading ? 'loading' : ( paused ? 'paused' : 'playing' ) );
		if ( paused ) {
			this.setButton( this.$play, 'play', mw.msg( 'timedmedia-play-audio' ) );
		} else {
			this.setButton( this.$play, 'pause', mw.msg( 'timedmedia-audiobar-pause' ) );
		}
	}

	/**
	 * @param {boolean} isSeek
	 */
	updateTime( isSeek ) {
		const audio = this.current.element;
		const { currentTime, buffered } = audio;
		const duration = Number.isFinite( audio.duration ) ?
			audio.duration :
			Number( audio.dataset.durationhint || 0 );
		const bufferedEnd = buffered.length ? buffered.end( buffered.length - 1 ) : 0;
		const toPercent = ( time ) => time / ( duration || 1 ) * 100 + '%';

		const positionText = MediaElement.secondsToDurationLongString( currentTime );
		this.setTime( this.$position, currentTime, mw.msg( 'timedmedia-audiobar-current-position', positionText ) );
		this.setTime( this.$duration, duration, mw.msg(
			'timedmedia-duration',
			MediaElement.secondsToDurationLongString( duration )
		) );
		this.$progress
			.attr( 'max', duration )
			.val( currentTime )
			.css( {
				'--played': toPercent( currentTime ),
				'--buffered': toPercent( bufferedEnd )
			} );
		// Else screen readers read the time each second while the slider has the focus
		if ( isSeek || document.activeElement !== this.$progress[ 0 ] ) {
			this.$progress.attr( 'aria-valuetext', positionText );
		}
	}
}

// There is only one bar per page
module.exports = new AudioBar();
