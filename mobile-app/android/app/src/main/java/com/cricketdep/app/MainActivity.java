package com.cricketdep.app;

import android.os.Bundle;
import android.webkit.WebView;
import android.widget.Toast;
import androidx.activity.OnBackPressedCallback;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    private long lastBackPressMs = 0L;

    @Override
    public void onCreate(Bundle savedInstanceState) {
        registerPlugin(RtmpStreamerPlugin.class);
        super.onCreate(savedInstanceState);

        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                WebView webView = (getBridge() != null) ? getBridge().getWebView() : null;
                if (webView == null) {
                    handleRootBackExit();
                    return;
                }

                webView.evaluateJavascript(
                    "(function(){try{return window.__cricHandleAndroidBack?window.__cricHandleAndroidBack():'fallback';}catch(e){return 'fallback';}})()",
                    value -> {
                        if ("\"handled\"".equals(value)) {
                            return;
                        }
                        if ("\"go_back\"".equals(value) || ("\"fallback\"".equals(value) && webView.canGoBack())) {
                            if (webView.canGoBack()) {
                                webView.goBack();
                                return;
                            }
                        }
                        handleRootBackExit();
                    }
                );
            }
        });
    }

    private void handleRootBackExit() {
        long now = System.currentTimeMillis();
        if (now - lastBackPressMs < 2000L) {
            finish();
        } else {
            lastBackPressMs = now;
            Toast.makeText(MainActivity.this, "Press back again to exit", Toast.LENGTH_SHORT).show();
        }
    }
}
