# Fragmented MP4 test tracks for MP4HandlerTest
# They are low res/bitrate for compactness; should not affect testing.
set -e

# Public domain NASA video
# see https://commons.wikimedia.org/wiki/File:Apollo_15_feather_and_hammer_drop.ogv
INFILE="https://upload.wikimedia.org/wikipedia/commons/e/e8/Apollo_15_feather_and_hammer_drop.ogv"

INTERVAL=10
MOVFLAGS="-movflags +frag_keyframe+empty_moov"
AUDFLAGS="-movflags +empty_moov -frag_duration ${INTERVAL}000000"

BITRATE="-b:v 48k"
SIZE_240="-s 320x240"
VIDEO_VP9="-vcodec libvpx-vp9 -row-mt 1 -cpu-used 3 -g 300 $BITRATE"

STEREO="-ac 2 -ar 48000"
AUDIO_OPUS="-acodec libopus -ab 24k"

# Audio
ffmpeg -i "$INFILE" -vn $AUDIO_OPUS $STEREO $AUDFLAGS -y stream.stereo.audio.opus.mp4

# VP9
ffmpeg -i "$INFILE" -an $VIDEO_VP9 $MOVFLAGS $SIZE_240 -pass 1 -y stream.240p.video.vp9.mp4
ffmpeg -i "$INFILE" -an $VIDEO_VP9 $MOVFLAGS $SIZE_240 -pass 2 -y stream.240p.video.vp9.mp4
