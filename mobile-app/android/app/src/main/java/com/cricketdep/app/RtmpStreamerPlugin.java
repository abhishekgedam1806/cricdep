package com.cricketdep.app;

import android.Manifest;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.os.Handler;
import android.os.Looper;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;

import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;

import com.pedro.common.ConnectChecker;
import com.pedro.library.rtmp.RtmpCamera2;
import com.pedro.library.view.OpenGlView;
import com.pedro.encoder.input.gl.render.filters.AndroidViewFilterRender;

@CapacitorPlugin(
    name = "RtmpStreamer",
    permissions = {
        @Permission(
            alias = "camera",
            strings = { Manifest.permission.CAMERA, Manifest.permission.RECORD_AUDIO }
        )
    }
)
public class RtmpStreamerPlugin extends Plugin implements ConnectChecker {

    private RtmpCamera2 rtmpCamera2;
    private OpenGlView openGlView;
    private WebView overlayWebView;
    private FrameLayout containerLayout;
    private PluginCall activeStreamCall;
    private AndroidViewFilterRender androidViewFilterRender;
    private boolean isStreaming = false;

    @PluginMethod
    public void startStream(PluginCall call) {
        if (!hasRequiredPermissions()) {
            requestPermissionForAlias("camera", call, "cameraPermsCallback");
            return;
        }

        executeStartStream(call);
    }

    @PermissionCallback
    private void cameraPermsCallback(PluginCall call) {
        if (hasRequiredPermissions()) {
            executeStartStream(call);
        } else {
            call.reject("Camera and Audio permissions are required to stream.");
        }
    }

    private void executeStartStream(PluginCall call) {
        String rtmpUrl = call.getString("rtmpUrl");
        String overlayUrl = call.getString("overlayUrl");
        int width = call.getInt("width", 1280);
        int height = call.getInt("height", 720);
        int bitrate = call.getInt("bitrate", 2500000);
        int fps = call.getInt("fps", 30);

        if (rtmpUrl == null || rtmpUrl.isEmpty()) {
            call.reject("rtmpUrl is required.");
            return;
        }

        activeStreamCall = call;

        getActivity().runOnUiThread(() -> {
            try {
                if (isStreaming) {
                    stopNativeStreamInternal();
                }

                ViewGroup rootView = getActivity().findViewById(android.R.id.content);

                containerLayout = new FrameLayout(getContext());
                containerLayout.setLayoutParams(new FrameLayout.LayoutParams(
                        ViewGroup.LayoutParams.MATCH_PARENT,
                        ViewGroup.LayoutParams.MATCH_PARENT
                ));

                openGlView = new OpenGlView(getContext());
                openGlView.setLayoutParams(new FrameLayout.LayoutParams(
                        ViewGroup.LayoutParams.MATCH_PARENT,
                        ViewGroup.LayoutParams.MATCH_PARENT
                ));
                containerLayout.addView(openGlView);

                if (overlayUrl != null && !overlayUrl.isEmpty()) {
                    overlayWebView = new WebView(getContext());
                    overlayWebView.setLayoutParams(new FrameLayout.LayoutParams(
                            ViewGroup.LayoutParams.MATCH_PARENT,
                            ViewGroup.LayoutParams.MATCH_PARENT
                    ));
                    overlayWebView.setBackgroundColor(0x00000000);
                    overlayWebView.setLayerType(View.LAYER_TYPE_HARDWARE, null);

                    WebSettings webSettings = overlayWebView.getSettings();
                    webSettings.setJavaScriptEnabled(true);
                    webSettings.setDomStorageEnabled(true);
                    webSettings.setAllowFileAccess(true);
                    webSettings.setUserAgentString("CricketDepOverlay/1.0 AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36");

                    overlayWebView.setWebViewClient(new WebViewClient() {
                        @Override
                        public void onPageFinished(WebView view, String url) {
                            super.onPageFinished(view, url);
                            startOverlayCapture(width, height);
                        }
                    });

                    overlayWebView.loadUrl(overlayUrl);
                    containerLayout.addView(overlayWebView);
                }

                rootView.addView(containerLayout);

                rtmpCamera2 = new RtmpCamera2(openGlView, this);
                androidViewFilterRender = new AndroidViewFilterRender();

                if (rtmpCamera2.prepareVideo(width, height, fps, bitrate, 0) && rtmpCamera2.prepareAudio()) {
                    rtmpCamera2.startPreview();
                    rtmpCamera2.startStream(rtmpUrl);
                    isStreaming = true;
                } else {
                    call.reject("Error preparing video or audio stream.");
                }
            } catch (Exception e) {
                call.reject("Failed to initialize stream: " + e.getMessage(), e);
            }
        });
    }

    private void startOverlayCapture(int width, int height) {
        if (rtmpCamera2 == null || overlayWebView == null || androidViewFilterRender == null) return;
        androidViewFilterRender.setView(overlayWebView);
        androidViewFilterRender.setScale(100f, 100f);
        androidViewFilterRender.setPosition(0f, 0f);
        rtmpCamera2.getGlInterface().setFilter(androidViewFilterRender);
    }

    @PluginMethod
    public void stopStream(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            stopNativeStreamInternal();
            JSObject ret = new JSObject();
            ret.put("status", "stopped");
            call.resolve(ret);
        });
    }

    @PluginMethod
    public void switchCamera(PluginCall call) {
        getActivity().runOnUiThread(() -> {
            if (rtmpCamera2 != null && rtmpCamera2.isOnPreview()) {
                rtmpCamera2.switchCamera();
                JSObject ret = new JSObject();
                ret.put("status", "camera_switched");
                call.resolve(ret);
            } else {
                call.reject("Camera is not active.");
            }
        });
    }

    private void stopNativeStreamInternal() {
        isStreaming = false;
        androidViewFilterRender = null;
        if (rtmpCamera2 != null) {
            if (rtmpCamera2.isStreaming()) {
                rtmpCamera2.stopStream();
            }
            if (rtmpCamera2.isOnPreview()) {
                rtmpCamera2.stopPreview();
            }
            rtmpCamera2 = null;
        }
        if (containerLayout != null && containerLayout.getParent() != null) {
            ((ViewGroup) containerLayout.getParent()).removeView(containerLayout);
            containerLayout = null;
        }
        if (overlayWebView != null) {
            overlayWebView.destroy();
            overlayWebView = null;
        }
        openGlView = null;
    }

    @Override
    public void onConnectionStarted(String url) {
    }

    @Override
    public void onConnectionSuccess() {
        if (activeStreamCall != null) {
            JSObject ret = new JSObject();
            ret.put("status", "connected");
            activeStreamCall.resolve(ret);
            activeStreamCall = null;
        }
    }

    @Override
    public void onConnectionFailed(String reason) {
        if (activeStreamCall != null) {
            activeStreamCall.reject("RTMP Connection failed: " + reason);
            activeStreamCall = null;
        }
        getActivity().runOnUiThread(this::stopNativeStreamInternal);
    }

    @Override
    public void onNewBitrate(long bitrate) {
    }

    @Override
    public void onDisconnect() {
    }

    @Override
    public void onAuthError() {
        if (activeStreamCall != null) {
            activeStreamCall.reject("RTMP Authentication error.");
            activeStreamCall = null;
        }
    }

    @Override
    public void onAuthSuccess() {
    }
}
