'use strict';

// 20ms of 5.1 Opus silence in Ogg, made with:
// ffmpeg -f lavfi -i anullsrc=channel_layout=5.1:sample_rate=48000 -t 0.02 -c:a libopus \
//   -b:a 12k -frame_duration 20 -map_metadata -1 -fflags +bitexact -flags:a +bitexact \
//   -f ogg - | base64
const OPUS_SURROUND_SAMPLE = 'T2dnUwACAAAAAAAAAAA2SEn7AAAAAO2bV7gBG09wdXNIZWFkAQY4AYC7AAAAAAEEAgAEAQIDBU9nZ1MAAAAA' +
	'AAAAAAAANkhJ+wEAAADQlIitAS5PcHVzVGFncwYAAABmZm1wZWcBAAAAFAAAAGVuY29kZXI9TGF2YyBsaWJv' +
	'cHVzT2dnUwAE+AQAAAAAAAA2SEn7AgAAAL8AjDMCHxsIBgvx+RaF4AgGC/H5FoXgCAYL8fkWheAIC/H5FoXg' +
	'CAUKeLMOxggFCnizDsYIBQp4sw7GCAp4sw7G';

// Safari can't decode multichannel Opus, but its mediaCapabilities says it can.
// Assume stereo until the sample decodes.
let supported = false;
// Prefixed in Safari before 14.1, which can't decode Opus
if ( window.OfflineAudioContext ) {
	new window.OfflineAudioContext( 1, 1, 48000 ).decodeAudioData(
		Uint8Array.from( atob( OPUS_SURROUND_SAMPLE ), ( c ) => c.charCodeAt( 0 ) ).buffer
	).then( ( buffer ) => {
		supported = buffer.numberOfChannels === 6;
	}, () => {} );
}

/**
 * @param {Object} representation as parsed by dash.js
 * @return {number} 0 if unknown
 * @private
 */
function getChannels( representation ) {
	const config = ( representation.AudioChannelConfiguration_asArray || [] )[ 0 ];
	return config ? Number( config.value ) : 0;
}

/**
 * Leave out surround audio the browser can't decode, and pick it where it can
 *
 * @param {Object} mediaPlayer dash.js MediaPlayer
 * @private
 */
function setup( mediaPlayer ) {
	mediaPlayer.registerCustomCapabilitiesFilter(
		( representation ) => supported || getChannels( representation ) <= 2
	);
	// dash.js resets this function for each new source
	mediaPlayer.on( 'manifestLoaded', () => {
		const channels = ( track ) => Number( track.audioChannelConfiguration[ 0 ] || 0 );
		mediaPlayer.setCustomInitialTrackSelectionFunction(
			( tracks ) => tracks.slice().sort( ( a, b ) => channels( b ) - channels( a ) )
		);
	} );
}

module.exports = {
	setup,
	isSupported: () => supported
};
