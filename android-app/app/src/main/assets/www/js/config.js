/**
 * Ungalin Nanban (உங்களின் நண்பன்) - Client Environment Configuration
 *
 * When running inside the Android WebView, the API base URL is supplied by
 * the native Kotlin bridge (`UngalinNanbanNative.getApiBaseUrl()`).
 * For production builds, set the HTTPS domain in `AppConfig.kt` and below.
 */
window.UNGALIN_NANBAN_CONFIG = (function () {
    'use strict';

    var defaultBaseUrl = 'https://ungalnanban.onrender.com/api';

    if (window.UngalinNanbanNative && typeof window.UngalinNanbanNative.getApiBaseUrl === 'function') {
        try {
            var nativeUrl = window.UngalinNanbanNative.getApiBaseUrl();
            if (nativeUrl) {
                defaultBaseUrl = nativeUrl;
            }
        } catch (e) {
            // Fallback to configured URL
        }
    }

    return {
        API_BASE_URL: defaultBaseUrl.replace(/\/+$/, ''),
        OTP_LENGTH: 6,
        OTP_RESEND_COOLDOWN_SECONDS: 60,
        OTP_EXPIRY_SECONDS: 300
    };
})();
