# Keep WebView JavascriptInterface methods for UngalinNanbanBridge
-keepclassmembers class com.ungalinnanban.app.bridge.UngalinNanbanBridge {
    @android.webkit.JavascriptInterface <methods>;
}
-keepattributes JavascriptInterface
-keepattributes *Annotation*

# Keep Room offline hazard database entities
-keep class com.ungalinnanban.app.data.** { *; }
