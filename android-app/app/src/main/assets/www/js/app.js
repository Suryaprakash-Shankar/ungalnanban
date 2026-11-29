/**
 * Ungalin Nanban (உங்களின் நண்பன்) - Phase 2 Application & Authentication Controller
 *
 * Security Rules:
 * - No mock authentication: User is authenticated ONLY after backend OTP verification.
 * - On Android, session tokens are encrypted in Android Keystore via `UngalinNanbanNative`
 *   and are never exposed to JavaScript or stored in localStorage.
 */
(function () {
    'use strict';

    var STORAGE_KEY_LANG = 'ungalin_nanban_lang';
    var STORAGE_KEY_THEME = 'ungalin_nanban_theme';

    var config = window.UNGALIN_NANBAN_CONFIG || {
        API_BASE_URL: 'https://ungalnanban.onrender.com/api',
        OTP_LENGTH: 6,
        OTP_RESEND_COOLDOWN_SECONDS: 60
    };

    var nativeBridge = window.UngalinNanbanNative || null;

    var state = {
        currentScreen: 'auth-login',
        language: 'ta',
        theme: 'dark',
        drivingModeActive: false,
        isAuthenticated: false,
        currentUser: null,
        pendingEmail: '',
        verificationReference: '',
        isRequestInFlight: false,
        cooldownTimerId: null,
        cooldownRemaining: 0,
        districts: [],
        // Used only when testing in a desktop browser outside the Android WebView; never stored in localStorage
        browserDevMemoryToken: null
    };

    var AUTH_SCREENS = ['auth-login', 'auth-otp', 'auth-register'];

    /**
     * Load non-sensitive UI language and theme preferences.
     */
    function loadPreferences() {
        var savedLang = 'ta';
        var savedTheme = 'dark';

        try {
            if (nativeBridge && typeof nativeBridge.getLanguage === 'function') {
                savedLang = nativeBridge.getLanguage() || 'ta';
            } else if (window.localStorage) {
                savedLang = window.localStorage.getItem(STORAGE_KEY_LANG) || 'ta';
            }

            if (nativeBridge && typeof nativeBridge.getTheme === 'function') {
                savedTheme = nativeBridge.getTheme() || 'dark';
            } else if (window.localStorage) {
                savedTheme = window.localStorage.getItem(STORAGE_KEY_THEME) || 'dark';
            }
        } catch (e) {
            savedLang = 'ta';
            savedTheme = 'dark';
        }

        state.language = (savedLang === 'en') ? 'en' : 'ta';
        state.theme = (savedTheme === 'light') ? 'light' : 'dark';
    }

    function getDict() {
        return (window.UNGALIN_NANBAN_I18N && window.UNGALIN_NANBAN_I18N[state.language])
            ? window.UNGALIN_NANBAN_I18N[state.language]
            : {};
    }

    /**
     * Apply Tamil ('ta') or English ('en') across all [data-i18n] elements.
     */
    function applyLanguage(langCode) {
        var lang = (langCode === 'en') ? 'en' : 'ta';
        state.language = lang;

        document.documentElement.setAttribute('lang', lang);

        try {
            if (nativeBridge && typeof nativeBridge.setLanguage === 'function') {
                nativeBridge.setLanguage(lang);
            }
            if (window.localStorage) {
                window.localStorage.setItem(STORAGE_KEY_LANG, lang);
            }
        } catch (e) {
            // Ignore storage restriction
        }

        var dict = getDict();

        var nodes = document.querySelectorAll('[data-i18n]');
        for (var i = 0; i < nodes.length; i++) {
            var key = nodes[i].getAttribute('data-i18n');
            if (key && dict[key]) {
                nodes[i].textContent = dict[key];
            }
        }

        var placeholderNodes = document.querySelectorAll('[data-i18n-placeholder]');
        for (var j = 0; j < placeholderNodes.length; j++) {
            var pKey = placeholderNodes[j].getAttribute('data-i18n-placeholder');
            if (pKey && dict[pKey]) {
                placeholderNodes[j].setAttribute('placeholder', dict[pKey]);
            }
        }

        var headerLangBadge = document.getElementById('headerLangBadge');
        if (headerLangBadge) {
            headerLangBadge.textContent = (lang === 'ta') ? 'EN' : 'தமிழ்';
        }

        var btnTa = document.getElementById('btnSelectTamil');
        var btnEn = document.getElementById('btnSelectEnglish');
        if (btnTa && btnEn) {
            btnTa.classList.toggle('selected', lang === 'ta');
            btnEn.classList.toggle('selected', lang === 'en');
        }

        var authLangPills = document.querySelectorAll('[data-auth-lang]');
        for (var k = 0; k < authLangPills.length; k++) {
            var pillLang = authLangPills[k].getAttribute('data-auth-lang');
            authLangPills[k].classList.toggle('active', pillLang === lang);
        }

        var regLangSelect = document.getElementById('regPreferredLanguage');
        if (regLangSelect && !state.isAuthenticated) {
            regLangSelect.value = lang;
        }

        renderDistrictOptions();
        renderAuthenticatedUserUi();
        updateDrivingModeBadge();
    }

    /**
     * Apply Dark ('dark') or Light ('light') theme.
     */
    function applyTheme(themeName) {
        var theme = (themeName === 'light') ? 'light' : 'dark';
        state.theme = theme;
        document.documentElement.setAttribute('data-theme', theme);

        try {
            if (nativeBridge && typeof nativeBridge.setTheme === 'function') {
                nativeBridge.setTheme(theme);
            }
            if (window.localStorage) {
                window.localStorage.setItem(STORAGE_KEY_THEME, theme);
            }
        } catch (e) {
            // Ignore
        }

        var themeIcon = document.getElementById('headerThemeIcon');
        if (themeIcon) {
            themeIcon.innerHTML = (theme === 'dark') ? '&#9728;' : '&#9790;';
        }
    }

    /**
     * Navigate to a screen, enforcing authentication for protected screens.
     */
    function navigateTo(screenName) {
        var isAuthScreen = AUTH_SCREENS.indexOf(screenName) !== -1;

        // Guard protected screens: redirect unauthenticated users to login
        if (!isAuthScreen && screenName !== 'language' && !state.isAuthenticated) {
            screenName = 'auth-login';
            isAuthScreen = true;
        }

        var targetId = 'screen-' + screenName;
        var targetEl = document.getElementById(targetId);
        if (!targetEl) {
            return;
        }

        var screens = document.querySelectorAll('.screen-view');
        for (var i = 0; i < screens.length; i++) {
            screens[i].classList.remove('active');
        }

        targetEl.classList.add('active');
        state.currentScreen = screenName;

        var appShell = document.getElementById('appShell');
        if (appShell) {
            appShell.classList.toggle('auth-mode', !state.isAuthenticated || isAuthScreen);
        }

        var backBtn = document.getElementById('btnHeaderBack');
        if (backBtn) {
            var showBack = (state.isAuthenticated && screenName !== 'home' && !isAuthScreen)
                || (!state.isAuthenticated && screenName === 'language');
            backBtn.classList.toggle('visible', showBack);
        }

        var navBtns = document.querySelectorAll('.bottom-nav-btn');
        for (var j = 0; j < navBtns.length; j++) {
            var navTarget = navBtns[j].getAttribute('data-nav-target');
            navBtns[j].classList.toggle('active', navTarget === screenName);
        }

        if (screenName === 'highway') {
            refreshDrivingTelemetryUi();
        } else if (screenName === 'weather') {
            loadWeatherScreen(false);
        } else if (screenName === 'market') {
            loadMarketPricesScreen();
        } else if (screenName === 'schemes') {
            loadSchemesScreen();
        } else if (screenName === 'vaccination-camps') {
            loadVaccinationCampsScreen();
        } else if (screenName === 'veterinary-hospitals') {
            loadVeterinaryHospitalsScreen(false);
        } else if (screenName === 'marketplace') {
            loadMarketplaceApprovedListings();
        } else if (screenName === 'my-livestock') {
            loadMyLivestockAndReminders();
        } else if (screenName === 'profile') {
            loadNotificationPreferences();
            loadGreetingAndAiPreferences();
        } else if (screenName === 'nearby') {
            loadNearbyMechanics();
        } else if (screenName === 'ai') {
            loadAiAssistantScreen();
        } else if (screenName === 'greetings') {
            loadGreetingsScreen();
        } else if (screenName === 'ramanathapuram-map') {
            if (window.RamnadMap && typeof window.RamnadMap.open === 'function') {
                window.RamnadMap.open();
            }
        }

        window.scrollTo(0, 0);
    }

    /**
     * Display or clear an alert banner on Login, OTP, or Registration screens.
     */
    function setAlert(boxId, message, type) {
        var box = document.getElementById(boxId);
        if (!box) return;

        if (!message) {
            box.textContent = '';
            box.className = 'auth-alert';
            return;
        }

        box.textContent = message;
        box.className = 'auth-alert visible ' + (type === 'success' ? 'success' : 'error');
    }

    /**
     * Perform an API request to the PHP backend.
     */
    function apiFetch(endpointPath, method, payload, headers) {
        var url = config.API_BASE_URL + '/' + endpointPath.replace(/^\/+/, '');
        var reqHeaders = {
            'Accept': 'application/json',
            'Content-Type': 'application/json; charset=utf-8',
            'Accept-Language': state.language
        };

        if (headers) {
            for (var k in headers) {
                if (Object.prototype.hasOwnProperty.call(headers, k)) {
                    reqHeaders[k] = headers[k];
                }
            }
        }

        var options = {
            method: method,
            headers: reqHeaders
        };

        if (payload && (method === 'POST' || method === 'PUT' || method === 'PATCH')) {
            options.body = JSON.stringify(payload);
        }

        return window.fetch(url, options)
            .then(function (response) {
                return response.json().then(function (json) {
                    json.httpStatus = response.status;
                    return json;
                });
            })
            .catch(function () {
                return {
                    success: false,
                    httpStatus: 0,
                    networkError: true,
                    message: (state.language === 'ta')
                        ? 'சேவையகத்தை இணைக்க முடியவில்லை. உங்கள் இணைய இணைப்பு மற்றும் PHP சேவையகத்தைச் சரிபார்க்கவும்.'
                        : 'Unable to reach the server. Please check your network connection and ensure the PHP API server is running.'
                };
            });
    }

    /**
     * Load the 38 Tamil Nadu districts from GET /api/districts for the registration dropdown.
     */
    function fetchDistricts() {
        apiFetch('/districts', 'GET', null, null).then(function (res) {
            if (res && res.success && res.data && Array.isArray(res.data.districts)) {
                state.districts = res.data.districts;
                renderDistrictOptions();
            }
        });
    }

    function renderDistrictOptions() {
        var dict = getDict();
        var regSelect = document.getElementById('regDistrictSelect');
        if (regSelect) {
            var currentVal = regSelect.value;
            regSelect.innerHTML = '';
            var placeholderOpt = document.createElement('option');
            placeholderOpt.value = '';
            placeholderOpt.textContent = dict.auth_reg_district_placeholder || '-- Select your district --';
            regSelect.appendChild(placeholderOpt);

            for (var i = 0; i < state.districts.length; i++) {
                var d = state.districts[i];
                var opt = document.createElement('option');
                opt.value = String(d.id);
                opt.textContent = (state.language === 'ta')
                    ? (d.name_ta + ' (' + d.name_en + ')')
                    : (d.name_en + ' (' + d.name_ta + ')');
                regSelect.appendChild(opt);
            }
            if (currentVal) regSelect.value = currentVal;
        }

        // Phase 6: Populate district filter dropdowns across Weather, Market Prices, Schemes, Camps, Hospitals, Marketplace
        var filterSelectIds = [
            'marketDistrictFilter',
            'schemesDistrictFilter',
            'campsDistrictFilter',
            'hospitalsDistrictFilter',
            'mpDistrictFilter'
        ];
        for (var f = 0; f < filterSelectIds.length; f++) {
            var fEl = document.getElementById(filterSelectIds[f]);
            if (!fEl) continue;
            var prev = fEl.value;
            fEl.innerHTML = '';
            var allOpt = document.createElement('option');
            allOpt.value = '';
            allOpt.textContent = dict.market_filter_all_districts || 'All Districts';
            fEl.appendChild(allOpt);
            for (var k = 0; k < state.districts.length; k++) {
                var dk = state.districts[k];
                var o = document.createElement('option');
                o.value = String(dk.id);
                o.textContent = (state.language === 'ta') ? (dk.name_ta + ' (' + dk.name_en + ')') : (dk.name_en + ' (' + dk.name_ta + ')');
                fEl.appendChild(o);
            }
            if (prev) fEl.value = prev;
        }

        // Required District selects (Weather & Create Marketplace Listing)
        var reqSelectIds = ['weatherDistrictSelect', 'mpInputDistrict'];
        for (var r = 0; r < reqSelectIds.length; r++) {
            var rEl = document.getElementById(reqSelectIds[r]);
            if (!rEl) continue;
            var rPrev = rEl.value || (state.currentUser && state.currentUser.district_id ? String(state.currentUser.district_id) : '3');
            rEl.innerHTML = '';
            for (var m = 0; m < state.districts.length; m++) {
                var dm = state.districts[m];
                var ro = document.createElement('option');
                ro.value = String(dm.id);
                ro.textContent = (state.language === 'ta') ? (dm.name_ta + ' (' + dm.name_en + ')') : (dm.name_en + ' (' + dm.name_ta + ')');
                rEl.appendChild(ro);
            }
            if (rPrev) rEl.value = rPrev;
        }
    }

    /**
     * Start the 60-second resend cooldown timer on the OTP screen.
     */
    function startResendCooldown(seconds) {
        if (state.cooldownTimerId) {
            window.clearInterval(state.cooldownTimerId);
            state.cooldownTimerId = null;
        }

        state.cooldownRemaining = seconds > 0 ? seconds : config.OTP_RESEND_COOLDOWN_SECONDS;

        var btnResend = document.getElementById('btnResendOtp');
        var timerSpan = document.getElementById('otpCooldownSeconds');
        var timerNotice = document.getElementById('otpCooldownNotice');

        function updateTimerUi() {
            if (timerSpan) {
                timerSpan.textContent = state.cooldownRemaining + 's';
            }
            if (state.cooldownRemaining <= 0) {
                if (btnResend) btnResend.disabled = false;
                if (timerNotice) timerNotice.style.display = 'none';
                if (state.cooldownTimerId) {
                    window.clearInterval(state.cooldownTimerId);
                    state.cooldownTimerId = null;
                }
            } else {
                if (btnResend) btnResend.disabled = true;
                if (timerNotice) timerNotice.style.display = 'block';
            }
        }

        updateTimerUi();

        state.cooldownTimerId = window.setInterval(function () {
            state.cooldownRemaining = Math.max(0, state.cooldownRemaining - 1);
            updateTimerUi();
        }, 1000);
    }

    /**
     * Read or clear the 6 OTP digit boxes.
     */
    function getOtpBoxes() {
        return document.querySelectorAll('.otp-digit-input');
    }

    function getEnteredOtpCode() {
        var boxes = getOtpBoxes();
        var code = '';
        for (var i = 0; i < boxes.length; i++) {
            code += (boxes[i].value || '').trim();
        }
        return code;
    }

    function clearOtpBoxes() {
        var boxes = getOtpBoxes();
        for (var i = 0; i < boxes.length; i++) {
            boxes[i].value = '';
        }
        if (boxes.length > 0) {
            boxes[0].focus();
        }
    }

    /**
     * Setup auto-focus, backspace navigation, and 6-digit paste support on OTP boxes.
     */
    function setupOtpInputBoxes() {
        var boxes = getOtpBoxes();

        for (var i = 0; i < boxes.length; i++) {
            (function (index) {
                var box = boxes[index];

                box.addEventListener('input', function (e) {
                    var cleaned = (e.target.value || '').replace(/[^0-9]/g, '');
                    if (cleaned.length > 1) {
                        cleaned = cleaned.charAt(cleaned.length - 1);
                    }
                    e.target.value = cleaned;

                    if (cleaned !== '' && index < boxes.length - 1) {
                        boxes[index + 1].focus();
                    }
                });

                box.addEventListener('keydown', function (e) {
                    if (e.key === 'Backspace' && !box.value && index > 0) {
                        boxes[index - 1].value = '';
                        boxes[index - 1].focus();
                    } else if (e.key === 'ArrowLeft' && index > 0) {
                        boxes[index - 1].focus();
                    } else if (e.key === 'ArrowRight' && index < boxes.length - 1) {
                        boxes[index + 1].focus();
                    }
                });

                box.addEventListener('paste', function (e) {
                    e.preventDefault();
                    var clipboardData = (e.clipboardData || window.clipboardData);
                    if (!clipboardData) return;

                    var pasted = (clipboardData.getData('text') || '').replace(/[^0-9]/g, '');
                    if (!pasted) return;

                    for (var j = 0; j < boxes.length; j++) {
                        boxes[j].value = pasted.charAt(j) || '';
                    }

                    var focusIdx = Math.min(pasted.length, boxes.length - 1);
                    boxes[focusIdx].focus();
                });
            })(i);
        }
    }

    /**
     * Step 1: Request 6-digit Email OTP (POST /api/auth/request-otp).
     */
    function handleRequestOtp(isResend) {
        if (state.isRequestInFlight) return;

        var emailInput = document.getElementById('authEmailInput');
        var email = isResend
            ? state.pendingEmail
            : (emailInput ? emailInput.value.trim().toLowerCase() : '');

        var alertBoxId = isResend ? 'otpAlertBox' : 'loginAlertBox';
        setAlert(alertBoxId, '', 'error');

        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            setAlert(
                alertBoxId,
                state.language === 'ta'
                    ? 'சரியான மின்னஞ்சல் முகவரியை உள்ளிடவும்.'
                    : 'Please enter a valid email address.',
                'error'
            );
            return;
        }

        state.isRequestInFlight = true;
        var dict = getDict();
        var btnReq = document.getElementById('btnRequestOtp');
        var btnReqText = document.getElementById('btnRequestOtpText');
        var btnResend = document.getElementById('btnResendOtp');

        if (btnReq) btnReq.disabled = true;
        if (btnReqText && !isResend) btnReqText.textContent = dict.auth_requesting_otp || 'Sending OTP...';
        if (btnResend) btnResend.disabled = true;

        var endpoint = isResend ? '/auth/resend-otp' : '/auth/request-otp';

        apiFetch(endpoint, 'POST', { email: email }, null).then(function (res) {
            state.isRequestInFlight = false;
            if (btnReq) btnReq.disabled = false;
            if (btnReqText) btnReqText.textContent = dict.auth_get_otp_btn || 'Get OTP';

            if (!res || !res.success) {
                if (res && res.retry_after_seconds) {
                    startResendCooldown(parseInt(res.retry_after_seconds, 10));
                }
                setAlert(
                    alertBoxId,
                    (res && res.message) ? res.message : 'Unable to send OTP.',
                    'error'
                );
                return;
            }

            state.pendingEmail = email;
            var emailChip = document.getElementById('otpTargetEmailDisplay');
            if (emailChip) {
                emailChip.textContent = email;
            }

            clearOtpBoxes();
            startResendCooldown(res.cooldown_seconds || config.OTP_RESEND_COOLDOWN_SECONDS);
            navigateTo('auth-otp');
            setAlert('otpAlertBox', res.message, 'success');
        });
    }

    /**
     * Step 2: Verify 6-digit OTP (POST /api/auth/verify-otp).
     */
    function handleVerifyOtp() {
        if (state.isRequestInFlight) return;

        var otpCode = getEnteredOtpCode();
        setAlert('otpAlertBox', '', 'error');

        if (!/^\d{6}$/.test(otpCode)) {
            setAlert(
                'otpAlertBox',
                state.language === 'ta'
                    ? '6 இலக்க OTP எண்ணை முழுமையாக உள்ளிடவும்.'
                    : 'Please enter all 6 numeric digits of the OTP.',
                'error'
            );
            return;
        }

        state.isRequestInFlight = true;
        var dict = getDict();
        var btnVerify = document.getElementById('btnVerifyOtp');
        var btnVerifyText = document.getElementById('btnVerifyOtpText');
        if (btnVerify) btnVerify.disabled = true;
        if (btnVerifyText) btnVerifyText.textContent = dict.auth_verifying_otp || 'Verifying...';

        var verifyPromise;

        if (nativeBridge && typeof nativeBridge.verifyOtpNative === 'function') {
            // Native Android Keystore path: token is encrypted in Android Keystore and stripped before returning
            verifyPromise = new Promise(function (resolve) {
                window.setTimeout(function () {
                    try {
                        var rawJson = nativeBridge.verifyOtpNative(state.pendingEmail, otpCode);
                        resolve(JSON.parse(rawJson));
                    } catch (e) {
                        resolve({
                            success: false,
                            message: 'Verification error occurred.'
                        });
                    }
                }, 20);
            });
        } else {
            verifyPromise = apiFetch('/auth/verify-otp', 'POST', {
                email: state.pendingEmail,
                otp: otpCode
            }, null).then(function (res) {
                if (res && res.success && !res.requires_registration && res.token) {
                    state.browserDevMemoryToken = res.token;
                    try {
                        if (window.sessionStorage) {
                            window.sessionStorage.setItem('ungalin_nanban_dev_session', res.token);
                        }
                    } catch (e) {
                        // Ignore
                    }
                    delete res.token;
                }
                return res;
            });
        }

        verifyPromise.then(function (res) {
            state.isRequestInFlight = false;
            if (btnVerify) btnVerify.disabled = false;
            if (btnVerifyText) btnVerifyText.textContent = dict.auth_verify_otp_btn || 'Verify OTP';

            if (!res || !res.success) {
                setAlert(
                    'otpAlertBox',
                    (res && res.message) ? res.message : 'Invalid or expired OTP.',
                    'error'
                );
                return;
            }

            if (res.requires_registration) {
                state.verificationReference = res.verification_reference || '';
                var regEmailInput = document.getElementById('regVerifiedEmail');
                if (regEmailInput) {
                    regEmailInput.value = state.pendingEmail;
                }
                var regLangSelect = document.getElementById('regPreferredLanguage');
                if (regLangSelect) {
                    regLangSelect.value = state.language;
                }
                if (state.districts.length === 0) {
                    fetchDistricts();
                }
                setAlert('registerAlertBox', '', 'error');
                navigateTo('auth-register');
                return;
            }

            // Existing user logged in! Load full profile from GET /api/auth/me
            if (res.user) {
                setAuthenticatedUser(res.user);
            }
            loadCurrentUserProfile(true);
        });
    }

    /**
     * Step 3: Complete New User Registration (POST /api/auth/register).
     */
    function handleCompleteRegistration() {
        if (state.isRequestInFlight) return;

        setAlert('registerAlertBox', '', 'error');

        var fullNameEl = document.getElementById('regFullName');
        var mobileEl = document.getElementById('regMobileNumber');
        var districtEl = document.getElementById('regDistrictSelect');
        var langEl = document.getElementById('regPreferredLanguage');
        var termsEl = document.getElementById('regAcceptTerms');

        var fullName = fullNameEl ? fullNameEl.value.trim() : '';
        var mobileNumber = mobileEl ? mobileEl.value.trim() : '';
        var districtId = districtEl && districtEl.value ? parseInt(districtEl.value, 10) : 0;
        var preferredLanguage = langEl ? langEl.value : state.language;
        var acceptedTerms = termsEl ? termsEl.checked : false;

        if (fullName.length < 2) {
            setAlert(
                'registerAlertBox',
                state.language === 'ta'
                    ? 'உங்கள் முழு பெயரை உள்ளிடவும்.'
                    : 'Please enter your full name.',
                'error'
            );
            return;
        }

        if (mobileNumber !== '' && !/^(\+91[\-\s]?)?[6-9]\d{9}$/.test(mobileNumber)) {
            setAlert(
                'registerAlertBox',
                state.language === 'ta'
                    ? 'சரியான 10 இலக்க கைபேசி எண்ணை உள்ளிடவும் அல்லது காலியாக விடவும்.'
                    : 'Please enter a valid 10-digit mobile number or leave it blank.',
                'error'
            );
            return;
        }

        if (!districtId || districtId <= 0) {
            setAlert(
                'registerAlertBox',
                state.language === 'ta'
                    ? 'உங்கள் மாவட்டத்தைத் தேர்ந்தெடுக்கவும்.'
                    : 'Please select your Tamil Nadu district.',
                'error'
            );
            return;
        }

        if (!acceptedTerms) {
            setAlert(
                'registerAlertBox',
                state.language === 'ta'
                    ? 'தனியுரிமைக் கொள்கை மற்றும் விதிமுறைகளை ஏற்றுக்கொள்ளவும்.'
                    : 'Please accept the Privacy Policy and Terms & Conditions.',
                'error'
            );
            return;
        }

        var payload = {
            verification_reference: state.verificationReference,
            full_name: fullName,
            mobile_number: mobileNumber,
            district_id: districtId,
            preferred_language: preferredLanguage,
            accepted_terms: true
        };

        state.isRequestInFlight = true;
        var dict = getDict();
        var btnReg = document.getElementById('btnCompleteRegistration');
        var btnRegText = document.getElementById('btnCompleteRegistrationText');
        if (btnReg) btnReg.disabled = true;
        if (btnRegText) btnRegText.textContent = dict.auth_reg_submitting || 'Creating account...';

        var registerPromise;

        if (nativeBridge && typeof nativeBridge.completeRegistrationNative === 'function') {
            registerPromise = new Promise(function (resolve) {
                window.setTimeout(function () {
                    try {
                        var rawJson = nativeBridge.completeRegistrationNative(JSON.stringify(payload));
                        resolve(JSON.parse(rawJson));
                    } catch (e) {
                        resolve({
                            success: false,
                            message: 'Registration error occurred.'
                        });
                    }
                }, 20);
            });
        } else {
            registerPromise = apiFetch('/auth/register', 'POST', payload, null).then(function (res) {
                if (res && res.success && res.token) {
                    state.browserDevMemoryToken = res.token;
                    try {
                        if (window.sessionStorage) {
                            window.sessionStorage.setItem('ungalin_nanban_dev_session', res.token);
                        }
                    } catch (e) {
                        // Ignore
                    }
                    delete res.token;
                }
                return res;
            });
        }

        registerPromise.then(function (res) {
            state.isRequestInFlight = false;
            if (btnReg) btnReg.disabled = false;
            if (btnRegText) btnRegText.textContent = dict.auth_reg_submit_btn || 'Complete Registration';

            if (!res || !res.success) {
                setAlert(
                    'registerAlertBox',
                    (res && res.message) ? res.message : 'Unable to complete registration.',
                    'error'
                );
                return;
            }

            state.verificationReference = '';
            if (res.user) {
                setAuthenticatedUser(res.user);
            }
            loadCurrentUserProfile(true);
        });
    }

    /**
     * Set authenticated user state and update Dashboard & Profile UI.
     */
    function setAuthenticatedUser(user) {
        if (!user) return;
        state.isAuthenticated = true;
        state.currentUser = user;

        if (user.preferred_language && (user.preferred_language === 'ta' || user.preferred_language === 'en')) {
            if (user.preferred_language !== state.language) {
                applyLanguage(user.preferred_language);
                return;
            }
        }

        renderAuthenticatedUserUi();
    }

    function renderAuthenticatedUserUi() {
        var user = state.currentUser;
        var greetingTitle = document.getElementById('homeUserGreetingTitle');
        var districtSub = document.getElementById('homeUserDistrictSub');
        var dict = getDict();

        if (!user) {
            if (greetingTitle) greetingTitle.textContent = dict.home_welcome_title || '';
            if (districtSub) districtSub.textContent = dict.home_welcome_desc || '';
            return;
        }

        if (greetingTitle) {
            greetingTitle.textContent = (state.language === 'ta')
                ? ('வணக்கம், ' + user.full_name + '! உங்களின் நண்பன் வரவேற்கிறது')
                : ('Welcome, ' + user.full_name + '!');
        }

        var districtText = '';
        if (user.district_name_ta || user.district_name_en) {
            districtText = (state.language === 'ta')
                ? ((user.district_name_ta || user.district_name_en) + ' மாவட்டம் • ')
                : ((user.district_name_en || user.district_name_ta) + ' District • ');
        }

        if (districtSub) {
            districtSub.textContent = districtText + (dict.home_welcome_desc || '');
        }

        var nameBox = document.getElementById('profileNameValue');
        var emailBox = document.getElementById('profileEmailValue');
        var phoneBox = document.getElementById('profilePhoneValue');
        var districtBox = document.getElementById('profileDistrictValue');
        var langBox = document.getElementById('profileLangValue');

        if (nameBox) nameBox.textContent = user.full_name || '—';
        if (emailBox) emailBox.textContent = user.email || '—';
        if (phoneBox) {
            phoneBox.textContent = user.mobile_number
                ? user.mobile_number
                : (state.language === 'ta' ? 'வழங்கப்படவில்லை' : 'Not provided');
        }
        if (districtBox) {
            if (user.district_name_en || user.district_name_ta) {
                districtBox.textContent = (state.language === 'ta')
                    ? ((user.district_name_ta || '') + ' (' + (user.district_name_en || '') + ')')
                    : ((user.district_name_en || '') + ' (' + (user.district_name_ta || '') + ')');
            } else {
                districtBox.textContent = '—';
            }
        }
        if (langBox) {
            langBox.textContent = (user.preferred_language === 'en')
                ? 'English (ஆங்கிலம்)'
                : 'தமிழ் (Tamil)';
        }
    }

    /**
     * Load the authenticated user's profile from GET /api/auth/me.
     */
    function loadCurrentUserProfile(openHomeOnSuccess) {
        var profilePromise;

        if (nativeBridge && typeof nativeBridge.fetchCurrentUserNative === 'function') {
            if (!nativeBridge.hasAuthenticatedSession()) {
                clearLocalAuthStateAndRedirect();
                return;
            }
            profilePromise = new Promise(function (resolve) {
                window.setTimeout(function () {
                    try {
                        var rawJson = nativeBridge.fetchCurrentUserNative();
                        resolve(JSON.parse(rawJson));
                    } catch (e) {
                        resolve({ success: false, httpStatus: 401 });
                    }
                }, 10);
            });
        } else {
            var devToken = state.browserDevMemoryToken;
            if (!devToken) {
                try {
                    if (window.sessionStorage) {
                        devToken = window.sessionStorage.getItem('ungalin_nanban_dev_session');
                    }
                } catch (e) {
                    devToken = null;
                }
            }

            if (!devToken) {
                clearLocalAuthStateAndRedirect();
                return;
            }

            state.browserDevMemoryToken = devToken;
            profilePromise = apiFetch('/auth/me', 'GET', null, {
                'Authorization': 'Bearer ' + devToken
            });
        }

        profilePromise.then(function (res) {
            if (!res || !res.success || !res.user) {
                clearLocalAuthStateAndRedirect();
                return;
            }

            setAuthenticatedUser(res.user);
            if (openHomeOnSuccess) {
                navigateTo('home');
            }
        });
    }

    /**
     * Clear local authentication state securely and redirect to Login.
     */
    function clearLocalAuthStateAndRedirect() {
        state.isAuthenticated = false;
        state.currentUser = null;
        state.verificationReference = '';
        state.browserDevMemoryToken = null;

        try {
            if (nativeBridge && typeof nativeBridge.clearAuthenticatedSession === 'function') {
                nativeBridge.clearAuthenticatedSession();
            }
            if (window.sessionStorage) {
                window.sessionStorage.removeItem('ungalin_nanban_dev_session');
            }
        } catch (e) {
            // Ignore
        }

        navigateTo('auth-login');
    }

    /**
     * Perform Logout (POST /api/auth/logout) and clear Keystore / session state.
     */
    function handleLogout() {
        var logoutPromise;

        if (nativeBridge && typeof nativeBridge.logoutNative === 'function') {
            logoutPromise = new Promise(function (resolve) {
                window.setTimeout(function () {
                    try {
                        var rawJson = nativeBridge.logoutNative();
                        resolve(JSON.parse(rawJson));
                    } catch (e) {
                        resolve({ success: true });
                    }
                }, 10);
            });
        } else {
            var devToken = state.browserDevMemoryToken;
            if (devToken) {
                logoutPromise = apiFetch('/auth/logout', 'POST', {}, {
                    'Authorization': 'Bearer ' + devToken
                });
            } else {
                logoutPromise = Promise.resolve({ success: true });
            }
        }

        logoutPromise.then(function () {
            var dict = getDict();
            notifyUser(dict.profile_logout_msg || 'Logged out securely.');
            clearLocalAuthStateAndRedirect();
        });
    }

    function dismissSplash() {
        var splash = document.getElementById('screen-splash');
        if (splash && splash.classList.contains('active')) {
            splash.classList.remove('active');
        }
    }

    function updateDrivingModeBadge() {
        var badge = document.getElementById('drivingModeBadge');
        if (!badge) return;

        var dict = getDict();

        if (state.drivingModeActive) {
            badge.textContent = dict.driving_mode_active || 'Active';
            badge.className = 'status-tag tag-green';
        } else {
            badge.textContent = dict.driving_mode_inactive || 'Inactive';
            badge.className = 'status-tag tag-orange';
        }
    }

    /**
     * Phase 4: Read native DrivingLocationService telemetry snapshot and update Highway UI.
     * Note: Continuous GPS tracking runs exclusively in the native Kotlin foreground service.
     */
    function refreshDrivingTelemetryUi() {
        if (!nativeBridge || typeof nativeBridge.getDrivingTelemetryStatus !== 'function') {
            return;
        }

        try {
            var raw = nativeBridge.getDrivingTelemetryStatus();
            var t = JSON.parse(raw);

            state.drivingModeActive = Boolean(t.drivingModeActive);
            updateDrivingModeBadge();

            var speedEl = document.getElementById('drivingSpeedValue');
            if (speedEl) speedEl.textContent = String(t.speedKmh || 0);

            var accEl = document.getElementById('drivingAccuracyValue');
            if (accEl) accEl.textContent = String(t.accuracyMeters || 0);

            var gpsTextEl = document.getElementById('gpsStatusText');
            var gpsBadgeEl = document.getElementById('gpsStatusBadge');
            if (gpsTextEl && t.gpsStatus) {
                gpsTextEl.textContent = t.gpsStatus;
            }
            if (gpsBadgeEl) {
                gpsBadgeEl.textContent = t.gpsProviderEnabled ? 'GPS ON' : 'GPS OFF';
                gpsBadgeEl.className = 'status-tag ' + (t.gpsProviderEnabled ? 'tag-green' : 'tag-orange');
            }

            var countBadge = document.getElementById('offlineHazardCountBadge');
            if (countBadge) {
                countBadge.textContent = String(t.offlineHazardCount || 0) + ' Hazards';
            }

            var syncTextEl = document.getElementById('offlineHazardSyncText');
            if (syncTextEl) {
                if (t.lastSyncedAt) {
                    syncTextEl.textContent = (state.language === 'ta')
                        ? ('கடைசி ஒத்திசைவு: ' + t.lastSyncedAt + ' (ஆஃப்லைனில் தயார்)')
                        : ('Last Sync: ' + t.lastSyncedAt + ' (Available Offline)');
                } else {
                    syncTextEl.textContent = (state.language === 'ta')
                        ? 'கடைசி ஒத்திசைவு: இன்னும் ஒத்திசைக்கப்படவில்லை'
                        : 'Last Sync: Not yet synchronized';
                }
            }

            var toggleVoice = document.getElementById('toggleVoiceAlert');
            if (toggleVoice) {
                toggleVoice.checked = Boolean(t.voiceAlertsEnabled);
            }

            var selectWarnLang = document.getElementById('selectWarningLanguage');
            if (selectWarnLang && t.warningLanguage) {
                selectWarnLang.value = t.warningLanguage;
            }

            var permBox = document.getElementById('drivingPermissionNotice');
            if (permBox) {
                if (!t.locationPermissionGranted || !t.gpsProviderEnabled) {
                    permBox.style.display = 'block';
                    var permText = document.getElementById('drivingPermissionText');
                    if (permText) {
                        if (!t.locationPermissionGranted) {
                            permText.textContent = (state.language === 'ta')
                                ? '1 கி.மீ நெடுஞ்சாலை அபாய குரல் எச்சரிக்கைகளைப் பெற இருப்பிட அனுமதி (Location Permission) தேவை.'
                                : 'Location permission is required to detect highway hazards 1 km ahead and speak voice warnings.';
                        } else {
                            permText.textContent = (state.language === 'ta')
                                ? 'உங்கள் தொலைபேசியில் GPS அணைக்கப்பட்டுள்ளது. துல்லியமான எச்சரிக்கைகளுக்கு GPS-ஐ இயக்கவும்.'
                                : 'Device GPS is currently turned off. Please enable GPS for accurate highway warnings.';
                        }
                    }
                } else {
                    permBox.style.display = 'none';
                }
            }

            var liveAlertBox = document.getElementById('highwayLiveAlertBox');
            var liveAlertTitle = document.getElementById('highwayLiveAlertTitle');
            var liveAlertMsg = document.getElementById('highwayLiveAlertMessage');
            if (liveAlertBox && liveAlertTitle && liveAlertMsg) {
                if (t.lastTriggeredHazardTitle && t.lastTriggeredMessage) {
                    liveAlertTitle.textContent = t.lastTriggeredHazardTitle + ' (' + (t.lastTriggeredDistanceMeters || 0) + ' m)';
                    liveAlertMsg.textContent = t.lastTriggeredMessage;
                    liveAlertBox.style.display = 'block';
                } else {
                    liveAlertBox.style.display = 'none';
                }
            }

            // Phase 5: Update Night Driving Check-in UI from native service snapshot
            if (t.nightCheckIn) {
                renderNightCheckInStatus(t.nightCheckIn);
            }
        } catch (e) {
            // Ignore parse error
        }
    }

    /**
     * Phase 5: Render active Night Check-in countdown, escalation state, schedule, and local history.
     */
    function renderNightCheckInStatus(nc) {
        var toggleDrowsy = document.getElementById('toggleDrowsinessAlert');
        if (toggleDrowsy) {
            toggleDrowsy.checked = Boolean(nc.enabled);
        }

        var intervalSelect = document.getElementById('selectNightInterval');
        if (intervalSelect && nc.intervalMinutes) {
            intervalSelect.value = String(nc.intervalMinutes);
        }

        var scheduleSub = document.getElementById('nightScheduleSubtext');
        if (scheduleSub) {
            if (nc.nextScheduledCheckIn) {
                scheduleSub.textContent = (state.language === 'ta')
                    ? ('அடுத்த இரவு நேர சோதனை: ' + nc.nextScheduledCheckIn + ' (11 PM – 4 AM)')
                    : ('Next Scheduled Check-in: ' + nc.nextScheduledCheckIn + ' (11 PM – 4 AM)');
            } else {
                var dict = getDict();
                scheduleSub.textContent = dict.drowsiness_alert_desc || '';
            }
        }

        var activeCard = document.getElementById('nightCheckInActiveCard');
        var promptBlock = document.getElementById('nightCheckInPromptBlock');
        var escalationBlock = document.getElementById('nightEscalationBlock');
        var countdownBadge = document.getElementById('nightCountdownBadge');

        if (activeCard && promptBlock && escalationBlock && countdownBadge) {
            if (nc.state === 'COUNTDOWN_ACTIVE') {
                activeCard.style.display = 'block';
                promptBlock.style.display = 'block';
                escalationBlock.style.display = 'none';
                countdownBadge.textContent = String(nc.countdownSeconds || 0) + 's';
            } else if (nc.state === 'ALARM_ESCALATED') {
                activeCard.style.display = 'block';
                promptBlock.style.display = 'none';
                escalationBlock.style.display = 'block';
                countdownBadge.textContent = 'ALARM';
            } else {
                activeCard.style.display = 'none';
            }
        }

        var historyListEl = document.getElementById('nightCheckInHistoryList');
        if (historyListEl && Array.isArray(nc.history)) {
            if (nc.history.length === 0) {
                var d = getDict();
                historyListEl.textContent = d.night_history_empty || 'No night check-in records yet';
            } else {
                historyListEl.innerHTML = '';
                for (var i = 0; i < nc.history.length; i++) {
                    var item = nc.history[i];
                    var row = document.createElement('div');
                    row.style.padding = '8px 0';
                    row.style.borderBottom = '1px solid var(--border-color)';

                    var dateStr = new Date(item.timestampMillis || Date.now()).toLocaleTimeString();
                    var durSec = ((item.responseDurationMs || 0) / 1000).toFixed(1);
                    row.textContent = '#' + item.checkInId + ' • '
                        + String(item.responseStatus || '').toUpperCase()
                        + ' • ' + durSec + 's'
                        + (item.alarmTriggered ? ' • Alarm Triggered' : '')
                        + ' • ' + dateStr;
                    historyListEl.appendChild(row);
                }
            }
        }
    }

    /**
     * Synchronize active highway hazards from GET /api/hazards/active into local Room SQLite database.
     */
    function handleSyncHazardsNow() {
        var btnSync = document.getElementById('btnSyncHazardsNow');
        if (btnSync) btnSync.disabled = true;

        if (nativeBridge && typeof nativeBridge.syncHazardsNow === 'function') {
            window.setTimeout(function () {
                try {
                    var res = JSON.parse(nativeBridge.syncHazardsNow());
                    notifyUser(res.message || 'Hazard sync finished.');
                } catch (e) {
                    // Ignore
                }
                if (btnSync) btnSync.disabled = false;
                refreshDrivingTelemetryUi();
            }, 20);
            return;
        }

        // Desktop browser preview fallback
        apiFetch('/hazards/active', 'GET', null, null).then(function (res) {
            if (btnSync) btnSync.disabled = false;
            var countBadge = document.getElementById('offlineHazardCountBadge');
            var syncTextEl = document.getElementById('offlineHazardSyncText');

            if (res && res.success && res.data) {
                if (countBadge) countBadge.textContent = String(res.data.count || 0) + ' Hazards';
                if (syncTextEl) {
                    syncTextEl.textContent = (state.language === 'ta')
                        ? ('கடைசி ஒத்திசைவு: ' + (res.data.server_timestamp || 'இப்போது'))
                        : ('Last Sync: ' + (res.data.server_timestamp || 'Just now'));
                }
            }
        });
    }

    function dialEmergencyNumber(number) {
        if (nativeBridge && typeof nativeBridge.openEmergencyDialer === 'function') {
            nativeBridge.openEmergencyDialer(number);
        } else {
            window.location.href = 'tel:' + encodeURIComponent(number);
        }
    }

    function notifyUser(message) {
        if (nativeBridge && typeof nativeBridge.showToast === 'function') {
            nativeBridge.showToast(message);
        }
    }

    function openLegalModal(type) {
        var backdrop = document.getElementById('legalModalBackdrop');
        var titleEl = document.getElementById('legalModalTitle');
        var bodyEl = document.getElementById('legalModalBody');
        var dict = getDict();

        if (!backdrop || !titleEl || !bodyEl) return;

        if (type === 'terms') {
            titleEl.textContent = dict.legal_terms_title || 'Terms & Conditions';
            bodyEl.textContent = dict.legal_terms_body || '';
        } else {
            titleEl.textContent = dict.legal_privacy_title || 'Privacy Policy';
            bodyEl.textContent = dict.legal_privacy_body || '';
        }

        backdrop.classList.add('active');
    }

    function closeLegalModal() {
        var backdrop = document.getElementById('legalModalBackdrop');
        if (backdrop) {
            backdrop.classList.remove('active');
        }
    }

    // =========================================================================
    // PHASE 6: AGRICULTURE, LIVESTOCK, WEATHER, MARKET PRICES & RURAL SERVICES
    // =========================================================================

    state.latestMarketPrices = [];
    state.myLivestock = [];
    state.myReminders = [];
    state.selectedMpPhotosBase64 = [];

    /**
     * Perform an authenticated API request using Android Keystore bridge (`apiRequestNative`)
     * or browser dev memory token when testing in a desktop browser.
     */
    function authApiFetch(endpointPath, method, payload) {
        if (nativeBridge && typeof nativeBridge.apiRequestNative === 'function') {
            return new Promise(function (resolve) {
                window.setTimeout(function () {
                    try {
                        var bodyStr = payload ? JSON.stringify(payload) : '';
                        var raw = nativeBridge.apiRequestNative(endpointPath, method, bodyStr);
                        resolve(JSON.parse(raw));
                    } catch (e) {
                        resolve({
                            success: false,
                            networkError: true,
                            message: 'Network request error.'
                        });
                    }
                }, 15);
            });
        }

        var devToken = state.browserDevMemoryToken;
        if (!devToken && window.sessionStorage) {
            devToken = window.sessionStorage.getItem('ungalin_nanban_dev_session');
        }
        var headers = devToken ? { 'Authorization': 'Bearer ' + devToken } : null;
        return apiFetch(endpointPath, method, payload, headers);
    }

    function saveOfflineCache(cacheKey, dataObj) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem('un_cache_' + cacheKey, JSON.stringify({
                    cachedAt: new Date().toLocaleString(),
                    data: dataObj
                }));
            }
        } catch (e) {
        }
    }

    function loadOfflineCache(cacheKey) {
        try {
            if (window.localStorage) {
                var raw = window.localStorage.getItem('un_cache_' + cacheKey);
                return raw ? JSON.parse(raw) : null;
            }
        } catch (e) {
        }
        return null;
    }

    function dispatchVerifiedNotification(category, title, message, dedupKey) {
        if (nativeBridge && typeof nativeBridge.postVerifiedAlertNotificationNative === 'function') {
            try {
                nativeBridge.postVerifiedAlertNotificationNative(category, title, message, dedupKey);
            } catch (e) {
            }
        }
    }

    function openSafeExternalUrl(url) {
        if (!url || (!/^https?:\/\//i.test(url.trim()))) {
            notifyUser(state.language === 'ta' ? 'செல்லுபடியாகாத இணைய இணைப்பு.' : 'Invalid external URL.');
            return;
        }
        if (nativeBridge && typeof nativeBridge.openExternalUrl === 'function') {
            nativeBridge.openExternalUrl(url.trim());
        } else {
            window.open(url.trim(), '_blank', 'noopener,noreferrer');
        }
    }

    function openMapsDirections(lat, lng, label) {
        var numLat = parseFloat(lat) || 0;
        var numLng = parseFloat(lng) || 0;
        if (nativeBridge && typeof nativeBridge.openMapsLocation === 'function') {
            nativeBridge.openMapsLocation(numLat, numLng, label || 'Location');
        } else {
            var q = (numLat !== 0 || numLng !== 0) ? (numLat + ',' + numLng) : encodeURIComponent(label || 'Tamil Nadu');
            window.open('https://www.google.com/maps/search/?api=1&query=' + q, '_blank', 'noopener,noreferrer');
        }
    }

    // -------------------------------------------------------------------------
    // 2. Weather and Rain Alerts (`GET /api/weather`)
    // -------------------------------------------------------------------------
    function loadWeatherScreen(useDeviceLocation) {
        var errBox = document.getElementById('weatherErrorBox');
        setAlert('weatherErrorBox', '', 'error');

        var districtSelect = document.getElementById('weatherDistrictSelect');
        if (districtSelect && !districtSelect.value && state.currentUser && state.currentUser.district_id) {
            districtSelect.value = String(state.currentUser.district_id);
        }

        var query = '';
        if (useDeviceLocation && nativeBridge && typeof nativeBridge.getLastKnownLocationOnce === 'function') {
            try {
                var locInfo = JSON.parse(nativeBridge.getLastKnownLocationOnce());
                if (locInfo && locInfo.available) {
                    query = '?latitude=' + encodeURIComponent(locInfo.latitude) + '&longitude=' + encodeURIComponent(locInfo.longitude);
                }
            } catch (e) {
            }
        }

        if (!query) {
            var did = (districtSelect && districtSelect.value)
                ? districtSelect.value
                : ((state.currentUser && state.currentUser.district_id) ? state.currentUser.district_id : 3);
            query = '?district_id=' + encodeURIComponent(did);
        }

        apiFetch('/weather' + query, 'GET', null, null).then(function (res) {
            if (!res || !res.success || !res.data) {
                var cached = loadOfflineCache('weather');
                if (cached && cached.data) {
                    setAlert(
                        'weatherErrorBox',
                        (state.language === 'ta'
                            ? 'நேரடி வானிலை இணைப்பு கிடைக்கவில்லை. சேமிக்கப்பட்ட தரவு (' + cached.cachedAt + ') காட்டப்படுகிறது.'
                            : 'Live weather unavailable. Showing cached data from ' + cached.cachedAt + '.'),
                        'error'
                    );
                    renderWeatherData(cached.data);
                } else {
                    setAlert(
                        'weatherErrorBox',
                        (res && res.message)
                            ? res.message
                            : (state.language === 'ta' ? 'வானிலை தகவலைப் பெற முடியவில்லை.' : 'Unable to load weather data.'),
                        'error'
                    );
                }
                return;
            }

            saveOfflineCache('weather', res.data);
            renderWeatherData(res.data);
        });
    }

    function renderWeatherData(data) {
        var loc = data.location || {};
        var cur = data.current || {};
        var prov = data.provider || {};
        var alerts = data.alerts || {};
        var forecast = data.daily_forecast || [];
        var isTa = (state.language === 'ta');

        var headingEl = document.getElementById('weatherLocationHeading');
        if (headingEl) {
            headingEl.textContent = isTa
                ? ((loc.district_name_ta || loc.district_name_en || 'தமிழ்நாடு') + ' வானிலை')
                : ((loc.district_name_en || 'Tamil Nadu') + ' Weather');
        }

        var badgeEl = document.getElementById('weatherConditionBadge');
        if (badgeEl) {
            badgeEl.textContent = isTa ? (cur.condition_ta || cur.condition_en || '—') : (cur.condition_en || '—');
            badgeEl.className = 'status-tag ' + ((alerts.rain_alert_active || alerts.lightning_alert_active) ? 'tag-orange' : 'tag-green');
        }

        var tempEl = document.getElementById('weatherTempValue');
        if (tempEl) tempEl.textContent = (cur.temperature_c !== undefined ? cur.temperature_c : '--') + ' °C';

        var humEl = document.getElementById('weatherHumidityValue');
        if (humEl) humEl.textContent = (cur.humidity_percent !== undefined ? cur.humidity_percent : '--') + ' %';

        var rainEl = document.getElementById('weatherRainProbValue');
        if (rainEl) rainEl.textContent = (cur.rain_probability_percent !== undefined ? cur.rain_probability_percent : '--') + ' %';

        var windEl = document.getElementById('weatherWindValue');
        if (windEl) windEl.textContent = (cur.wind_speed_kmh !== undefined ? cur.wind_speed_kmh : '--') + ' km/h';

        var metaEl = document.getElementById('weatherMetaFooter');
        if (metaEl) {
            var lightningSupportText = isTa
                ? (prov.lightning_support_note_ta || '')
                : (prov.lightning_support_note_en || '');
            metaEl.textContent = (isTa ? 'ஆதாரம்: ' : 'Source: ') + (prov.name || 'Open-Meteo')
                + ' • ' + (isTa ? 'கடைசி புதுப்பிப்பு: ' : 'Last Updated: ') + (prov.last_updated || '')
                + (lightningSupportText ? (' • ' + lightningSupportText) : '');
        }

        var alertBox = document.getElementById('weatherActiveAlertsBox');
        if (alertBox) {
            alertBox.innerHTML = '';
            var items = Array.isArray(alerts.items) ? alerts.items : [];
            if (items.length > 0 || alerts.rain_alert_active || alerts.lightning_alert_active) {
                alertBox.style.display = 'block';
                var header = document.createElement('div');
                header.className = 'info-card-header';
                var hTitle = document.createElement('strong');
                hTitle.style.color = 'var(--orange-primary)';
                hTitle.textContent = alerts.lightning_alert_active
                    ? (isTa ? '⚡ இடி மின்னல் மற்றும் மழை முன்னறிவிப்பு' : '⚡ Thunderstorm & Rain Forecast Advisory')
                    : (isTa ? '🌧 மழை முன்னறிவிப்பு எச்சரிக்கை' : '🌧 Rain Forecast Advisory');
                header.appendChild(hTitle);
                alertBox.appendChild(header);

                for (var i = 0; i < items.length; i++) {
                    var a = items[i];
                    var p = document.createElement('p');
                    p.className = 'info-card-desc';
                    p.style.marginBottom = '6px';
                    p.textContent = isTa ? (a.message_ta || a.message_en) : (a.message_en || a.message_ta);
                    alertBox.appendChild(p);
                }

                var metaP = document.createElement('p');
                metaP.style.fontSize = '0.78rem';
                metaP.style.color = 'var(--text-muted)';
                metaP.textContent = (isTa ? 'முன்னறிவிப்பு நேரம்: ' : 'Forecast Time: ') + (alerts.forecast_time || '')
                    + ' • ' + (isTa ? 'ஆதாரம்: ' : 'Alert Source: ') + (alerts.source || prov.alert_source || '')
                    + ' • ' + (isTa ? 'புதுப்பிக்கப்பட்டது: ' : 'Updated: ') + (alerts.last_updated || '');
                alertBox.appendChild(metaP);

                // Dispatch native Android notification once per day per district
                var firstMsg = items[0]
                    ? (isTa ? items[0].message_ta : items[0].message_en)
                    : (isTa ? 'உங்கள் மாவட்டத்தில் மழை பெய்ய வாய்ப்புள்ளது.' : 'Rain forecast for your selected district.');
                dispatchVerifiedNotification(
                    alerts.lightning_alert_active ? 'lightning' : 'rain',
                    hTitle.textContent,
                    firstMsg,
                    'weather_' + (loc.district_id || 'loc') + '_' + (alerts.forecast_time || '')
                );
            } else {
                alertBox.style.display = 'block';
                var dict = getDict();
                var okP = document.createElement('p');
                okP.className = 'info-card-desc';
                okP.style.marginBottom = '0';
                okP.textContent = dict.weather_no_active_alerts || 'No active weather alerts.';
                alertBox.appendChild(okP);
            }
        }

        var fList = document.getElementById('weatherForecastList');
        if (fList) {
            fList.innerHTML = '';
            for (var d = 0; d < forecast.length; d++) {
                var day = forecast[d];
                var row = document.createElement('div');
                row.className = 'setting-row';
                var left = document.createElement('div');
                var dTitle = document.createElement('strong');
                dTitle.textContent = day.date + ' — ' + (isTa ? (day.condition_ta || day.condition_en) : day.condition_en);
                var dSub = document.createElement('div');
                dSub.style.fontSize = '0.82rem';
                dSub.style.color = 'var(--text-muted)';
                dSub.textContent = (isTa ? 'மழை வாய்ப்பு: ' : 'Rain Prob: ') + day.rain_probability_percent + '% (' + day.precipitation_sum_mm + ' mm)'
                    + (day.thunderstorm_forecast ? (isTa ? ' • ⚡ இடி மின்னல் வாய்ப்பு' : ' • ⚡ Thunderstorm risk') : '');
                left.appendChild(dTitle);
                left.appendChild(dSub);

                var right = document.createElement('span');
                right.className = 'status-tag ' + (day.rain_probability_percent >= 60 ? 'tag-orange' : 'tag-green');
                right.textContent = day.temp_min_c + '°C – ' + day.temp_max_c + '°C';

                row.appendChild(left);
                row.appendChild(right);
                fList.appendChild(row);
            }
        }
    }

    // -------------------------------------------------------------------------
    // 3 & 4. Market Prices & Daily 6:30 AM Spoken Market Prices
    // -------------------------------------------------------------------------
    function loadMarketPricesScreen() {
        var toggleDaily = document.getElementById('toggleDailySpokenPrices');
        if (toggleDaily && nativeBridge && typeof nativeBridge.isDailySpokenPricesEnabled === 'function') {
            try {
                toggleDaily.checked = Boolean(nativeBridge.isDailySpokenPricesEnabled());
            } catch (e) {
            }
        }

        var prodEl = document.getElementById('marketProductFilter');
        var distEl = document.getElementById('marketDistrictFilter');
        var sortEl = document.getElementById('marketSortSelect');
        var searchEl = document.getElementById('marketNameSearchInput');

        var params = ['limit=50'];
        if (prodEl && prodEl.value) params.push('product_name=' + encodeURIComponent(prodEl.value));
        if (distEl && distEl.value) params.push('district_id=' + encodeURIComponent(distEl.value));
        if (sortEl && sortEl.value) params.push('sort=' + encodeURIComponent(sortEl.value));
        if (searchEl && searchEl.value.trim()) params.push('market_name=' + encodeURIComponent(searchEl.value.trim()));

        setAlert('marketAlertBanner', '', 'error');

        apiFetch('/market-prices?' + params.join('&'), 'GET', null, null).then(function (res) {
            if (!res || !res.success || !res.data) {
                var cached = loadOfflineCache('market_prices');
                if (cached && Array.isArray(cached.data)) {
                    setAlert(
                        'marketAlertBanner',
                        state.language === 'ta'
                            ? ('ஆஃப்லைன் சேமிக்கப்பட்ட சந்தை விலைகள் (' + cached.cachedAt + ')')
                            : ('Offline cached market prices (' + cached.cachedAt + ')'),
                        'error'
                    );
                    state.latestMarketPrices = cached.data;
                    renderMarketPricesList(cached.data);
                } else {
                    state.latestMarketPrices = [];
                    renderMarketPricesList([]);
                }
                return;
            }

            var items = Array.isArray(res.data.items) ? res.data.items : [];
            state.latestMarketPrices = items;
            saveOfflineCache('market_prices', items);
            renderMarketPricesList(items);

            if (items.length > 0) {
                var top = items[0];
                dispatchVerifiedNotification(
                    'market',
                    state.language === 'ta' ? 'புதிய சந்தை விலை புதுப்பிப்பு' : 'Verified Market Price Update',
                    (top.market_name || '') + ': ₹' + top.price + ' (' + top.price_date + ')',
                    'market_latest_' + top.id + '_' + top.price_date
                );
            }
        });
    }

    function formatProductLabel(code) {
        var isTa = (state.language === 'ta');
        switch ((code || '').toLowerCase()) {
            case 'goat': return isTa ? 'ஆடு (Goat)' : 'Goat (ஆடு)';
            case 'cow': return isTa ? 'மாடு (Cow)' : 'Cow (மாடு)';
            case 'chicken': return isTa ? 'கோழி (Chicken)' : 'Chicken (கோழி)';
            case 'paddy': return isTa ? 'நெல் (Paddy)' : 'Paddy (நெல்)';
            case 'red_chilli': return isTa ? 'வரமிளகாய் (Red Chilli)' : 'Red Chilli (வரமிளகாய்)';
            default: return code || '';
        }
    }

    function formatUnitLabel(unitCode) {
        var isTa = (state.language === 'ta');
        switch (unitCode) {
            case 'per_kg': return isTa ? '1 கிலோ (Per Kg)' : 'Per Kg (1 கிலோ)';
            case 'per_quintal': return isTa ? '1 குவிண்டால் / 100 Kg (Per Quintal)' : 'Per Quintal / 100 Kg (1 குவிண்டால்)';
            case 'per_animal': return isTa ? '1 கால்நடை (Per Animal)' : 'Per Animal (1 கால்நடை)';
            default: return unitCode || '';
        }
    }

    function renderMarketPricesList(items) {
        var container = document.getElementById('marketPricesContainer');
        if (!container) return;
        container.innerHTML = '';

        var isTa = (state.language === 'ta');

        if (!items || items.length === 0) {
            var emptyCard = document.createElement('div');
            emptyCard.className = 'info-card';
            emptyCard.style.textAlign = 'center';
            var emptyTitle = document.createElement('h3');
            emptyTitle.className = 'info-card-title';
            emptyTitle.textContent = isTa
                ? 'சந்தை விலை தற்போது கிடைக்கவில்லை.'
                : 'Market price not available.';
            var emptySub = document.createElement('p');
            emptySub.className = 'info-card-desc';
            emptySub.style.marginTop = '6px';
            emptySub.style.marginBottom = '0';
            emptySub.textContent = isTa
                ? 'Market price not available. (சந்தை விலை தற்போது கிடைக்கவில்லை.)'
                : 'சந்தை விலை தற்போது கிடைக்கவில்லை. (Market price not available.)';
            emptyCard.appendChild(emptyTitle);
            emptyCard.appendChild(emptySub);
            container.appendChild(emptyCard);
            return;
        }

        // Group history by product + market_name so users can view price history when multiple dates exist
        var historyMap = {};
        for (var h = 0; h < items.length; h++) {
            var rec = items[h];
            var key = (rec.product_name || '') + '::' + (rec.market_name || '');
            if (!historyMap[key]) historyMap[key] = [];
            historyMap[key].push(rec);
        }

        for (var i = 0; i < items.length; i++) {
            var item = items[i];
            var card = document.createElement('article');
            card.className = 'info-card';

            var header = document.createElement('div');
            header.className = 'info-card-header';

            var title = document.createElement('h3');
            title.className = 'info-card-title';
            title.textContent = formatProductLabel(item.product_name) + ' — ' + (item.market_name || '');

            var priceBadge = document.createElement('span');
            priceBadge.className = 'status-tag tag-green';
            priceBadge.style.fontSize = '1.05rem';
            priceBadge.textContent = '₹' + Number(item.price || 0).toLocaleString('en-IN') + ' / ' + formatUnitLabel(item.unit);

            header.appendChild(title);
            header.appendChild(priceBadge);
            card.appendChild(header);

            var distName = isTa ? (item.district_name_ta || item.district_name_en) : (item.district_name_en || item.district_name_ta);
            var details = document.createElement('p');
            details.className = 'info-card-desc';
            details.style.marginBottom = '6px';
            details.textContent = (isTa ? 'மாவட்டம்: ' : 'District: ') + (distName || '—')
                + ' • ' + (isTa ? 'அலகு: ' : 'Unit: ') + formatUnitLabel(item.unit)
                + ' • ' + (isTa ? 'விலை தேதி: ' : 'Price Date: ') + (item.price_date || '—');
            card.appendChild(details);

            var meta = document.createElement('p');
            meta.style.fontSize = '0.8rem';
            meta.style.color = 'var(--text-muted)';
            meta.style.marginBottom = '0';
            meta.textContent = (isTa ? 'ஆதாரம்: ' : 'Source: ') + (item.source || '—')
                + ' • ' + (isTa ? 'கடைசி புதுப்பிப்பு: ' : 'Last Updated: ') + (item.updated_at || item.price_date || '—');
            card.appendChild(meta);

            var hKey = (item.product_name || '') + '::' + (item.market_name || '');
            var relatedHistory = historyMap[hKey] || [];
            if (relatedHistory.length > 1 && relatedHistory[0].id === item.id) {
                var histBox = document.createElement('div');
                histBox.style.marginTop = '10px';
                histBox.style.paddingTop = '8px';
                histBox.style.borderTop = '1px solid var(--border-color)';
                histBox.style.fontSize = '0.82rem';
                var histTitle = document.createElement('strong');
                histTitle.textContent = isTa ? 'முந்தைய விலை வரலாறு (Price History): ' : 'Price History: ';
                histBox.appendChild(histTitle);

                var parts = [];
                for (var r = 1; r < Math.min(relatedHistory.length, 5); r++) {
                    parts.push(relatedHistory[r].price_date + ': ₹' + Number(relatedHistory[r].price).toLocaleString('en-IN'));
                }
                var spanHist = document.createElement('span');
                spanHist.textContent = parts.join(' | ');
                histBox.appendChild(spanHist);
                card.appendChild(histBox);
            }

            container.appendChild(card);
        }
    }

    function handleSpeakMarketPricesNow() {
        var items = state.latestMarketPrices || [];
        var jsonStr = JSON.stringify(items);

        if (nativeBridge && typeof nativeBridge.speakMarketPricesNow === 'function') {
            try {
                var res = JSON.parse(nativeBridge.speakMarketPricesNow(jsonStr, state.language));
                if (res && res.spokenText) {
                    notifyUser(res.spokenText);
                }
            } catch (e) {
            }
            return;
        }

        // Browser SpeechSynthesis fallback
        var isTa = (state.language === 'ta');
        var text = '';
        if (items.length === 0) {
            text = isTa
                ? 'காலை வணக்கம். இன்றைய சரிபார்க்கப்பட்ட சந்தை விலைகள் இன்னும் புதுப்பிக்கப்படவில்லை.'
                : 'Good morning. Verified market prices have not yet been updated.';
        } else {
            text = isTa ? 'காலை வணக்கம். இன்றைய சந்தை விலைகள். ' : 'Good morning. Verified market prices. ';
            for (var i = 0; i < Math.min(5, items.length); i++) {
                var it = items[i];
                text += (it.market_name || '') + ' ' + formatProductLabel(it.product_name) + ' ₹' + it.price + ' (' + it.price_date + '). ';
            }
        }
        notifyUser(text);
        if (window.speechSynthesis && window.SpeechSynthesisUtterance) {
            var u = new window.SpeechSynthesisUtterance(text);
            u.lang = isTa ? 'ta-IN' : 'en-IN';
            window.speechSynthesis.speak(u);
        }
    }

    // -------------------------------------------------------------------------
    // 5. Government Schemes (`GET /api/schemes`)
    // -------------------------------------------------------------------------
    function loadSchemesScreen() {
        var deptEl = document.getElementById('schemesDepartmentFilter');
        var distEl = document.getElementById('schemesDistrictFilter');
        var searchEl = document.getElementById('schemesSearchInput');
        var activeEl = document.getElementById('schemesActiveOnlyCheck');

        var params = ['limit=40'];
        if (deptEl && deptEl.value) params.push('department=' + encodeURIComponent(deptEl.value));
        if (distEl && distEl.value) params.push('district_id=' + encodeURIComponent(distEl.value));
        if (searchEl && searchEl.value.trim()) params.push('search=' + encodeURIComponent(searchEl.value.trim()));
        params.push('active_only=' + ((activeEl && !activeEl.checked) ? '0' : '1'));

        apiFetch('/schemes?' + params.join('&'), 'GET', null, null).then(function (res) {
            var container = document.getElementById('schemesListContainer');
            if (!container) return;

            if (!res || !res.success || !res.data) {
                var cached = loadOfflineCache('schemes');
                if (cached && Array.isArray(cached.data)) {
                    renderSchemesList(cached.data);
                } else {
                    renderSchemesList([]);
                }
                return;
            }

            if (deptEl && Array.isArray(res.data.departments) && deptEl.options.length <= 1) {
                for (var d = 0; d < res.data.departments.length; d++) {
                    var deptName = res.data.departments[d];
                    if (deptName) {
                        var opt = document.createElement('option');
                        opt.value = deptName;
                        opt.textContent = deptName;
                        deptEl.appendChild(opt);
                    }
                }
            }

            var items = Array.isArray(res.data.items) ? res.data.items : [];
            saveOfflineCache('schemes', items);
            renderSchemesList(items);
        });
    }

    function renderSchemesList(items) {
        var container = document.getElementById('schemesListContainer');
        if (!container) return;
        container.innerHTML = '';
        var isTa = (state.language === 'ta');
        var dict = getDict();

        if (!items || items.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'info-card';
            empty.textContent = dict.schemes_empty_state || 'No verified government schemes found.';
            container.appendChild(empty);
            return;
        }

        for (var i = 0; i < items.length; i++) {
            (function (scheme) {
                var card = document.createElement('article');
                card.className = 'info-card';

                var header = document.createElement('div');
                header.className = 'info-card-header';
                var title = document.createElement('h3');
                title.className = 'info-card-title';
                title.textContent = scheme.scheme_title || '';

                var badge = document.createElement('span');
                badge.className = 'status-tag ' + (scheme.scheme_active_state === 'expired' ? 'tag-orange' : 'tag-green');
                badge.textContent = scheme.scheme_active_state === 'expired'
                    ? (isTa ? 'காலாவதியானது (Expired)' : 'Expired')
                    : (isTa ? 'செயலில் உள்ளது (Active)' : 'Active');

                header.appendChild(title);
                header.appendChild(badge);
                card.appendChild(header);

                var deptP = document.createElement('p');
                deptP.style.fontWeight = '600';
                deptP.style.color = 'var(--orange-primary)';
                deptP.style.marginBottom = '6px';
                var distLabel = scheme.district_id
                    ? (isTa ? (scheme.district_name_ta || scheme.district_name_en) : scheme.district_name_en)
                    : (isTa ? 'தமிழ்நாடு முழுவதும் (All Districts)' : 'All 38 Tamil Nadu Districts');
                deptP.textContent = (scheme.department || '') + ' • ' + distLabel;
                card.appendChild(deptP);

                var descP = document.createElement('p');
                descP.className = 'info-card-desc';
                descP.textContent = scheme.description || '';
                card.appendChild(descP);

                var eligP = document.createElement('p');
                eligP.className = 'info-card-desc';
                eligP.innerHTML = '<strong>' + (isTa ? 'தகுதி (Eligibility): ' : 'Eligibility: ') + '</strong>';
                var eligSpan = document.createElement('span');
                eligSpan.textContent = scheme.eligibility || '—';
                eligP.appendChild(eligSpan);
                card.appendChild(eligP);

                var benP = document.createElement('p');
                benP.className = 'info-card-desc';
                benP.innerHTML = '<strong>' + (isTa ? 'பயன்கள் (Benefits): ' : 'Benefits: ') + '</strong>';
                var benSpan = document.createElement('span');
                benSpan.textContent = scheme.benefits || '—';
                benP.appendChild(benSpan);
                card.appendChild(benP);

                var metaP = document.createElement('p');
                metaP.style.fontSize = '0.8rem';
                metaP.style.color = 'var(--text-muted)';
                metaP.style.marginBottom = '10px';
                metaP.textContent = (isTa ? 'கடைசி தேதி (Deadline): ' : 'Application Deadline: ')
                    + (scheme.end_date || (isTa ? 'தொடர் திட்டம் (Ongoing)' : 'Ongoing'))
                    + ' • ' + (isTa ? 'சரிபார்க்கப்பட்ட தேதி: ' : 'Last Verified: ') + (scheme.last_verified_date || '—')
                    + ' • ' + (isTa ? 'ஆதாரம்: ' : 'Source: ') + (scheme.source_url || '—');
                card.appendChild(metaP);

                var targetUrl = scheme.application_url || scheme.source_url;
                if (targetUrl && /^https?:\/\//i.test(targetUrl)) {
                    var btnLink = document.createElement('button');
                    btnLink.type = 'button';
                    btnLink.className = 'btn-touch btn-green';
                    btnLink.textContent = dict.schemes_apply_btn || 'Open Official Application Link';
                    btnLink.addEventListener('click', function () {
                        openSafeExternalUrl(targetUrl);
                    });
                    card.appendChild(btnLink);
                }

                container.appendChild(card);
            })(items[i]);
        }
    }

    // -------------------------------------------------------------------------
    // 6. Vaccination Camps (`GET /api/vaccination-camps`)
    // -------------------------------------------------------------------------
    function loadVaccinationCampsScreen() {
        var distEl = document.getElementById('campsDistrictFilter');
        var animEl = document.getElementById('campsAnimalFilter');
        var dateEl = document.getElementById('campsDateFilter');

        var params = ['limit=40'];
        if (distEl && distEl.value) params.push('district_id=' + encodeURIComponent(distEl.value));
        if (animEl && animEl.value) params.push('animal_type=' + encodeURIComponent(animEl.value));
        if (dateEl && dateEl.value) params.push('camp_date=' + encodeURIComponent(dateEl.value));

        apiFetch('/vaccination-camps?' + params.join('&'), 'GET', null, null).then(function (res) {
            if (!res || !res.success || !res.data) {
                var cached = loadOfflineCache('vaccination_camps');
                renderVaccinationCampsList((cached && Array.isArray(cached.data)) ? cached.data : []);
                return;
            }
            var items = Array.isArray(res.data.items) ? res.data.items : [];
            saveOfflineCache('vaccination_camps', items);
            renderVaccinationCampsList(items);
        });
    }

    function renderVaccinationCampsList(items) {
        var container = document.getElementById('campsListContainer');
        if (!container) return;
        container.innerHTML = '';
        var isTa = (state.language === 'ta');
        var dict = getDict();

        if (!items || items.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'info-card';
            empty.textContent = dict.camps_empty_state || 'No vaccination camps found.';
            container.appendChild(empty);
            return;
        }

        for (var i = 0; i < items.length; i++) {
            (function (camp) {
                var card = document.createElement('article');
                card.className = 'info-card';

                var isExpired = (camp.display_status === 'expired');

                var header = document.createElement('div');
                header.className = 'info-card-header';
                var title = document.createElement('h3');
                title.className = 'info-card-title';
                title.textContent = camp.camp_title || '';

                var badge = document.createElement('span');
                badge.className = 'status-tag ' + (isExpired ? 'tag-danger' : 'tag-green');
                badge.textContent = isExpired
                    ? (isTa ? 'முடிவடைந்தது (Expired)' : 'Expired')
                    : (camp.display_status === 'today'
                        ? (isTa ? 'இன்று (Today)' : 'Today')
                        : (isTa ? 'வரவிருக்கும் முகாம் (Upcoming)' : 'Upcoming'));

                header.appendChild(title);
                header.appendChild(badge);
                card.appendChild(header);

                var distName = isTa ? (camp.district_name_ta || camp.district_name_en) : camp.district_name_en;
                var infoP = document.createElement('p');
                infoP.className = 'info-card-desc';
                infoP.textContent = (isTa ? 'தடுப்பூசி / சேவை: ' : 'Vaccine/Service: ') + (camp.vaccine_name || '')
                    + ' • ' + (isTa ? 'கால்நடை: ' : 'Animal: ') + (camp.animal_type || '')
                    + ' • ' + (isTa ? 'மாவட்டம்: ' : 'District: ') + (distName || '');
                card.appendChild(infoP);

                var venueP = document.createElement('p');
                venueP.className = 'info-card-desc';
                venueP.textContent = (isTa ? 'இடம் (Venue): ' : 'Venue: ') + (camp.venue || '')
                    + ' • ' + (isTa ? 'தேதி: ' : 'Date: ') + (camp.camp_date || '')
                    + ' (' + (camp.start_time || '') + ' – ' + (camp.end_time || '') + ')';
                card.appendChild(venueP);

                var orgP = document.createElement('p');
                orgP.style.fontSize = '0.82rem';
                orgP.style.color = 'var(--text-muted)';
                orgP.style.marginBottom = '10px';
                orgP.textContent = (isTa ? 'அமைப்பாளர்: ' : 'Organizer: ') + (camp.organizer || '')
                    + ' • ' + (isTa ? 'தொடர்பு எண்: ' : 'Contact: ') + (camp.contact_number || '');
                card.appendChild(orgP);

                var btnStack = document.createElement('div');
                btnStack.className = 'button-stack';

                var btnMaps = document.createElement('button');
                btnMaps.type = 'button';
                btnMaps.className = 'btn-touch btn-outline';
                btnMaps.textContent = '📍 ' + (dict.camps_open_maps_btn || 'Open in Maps');
                btnMaps.addEventListener('click', function () {
                    openMapsDirections(camp.latitude, camp.longitude, (camp.venue || '') + ', ' + (camp.district_name_en || ''));
                });
                btnStack.appendChild(btnMaps);

                if (camp.contact_number) {
                    var btnCall = document.createElement('button');
                    btnCall.type = 'button';
                    btnCall.className = 'btn-touch btn-green';
                    btnCall.textContent = '📞 ' + camp.contact_number;
                    btnCall.addEventListener('click', function () {
                        dialEmergencyNumber(camp.contact_number);
                    });
                    btnStack.appendChild(btnCall);
                }

                if (!isExpired) {
                    var btnRem = document.createElement('button');
                    btnRem.type = 'button';
                    btnRem.className = 'btn-touch btn-orange';
                    btnRem.textContent = '🔔 ' + (dict.camps_add_reminder_btn || 'Add Reminder');
                    btnRem.addEventListener('click', function () {
                        if (nativeBridge && typeof nativeBridge.scheduleVaccinationCampReminderNative === 'function') {
                            nativeBridge.scheduleVaccinationCampReminderNative(
                                parseInt(camp.id, 10) || 1,
                                camp.camp_title || '',
                                camp.vaccine_name || '',
                                camp.venue || '',
                                camp.camp_date || '',
                                camp.start_time || '09:00'
                            );
                        }
                        notifyUser(isTa
                            ? 'தடுப்பூசி முகாம் நினைவூட்டல் அமைக்கப்பட்டது!'
                            : 'Vaccination camp reminder scheduled!');
                    });
                    btnStack.appendChild(btnRem);
                }

                card.appendChild(btnStack);
                container.appendChild(card);
            })(items[i]);
        }
    }

    // -------------------------------------------------------------------------
    // 7. Veterinary Hospitals (`GET /api/veterinary-hospitals`)
    // -------------------------------------------------------------------------
    function loadVeterinaryHospitalsScreen(useNearbyLocation) {
        var distEl = document.getElementById('hospitalsDistrictFilter');
        var searchEl = document.getElementById('hospitalsSearchInput');

        var params = ['limit=40'];
        if (distEl && distEl.value) params.push('district_id=' + encodeURIComponent(distEl.value));
        if (searchEl && searchEl.value.trim()) params.push('search=' + encodeURIComponent(searchEl.value.trim()));

        if (useNearbyLocation || (nativeBridge && typeof nativeBridge.getLastKnownLocationOnce === 'function')) {
            try {
                if (nativeBridge && typeof nativeBridge.getLastKnownLocationOnce === 'function') {
                    var loc = JSON.parse(nativeBridge.getLastKnownLocationOnce());
                    if (loc && loc.available) {
                        params.push('latitude=' + encodeURIComponent(loc.latitude));
                        params.push('longitude=' + encodeURIComponent(loc.longitude));
                    } else if (useNearbyLocation) {
                        notifyUser(state.language === 'ta'
                            ? 'இருப்பிட அனுமதி இருந்தால் தூரம் கணக்கிடப்படும். மாவட்ட வாரியாகப் பட்டியலிடப்படுகிறது.'
                            : 'Enable location permission to sort by distance. Showing district directory.');
                    }
                }
            } catch (e) {
            }
        }

        apiFetch('/veterinary-hospitals?' + params.join('&'), 'GET', null, null).then(function (res) {
            if (!res || !res.success || !res.data) {
                var cached = loadOfflineCache('vet_hospitals');
                renderVeterinaryHospitalsList((cached && Array.isArray(cached.data)) ? cached.data : []);
                return;
            }
            var items = Array.isArray(res.data.items) ? res.data.items : [];
            saveOfflineCache('vet_hospitals', items);
            renderVeterinaryHospitalsList(items);
        });
    }

    function renderVeterinaryHospitalsList(items) {
        var container = document.getElementById('hospitalsListContainer');
        if (!container) return;
        container.innerHTML = '';
        var isTa = (state.language === 'ta');
        var dict = getDict();

        if (!items || items.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'info-card';
            empty.textContent = dict.vet_hosp_empty_state || 'No veterinary hospitals found.';
            container.appendChild(empty);
            return;
        }

        for (var i = 0; i < items.length; i++) {
            (function (hosp) {
                var card = document.createElement('article');
                card.className = 'info-card';

                var header = document.createElement('div');
                header.className = 'info-card-header';
                var title = document.createElement('h3');
                title.className = 'info-card-title';
                title.textContent = hosp.hospital_name || '';

                var badge = document.createElement('span');
                badge.className = 'status-tag tag-green';
                if (hosp.distance_km !== null && hosp.distance_km !== undefined) {
                    badge.textContent = hosp.distance_km + ' km';
                } else {
                    badge.textContent = isTa ? (hosp.district_name_ta || hosp.district_name_en) : hosp.district_name_en;
                }

                header.appendChild(title);
                header.appendChild(badge);
                card.appendChild(header);

                var addrP = document.createElement('p');
                addrP.className = 'info-card-desc';
                addrP.textContent = (isTa ? 'முகவரி: ' : 'Address: ') + (hosp.address || '')
                    + ' (' + (isTa ? (hosp.district_name_ta || hosp.district_name_en) : hosp.district_name_en) + ')';
                card.appendChild(addrP);

                var hoursP = document.createElement('p');
                hoursP.className = 'info-card-desc';
                hoursP.textContent = (isTa ? 'செயல்படும் நேரம் (Opening Hours): ' : 'Recorded Opening Hours: ')
                    + (hosp.opening_hours || '—')
                    + (hosp.services ? (' • ' + (isTa ? 'சேவைகள்: ' : 'Services: ') + hosp.services) : '');
                card.appendChild(hoursP);

                var btnStack = document.createElement('div');
                btnStack.className = 'button-stack';

                if (hosp.phone_number) {
                    var btnCall = document.createElement('button');
                    btnCall.type = 'button';
                    btnCall.className = 'btn-touch btn-green';
                    btnCall.textContent = '📞 ' + (isTa ? 'மருத்துவமனையை அழை (' : 'Call Hospital (') + hosp.phone_number + ')';
                    btnCall.addEventListener('click', function () {
                        dialEmergencyNumber(hosp.phone_number);
                    });
                    btnStack.appendChild(btnCall);
                }

                var btnDir = document.createElement('button');
                btnDir.type = 'button';
                btnDir.className = 'btn-touch btn-outline';
                btnDir.textContent = '🗺️ ' + (isTa ? 'வரைபட வழிகாட்டி (Open Directions)' : 'Open Directions in Maps');
                btnDir.addEventListener('click', function () {
                    openMapsDirections(hosp.latitude, hosp.longitude, hosp.hospital_name + ', ' + hosp.address);
                });
                btnStack.appendChild(btnDir);

                card.appendChild(btnStack);
                container.appendChild(card);
            })(items[i]);
        }
    }

    function loadNearbyMechanics() {
        var container = document.getElementById('mechanicsListContainer');
        if (!container) return;
        apiFetch('/mechanics?limit=25', 'GET', null, null).then(function (res) {
            container.innerHTML = '';
            var items = (res && res.success && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
            if (items.length === 0) {
                var empty = document.createElement('div');
                empty.className = 'info-card';
                empty.textContent = state.language === 'ta'
                    ? 'பழுதுபார்ப்போர் விவரங்கள் தற்போது கிடைக்கவில்லை.'
                    : 'No mechanic records available right now.';
                container.appendChild(empty);
                return;
            }
            for (var i = 0; i < items.length; i++) {
                (function (m) {
                    var card = document.createElement('article');
                    card.className = 'info-card';
                    var h = document.createElement('h3');
                    h.className = 'info-card-title';
                    h.textContent = m.shop_name + ' (' + m.service_type + ')';
                    var p = document.createElement('p');
                    p.className = 'info-card-desc';
                    p.textContent = (m.address || '') + ' • ' + (m.opening_hours || '');
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn-touch btn-orange';
                    btn.textContent = '📞 ' + m.phone_number;
                    btn.addEventListener('click', function () {
                        dialEmergencyNumber(m.phone_number);
                    });
                    card.appendChild(h);
                    card.appendChild(p);
                    card.appendChild(btn);
                    container.appendChild(card);
                })(items[i]);
            }
        });
    }

    // -------------------------------------------------------------------------
    // 9. Livestock Marketplace (`GET/POST/PUT /api/marketplace/...`)
    // -------------------------------------------------------------------------
    function switchMarketplaceTab(tabName) {
        var tabs = document.querySelectorAll('[data-mp-tab]');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].classList.toggle('active', tabs[i].getAttribute('data-mp-tab') === tabName);
        }

        var browsePane = document.getElementById('mpTabBrowse');
        var createPane = document.getElementById('mpTabCreate');
        var myPane = document.getElementById('mpTabMyListings');

        if (browsePane) browsePane.style.display = (tabName === 'browse') ? 'block' : 'none';
        if (createPane) createPane.style.display = (tabName === 'create') ? 'block' : 'none';
        if (myPane) myPane.style.display = (tabName === 'my-listings') ? 'block' : 'none';

        if (tabName === 'browse') {
            loadMarketplaceApprovedListings();
        } else if (tabName === 'my-listings') {
            loadMyMarketplaceListings();
        } else if (tabName === 'create') {
            var phoneInput = document.getElementById('mpInputPhone');
            if (phoneInput && !phoneInput.value && state.currentUser && state.currentUser.mobile_number) {
                phoneInput.value = state.currentUser.mobile_number;
            }
        }
    }

    function loadMarketplaceApprovedListings() {
        var animEl = document.getElementById('mpAnimalFilter');
        var distEl = document.getElementById('mpDistrictFilter');
        var priceEl = document.getElementById('mpMaxPriceFilter');
        var searchEl = document.getElementById('mpSearchInput');

        var params = ['limit=30'];
        if (animEl && animEl.value) params.push('animal_type=' + encodeURIComponent(animEl.value));
        if (distEl && distEl.value) params.push('district_id=' + encodeURIComponent(distEl.value));
        if (priceEl && priceEl.value && Number(priceEl.value) > 0) params.push('max_price=' + encodeURIComponent(priceEl.value));
        if (searchEl && searchEl.value.trim()) params.push('search=' + encodeURIComponent(searchEl.value.trim()));

        apiFetch('/marketplace/listings?' + params.join('&'), 'GET', null, null).then(function (res) {
            var items = (res && res.success && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
            renderMarketplaceApprovedListings(items);
        });
    }

    function resolveListingImageUrl(imgUrl) {
        if (!imgUrl) return '';
        if (/^(https?:\/\/|data:image\/)/i.test(imgUrl)) return imgUrl;
        var baseRoot = config.API_BASE_URL.replace(/\/api\/?$/, '');
        return baseRoot + '/' + imgUrl.replace(/^\/+/, '');
    }

    function renderMarketplaceApprovedListings(items) {
        var container = document.getElementById('mpListingsContainer');
        if (!container) return;
        container.innerHTML = '';
        var isTa = (state.language === 'ta');
        var dict = getDict();

        if (!items || items.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'info-card';
            empty.textContent = dict.mp_empty_state || 'No approved livestock listings available right now.';
            container.appendChild(empty);
            return;
        }

        for (var i = 0; i < items.length; i++) {
            (function (item) {
                var card = document.createElement('article');
                card.className = 'info-card';

                var header = document.createElement('div');
                header.className = 'info-card-header';
                var title = document.createElement('h3');
                title.className = 'info-card-title';
                title.textContent = '[' + formatProductLabel(item.animal_type) + '] ' + (item.title || '');

                var priceBadge = document.createElement('span');
                priceBadge.className = 'status-tag tag-green';
                priceBadge.style.fontSize = '1.05rem';
                priceBadge.textContent = '₹' + Number(item.price || 0).toLocaleString('en-IN');

                header.appendChild(title);
                header.appendChild(priceBadge);
                card.appendChild(header);

                if (Array.isArray(item.images) && item.images.length > 0) {
                    var imgRow = document.createElement('div');
                    imgRow.style.display = 'flex';
                    imgRow.style.gap = '8px';
                    imgRow.style.overflowX = 'auto';
                    imgRow.style.marginBottom = '10px';
                    for (var im = 0; im < item.images.length; im++) {
                        var imgEl = document.createElement('img');
                        imgEl.src = resolveListingImageUrl(item.images[im].image_url);
                        imgEl.alt = item.title || 'Livestock Photo';
                        imgEl.style.width = '110px';
                        imgEl.style.height = '85px';
                        imgEl.style.objectFit = 'cover';
                        imgEl.style.borderRadius = '8px';
                        imgRow.appendChild(imgEl);
                    }
                    card.appendChild(imgRow);
                }

                var descP = document.createElement('p');
                descP.className = 'info-card-desc';
                descP.textContent = (item.description || '')
                    + (item.breed ? (' • ' + (isTa ? 'இனம்: ' : 'Breed: ') + item.breed) : '');
                card.appendChild(descP);

                var distName = isTa ? (item.district_name_ta || item.district_name_en) : item.district_name_en;
                var locP = document.createElement('p');
                locP.style.fontSize = '0.82rem';
                locP.style.color = 'var(--text-muted)';
                locP.style.marginBottom = '10px';
                locP.textContent = (isTa ? 'இடம்: ' : 'Location: ') + (item.location_address ? (item.location_address + ', ') : '') + (distName || '')
                    + ' • ' + (isTa ? 'விற்பனையாளர்: ' : 'Seller: ') + (item.seller_name || '')
                    + ' • ' + (isTa ? 'தேதி: ' : 'Listed: ') + String(item.created_at || '').slice(0, 10);
                card.appendChild(locP);

                if (item.seller_phone) {
                    var btnCall = document.createElement('button');
                    btnCall.type = 'button';
                    btnCall.className = 'btn-touch btn-green';
                    btnCall.textContent = '📞 ' + (isTa ? 'விற்பனையாளரைத் தொடர்பு கொள் (' : 'Contact Seller (') + item.seller_phone + ')';
                    btnCall.addEventListener('click', function () {
                        dialEmergencyNumber(item.seller_phone);
                    });
                    card.appendChild(btnCall);
                }

                container.appendChild(card);
            })(items[i]);
        }
    }

    function handlePhotoFilesSelected(fileInput) {
        var previewRow = document.getElementById('mpPhotoPreviewRow');
        if (previewRow) previewRow.innerHTML = '';
        state.selectedMpPhotosBase64 = [];

        if (!fileInput || !fileInput.files || fileInput.files.length === 0) return;

        if (fileInput.files.length > 4) {
            setAlert('mpAlertBox', state.language === 'ta' ? 'அதிகபட்சம் 4 புகைப்படங்கள் மட்டுமே அனுமதிக்கப்படும்.' : 'Maximum 4 photos are allowed.', 'error');
            fileInput.value = '';
            return;
        }

        for (var i = 0; i < fileInput.files.length; i++) {
            (function (file) {
                if (['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) === -1) {
                    setAlert('mpAlertBox', 'Only JPEG, PNG, and WEBP images are allowed.', 'error');
                    return;
                }
                if (file.size > 2 * 1024 * 1024) {
                    setAlert('mpAlertBox', 'Each photo must be under 2 MB.', 'error');
                    return;
                }
                var reader = new window.FileReader();
                reader.onload = function (evt) {
                    var dataUrl = evt.target.result;
                    if (dataUrl) {
                        state.selectedMpPhotosBase64.push(dataUrl);
                        if (previewRow) {
                            var thumb = document.createElement('img');
                            thumb.src = dataUrl;
                            thumb.style.width = '68px';
                            thumb.style.height = '68px';
                            thumb.style.objectFit = 'cover';
                            thumb.style.borderRadius = '8px';
                            previewRow.appendChild(thumb);
                        }
                    }
                };
                reader.readAsDataURL(file);
            })(fileInput.files[i]);
        }
    }

    function handleSubmitMarketplaceListing() {
        setAlert('mpAlertBox', '', 'error');

        var editIdEl = document.getElementById('mpEditListingId');
        var editId = editIdEl && editIdEl.value ? parseInt(editIdEl.value, 10) : 0;

        var animalType = document.getElementById('mpInputAnimalType').value;
        var title = document.getElementById('mpInputTitle').value.trim();
        var breed = document.getElementById('mpInputBreed').value.trim();
        var price = document.getElementById('mpInputPrice').value.trim();
        var districtId = parseInt(document.getElementById('mpInputDistrict').value, 10) || 0;
        var address = document.getElementById('mpInputAddress').value.trim();
        var phone = document.getElementById('mpInputPhone').value.trim();
        var description = document.getElementById('mpInputDescription').value.trim();

        var payload = {
            animal_type: animalType,
            title: title,
            breed: breed,
            price: parseFloat(price) || 0,
            district_id: districtId,
            location_address: address,
            contact_number: phone,
            description: description
        };

        if (state.selectedMpPhotosBase64.length > 0) {
            payload.photos = state.selectedMpPhotosBase64;
        }

        var btnSubmit = document.getElementById('btnSubmitMarketplaceListing');
        if (btnSubmit) btnSubmit.disabled = true;

        var endpoint = editId > 0 ? ('/marketplace/listings/' + editId) : '/marketplace/listings';
        var method = editId > 0 ? 'PUT' : 'POST';

        authApiFetch(endpoint, method, payload).then(function (res) {
            if (btnSubmit) btnSubmit.disabled = false;

            if (!res || !res.success) {
                setAlert('mpAlertBox', (res && res.message) ? res.message : 'Unable to submit listing.', 'error');
                return;
            }

            // Reset form
            document.getElementById('mpCreateListingForm').reset();
            if (editIdEl) editIdEl.value = '';
            state.selectedMpPhotosBase64 = [];
            var previewRow = document.getElementById('mpPhotoPreviewRow');
            if (previewRow) previewRow.innerHTML = '';

            var pendingMsg = 'உங்கள் விளம்பரம் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது.';
            if (state.language === 'en') {
                pendingMsg = 'Your listing has been submitted for admin approval. (உங்கள் விளம்பரம் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது.)';
            }

            setAlert('mpAlertBox', pendingMsg, 'success');
            notifyUser(pendingMsg);
            switchMarketplaceTab('my-listings');
        });
    }

    function loadMyMarketplaceListings() {
        authApiFetch('/marketplace/my-listings', 'GET', null).then(function (res) {
            var container = document.getElementById('mpMyListingsContainer');
            if (!container) return;
            container.innerHTML = '';
            var isTa = (state.language === 'ta');

            var items = (res && res.success && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
            if (items.length === 0) {
                var empty = document.createElement('div');
                empty.className = 'info-card';
                empty.textContent = isTa
                    ? 'நீங்கள் இன்னும் எந்த கால்நடை விளம்பரமும் பதிவிடவில்லை.'
                    : 'You have not created any livestock marketplace listings yet.';
                container.appendChild(empty);
                return;
            }

            for (var i = 0; i < items.length; i++) {
                (function (item) {
                    var card = document.createElement('article');
                    card.className = 'info-card';

                    var header = document.createElement('div');
                    header.className = 'info-card-header';
                    var title = document.createElement('h3');
                    title.className = 'info-card-title';
                    title.textContent = item.title + ' (₹' + Number(item.price || 0).toLocaleString('en-IN') + ')';

                    var st = String(item.approval_status || 'pending');
                    var badge = document.createElement('span');
                    badge.className = 'status-tag ' + (st === 'approved' ? 'tag-green' : (st === 'rejected' ? 'tag-danger' : 'tag-orange'));
                    badge.textContent = st.toUpperCase();

                    header.appendChild(title);
                    header.appendChild(badge);
                    card.appendChild(header);

                    if (st === 'approved' || st === 'rejected') {
                        dispatchVerifiedNotification(
                            'marketplace',
                            isTa ? 'கால்நடை சந்தை விளம்பர நிலை' : 'Marketplace Listing Moderation Update',
                            item.title + ' — ' + st.toUpperCase(),
                            'mp_status_' + item.id + '_' + st
                        );
                    }

                    var p = document.createElement('p');
                    p.className = 'info-card-desc';
                    p.textContent = (item.description || '') + ' • ' + (item.location_address || '');
                    card.appendChild(p);

                    if (item.rejection_reason) {
                        var rejP = document.createElement('p');
                        rejP.style.color = 'var(--danger-color)';
                        rejP.style.fontSize = '0.85rem';
                        rejP.textContent = (isTa ? 'நிர்வாகி குறிப்பு: ' : 'Admin Note: ') + item.rejection_reason;
                        card.appendChild(rejP);
                    }

                    var btnStack = document.createElement('div');
                    btnStack.className = 'button-stack';

                    if (st === 'pending' || st === 'correction_requested') {
                        var btnEdit = document.createElement('button');
                        btnEdit.type = 'button';
                        btnEdit.className = 'btn-touch btn-orange';
                        btnEdit.textContent = isTa ? '✏️ விளம்பரத்தைத் திருத்து (Edit Pending Listing)' : '✏️ Edit Pending Listing';
                        btnEdit.addEventListener('click', function () {
                            document.getElementById('mpEditListingId').value = String(item.id);
                            document.getElementById('mpInputAnimalType').value = item.animal_type || 'goat';
                            document.getElementById('mpInputTitle').value = item.title || '';
                            document.getElementById('mpInputBreed').value = item.breed || '';
                            document.getElementById('mpInputPrice').value = item.price || '';
                            document.getElementById('mpInputDistrict').value = String(item.district_id || '');
                            document.getElementById('mpInputAddress').value = item.location_address || '';
                            document.getElementById('mpInputPhone').value = item.seller_phone || '';
                            document.getElementById('mpInputDescription').value = item.description || '';
                            switchMarketplaceTab('create');
                        });
                        btnStack.appendChild(btnEdit);
                    }

                    if (st === 'approved') {
                        var btnSold = document.createElement('button');
                        btnSold.type = 'button';
                        btnSold.className = 'btn-touch btn-green';
                        btnSold.textContent = isTa ? '✓ விற்பனையானது எனக் குறி (Mark as Sold)' : '✓ Mark as Sold';
                        btnSold.addEventListener('click', function () {
                            authApiFetch('/marketplace/listings/' + item.id + '/sold', 'POST', { status: 'sold' }).then(function (r) {
                                if (r && r.message) notifyUser(r.message);
                                loadMyMarketplaceListings();
                            });
                        });
                        btnStack.appendChild(btnSold);
                    }

                    if (st !== 'inactive' && st !== 'sold') {
                        var btnDeact = document.createElement('button');
                        btnDeact.type = 'button';
                        btnDeact.className = 'btn-touch btn-outline';
                        btnDeact.textContent = isTa ? 'விளம்பரத்தை நீக்கு / செயலிழக்கச் செய் (Deactivate)' : 'Deactivate Listing';
                        btnDeact.addEventListener('click', function () {
                            authApiFetch('/marketplace/listings/' + item.id, 'PUT', { action: 'deactivate' }).then(function (r) {
                                if (r && r.message) notifyUser(r.message);
                                loadMyMarketplaceListings();
                            });
                        });
                        btnStack.appendChild(btnDeact);
                    }

                    card.appendChild(btnStack);
                    container.appendChild(card);
                })(items[i]);
            }
        });
    }

    // -------------------------------------------------------------------------
    // 10. My Livestock & Vaccination Reminders (`/api/livestock` & `/api/livestock/reminders`)
    // -------------------------------------------------------------------------
    function loadMyLivestockAndReminders() {
        setAlert('livestockAlertBox', '', 'error');
        authApiFetch('/livestock', 'GET', null).then(function (res) {
            var items = (res && res.success && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
            state.myLivestock = items;
            renderMyLivestockAnimals(items);
        });

        authApiFetch('/livestock/reminders', 'GET', null).then(function (res) {
            if (!res || !res.success || !res.data) return;
            state.myReminders = res.data.items || [];
            renderLivestockReminders(res.data.overdue || [], res.data.upcoming || [], res.data.completed || []);
        });
    }

    function renderMyLivestockAnimals(animals) {
        var container = document.getElementById('myLivestockListContainer');
        var selectEl = document.getElementById('remAnimalSelect');
        var isTa = (state.language === 'ta');

        if (selectEl) {
            selectEl.innerHTML = '';
            if (animals.length === 0) {
                var emptyOpt = document.createElement('option');
                emptyOpt.value = '';
                emptyOpt.textContent = isTa ? '-- முதலில் மேலே கால்நடையைச் சேர்க்கவும் --' : '-- Add an animal above first --';
                selectEl.appendChild(emptyOpt);
            } else {
                for (var s = 0; s < animals.length; s++) {
                    var a = animals[s];
                    var opt = document.createElement('option');
                    opt.value = String(a.id);
                    opt.textContent = a.animal_name + ' (' + formatProductLabel(a.animal_type) + ')';
                    selectEl.appendChild(opt);
                }
            }
        }

        if (!container) return;
        container.innerHTML = '';
        if (animals.length === 0) {
            var p = document.createElement('p');
            p.className = 'info-card-desc';
            p.style.marginBottom = '0';
            p.textContent = isTa
                ? 'உங்கள் கால்நடைகள் இன்னும் சேர்க்கப்படவில்லை.'
                : 'No livestock registered yet. Add your goat or cow above.';
            container.appendChild(p);
            return;
        }

        for (var i = 0; i < animals.length; i++) {
            var item = animals[i];
            var row = document.createElement('div');
            row.className = 'setting-row';
            var left = document.createElement('div');
            var st = document.createElement('strong');
            st.textContent = item.animal_name + ' • ' + formatProductLabel(item.animal_type);
            var sub = document.createElement('div');
            sub.style.fontSize = '0.82rem';
            sub.style.color = 'var(--text-muted)';
            sub.textContent = (item.breed ? (item.breed + ' • ') : '')
                + (item.date_of_birth ? ('DOB: ' + item.date_of_birth + ' • ') : '')
                + (item.notes || '');
            left.appendChild(st);
            left.appendChild(sub);
            row.appendChild(left);
            container.appendChild(row);
        }
    }

    function renderLivestockReminders(overdueList, upcomingList, completedList) {
        var overdueEl = document.getElementById('overdueRemindersContainer');
        var upcomingEl = document.getElementById('upcomingRemindersContainer');
        var isTa = (state.language === 'ta');

        if (overdueEl) {
            overdueEl.innerHTML = '';
            if (overdueList.length === 0) {
                var p = document.createElement('p');
                p.className = 'info-card-desc';
                p.style.marginBottom = '0';
                p.textContent = isTa ? 'காலாவதியான நினைவூட்டல்கள் எதுவும் இல்லை.' : 'No overdue reminders.';
                overdueEl.appendChild(p);
            } else {
                for (var i = 0; i < overdueList.length; i++) {
                    overdueEl.appendChild(buildReminderCardElement(overdueList[i], true));
                }
            }
        }

        if (upcomingEl) {
            upcomingEl.innerHTML = '';
            var combined = upcomingList.concat(completedList);
            if (combined.length === 0) {
                var p2 = document.createElement('p');
                p2.className = 'info-card-desc';
                p2.style.marginBottom = '0';
                p2.textContent = isTa ? 'வரவிருக்கும் நினைவூட்டல்கள் எதுவும் இல்லை.' : 'No upcoming reminders scheduled.';
                upcomingEl.appendChild(p2);
            } else {
                for (var j = 0; j < combined.length; j++) {
                    upcomingEl.appendChild(buildReminderCardElement(combined[j], false));
                }
            }
        }
    }

    function buildReminderCardElement(rem, isOverdue) {
        var isTa = (state.language === 'ta');
        var card = document.createElement('div');
        card.className = 'info-card';
        card.style.border = isOverdue ? '1px solid var(--danger-color)' : '1px solid var(--border-color)';

        var header = document.createElement('div');
        header.className = 'info-card-header';
        var title = document.createElement('strong');
        title.textContent = rem.animal_name + ' — ' + rem.reminder_name;

        var badge = document.createElement('span');
        var isCompleted = (rem.status === 'completed');
        badge.className = 'status-tag ' + (isCompleted ? 'tag-green' : (isOverdue ? 'tag-danger' : 'tag-orange'));
        badge.textContent = isCompleted
            ? (isTa ? 'முடிக்கப்பட்டது (Completed)' : 'Completed')
            : (isOverdue ? (isTa ? 'காலாவதியானது (Overdue)' : 'Overdue') : (isTa ? 'வரவிருக்கிறது (Upcoming)' : 'Upcoming'));

        header.appendChild(title);
        header.appendChild(badge);
        card.appendChild(header);

        var desc = document.createElement('p');
        desc.className = 'info-card-desc';
        desc.textContent = (isTa ? 'தேதி: ' : 'Due: ') + rem.due_date + ' ' + String(rem.reminder_time || '').slice(0, 5)
            + (rem.notes ? (' • ' + rem.notes) : '');
        card.appendChild(desc);

        var btnStack = document.createElement('div');
        btnStack.className = 'button-stack';

        if (!isCompleted) {
            var btnDone = document.createElement('button');
            btnDone.type = 'button';
            btnDone.className = 'btn-touch btn-green';
            btnDone.textContent = isTa ? '✓ முடிந்தது எனக் குறி (Mark Completed)' : '✓ Mark Completed';
            btnDone.addEventListener('click', function () {
                authApiFetch('/livestock/reminders/' + rem.id, 'PUT', { status: 'completed' }).then(function (r) {
                    if (nativeBridge && typeof nativeBridge.cancelLivestockReminderNative === 'function') {
                        nativeBridge.cancelLivestockReminderNative(parseInt(rem.id, 10));
                    }
                    if (r && r.message) notifyUser(r.message);
                    loadMyLivestockAndReminders();
                });
            });
            btnStack.appendChild(btnDone);

            var btnEdit = document.createElement('button');
            btnEdit.type = 'button';
            btnEdit.className = 'btn-touch btn-outline';
            btnEdit.textContent = isTa ? '✏️ திருத்து (Edit)' : '✏️ Edit';
            btnEdit.addEventListener('click', function () {
                document.getElementById('remEditId').value = String(rem.id);
                document.getElementById('remAnimalSelect').value = String(rem.animal_id);
                document.getElementById('remVaccineName').value = rem.reminder_name || '';
                document.getElementById('remDueDate').value = rem.due_date || '';
                document.getElementById('remDueTime').value = String(rem.reminder_time || '08:00').slice(0, 5);
                document.getElementById('remNotes').value = rem.notes || '';
            });
            btnStack.appendChild(btnEdit);
        }

        var btnDel = document.createElement('button');
        btnDel.type = 'button';
        btnDel.className = 'btn-touch btn-danger';
        btnDel.textContent = isTa ? '🗑️ நீக்கு (Delete)' : '🗑️ Delete';
        btnDel.addEventListener('click', function () {
            authApiFetch('/livestock/reminders/' + rem.id, 'PUT', { action: 'delete' }).then(function (r) {
                if (nativeBridge && typeof nativeBridge.cancelLivestockReminderNative === 'function') {
                    nativeBridge.cancelLivestockReminderNative(parseInt(rem.id, 10));
                }
                if (r && r.message) notifyUser(r.message);
                loadMyLivestockAndReminders();
            });
        });
        btnStack.appendChild(btnDel);

        card.appendChild(btnStack);
        return card;
    }

    function handleAddLivestockAnimal() {
        setAlert('livestockAlertBox', '', 'error');
        var payload = {
            animal_name: document.getElementById('lsAnimalName').value.trim(),
            animal_type: document.getElementById('lsAnimalType').value,
            date_of_birth: document.getElementById('lsAnimalDob').value,
            breed: document.getElementById('lsAnimalBreed').value.trim(),
            notes: document.getElementById('lsAnimalNotes').value.trim()
        };

        authApiFetch('/livestock', 'POST', payload).then(function (res) {
            if (!res || !res.success) {
                setAlert('livestockAlertBox', (res && res.message) ? res.message : 'Unable to add animal.', 'error');
                return;
            }
            document.getElementById('formAddLivestock').reset();
            setAlert('livestockAlertBox', res.message, 'success');
            loadMyLivestockAndReminders();
        });
    }

    function handleSaveLivestockReminder() {
        setAlert('livestockAlertBox', '', 'error');
        var editIdEl = document.getElementById('remEditId');
        var editId = editIdEl && editIdEl.value ? parseInt(editIdEl.value, 10) : 0;

        var animalId = parseInt(document.getElementById('remAnimalSelect').value, 10) || 0;
        var reminderName = document.getElementById('remVaccineName').value.trim();
        var dueDate = document.getElementById('remDueDate').value;
        var dueTime = document.getElementById('remDueTime').value || '08:00';
        var notes = document.getElementById('remNotes').value.trim();

        var payload = {
            animal_id: animalId,
            reminder_name: reminderName,
            due_date: dueDate,
            reminder_time: dueTime,
            notes: notes
        };

        var endpoint = editId > 0 ? ('/livestock/reminders/' + editId) : '/livestock/reminders';
        var method = editId > 0 ? 'PUT' : 'POST';

        authApiFetch(endpoint, method, payload).then(function (res) {
            if (!res || !res.success) {
                setAlert('livestockAlertBox', (res && res.message) ? res.message : 'Unable to save reminder.', 'error');
                return;
            }

            document.getElementById('formAddLivestockReminder').reset();
            if (editIdEl) editIdEl.value = '';

            var savedRem = (res.data && res.data.reminder) ? res.data.reminder : null;
            if (savedRem && nativeBridge && typeof nativeBridge.scheduleLivestockReminderNative === 'function') {
                nativeBridge.scheduleLivestockReminderNative(
                    parseInt(savedRem.id, 10),
                    savedRem.animal_name || 'Livestock',
                    savedRem.reminder_name || reminderName,
                    savedRem.due_date || dueDate,
                    savedRem.reminder_time || dueTime
                );
            }

            setAlert('livestockAlertBox', res.message, 'success');
            notifyUser(res.message);
            loadMyLivestockAndReminders();
        });
    }

    // -------------------------------------------------------------------------
    // 11. Notification Preferences (`/api/notifications/preferences`)
    // -------------------------------------------------------------------------
    function loadNotificationPreferences() {
        authApiFetch('/notifications/preferences', 'GET', null).then(function (res) {
            var prefs = (res && res.success && res.data && res.data.preferences) ? res.data.preferences : null;
            if (!prefs && nativeBridge && typeof nativeBridge.getNotificationPreferencesNative === 'function') {
                try {
                    prefs = JSON.parse(nativeBridge.getNotificationPreferencesNative());
                } catch (e) {
                }
            }
            if (!prefs) return;

            var checkboxes = document.querySelectorAll('[data-notif-pref]');
            for (var i = 0; i < checkboxes.length; i++) {
                var key = checkboxes[i].getAttribute('data-notif-pref');
                if (key && prefs[key] !== undefined) {
                    checkboxes[i].checked = Boolean(prefs[key]);
                }
            }

            var toggleDailyMarket = document.getElementById('toggleDailySpokenPrices');
            if (toggleDailyMarket && prefs.daily_spoken_market_prices !== undefined) {
                toggleDailyMarket.checked = Boolean(prefs.daily_spoken_market_prices);
            }

            if (nativeBridge && typeof nativeBridge.syncNotificationPreferencesNative === 'function') {
                nativeBridge.syncNotificationPreferencesNative(JSON.stringify(prefs));
            }
        });
    }

    function saveNotificationPreferencesFromUi() {
        var payload = {};
        var checkboxes = document.querySelectorAll('[data-notif-pref]');
        for (var i = 0; i < checkboxes.length; i++) {
            var key = checkboxes[i].getAttribute('data-notif-pref');
            if (key) {
                payload[key] = Boolean(checkboxes[i].checked);
            }
        }

        if (nativeBridge && typeof nativeBridge.syncNotificationPreferencesNative === 'function') {
            nativeBridge.syncNotificationPreferencesNative(JSON.stringify(payload));
        }

        var toggleDailyMarket = document.getElementById('toggleDailySpokenPrices');
        if (toggleDailyMarket && payload.daily_spoken_market_prices !== undefined) {
            toggleDailyMarket.checked = payload.daily_spoken_market_prices;
        }

        authApiFetch('/notifications/preferences', 'PUT', payload).then(function (res) {
            if (res && res.message) {
                notifyUser(res.message);
            }
        });
    }

    // =========================================================================
    // PHASE 7: GEMINI AI ASSISTANT, VOICE INPUT/OUTPUT, BIRTHDAY (7:00 AM)
    //          & SHAREABLE FESTIVAL GREETING CARDS
    // =========================================================================

    state.lastAssistantReplyText = '';
    state.lastAssistantReplyLang = 'ta';
    state.autoVoiceOutputEnabled = false;
    state.voiceInputEnabled = true;
    state.suggestedQuestions = [];
    state.birthdayGreetingData = null;
    state.festivalGreetings = [];
    state.activePreviewCard = null;

    function syncAiLangPills() {
        var aiPills = document.querySelectorAll('[data-ai-lang]');
        for (var i = 0; i < aiPills.length; i++) {
            aiPills[i].classList.toggle('active', aiPills[i].getAttribute('data-ai-lang') === state.language);
        }
    }

    function speakTextWithNativeOrBrowserTts(text, langCode) {
        if (!text || !text.trim()) return;
        var clean = text.trim();

        if (nativeBridge && typeof nativeBridge.speakAiOrGreetingTextNative === 'function') {
            try {
                var res = JSON.parse(nativeBridge.speakAiOrGreetingTextNative(clean, langCode || 'auto'));
                if (res && res.tamilVoiceUnavailable && res.notice) {
                    setAlert('aiAlertBanner', res.notice, 'error');
                    notifyUser(res.notice);
                }
            } catch (e) {
            }
            return;
        }

        if (window.speechSynthesis && window.SpeechSynthesisUtterance) {
            window.speechSynthesis.cancel();
            var isTamil = /[\u0B80-\u0BFF]/.test(clean);
            var u = new window.SpeechSynthesisUtterance(clean);
            u.lang = (langCode === 'ta' || (langCode !== 'en' && isTamil)) ? 'ta-IN' : 'en-IN';
            window.speechSynthesis.speak(u);
        }
    }

    function stopNativeOrBrowserTts() {
        if (nativeBridge && typeof nativeBridge.stopSpeakingNative === 'function') {
            try {
                nativeBridge.stopSpeakingNative();
            } catch (e) {
            }
        }
        if (window.speechSynthesis) {
            window.speechSynthesis.cancel();
        }
    }

    function loadAiAssistantScreen() {
        syncAiLangPills();
        setAlert('aiAlertBanner', '', 'error');

        authApiFetch('/assistant/history', 'GET', null).then(function (res) {
            if (!res || !res.success || !res.data) return;

            if (Array.isArray(res.data.suggested_questions)) {
                state.suggestedQuestions = res.data.suggested_questions;
                renderSuggestedQuestionsChips();
            }

            var messages = Array.isArray(res.data.messages) ? res.data.messages : [];
            renderAiChatMessages(messages);
        });
    }

    function renderSuggestedQuestionsChips() {
        var container = document.getElementById('aiSuggestedChipsContainer');
        if (!container) return;
        container.innerHTML = '';

        var isTa = (state.language === 'ta');
        var list = state.suggestedQuestions || [];

        for (var i = 0; i < list.length; i++) {
            (function (item) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'chip-btn';
                btn.textContent = isTa ? item.label_ta : item.label_en;
                btn.title = isTa ? item.question_ta : item.question_en;
                btn.addEventListener('click', function () {
                    var input = document.getElementById('aiChatInput');
                    if (input) {
                        input.value = isTa ? item.question_ta : item.question_en;
                        input.focus();
                    }
                });
                container.appendChild(btn);
            })(list[i]);
        }
    }

    function renderAiChatMessages(messages) {
        var container = document.getElementById('aiChatMessages');
        if (!container) return;
        container.innerHTML = '';

        var dict = getDict();
        var welcomeBubble = document.createElement('div');
        welcomeBubble.className = 'chat-bubble assistant';
        welcomeBubble.textContent = (state.language === 'ta')
            ? (dict.ai_welcome_msg_ta || 'வணக்கம்! நான் உங்களின் நண்பன் AI உதவியாளர்.')
            : (dict.ai_welcome_msg_en || 'Hello! I am the Ungalin Nanban AI Assistant.');
        container.appendChild(welcomeBubble);

        for (var i = 0; i < messages.length; i++) {
            appendChatBubbleElement(messages[i].sender_role, messages[i].message_text, messages[i].language);
        }

        container.scrollTop = container.scrollHeight;
    }

    function appendChatBubbleElement(role, text, lang) {
        var container = document.getElementById('aiChatMessages');
        if (!container) return;

        var bubble = document.createElement('div');
        bubble.className = 'chat-bubble ' + (role === 'user' ? 'user' : 'assistant');
        bubble.style.whiteSpace = 'pre-wrap';
        bubble.textContent = text || '';

        if (role === 'assistant' && text) {
            state.lastAssistantReplyText = text;
            state.lastAssistantReplyLang = lang || state.language;

            var actionRow = document.createElement('div');
            actionRow.style.marginTop = '8px';
            actionRow.style.display = 'flex';
            actionRow.style.gap = '6px';

            var speakBtn = document.createElement('button');
            speakBtn.type = 'button';
            speakBtn.className = 'chip-btn';
            speakBtn.style.fontSize = '0.74rem';
            speakBtn.textContent = (state.language === 'ta') ? '🔊 வாசி' : '🔊 Read Aloud';
            speakBtn.addEventListener('click', function () {
                speakTextWithNativeOrBrowserTts(text, lang || 'auto');
            });

            actionRow.appendChild(speakBtn);
            bubble.appendChild(actionRow);
        }

        container.appendChild(bubble);
        container.scrollTop = container.scrollHeight;
    }

    function handleSendAiQuestion(questionText) {
        var text = (questionText || '').trim();
        if (!text) return;

        setAlert('aiAlertBanner', '', 'error');
        var inputEl = document.getElementById('aiChatInput');
        var sendBtn = document.getElementById('btnAiSend');
        var loadingEl = document.getElementById('aiLoadingIndicator');

        if (inputEl) inputEl.value = '';
        if (sendBtn) sendBtn.disabled = true;
        if (loadingEl) loadingEl.style.display = 'block';

        appendChatBubbleElement('user', text, state.language);

        authApiFetch('/assistant/chat', 'POST', {
            message: text,
            language: state.language
        }).then(function (res) {
            if (sendBtn) sendBtn.disabled = false;
            if (loadingEl) loadingEl.style.display = 'none';

            if (!res || !res.success || !res.data || !res.data.assistant_message) {
                var errMsg = (res && res.message)
                    ? res.message
                    : (state.language === 'ta'
                        ? 'AI பதிலைப் பெற முடியவில்லை. இணைய இணைப்பைச் சரிபார்க்கவும்.'
                        : 'Unable to get AI response. Please check your connection.');
                setAlert('aiAlertBanner', errMsg, 'error');
                return;
            }

            var assistantMsg = res.data.assistant_message;
            appendChatBubbleElement('assistant', assistantMsg.message_text, assistantMsg.language || state.language);

            // Only play voice output automatically if the user has enabled auto voice output preference
            var autoVoiceChk = document.getElementById('chkAiAutoVoiceOutput');
            if ((autoVoiceChk && autoVoiceChk.checked) || state.autoVoiceOutputEnabled) {
                speakTextWithNativeOrBrowserTts(assistantMsg.message_text, assistantMsg.language || 'auto');
            }
        });
    }

    function handleClearAiHistory() {
        stopNativeOrBrowserTts();
        authApiFetch('/assistant/history', 'DELETE', null).then(function (res) {
            state.lastAssistantReplyText = '';
            renderAiChatMessages([]);
            if (res && res.message) {
                notifyUser(res.message);
            }
        });
    }

    function handleStartAiVoiceInput() {
        setAlert('aiAlertBanner', '', 'error');
        var statusBanner = document.getElementById('aiVoiceStatusBanner');

        if (!state.voiceInputEnabled) {
            setAlert(
                'aiAlertBanner',
                state.language === 'ta'
                    ? 'குரல் உள்ளீடு உங்கள் சுயவிவர அமைப்புகளில் முடக்கப்பட்டுள்ளது.'
                    : 'Voice input is currently disabled in your user settings.',
                'error'
            );
            return;
        }

        if (nativeBridge && typeof nativeBridge.startAiVoiceInputNative === 'function') {
            try {
                var res = JSON.parse(nativeBridge.startAiVoiceInputNative(state.language));
                if (!res.started && res.message) {
                    setAlert('aiAlertBanner', res.message, 'error');
                    if (statusBanner) statusBanner.style.display = 'none';
                } else if (statusBanner) {
                    var dict = getDict();
                    statusBanner.textContent = dict.p7_ai_voice_listening || 'Listening...';
                    statusBanner.style.display = 'block';
                }
            } catch (e) {
            }
            return;
        }

        // Browser Web Speech API fallback when testing outside Android
        var SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (!SpeechRec) {
            setAlert(
                'aiAlertBanner',
                state.language === 'ta'
                    ? 'இந்த உலாவியில் குரல் அறிதல் வசதி இல்லை. தயவுசெய்து கேள்வியைத் தட்டச்சு செய்யவும்.'
                    : 'Speech recognition is not supported in this browser. Please type your question.',
                'error'
            );
            return;
        }

        var rec = new SpeechRec();
        rec.lang = (state.language === 'ta') ? 'ta-IN' : 'en-IN';
        rec.interimResults = true;
        if (statusBanner) {
            statusBanner.textContent = (state.language === 'ta') ? 'கேட்கிறது... பேசவும்' : 'Listening...';
            statusBanner.style.display = 'block';
        }
        rec.onresult = function (evt) {
            var transcript = evt.results[0][0].transcript || '';
            var inputEl = document.getElementById('aiChatInput');
            if (inputEl && transcript) {
                inputEl.value = transcript;
                inputEl.focus();
            }
        };
        rec.onerror = function () {
            if (statusBanner) statusBanner.style.display = 'none';
        };
        rec.onend = function () {
            if (statusBanner) statusBanner.style.display = 'none';
        };
        rec.start();
    }

    // -------------------------------------------------------------------------
    // Phase 7: Festival Greetings, Personalized Birthday & ~40-Second Spoken Greetings
    // -------------------------------------------------------------------------
    function loadGreetingsScreen() {
        authApiFetch('/greetings/birthday', 'GET', null).then(function (res) {
            if (res && res.success && res.data) {
                state.birthdayGreetingData = res.data;
                renderBirthdayGreetingBox(res.data);
            }
        });

        authApiFetch('/greetings/festivals', 'GET', null).then(function (res) {
            if (res && res.success && res.data && Array.isArray(res.data.items)) {
                state.festivalGreetings = res.data.items;
                renderFestivalGreetingsList(res.data.items);
            }
        });
    }

    function renderBirthdayGreetingBox(bday) {
        var isTa = (state.language === 'ta');
        var shortEl = document.getElementById('bdayShortGreetingText');
        var longEl = document.getElementById('bdayLong40sPreviewText');
        var badgeEl = document.getElementById('bdayScheduleStatusBadge');

        if (shortEl) {
            shortEl.textContent = isTa ? (bday.short_greeting_ta || '') : (bday.short_greeting_en || '');
        }
        if (longEl) {
            longEl.textContent = isTa ? (bday.personalized_40s_speech_ta || '') : (bday.personalized_40s_speech_en || '');
        }
        if (badgeEl) {
            if (bday.birthday_greeting_active) {
                badgeEl.textContent = bday.is_birthday_today
                    ? (isTa ? '🎂 இன்று பிறந்தநாள்!' : '🎂 Birthday Today!')
                    : (isTa ? '7:00 AM திட்டமிடப்பட்டது' : '7:00 AM Scheduled');
                badgeEl.className = 'status-tag tag-green';
            } else {
                badgeEl.textContent = isTa ? 'பிறந்த தேதி அமைக்கப்படவில்லை' : 'DOB Not Configured';
                badgeEl.className = 'status-tag tag-orange';
            }
        }
    }

    function renderFestivalGreetingsList(items) {
        var container = document.getElementById('festivalGreetingsListContainer');
        if (!container) return;
        container.innerHTML = '';
        var isTa = (state.language === 'ta');
        var dict = getDict();

        for (var i = 0; i < items.length; i++) {
            (function (fest) {
                var card = document.createElement('article');
                card.className = 'info-card';

                var header = document.createElement('div');
                header.className = 'info-card-header';
                var title = document.createElement('h3');
                title.className = 'info-card-title';
                title.textContent = isTa ? (fest.festival_name_ta + ' (' + fest.festival_name_en + ')') : (fest.festival_name_en + ' (' + fest.festival_name_ta + ')');

                var dateBadge = document.createElement('span');
                dateBadge.className = 'status-tag tag-orange';
                dateBadge.textContent = fest.festival_date || '';

                header.appendChild(title);
                header.appendChild(dateBadge);
                card.appendChild(header);

                var gTitle = document.createElement('p');
                gTitle.style.fontWeight = '700';
                gTitle.style.color = 'var(--orange-primary)';
                gTitle.style.marginBottom = '6px';
                gTitle.textContent = isTa ? fest.greeting_title_ta : fest.greeting_title_en;
                card.appendChild(gTitle);

                var gMsg = document.createElement('p');
                gMsg.className = 'info-card-desc';
                gMsg.textContent = isTa ? fest.greeting_message_ta : fest.greeting_message_en;
                card.appendChild(gMsg);

                var btnStack = document.createElement('div');
                btnStack.className = 'button-stack';

                var btnPrev = document.createElement('button');
                btnPrev.type = 'button';
                btnPrev.className = 'btn-touch btn-outline';
                btnPrev.textContent = dict.p7_fest_preview_btn || '👁 Preview Card';
                btnPrev.addEventListener('click', function () {
                    openFestivalCardPreview(fest);
                });
                btnStack.appendChild(btnPrev);

                var btnSpeak40s = document.createElement('button');
                btnSpeak40s.type = 'button';
                btnSpeak40s.className = 'btn-touch btn-orange';
                btnSpeak40s.textContent = dict.p7_fest_play_40s_btn || '🔊 Play ~40s Spoken Greeting';
                btnSpeak40s.addEventListener('click', function () {
                    var script = isTa ? fest.personalized_40s_speech_ta : fest.personalized_40s_speech_en;
                    speakTextWithNativeOrBrowserTts(script, state.language);
                });
                btnStack.appendChild(btnSpeak40s);

                var shareRow = document.createElement('div');
                shareRow.style.display = 'flex';
                shareRow.style.gap = '8px';
                shareRow.style.flexWrap = 'wrap';

                var btnWa = document.createElement('button');
                btnWa.type = 'button';
                btnWa.className = 'btn-touch btn-green';
                btnWa.style.flex = '1';
                btnWa.textContent = dict.p7_fest_share_whatsapp_btn || '💬 WhatsApp';
                btnWa.addEventListener('click', function () {
                    var sTitle = isTa ? fest.greeting_title_ta : fest.greeting_title_en;
                    var sText = isTa ? fest.share_text_ta : fest.share_text_en;
                    shareGreetingViaNativeOrWeb(sTitle, sText, true);
                });

                var btnSheet = document.createElement('button');
                btnSheet.type = 'button';
                btnSheet.className = 'btn-touch btn-outline';
                btnSheet.style.flex = '1';
                btnSheet.textContent = dict.p7_fest_share_sheet_btn || '📤 Share';
                btnSheet.addEventListener('click', function () {
                    var sTitle = isTa ? fest.greeting_title_ta : fest.greeting_title_en;
                    var sText = isTa ? fest.share_text_ta : fest.share_text_en;
                    shareGreetingViaNativeOrWeb(sTitle, sText, false);
                });

                shareRow.appendChild(btnWa);
                shareRow.appendChild(btnSheet);
                btnStack.appendChild(shareRow);

                card.appendChild(btnStack);
                container.appendChild(card);
            })(items[i]);
        }
    }

    function openFestivalCardPreview(fest) {
        state.activePreviewCard = fest;
        var isTa = (state.language === 'ta');
        var box = document.getElementById('festivalCardPreviewSpotlight');
        if (!box) return;

        var titleEl = document.getElementById('previewCardTitle');
        var badgeEl = document.getElementById('previewCardFestivalBadge');
        var msgEl = document.getElementById('previewCardMessage');
        var scriptEl = document.getElementById('previewCard40sScript');

        if (titleEl) titleEl.textContent = isTa ? fest.greeting_title_ta : fest.greeting_title_en;
        if (badgeEl) badgeEl.textContent = (isTa ? fest.festival_name_ta : fest.festival_name_en) + ' • ' + (fest.festival_date || '');
        if (msgEl) msgEl.textContent = isTa ? fest.greeting_message_ta : fest.greeting_message_en;
        if (scriptEl) scriptEl.textContent = isTa ? fest.personalized_40s_speech_ta : fest.personalized_40s_speech_en;

        box.style.display = 'block';
        box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function shareGreetingViaNativeOrWeb(title, shareMessage, preferWhatsApp) {
        if (nativeBridge && typeof nativeBridge.shareGreetingCardNative === 'function') {
            nativeBridge.shareGreetingCardNative(title || 'Ungalin Nanban', shareMessage || '', Boolean(preferWhatsApp));
            return;
        }

        if (preferWhatsApp) {
            var waUrl = 'https://wa.me/?text=' + encodeURIComponent(shareMessage || '');
            window.open(waUrl, '_blank', 'noopener,noreferrer');
            return;
        }

        if (navigator.share) {
            navigator.share({ title: title, text: shareMessage }).catch(function () {});
        } else {
            notifyUser(shareMessage);
        }
    }

    // -------------------------------------------------------------------------
    // Phase 7: User Greeting, Birthday 7:00 AM & AI Voice Settings
    // -------------------------------------------------------------------------
    function loadGreetingAndAiPreferences() {
        setAlert('greetingPrefsAlertBox', '', 'error');
        authApiFetch('/user/greeting-preferences', 'GET', null).then(function (res) {
            if (!res || !res.success || !res.data || !res.data.preferences) return;
            var p = res.data.preferences;

            var dobInput = document.getElementById('prefDobInput');
            var consentChk = document.getElementById('prefDobConsentCheck');
            var aiChk = document.getElementById('prefAiAssistantEnabled');
            var vInChk = document.getElementById('prefVoiceInputEnabled');
            var vOutChk = document.getElementById('prefVoiceOutputEnabled');
            var bdayChk = document.getElementById('prefBirthdayGreetingEnabled');
            var festChk = document.getElementById('prefFestivalNotifEnabled');
            var sndChk = document.getElementById('prefGreetingSoundEnabled');
            var autoAiTtsChk = document.getElementById('chkAiAutoVoiceOutput');

            if (dobInput) dobInput.value = p.date_of_birth || '';
            if (consentChk) consentChk.checked = Boolean(p.dob_consent_given);
            if (aiChk) aiChk.checked = Boolean(p.ai_assistant_enabled);
            if (vInChk) vInChk.checked = Boolean(p.voice_input_enabled);
            if (vOutChk) vOutChk.checked = Boolean(p.voice_output_enabled);
            if (bdayChk) bdayChk.checked = Boolean(p.birthday_greeting_enabled);
            if (festChk) festChk.checked = Boolean(p.festival_notifications_enabled);
            if (sndChk) sndChk.checked = Boolean(p.greeting_sound_enabled);
            if (autoAiTtsChk) autoAiTtsChk.checked = Boolean(p.voice_output_enabled);

            state.autoVoiceOutputEnabled = Boolean(p.voice_output_enabled);
            state.voiceInputEnabled = Boolean(p.voice_input_enabled);

            syncBirthdayAlarmWithNative(p);
        });
    }

    function syncBirthdayAlarmWithNative(prefsObj) {
        if (!nativeBridge || typeof nativeBridge.configureBirthdayGreetingNative !== 'function') return;
        try {
            var firstName = (state.currentUser && state.currentUser.full_name)
                ? String(state.currentUser.full_name).trim().split(/\s+/)[0]
                : 'நண்பரே';
            var month = parseInt(prefsObj.birth_month, 10) || 0;
            var day = parseInt(prefsObj.birth_day, 10) || 0;
            nativeBridge.configureBirthdayGreetingNative(
                Boolean(prefsObj.birthday_greeting_enabled),
                Boolean(prefsObj.dob_consent_given),
                month,
                day,
                firstName
            );
        } catch (e) {
        }
    }

    function saveGreetingAndAiPreferencesFromUi() {
        setAlert('greetingPrefsAlertBox', '', 'error');

        var dobVal = (document.getElementById('prefDobInput') || {}).value || '';
        var consentVal = Boolean((document.getElementById('prefDobConsentCheck') || {}).checked);
        var aiVal = Boolean((document.getElementById('prefAiAssistantEnabled') || {}).checked);
        var vInVal = Boolean((document.getElementById('prefVoiceInputEnabled') || {}).checked);
        var vOutVal = Boolean((document.getElementById('prefVoiceOutputEnabled') || {}).checked);
        var bdayVal = Boolean((document.getElementById('prefBirthdayGreetingEnabled') || {}).checked);
        var festVal = Boolean((document.getElementById('prefFestivalNotifEnabled') || {}).checked);
        var sndVal = Boolean((document.getElementById('prefGreetingSoundEnabled') || {}).checked);

        if (dobVal && !consentVal) {
            setAlert(
                'greetingPrefsAlertBox',
                state.language === 'ta'
                    ? 'பிறந்த தேதியைச் சேமிக்க பிறந்தநாள் வாழ்த்து ஒப்புதல் பெட்டியைத் (Consent) தேர்ந்தெடுக்கவும்.'
                    : 'Please check the birthday greeting consent box to save your date of birth.',
                'error'
            );
            return;
        }

        var payload = {
            date_of_birth: consentVal ? dobVal : '',
            dob_consent_given: consentVal,
            ai_assistant_enabled: aiVal,
            voice_input_enabled: vInVal,
            voice_output_enabled: vOutVal,
            birthday_greeting_enabled: bdayVal,
            festival_notifications_enabled: festVal,
            greeting_sound_enabled: sndVal,
            preferred_language: state.language
        };

        authApiFetch('/user/greeting-preferences', 'PUT', payload).then(function (res) {
            if (!res || !res.success) {
                setAlert('greetingPrefsAlertBox', (res && res.message) ? res.message : 'Unable to save preferences.', 'error');
                return;
            }

            var updated = (res.data && res.data.preferences) ? res.data.preferences : payload;
            state.autoVoiceOutputEnabled = Boolean(updated.voice_output_enabled);
            state.voiceInputEnabled = Boolean(updated.voice_input_enabled);

            var autoAiTtsChk = document.getElementById('chkAiAutoVoiceOutput');
            if (autoAiTtsChk) autoAiTtsChk.checked = state.autoVoiceOutputEnabled;

            syncBirthdayAlarmWithNative(updated);
            setAlert('greetingPrefsAlertBox', res.message, 'success');
            notifyUser(res.message);
        });
    }

    function bindEvents() {
        setupOtpInputBoxes();

        var btnSplashEnter = document.getElementById('btnSplashEnter');
        if (btnSplashEnter) {
            btnSplashEnter.addEventListener('click', function () {
                dismissSplash();
            });
        }

        var btnSplashLanguage = document.getElementById('btnSplashLanguage');
        if (btnSplashLanguage) {
            btnSplashLanguage.addEventListener('click', function () {
                dismissSplash();
                navigateTo('language');
            });
        }

        window.setTimeout(function () {
            dismissSplash();
        }, 1200);

        var btnHeaderBack = document.getElementById('btnHeaderBack');
        if (btnHeaderBack) {
            btnHeaderBack.addEventListener('click', function () {
                if (state.isAuthenticated) {
                    navigateTo('home');
                } else {
                    navigateTo('auth-login');
                }
            });
        }

        var btnHeaderLang = document.getElementById('btnHeaderLang');
        if (btnHeaderLang) {
            btnHeaderLang.addEventListener('click', function () {
                var nextLang = (state.language === 'ta') ? 'en' : 'ta';
                applyLanguage(nextLang);
            });
        }

        var btnHeaderTheme = document.getElementById('btnHeaderTheme');
        if (btnHeaderTheme) {
            btnHeaderTheme.addEventListener('click', function () {
                var nextTheme = (state.theme === 'dark') ? 'light' : 'dark';
                applyTheme(nextTheme);
            });
        }

        // Auth screen language pills
        var authLangPills = document.querySelectorAll('[data-auth-lang]');
        for (var p = 0; p < authLangPills.length; p++) {
            authLangPills[p].addEventListener('click', function () {
                var chosenLang = this.getAttribute('data-auth-lang');
                applyLanguage(chosenLang);
            });
        }

        // Language Selection screen option buttons
        var langChoiceBtns = document.querySelectorAll('[data-lang-choice]');
        for (var i = 0; i < langChoiceBtns.length; i++) {
            langChoiceBtns[i].addEventListener('click', function () {
                var chosen = this.getAttribute('data-lang-choice');
                applyLanguage(chosen);
            });
        }

        var btnConfirmLanguage = document.getElementById('btnConfirmLanguage');
        if (btnConfirmLanguage) {
            btnConfirmLanguage.addEventListener('click', function () {
                navigateTo(state.isAuthenticated ? 'home' : 'auth-login');
            });
        }

        // Phase 2 Login Form
        var authLoginForm = document.getElementById('authLoginForm');
        if (authLoginForm) {
            authLoginForm.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleRequestOtp(false);
            });
        }

        // Phase 2 OTP Verification Form
        var authOtpForm = document.getElementById('authOtpForm');
        if (authOtpForm) {
            authOtpForm.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleVerifyOtp();
            });
        }

        var btnResendOtp = document.getElementById('btnResendOtp');
        if (btnResendOtp) {
            btnResendOtp.addEventListener('click', function () {
                handleRequestOtp(true);
            });
        }

        var btnChangeEmail = document.getElementById('btnChangeEmail');
        if (btnChangeEmail) {
            btnChangeEmail.addEventListener('click', function () {
                setAlert('loginAlertBox', '', 'error');
                navigateTo('auth-login');
            });
        }

        // Phase 2 Registration Form
        var authRegisterForm = document.getElementById('authRegisterForm');
        if (authRegisterForm) {
            authRegisterForm.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleCompleteRegistration();
            });
        }

        // Legal Modal Links
        var btnOpenPrivacy = document.getElementById('btnOpenPrivacy');
        var btnRegOpenPrivacy = document.getElementById('btnRegOpenPrivacy');
        var btnOpenTerms = document.getElementById('btnOpenTerms');
        var btnRegOpenTerms = document.getElementById('btnRegOpenTerms');
        var btnCloseLegalModal = document.getElementById('btnCloseLegalModal');

        if (btnOpenPrivacy) btnOpenPrivacy.addEventListener('click', function () { openLegalModal('privacy'); });
        if (btnRegOpenPrivacy) btnRegOpenPrivacy.addEventListener('click', function () { openLegalModal('privacy'); });
        if (btnOpenTerms) btnOpenTerms.addEventListener('click', function () { openLegalModal('terms'); });
        if (btnRegOpenTerms) btnRegOpenTerms.addEventListener('click', function () { openLegalModal('terms'); });
        if (btnCloseLegalModal) btnCloseLegalModal.addEventListener('click', closeLegalModal);

        // Delegated Navigation Buttons ([data-nav-target])
        var navTriggers = document.querySelectorAll('[data-nav-target]');
        for (var j = 0; j < navTriggers.length; j++) {
            navTriggers[j].addEventListener('click', function () {
                var target = this.getAttribute('data-nav-target');
                if (target) {
                    navigateTo(target);
                }
            });
        }

        // Highway Safety: Start / Stop Driving Mode (Phase 4 Native Foreground Service)
        var btnStartDriving = document.getElementById('btnStartDriving');
        if (btnStartDriving) {
            btnStartDriving.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.startDrivingMode === 'function') {
                    try {
                        var res = JSON.parse(nativeBridge.startDrivingMode());
                        state.drivingModeActive = Boolean(res.started);
                        updateDrivingModeBadge();
                        if (res.message) notifyUser(res.message);
                    } catch (e) {
                        // Ignore
                    }
                    window.setTimeout(refreshDrivingTelemetryUi, 400);
                } else {
                    state.drivingModeActive = true;
                    updateDrivingModeBadge();
                }
            });
        }

        var btnStopDriving = document.getElementById('btnStopDriving');
        if (btnStopDriving) {
            btnStopDriving.addEventListener('click', function () {
                state.drivingModeActive = false;
                if (nativeBridge && typeof nativeBridge.stopDrivingMode === 'function') {
                    nativeBridge.stopDrivingMode();
                } else if (nativeBridge && typeof nativeBridge.setDrivingModeState === 'function') {
                    nativeBridge.setDrivingModeState(false);
                }
                updateDrivingModeBadge();
                notifyUser(state.language === 'ta'
                    ? 'ஓட்டுநர் பயன்முறை நிறுத்தப்பட்டது'
                    : 'Driving Mode Stopped');
                window.setTimeout(refreshDrivingTelemetryUi, 300);
            });
        }

        var btnSyncHazardsNow = document.getElementById('btnSyncHazardsNow');
        if (btnSyncHazardsNow) {
            btnSyncHazardsNow.addEventListener('click', function () {
                handleSyncHazardsNow();
            });
        }

        var toggleVoiceAlert = document.getElementById('toggleVoiceAlert');
        if (toggleVoiceAlert) {
            toggleVoiceAlert.addEventListener('change', function () {
                if (nativeBridge && typeof nativeBridge.setVoiceWarningsEnabled === 'function') {
                    nativeBridge.setVoiceWarningsEnabled(Boolean(this.checked));
                }
            });
        }

        var selectWarningLanguage = document.getElementById('selectWarningLanguage');
        if (selectWarningLanguage) {
            selectWarningLanguage.addEventListener('change', function () {
                if (nativeBridge && typeof nativeBridge.setWarningLanguage === 'function') {
                    nativeBridge.setWarningLanguage(this.value);
                }
            });
        }

        var btnTestVoiceWarning = document.getElementById('btnTestVoiceWarning');
        if (btnTestVoiceWarning) {
            btnTestVoiceWarning.addEventListener('click', function () {
                var chosenWarnLang = selectWarningLanguage ? selectWarningLanguage.value : state.language;
                if (nativeBridge && typeof nativeBridge.testVoiceWarning === 'function') {
                    try {
                        var res = JSON.parse(nativeBridge.testVoiceWarning(chosenWarnLang));
                        if (res && res.spokenText) {
                            notifyUser(res.spokenText);
                        }
                    } catch (e) {
                        // Ignore
                    }
                } else if (window.speechSynthesis && window.SpeechSynthesisUtterance) {
                    var sampleText = (chosenWarnLang === 'ta')
                        ? 'முன்னால் ஒரு ஆபத்தான வளைவு உள்ளது. கவனமாக செல்லுங்கள்.'
                        : 'Warning. Dangerous curve ahead. Please drive carefully.';
                    var utter = new window.SpeechSynthesisUtterance(sampleText);
                    utter.lang = (chosenWarnLang === 'ta') ? 'ta-IN' : 'en-IN';
                    window.speechSynthesis.speak(utter);
                }
            });
        }

        var btnOpenAppPermSettings = document.getElementById('btnOpenAppPermSettings');
        if (btnOpenAppPermSettings) {
            btnOpenAppPermSettings.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.openAppLocationSettings === 'function') {
                    nativeBridge.openAppLocationSettings(false);
                }
            });
        }

        var btnOpenDeviceGpsSettings = document.getElementById('btnOpenDeviceGpsSettings');
        if (btnOpenDeviceGpsSettings) {
            btnOpenDeviceGpsSettings.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.openAppLocationSettings === 'function') {
                    nativeBridge.openAppLocationSettings(true);
                }
            });
        }

        // Phase 5: Night Driving Check-in Controls
        var toggleDrowsinessAlert = document.getElementById('toggleDrowsinessAlert');
        if (toggleDrowsinessAlert) {
            toggleDrowsinessAlert.addEventListener('change', function () {
                if (nativeBridge && typeof nativeBridge.setNightCheckInEnabled === 'function') {
                    nativeBridge.setNightCheckInEnabled(Boolean(this.checked));
                    window.setTimeout(refreshDrivingTelemetryUi, 200);
                }
            });
        }

        var selectNightInterval = document.getElementById('selectNightInterval');
        if (selectNightInterval) {
            selectNightInterval.addEventListener('change', function () {
                var mins = parseInt(this.value, 10) === 15 ? 15 : 20;
                if (nativeBridge && typeof nativeBridge.setNightCheckInIntervalMinutes === 'function') {
                    nativeBridge.setNightCheckInIntervalMinutes(mins);
                    window.setTimeout(refreshDrivingTelemetryUi, 200);
                }
            });
        }

        var btnTestNightPrompt = document.getElementById('btnTestNightPrompt');
        if (btnTestNightPrompt) {
            btnTestNightPrompt.addEventListener('click', function () {
                var chosenLang = selectWarningLanguage ? selectWarningLanguage.value : state.language;
                if (nativeBridge && typeof nativeBridge.testNightCheckInVoicePrompt === 'function') {
                    try {
                        var res = JSON.parse(nativeBridge.testNightCheckInVoicePrompt(chosenLang));
                        if (res && res.spokenText) {
                            notifyUser(res.spokenText);
                        }
                    } catch (e) {
                        // Ignore
                    }
                }
            });
        }

        var btnTestNightAlarm = document.getElementById('btnTestNightAlarm');
        if (btnTestNightAlarm) {
            btnTestNightAlarm.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.testNightAlarmSound === 'function') {
                    try {
                        var res = JSON.parse(nativeBridge.testNightAlarmSound());
                        if (res && res.statusDetail) {
                            notifyUser(res.statusDetail);
                        }
                    } catch (e) {
                        // Ignore
                    }
                }
            });
        }

        var btnTriggerTestCheckIn = document.getElementById('btnTriggerTestCheckIn');
        if (btnTriggerTestCheckIn) {
            btnTriggerTestCheckIn.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.triggerTestNightCheckInNow === 'function') {
                    try {
                        var res = JSON.parse(nativeBridge.triggerTestNightCheckInNow());
                        if (res && res.message) {
                            notifyUser(res.message);
                        }
                    } catch (e) {
                        // Ignore
                    }
                    window.setTimeout(refreshDrivingTelemetryUi, 300);
                }
            });
        }

        var btnNightDriverRespond = document.getElementById('btnNightDriverRespond');
        if (btnNightDriverRespond) {
            btnNightDriverRespond.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.respondToNightCheckIn === 'function') {
                    nativeBridge.respondToNightCheckIn();
                    window.setTimeout(refreshDrivingTelemetryUi, 200);
                }
            });
        }

        var btnNightAcknowledgeAlarm = document.getElementById('btnNightAcknowledgeAlarm');
        if (btnNightAcknowledgeAlarm) {
            btnNightAcknowledgeAlarm.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.acknowledgeNightAlarm === 'function') {
                    nativeBridge.acknowledgeNightAlarm();
                    window.setTimeout(refreshDrivingTelemetryUi, 200);
                }
            });
        }

        var btnRequestMicPerm = document.getElementById('btnRequestMicPerm');
        if (btnRequestMicPerm) {
            btnRequestMicPerm.addEventListener('click', function () {
                if (nativeBridge && typeof nativeBridge.requestMicrophonePermission === 'function') {
                    nativeBridge.requestMicrophonePermission();
                }
            });
        }

        // Poll native telemetry display snapshot every 1000ms ONLY when viewing the Highway screen
        window.setInterval(function () {
            if (state.currentScreen === 'highway') {
                refreshDrivingTelemetryUi();
            }
        }, 1000);

        // Emergency Dialer Buttons
        var dialButtons = document.querySelectorAll('[data-dial-number]');
        for (var k = 0; k < dialButtons.length; k++) {
            dialButtons[k].addEventListener('click', function () {
                var num = this.getAttribute('data-dial-number');
                if (num) {
                    dialEmergencyNumber(num);
                }
            });
        }

        // Phase 7: Ungalin Nanban AI – உங்களின் நண்பன் AI Chat Form & Voice Controls
        var aiChatForm = document.getElementById('aiChatForm');
        var aiChatInput = document.getElementById('aiChatInput');

        if (aiChatForm && aiChatInput) {
            aiChatForm.addEventListener('submit', function (evt) {
                evt.preventDefault();
                var text = aiChatInput.value.trim();
                if (!text) return;
                handleSendAiQuestion(text);
            });
        }

        var btnAiVoiceInput = document.getElementById('btnAiVoiceInput');
        if (btnAiVoiceInput) {
            btnAiVoiceInput.addEventListener('click', function () {
                handleStartAiVoiceInput();
            });
        }

        var btnClearAiHistory = document.getElementById('btnClearAiHistory');
        if (btnClearAiHistory) {
            btnClearAiHistory.addEventListener('click', function () {
                handleClearAiHistory();
            });
        }

        var aiLangPills = document.querySelectorAll('[data-ai-lang]');
        for (var al = 0; al < aiLangPills.length; al++) {
            aiLangPills[al].addEventListener('click', function () {
                var chosen = this.getAttribute('data-ai-lang');
                applyLanguage(chosen);
                syncAiLangPills();
                renderSuggestedQuestionsChips();
            });
        }

        var btnAiTtsPlay = document.getElementById('btnAiTtsPlay');
        if (btnAiTtsPlay) {
            btnAiTtsPlay.addEventListener('click', function () {
                if (state.lastAssistantReplyText) {
                    speakTextWithNativeOrBrowserTts(state.lastAssistantReplyText, state.lastAssistantReplyLang || 'auto');
                }
            });
        }

        var btnAiTtsStop = document.getElementById('btnAiTtsStop');
        if (btnAiTtsStop) {
            btnAiTtsStop.addEventListener('click', function () {
                stopNativeOrBrowserTts();
            });
        }

        var btnAiTtsReplay = document.getElementById('btnAiTtsReplay');
        if (btnAiTtsReplay) {
            btnAiTtsReplay.addEventListener('click', function () {
                stopNativeOrBrowserTts();
                if (state.lastAssistantReplyText) {
                    speakTextWithNativeOrBrowserTts(state.lastAssistantReplyText, state.lastAssistantReplyLang || 'auto');
                }
            });
        }

        var chkAiAutoVoiceOutput = document.getElementById('chkAiAutoVoiceOutput');
        if (chkAiAutoVoiceOutput) {
            chkAiAutoVoiceOutput.addEventListener('change', function () {
                state.autoVoiceOutputEnabled = Boolean(this.checked);
                var prefVOut = document.getElementById('prefVoiceOutputEnabled');
                if (prefVOut) prefVOut.checked = state.autoVoiceOutputEnabled;
            });
        }

        // Phase 7: Greetings Screen & ~40-Second Spoken Greeting Controls
        var btnPlay40sBirthdayGreeting = document.getElementById('btnPlay40sBirthdayGreeting');
        if (btnPlay40sBirthdayGreeting) {
            btnPlay40sBirthdayGreeting.addEventListener('click', function () {
                var bday = state.birthdayGreetingData;
                if (!bday) return;
                var script = (state.language === 'ta') ? bday.personalized_40s_speech_ta : bday.personalized_40s_speech_en;
                speakTextWithNativeOrBrowserTts(script, state.language);
            });
        }

        var btnStopGreetingSpeech = document.getElementById('btnStopGreetingSpeech');
        if (btnStopGreetingSpeech) {
            btnStopGreetingSpeech.addEventListener('click', function () {
                stopNativeOrBrowserTts();
            });
        }

        var btnShareBirthdayGreeting = document.getElementById('btnShareBirthdayGreeting');
        if (btnShareBirthdayGreeting) {
            btnShareBirthdayGreeting.addEventListener('click', function () {
                var bday = state.birthdayGreetingData;
                if (!bday) return;
                var isTa = (state.language === 'ta');
                shareGreetingViaNativeOrWeb(
                    isTa ? 'இனிய பிறந்தநாள் வாழ்த்துகள்' : 'Happy Birthday Wishes',
                    isTa ? bday.share_text_ta : bday.share_text_en,
                    false
                );
            });
        }

        var btnPlayPreview40sSpeech = document.getElementById('btnPlayPreview40sSpeech');
        if (btnPlayPreview40sSpeech) {
            btnPlayPreview40sSpeech.addEventListener('click', function () {
                var card = state.activePreviewCard;
                if (!card) return;
                var script = (state.language === 'ta') ? card.personalized_40s_speech_ta : card.personalized_40s_speech_en;
                speakTextWithNativeOrBrowserTts(script, state.language);
            });
        }

        var btnSharePreviewWhatsApp = document.getElementById('btnSharePreviewWhatsApp');
        if (btnSharePreviewWhatsApp) {
            btnSharePreviewWhatsApp.addEventListener('click', function () {
                var card = state.activePreviewCard;
                if (!card) return;
                var isTa = (state.language === 'ta');
                shareGreetingViaNativeOrWeb(
                    isTa ? card.greeting_title_ta : card.greeting_title_en,
                    isTa ? card.share_text_ta : card.share_text_en,
                    true
                );
            });
        }

        var btnSharePreviewAndroidSheet = document.getElementById('btnSharePreviewAndroidSheet');
        if (btnSharePreviewAndroidSheet) {
            btnSharePreviewAndroidSheet.addEventListener('click', function () {
                var card = state.activePreviewCard;
                if (!card) return;
                var isTa = (state.language === 'ta');
                shareGreetingViaNativeOrWeb(
                    isTa ? card.greeting_title_ta : card.greeting_title_en,
                    isTa ? card.share_text_ta : card.share_text_en,
                    false
                );
            });
        }

        var btnSaveGreetingPreferences = document.getElementById('btnSaveGreetingPreferences');
        if (btnSaveGreetingPreferences) {
            btnSaveGreetingPreferences.addEventListener('click', function () {
                saveGreetingAndAiPreferencesFromUi();
            });
        }

        // Profile Logout
        var btnProfileLogout = document.getElementById('btnProfileLogout');
        if (btnProfileLogout) {
            btnProfileLogout.addEventListener('click', function () {
                handleLogout();
            });
        }

        // Profile Account Deletion (Google Play Compliance)
        var btnProfileDelete = document.getElementById('btnProfileDeleteAccount');
        if (btnProfileDelete) {
            btnProfileDelete.addEventListener('click', function () {
                var isTa = (state.language !== 'en');
                var msg = isTa
                    ? 'உங்கள் கணக்கை நிரந்தரமாக நீக்க விரும்புகிறீர்களா? உங்கள் அனைத்து விவரங்களும் நீக்கப்படும்.'
                    : 'Are you sure you want to permanently delete your account? All your personal data will be removed.';
                if (window.confirm(msg)) {
                    authApiFetch('/auth/delete-account', 'POST', {}).then(function (res) {
                        if (res && res.success) {
                            notifyUser(res.message);
                            handleLogout();
                        } else {
                            notifyUser((res && res.message) ? res.message : 'Error deleting account.');
                        }
                    });
                }
            });
        }

        // =====================================================================
        // Phase 6: Event Listeners for Agriculture, Livestock & Rural Services
        // =====================================================================

        // 1. Weather Controls
        var weatherDistrictSelect = document.getElementById('weatherDistrictSelect');
        if (weatherDistrictSelect) {
            weatherDistrictSelect.addEventListener('change', function () {
                loadWeatherScreen(false);
            });
        }
        var btnRefreshWeather = document.getElementById('btnRefreshWeather');
        if (btnRefreshWeather) {
            btnRefreshWeather.addEventListener('click', function () {
                loadWeatherScreen(false);
            });
        }
        var btnWeatherUseLocation = document.getElementById('btnWeatherUseLocation');
        if (btnWeatherUseLocation) {
            btnWeatherUseLocation.addEventListener('click', function () {
                loadWeatherScreen(true);
            });
        }

        // 2. Market Prices & Daily 6:30 AM Spoken Prices Controls
        var toggleDailySpokenPrices = document.getElementById('toggleDailySpokenPrices');
        if (toggleDailySpokenPrices) {
            toggleDailySpokenPrices.addEventListener('change', function () {
                var enabled = Boolean(this.checked);
                if (nativeBridge && typeof nativeBridge.setDailySpokenPricesEnabled === 'function') {
                    nativeBridge.setDailySpokenPricesEnabled(enabled);
                }
                var prefDaily = document.getElementById('prefDailySpokenPrices');
                if (prefDaily) prefDaily.checked = enabled;
                saveNotificationPreferencesFromUi();
            });
        }

        var btnSpeakMarketPricesNow = document.getElementById('btnSpeakMarketPricesNow');
        if (btnSpeakMarketPricesNow) {
            btnSpeakMarketPricesNow.addEventListener('click', function () {
                handleSpeakMarketPricesNow();
            });
        }

        var marketProductFilter = document.getElementById('marketProductFilter');
        var marketDistrictFilter = document.getElementById('marketDistrictFilter');
        var marketSortSelect = document.getElementById('marketSortSelect');
        var btnFilterMarketPrices = document.getElementById('btnFilterMarketPrices');

        if (marketProductFilter) marketProductFilter.addEventListener('change', loadMarketPricesScreen);
        if (marketDistrictFilter) marketDistrictFilter.addEventListener('change', loadMarketPricesScreen);
        if (marketSortSelect) marketSortSelect.addEventListener('change', loadMarketPricesScreen);
        if (btnFilterMarketPrices) btnFilterMarketPrices.addEventListener('click', loadMarketPricesScreen);

        // 3. Government Schemes Controls
        var schemesDepartmentFilter = document.getElementById('schemesDepartmentFilter');
        var schemesDistrictFilter = document.getElementById('schemesDistrictFilter');
        var schemesActiveOnlyCheck = document.getElementById('schemesActiveOnlyCheck');
        var btnFilterSchemes = document.getElementById('btnFilterSchemes');

        if (schemesDepartmentFilter) schemesDepartmentFilter.addEventListener('change', loadSchemesScreen);
        if (schemesDistrictFilter) schemesDistrictFilter.addEventListener('change', loadSchemesScreen);
        if (schemesActiveOnlyCheck) schemesActiveOnlyCheck.addEventListener('change', loadSchemesScreen);
        if (btnFilterSchemes) btnFilterSchemes.addEventListener('click', loadSchemesScreen);

        // 4. Vaccination Camps Controls
        var btnFilterCamps = document.getElementById('btnFilterCamps');
        if (btnFilterCamps) {
            btnFilterCamps.addEventListener('click', loadVaccinationCampsScreen);
        }

        // 5. Veterinary Hospitals Controls
        var btnFilterHospitals = document.getElementById('btnFilterHospitals');
        if (btnFilterHospitals) {
            btnFilterHospitals.addEventListener('click', function () {
                loadVeterinaryHospitalsScreen(false);
            });
        }
        var btnFindNearbyHospitals = document.getElementById('btnFindNearbyHospitals');
        if (btnFindNearbyHospitals) {
            btnFindNearbyHospitals.addEventListener('click', function () {
                loadVeterinaryHospitalsScreen(true);
            });
        }

        var btnLoadNearbyMechanics = document.getElementById('btnLoadNearbyMechanics');
        if (btnLoadNearbyMechanics) {
            btnLoadNearbyMechanics.addEventListener('click', loadNearbyMechanics);
        }

        // 6. Livestock Marketplace Controls
        var mpTabBtns = document.querySelectorAll('[data-mp-tab]');
        for (var mt = 0; mt < mpTabBtns.length; mt++) {
            mpTabBtns[mt].addEventListener('click', function () {
                switchMarketplaceTab(this.getAttribute('data-mp-tab'));
            });
        }

        var btnFilterMarketplace = document.getElementById('btnFilterMarketplace');
        if (btnFilterMarketplace) {
            btnFilterMarketplace.addEventListener('click', loadMarketplaceApprovedListings);
        }

        var mpInputPhotos = document.getElementById('mpInputPhotos');
        if (mpInputPhotos) {
            mpInputPhotos.addEventListener('change', function () {
                handlePhotoFilesSelected(this);
            });
        }

        var mpCreateListingForm = document.getElementById('mpCreateListingForm');
        if (mpCreateListingForm) {
            mpCreateListingForm.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleSubmitMarketplaceListing();
            });
        }

        // 7. Personal Livestock & Vaccination Reminders Controls
        var formAddLivestock = document.getElementById('formAddLivestock');
        if (formAddLivestock) {
            formAddLivestock.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleAddLivestockAnimal();
            });
        }

        var formAddLivestockReminder = document.getElementById('formAddLivestockReminder');
        if (formAddLivestockReminder) {
            formAddLivestockReminder.addEventListener('submit', function (evt) {
                evt.preventDefault();
                handleSaveLivestockReminder();
            });
        }

        // 8. Notification Preferences Toggles
        var notifPrefBoxes = document.querySelectorAll('[data-notif-pref]');
        for (var np = 0; np < notifPrefBoxes.length; np++) {
            notifPrefBoxes[np].addEventListener('change', function () {
                saveNotificationPreferencesFromUi();
            });
        }
    }

    // Expose back press and permission callback handlers for MainActivity.kt
    window.UngalinNanbanApp = {
        navigateTo: navigateTo,
        setLanguage: applyLanguage,
        setTheme: applyTheme,
        refreshDrivingTelemetry: refreshDrivingTelemetryUi,
        // Phase 8: helpers shared with js/ramanathapuram-map.js
        authApiFetch: authApiFetch,
        apiFetch: apiFetch,
        getLanguage: function () { return state.language; },
        dialNumber: dialEmergencyNumber,
        notifyUser: notifyUser,
        onMapLocationPermissionResult: function (granted) {
            if (window.RamnadMap && typeof window.RamnadMap.onLocationPermissionResult === 'function') {
                window.RamnadMap.onLocationPermissionResult(granted);
            }
        },
        onDrivingPermissionResult: function (granted) {
            refreshDrivingTelemetryUi();
            var permBox = document.getElementById('drivingPermissionNotice');
            if (!granted && permBox) {
                permBox.style.display = 'block';
            }
        },
        onMicPermissionResult: function (granted) {
            refreshDrivingTelemetryUi();
            notifyUser(granted
                ? (state.language === 'ta' ? 'ஒலிவாங்கி அனுமதி வழங்கப்பட்டது (குரல் பதில் தயார்)' : 'Microphone permission granted for hands-free voice response.')
                : (state.language === 'ta' ? 'ஒலிவாங்கி அனுமதி மறுக்கப்பட்டது. பொத்தான் மூலம் பதிலளிக்கலாம்.' : 'Microphone permission denied. Use the fallback button when stopped.'));
        },
        onAiVoiceInputEvent: function (payload) {
            if (!payload) return;
            var statusBanner = document.getElementById('aiVoiceStatusBanner');
            var inputEl = document.getElementById('aiChatInput');

            if (payload.status === 'listening' || payload.status === 'processing') {
                if (statusBanner) {
                    statusBanner.textContent = (state.language === 'ta')
                        ? '🎤 கேட்கிறது... தமிழில் அல்லது ஆங்கிலத்தில் பேசவும்'
                        : '🎤 Listening... Speak in Tamil or English';
                    statusBanner.style.display = 'block';
                }
            } else if (payload.status === 'partial' || payload.status === 'result') {
                if (inputEl && payload.transcript) {
                    inputEl.value = payload.transcript;
                    inputEl.focus();
                }
                if (payload.status === 'result' && statusBanner) {
                    statusBanner.style.display = 'none';
                }
            } else if (payload.status === 'error') {
                if (statusBanner) statusBanner.style.display = 'none';
                if (payload.errorMessage) {
                    setAlert('aiAlertBanner', payload.errorMessage, 'error');
                }
            }
        },
        handleBackPress: function () {
            var legalModal = document.getElementById('legalModalBackdrop');
            if (legalModal && legalModal.classList.contains('active')) {
                closeLegalModal();
                return true;
            }
            var splash = document.getElementById('screen-splash');
            if (splash && splash.classList.contains('active')) {
                dismissSplash();
                return true;
            }
            if (!state.isAuthenticated) {
                if (state.currentScreen === 'auth-otp' || state.currentScreen === 'language') {
                    navigateTo('auth-login');
                    return true;
                }
                return false;
            }
            if (state.currentScreen !== 'home') {
                navigateTo('home');
                return true;
            }
            return false;
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        loadPreferences();
        applyTheme(state.theme);
        applyLanguage(state.language);
        bindEvents();
        fetchDistricts();
        loadCurrentUserProfile(true);
    });
})();
