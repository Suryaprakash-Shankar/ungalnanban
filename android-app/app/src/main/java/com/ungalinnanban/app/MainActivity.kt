package com.ungalinnanban.app

import android.Manifest
import android.annotation.SuppressLint
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import com.ungalinnanban.app.bridge.UngalinNanbanBridge
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.service.DrivingLocationService

class MainActivity : AppCompatActivity() {

    private lateinit var webView: WebView
    private lateinit var bridge: UngalinNanbanBridge
    private var fileUploadCallback: ValueCallback<Array<Uri>>? = null

    private val fileChooserLauncher = registerForActivityResult(
        ActivityResultContracts.StartActivityForResult()
    ) { result ->
        val callback = fileUploadCallback
        fileUploadCallback = null
        if (callback == null) return@registerForActivityResult

        val data = result.data
        if (result.resultCode != RESULT_OK || data == null) {
            callback.onReceiveValue(null)
            return@registerForActivityResult
        }

        val uris = mutableListOf<Uri>()
        val clipData = data.clipData
        if (clipData != null) {
            for (i in 0 until minOf(clipData.itemCount, 4)) {
                clipData.getItemAt(i)?.uri?.let { uris.add(it) }
            }
        } else {
            data.data?.let { uris.add(it) }
        }
        callback.onReceiveValue(uris.toTypedArray())
    }

