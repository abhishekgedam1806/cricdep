// Native RTMP Camera + Score Overlay Bridge for Capacitor (Android RootEncoder / iOS HaishinKit)
import { registerPlugin } from '@capacitor/core';

export const RtmpStreamer = registerPlugin('RtmpStreamer');

/**
 * Starts native camera broadcast with CricketDep's overlay.html rendered on top.
 * @param {Object} opts
 * @param {string} opts.rtmpUrl - e.g. "rtmps://a.rtmp.youtube.com/live2/xxxx-xxxx-xxxx-xxxx"
 * @param {string} opts.overlayUrl - e.g. "https://yourdomain.com/overlay.html?match_id=171"
 * @param {number} [opts.width=1280]
 * @param {number} [opts.height=720]
 * @param {number} [opts.bitrate=2500000]
 */
export async function startNativeCricketStream({ rtmpUrl, overlayUrl, width = 1280, height = 720, bitrate = 2500000 }) {
  if (!rtmpUrl || !overlayUrl) {
    throw new Error('Both rtmpUrl and overlayUrl are required.');
  }
  return RtmpStreamer.startStream({ rtmpUrl, overlayUrl, width, height, bitrate });
}

export async function stopNativeCricketStream() {
  return RtmpStreamer.stopStream();
}

export async function switchNativeCamera() {
  return RtmpStreamer.switchCamera();
}
