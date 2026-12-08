package com.offsideclub.app;

import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.ResolveInfo;
import android.graphics.Color;
import android.os.Build;
import android.os.Bundle;
import android.net.Uri;
import android.view.View;
import android.view.ViewParent;
import android.webkit.WebView;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.WebViewListener;
import java.util.List;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        
        // PASO 9: Crear canales de notificación para Firebase Cloud Messaging
        // Requerido para Android 8.0+ (API 26+)
        NotificationChannelManager.createNotificationChannels(this);

        setupSystemBars();

        handleDeepLink(getIntent());
    }

    // ==================== Barras del sistema (edge-to-edge) ====================
    // targetSdk 36 => Android 15+ fuerza edge-to-edge. Lo activamos tambien en versiones
    // anteriores para tener un unico comportamiento, y aplicamos los insets de barras del
    // sistema + recorte (notch) + teclado como padding del contenedor del WebView.
    // Devolvemos CONSUMED: el WebView ya no queda bajo las barras y env(safe-area-inset-*)
    // vale 0 dentro de la web, asi que no hay doble margen con el CSS.

    private static final String PREFS = "offside_system_bars";
    private static final String PREF_COLOR = "bar_color";
    private static final int DEFAULT_BAR_COLOR = Color.WHITE;

    private void setupSystemBars() {
        if (getBridge() == null || getBridge().getWebView() == null) {
            return;
        }

        WindowCompat.setDecorFitsSystemWindows(getWindow(), false);
        getWindow().setStatusBarColor(Color.TRANSPARENT);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            // Iconos oscuros en la barra de navegacion solo existen desde API 26
            getWindow().setNavigationBarColor(Color.TRANSPARENT);
        }

        final WebView webView = getBridge().getWebView();
        ViewParent parent = webView.getParent();
        final View container = parent instanceof View ? (View) parent : webView;

        // Ultimo color conocido para no parpadear al abrir la app
        applyBarColor(container, getSharedPreferences(PREFS, MODE_PRIVATE).getInt(PREF_COLOR, DEFAULT_BAR_COLOR));

        ViewCompat.setOnApplyWindowInsetsListener(container, (view, windowInsets) -> {
            Insets bars = windowInsets.getInsets(
                WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout()
            );
            Insets ime = windowInsets.getInsets(WindowInsetsCompat.Type.ime());
            view.setPadding(bars.left, bars.top, bars.right, Math.max(bars.bottom, ime.bottom));
            return WindowInsetsCompat.CONSUMED;
        });
        ViewCompat.requestApplyInsets(container);

        // Al cargar cada pagina leemos su <meta name="theme-color"> (fondo del header)
        getBridge().addWebViewListener(new WebViewListener() {
            @Override
            public void onPageLoaded(WebView loadedWebView) {
                loadedWebView.evaluateJavascript(
                    "(function(){var m=document.querySelector('meta[name=\"theme-color\"]');return m?m.getAttribute('content'):'';})()",
                    value -> {
                        Integer color = parseCssColor(value);
                        if (color != null) {
                            applyBarColor(container, color);
                            getSharedPreferences(PREFS, MODE_PRIVATE).edit().putInt(PREF_COLOR, color).apply();
                        }
                    }
                );
            }
        });
    }

    private void applyBarColor(View container, int color) {
        container.setBackgroundColor(color);
        boolean lightBackground = isLightColor(color);
        WindowInsetsControllerCompat controller = WindowCompat.getInsetsController(getWindow(), getWindow().getDecorView());
        controller.setAppearanceLightStatusBars(lightBackground);
        controller.setAppearanceLightNavigationBars(lightBackground);
    }

    private static Integer parseCssColor(String jsValue) {
        if (jsValue == null) {
            return null;
        }
        // evaluateJavascript devuelve un literal JSON: "\"#ffffff\""
        String value = jsValue.trim().replace("\"", "");
        if (!value.startsWith("#") || (value.length() != 7 && value.length() != 4)) {
            return null;
        }
        if (value.length() == 4) {
            value = "#" + value.charAt(1) + value.charAt(1) + value.charAt(2) + value.charAt(2) + value.charAt(3) + value.charAt(3);
        }
        try {
            return Color.parseColor(value);
        } catch (IllegalArgumentException e) {
            return null;
        }
    }

    private static boolean isLightColor(int color) {
        double luminance = (0.299 * Color.red(color) + 0.587 * Color.green(color) + 0.114 * Color.blue(color)) / 255;
        return luminance > 0.6;
    }

    @Override
    public void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        handleDeepLink(intent);
    }

    private void handleDeepLink(Intent intent) {
        String data = intent.getDataString();
        String action = intent.getAction();
        Uri uri = intent.getData();

        android.util.Log.d("DeepLink", "Intent data: " + data);
        android.util.Log.d("DeepLink", "Intent action: " + action);

        if (uri != null && uri.getHost() != null && uri.getHost().equals("app.offsideclub.es")) {
            // Verificar handlers disponibles
            Intent queryIntent = new Intent(Intent.ACTION_VIEW);
            queryIntent.setData(uri);
            List<ResolveInfo> resolveInfos = getPackageManager().queryIntentActivities(queryIntent, 0);
            
            android.util.Log.d("DeepLink", "Total handlers para dominio: " + resolveInfos.size());
            for (ResolveInfo info : resolveInfos) {
                android.util.Log.d("DeepLink", "  Handler: " + info.activityInfo.packageName);
            }
        }

        if (data != null && data.startsWith("https://app.offsideclub.es")) {
            android.util.Log.d("DeepLink", "Deep link detectado: " + data);
        }
    }
}