    private val notificationPermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestPermission()
    ) { _ -> }

    private val drivingPermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) { results ->
        val fineGranted = results[Manifest.permission.ACCESS_FINE_LOCATION] == true ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val coarseGranted = results[Manifest.permission.ACCESS_COARSE_LOCATION] == true ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED

        if (fineGranted || coarseGranted) {
            startDrivingServiceNow()
            notifyWebViewPermissionResult(granted = true)
        } else {
            notifyWebViewPermissionResult(granted = false)
        }
    }

    private val microphonePermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestPermission()
    ) { granted ->
        val js = "if (window.UngalinNanbanApp && typeof window.UngalinNanbanApp.onMicPermissionResult === 'function') { window.UngalinNanbanApp.onMicPermissionResult($granted); }"
        webView.post {
            webView.evaluateJavascript(js, null)
        }
    }

    private val mapLocationPermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) { results ->
        val fineGranted = results[Manifest.permission.ACCESS_FINE_LOCATION] == true ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val coarseGranted = results[Manifest.permission.ACCESS_COARSE_LOCATION] == true ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val granted = fineGranted || coarseGranted

        val js = "if (window.UngalinNanbanApp && typeof window.UngalinNanbanApp.onMapLocationPermissionResult === 'function') { window.UngalinNanbanApp.onMapLocationPermissionResult($granted); }"
        webView.post {
            webView.evaluateJavascript(js, null)
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)

        webView = findViewById(R.id.mainWebView)
        bridge = UngalinNanbanBridge(applicationContext, this)
        configureWebView()
        setupBackNavigation()

        if (savedInstanceState == null) {
            webView.loadUrl(AppConfig.LOCAL_ASSET_ENTRY_URL)
        } else {
            webView.restoreState(savedInstanceState)
        }
    }

    /**
     * Request foreground location (and Android 13+ notification) permissions only when the user starts Driving Mode.
     */
    fun requestDrivingPermissionsAndStart() {
        val permissionsToRequest = mutableListOf(
            Manifest.permission.ACCESS_FINE_LOCATION,
            Manifest.permission.ACCESS_COARSE_LOCATION
        )

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            permissionsToRequest.add(Manifest.permission.POST_NOTIFICATIONS)
        }

        drivingPermissionLauncher.launch(permissionsToRequest.toTypedArray())
    }

    /**
     * Phase 8: Request one-time foreground location permission for the Ramanathapuram 3D Map
     * ONLY when the user explicitly taps "My Location / எனது இருப்பிடம்" (does NOT start DrivingLocationService).
     */
    fun requestMapLocationPermissionOnly() {
        mapLocationPermissionLauncher.launch(
            arrayOf(
                Manifest.permission.ACCESS_FINE_LOCATION,
                Manifest.permission.ACCESS_COARSE_LOCATION
            )
        )
    }

    /**
     * Request RECORD_AUDIO permission for hands-free voice responses during Night Driving Check-in.
     */
    fun requestMicrophonePermissionForVoiceCheckIn() {
        microphonePermissionLauncher.launch(Manifest.permission.RECORD_AUDIO)
    }

    /**
     * Phase 7: Deliver native SpeechRecognizer status or transcript back to the WebView AI chat input.
     */
    fun evaluateJavaScriptOnWebView(jsCode: String) {
        webView.post {
            try {
                webView.evaluateJavascript(jsCode, null)
            } catch (_: Exception) {
            }
        }
    }

    /**
     * Request Android 13+ POST_NOTIFICATIONS permission when user enables Phase 6 notifications.
     */
    fun requestNotificationPermissionIfNeeded() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                notificationPermissionLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
            }
        }
    }

    fun startDrivingServiceNow() {
        val serviceIntent = Intent(applicationContext, DrivingLocationService::class.java).apply {
            action = DrivingLocationService.ACTION_START_DRIVING_MODE
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            ContextCompat.startForegroundService(applicationContext, serviceIntent)
        } else {
            startService(serviceIntent)
        }
    }

    private fun notifyWebViewPermissionResult(granted: Boolean) {
        val js = "if (window.UngalinNanbanApp && typeof window.UngalinNanbanApp.onDrivingPermissionResult === 'function') { window.UngalinNanbanApp.onDrivingPermissionResult($granted); }"
        webView.post {
            webView.evaluateJavascript(js, null)
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    private fun configureWebView() {
        webView.setBackgroundColor(Color.parseColor("#0B132B"))

        with(webView.settings) {
            javaScriptEnabled = true
            domStorageEnabled = true
            databaseEnabled = false
            allowFileAccess = true
            allowContentAccess = false
            @Suppress("DEPRECATION")
            allowFileAccessFromFileURLs = false
            @Suppress("DEPRECATION")
            allowUniversalAccessFromFileURLs = false
            cacheMode = WebSettings.LOAD_DEFAULT
            mediaPlaybackRequiresUserGesture = false
            textZoom = 100
        }

        webView.addJavascriptInterface(
            bridge,
            AppConfig.WEBVIEW_BRIDGE_NAME
        )

        webView.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(
                view: WebView?,
                request: WebResourceRequest?
            ): Boolean {
                val url = request?.url?.toString() ?: return false
                return !url.startsWith("file:///android_asset/")
            }
        }

        webView.webChromeClient = object : WebChromeClient() {
            override fun onShowFileChooser(
                webView: WebView?,
                filePathCallback: ValueCallback<Array<Uri>>?,
                fileChooserParams: FileChooserParams?
            ): Boolean {
                fileUploadCallback?.onReceiveValue(null)
                fileUploadCallback = filePathCallback

                return try {
                    val intent = Intent(Intent.ACTION_GET_CONTENT).apply {
                        addCategory(Intent.CATEGORY_OPENABLE)
                        type = "image/*"
                        putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true)
                    }
                    fileChooserLauncher.launch(Intent.createChooser(intent, "Select Livestock Photos"))
                    true
                } catch (_: Exception) {
                    fileUploadCallback = null
                    false
                }
            }
        }
    }

    private fun setupBackNavigation() {
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                webView.evaluateJavascript(
                    "(window.UngalinNanbanApp && typeof window.UngalinNanbanApp.handleBackPress === 'function') ? window.UngalinNanbanApp.handleBackPress() : false;"
                ) { result ->
                    if (result != "true") {
                        isEnabled = false
                        onBackPressedDispatcher.onBackPressed()
                    }
                }
            }
        })
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        webView.saveState(outState)
    }

    override fun onDestroy() {
        bridge.releaseResources()
        webView.removeJavascriptInterface(AppConfig.WEBVIEW_BRIDGE_NAME)
        webView.destroy()
        super.onDestroy()
    }
}
