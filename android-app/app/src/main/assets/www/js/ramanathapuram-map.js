/**
 * Ungalin Nanban — Phase 8: Ramanathapuram 3D District Map & Location-Based Features
 * Supports:
 * - MapLibre GL JS 3D terrain (pitch/tilt, rotation, pan, zoom) + offline 2D/3D Canvas vector fallback.
 * - Verified Ramanathapuram boundary GeoJSON (OSM Relation #1819773).
 * - On-demand one-shot user location via Android bridge (never tracks in background).
 * - Marker filtering (Hospitals, Vet Clinics, Mechanics, Petrol, Hazards, Blackspots, Govt, Marketplace).
 * - Tamil and English location search.
 * - Marker details with phone dialer and external navigation.
 * - Road hazard and map correction report submission.
 */
(function () {
    'use strict';

    var map = null;
    var mapData = null;
    var currentMarkers = [];
    var mapLibreMarkers = [];
    var userLocationMarker = null;
    var userLocationCoords = null;
    var selectedMarker = null;
    var is3DMode = true;
    var isBoundaryVisible = true;
    var activeCategory = 'all';
    var isFallbackMode = false;
    var fallbackScale = 1;
    var fallbackOffset = { x: 0, y: 0 };
    var isDraggingFallback = false;
    var dragStartPos = { x: 0, y: 0 };

    var RAMNAD_CENTER = [78.8395, 9.3649];
    var RAMNAD_BOUNDS = [
        [78.1500, 9.0500], // Southwest
        [79.5000, 9.9500]  // Northeast
    ];

    var CATEGORY_ICONS = {
        'town': { icon: '🏘️', color: '#64748b', label_ta: 'நகரம்', label_en: 'Town' },
        'village': { icon: '🏡', color: '#64748b', label_ta: 'கிராமம்', label_en: 'Village' },
        'hospital': { icon: '🏥', color: '#ef4444', label_ta: 'மருத்துவமனை', label_en: 'Hospital' },
        'veterinary_hospital': { icon: '🐾', color: '#10b981', label_ta: 'கால்நடை மருத்துவமனை', label_en: 'Veterinary Hospital' },
        'mechanic': { icon: '🔧', color: '#f59e0b', label_ta: 'மெக்கானிக்', label_en: 'Mechanic' },
        'petrol_station': { icon: '⛽', color: '#3b82f6', label_ta: 'பெட்ரோல் நிலையம்', label_en: 'Petrol Station' },
        'road_hazard': { icon: '⚠️', color: '#dc2626', label_ta: 'சாலை ஆபத்து', label_en: 'Road Hazard' },
        'accident_blackspot': { icon: '🛑', color: '#b91c1c', label_ta: 'விபத்துப் பகுதி', label_en: 'Accident Blackspot' },
        'government_office': { icon: '🏛️', color: '#8b5cf6', label_ta: 'அரசு அலுவலகம்', label_en: 'Govt Office' },
        'highway_landmark': { icon: '🌉', color: '#0ea5e9', label_ta: 'நெடுஞ்சாலைப் பாலம்', label_en: 'Highway Bridge' },
        'coastal_landmark': { icon: '🌊', color: '#06b6d4', label_ta: 'கடற்கரை இடம்', label_en: 'Coastal Landmark' },
        'marketplace_location': { icon: '🐄', color: '#22c55e', label_ta: 'கால்நடை சந்தை', label_en: 'Livestock Market' },
        'other': { icon: '📍', color: '#ff7a00', label_ta: 'இடம்', label_en: 'Place' }
    };

    function init() {
        bindControls();
    }

    function open() {
        var loading = document.getElementById('ramnadMapLoading');
        if (loading) loading.style.display = 'flex';

        loadMapData().then(function () {
            if (window.maplibregl && !isFallbackMode) {
                initMapLibre();
            } else {
                initFallbackMap();
            }
        }).catch(function (err) {
            console.warn('Map data load failed, using local offline fallback', err);
            initFallbackMap();
        });
    }

    function loadMapData() {
        var api = window.UngalinNanbanApp && window.UngalinNanbanApp.apiFetch
            ? window.UngalinNanbanApp.apiFetch
            : function (path) { return window.fetch('https://ungalnanban.onrender.com/api' + path).then(function (r) { return r.json(); }); };

        return api('/map/ramanathapuram', 'GET', null, null).then(function (res) {
            if (res && res.success && res.data) {
                mapData = res.data;
                currentMarkers = res.data.markers || [];
                renderMarkers();
            }
        });
    }

    function initMapLibre() {
        var container = document.getElementById('ramnadMapLibreContainer');
        var canvasFallback = document.getElementById('ramnadFallbackCanvas');
        if (!container) return;

        if (canvasFallback) canvasFallback.style.display = 'none';
        container.style.display = 'block';

        if (map) {
            map.resize();
            var loading = document.getElementById('ramnadMapLoading');
            if (loading) loading.style.display = 'none';
            return;
        }

        try {
            var mapStyle = {
                version: 8,
                sources: {
                    'osm-tiles': {
                        type: 'raster',
                        tiles: [
                            'https://cartodb-basemaps-a.global.ssl.fastly.net/dark_all/{z}/{x}/{y}.png',
                            'https://cartodb-basemaps-b.global.ssl.fastly.net/dark_all/{z}/{x}/{y}.png'
                        ],
                        tileSize: 256,
                        attribution: '&copy; OpenStreetMap contributors & CARTO'
                    },
                    'terrain-dem': {
                        type: 'raster-dem',
                        tiles: [
                            'https://s3.amazonaws.com/elevation-tiles-prod/terrarium/{z}/{x}/{y}.png'
                        ],
                        tileSize: 256,
                        encoding: 'terrarium'
                    }
                },
                layers: [
                    {
                        id: 'osm-tiles-layer',
                        type: 'raster',
                        source: 'osm-tiles',
                        minzoom: 0,
                        maxzoom: 19
                    }
                ],
                terrain: {
                    source: 'terrain-dem',
                    exaggeration: 1.5
                }
            };

            map = new maplibregl.Map({
                container: 'ramnadMapLibreContainer',
                style: mapStyle,
                center: RAMNAD_CENTER,
                zoom: 9.2,
                pitch: is3DMode ? 45 : 0,
                bearing: -15,
                maxBounds: RAMNAD_BOUNDS
            });

            map.addControl(new maplibregl.NavigationControl({ showCompass: true, showZoom: true }), 'top-left');

            map.on('load', function () {
                var loading = document.getElementById('ramnadMapLoading');
                if (loading) loading.style.display = 'none';

                addBoundaryLayer();
                renderMarkers();
            });

            map.on('error', function () {
                console.warn('MapLibre error encountered, falling back to 2D Canvas');
                initFallbackMap();
            });

            map.on('click', function (e) {
                var latInput = document.getElementById('mapReportLat');
                var lngInput = document.getElementById('mapReportLng');
                if (latInput && lngInput) {
                    latInput.value = e.lngLat.lat.toFixed(7);
                    lngInput.value = e.lngLat.lng.toFixed(7);
                }
            });

        } catch (e) {
            console.warn('WebGL / MapLibre initialization failed, switching to 2D canvas', e);
            initFallbackMap();
        }
    }

    function addBoundaryLayer() {
        if (!map) return;
        var boundaryData = window.RAMNAD_BOUNDARY_GEOJSON || null;
        if (!boundaryData) return;

        if (!map.getSource('ramnad-boundary')) {
            map.addSource('ramnad-boundary', {
                type: 'geojson',
                data: boundaryData
            });

            map.addLayer({
                id: 'ramnad-boundary-fill',
                type: 'fill',
                source: 'ramnad-boundary',
                paint: {
                    'fill-color': '#ff7a00',
                    'fill-opacity': isBoundaryVisible ? 0.08 : 0
                }
            });

            map.addLayer({
                id: 'ramnad-boundary-line',
                type: 'line',
                source: 'ramnad-boundary',
                paint: {
                    'line-color': '#ff7a00',
                    'line-width': isBoundaryVisible ? 2.5 : 0,
                    'line-dasharray': [2, 1]
                }
            });
        } else {
            map.setPaintProperty('ramnad-boundary-fill', 'fill-opacity', isBoundaryVisible ? 0.08 : 0);
            map.setPaintProperty('ramnad-boundary-line', 'line-width', isBoundaryVisible ? 2.5 : 0);
        }
    }

    function renderMarkers() {
        // Clean up previous MapLibre markers
        for (var i = 0; i < mapLibreMarkers.length; i++) {
            mapLibreMarkers[i].remove();
        }
        mapLibreMarkers = [];

        var filtered = currentMarkers.filter(function (m) {
            if (activeCategory === 'all') return true;
            var cats = activeCategory.split(',');
            return cats.indexOf(m.category) !== -1;
        });

        if (map && !isFallbackMode) {
            filtered.forEach(function (m) {
                var meta = CATEGORY_ICONS[m.category] || CATEGORY_ICONS.other;
                var el = document.createElement('div');
                el.className = 'ramnad-marker-pulse';
                el.style.backgroundColor = meta.color;
                el.textContent = meta.icon;
                el.title = m.title_ta || m.title_en;

                el.addEventListener('click', function (e) {
                    e.stopPropagation();
                    showMarkerDetail(m);
                });

                var marker = new maplibregl.Marker({ element: el })
                    .setLngLat([m.longitude, m.latitude])
                    .addTo(map);

                mapLibreMarkers.push(marker);
            });
        } else if (isFallbackMode) {
            drawFallbackCanvas();
        }
    }

    function showMarkerDetail(m) {
        selectedMarker = m;
        var card = document.getElementById('mapSelectedMarkerCard');
        if (!card) return;

        var titleEl = document.getElementById('mapDetailTitle');
        var subEl = document.getElementById('mapDetailSub');
        var descEl = document.getElementById('mapDetailDesc');
        var catBadge = document.getElementById('mapDetailCategory');
        var metaEl = document.getElementById('mapDetailMeta');
        var distEl = document.getElementById('mapDetailDistance');
        var callBtn = document.getElementById('btnMapDetailCall');

        var isTa = (!window.UngalinNanbanApp || window.UngalinNanbanApp.getLanguage() !== 'en');
        var catInfo = CATEGORY_ICONS[m.category] || CATEGORY_ICONS.other;

        if (catBadge) {
            catBadge.textContent = isTa ? catInfo.label_ta : catInfo.label_en;
            catBadge.style.backgroundColor = catInfo.color;
            catBadge.style.color = '#ffffff';
        }

        if (titleEl) titleEl.textContent = isTa ? (m.title_ta || m.title_en) : (m.title_en || m.title_ta);
        if (subEl) subEl.textContent = (m.road_name ? (m.road_name + ' • ') : '') + (m.address || '');
        if (descEl) descEl.textContent = isTa ? (m.description_ta || m.description_en) : (m.description_en || m.description_ta);

        if (metaEl) {
            metaEl.innerHTML = '<strong>' + (isTa ? 'ஆதாரம்' : 'Source') + ':</strong> ' + (m.source_name || 'Ungalin Nanban') +
                               (m.last_verified_date ? (' • ' + (isTa ? 'சரிபார்க்கப்பட்ட நாள்' : 'Verified') + ': ' + m.last_verified_date) : '');
        }

        if (distEl) {
            if (userLocationCoords) {
                var dKm = computeHaversineDistance(
                    userLocationCoords[1], userLocationCoords[0],
                    m.latitude, m.longitude
                );
                distEl.textContent = (isTa ? 'நேர்க்கோட்டுத் தூரம்: ~' : 'Straight-line distance: ~') + dKm.toFixed(1) + ' km';
            } else {
                distEl.textContent = '';
            }
        }

        if (callBtn) {
            if (m.contact_phone && m.contact_phone.trim() !== '') {
                callBtn.style.display = 'block';
                callBtn.onclick = function () {
                    if (window.UngalinNanbanApp && window.UngalinNanbanApp.dialNumber) {
                        window.UngalinNanbanApp.dialNumber(m.contact_phone);
                    }
                };
            } else {
                callBtn.style.display = 'none';
            }
        }

        var navBtn = document.getElementById('btnMapDetailNavigate');
        if (navBtn) {
            navBtn.onclick = function () {
                var url = 'https://www.google.com/maps/dir/?api=1&destination=' + m.latitude + ',' + m.longitude;
                if (window.UngalinNanbanNative && typeof window.UngalinNanbanNative.openMapsLocation === 'function') {
                    window.UngalinNanbanNative.openMapsLocation(m.latitude, m.longitude, m.title_en || m.title_ta);
                } else {
                    window.open(url, '_blank');
                }
            };
        }

        var corrBtn = document.getElementById('btnMapDetailCorrection');
        if (corrBtn) {
            corrBtn.onclick = function () {
                openReportForm('map_location_correction', m);
            };
        }

        card.style.display = 'block';
        card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function computeHaversineDistance(lat1, lon1, lat2, lon2) {
        var R = 6371; // Earth radius in km
        var dLat = (lat2 - lat1) * Math.PI / 180;
        var dLon = (lon2 - lon1) * Math.PI / 180;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                Math.sin(dLon / 2) * Math.sin(dLon / 2);
        var c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
        return R * c;
    }

    function initFallbackMap() {
        isFallbackMode = true;
        var loading = document.getElementById('ramnadMapLoading');
        if (loading) loading.style.display = 'none';

        var badge = document.getElementById('ramnadMapModeBadge');
        if (badge) badge.textContent = '2D Canvas';

        var container = document.getElementById('ramnadMapLibreContainer');
        var canvas = document.getElementById('ramnadFallbackCanvas');
        if (container) container.style.display = 'none';
        if (canvas) {
            canvas.style.display = 'block';
            setupFallbackInteractions(canvas);
            drawFallbackCanvas();
        }
    }

    function setupFallbackInteractions(canvas) {
        function resize() {
            canvas.width = canvas.parentElement.clientWidth || 360;
            canvas.height = canvas.parentElement.clientHeight || 380;
            drawFallbackCanvas();
        }
        window.addEventListener('resize', resize);
        resize();

        canvas.addEventListener('mousedown', function (e) {
            isDraggingFallback = true;
            dragStartPos = { x: e.clientX - fallbackOffset.x, y: e.clientY - fallbackOffset.y };
        });
        window.addEventListener('mousemove', function (e) {
            if (!isDraggingFallback) return;
            fallbackOffset.x = e.clientX - dragStartPos.x;
            fallbackOffset.y = e.clientY - dragStartPos.y;
            drawFallbackCanvas();
        });
        window.addEventListener('mouseup', function () { isDraggingFallback = false; });

        canvas.addEventListener('touchstart', function (e) {
            if (e.touches.length === 1) {
                isDraggingFallback = true;
                dragStartPos = { x: e.touches[0].clientX - fallbackOffset.x, y: e.touches[0].clientY - fallbackOffset.y };
            }
        });
        canvas.addEventListener('touchmove', function (e) {
            if (!isDraggingFallback || e.touches.length !== 1) return;
            fallbackOffset.x = e.touches[0].clientX - dragStartPos.x;
            fallbackOffset.y = e.touches[0].clientY - dragStartPos.y;
            drawFallbackCanvas();
        });
        canvas.addEventListener('touchend', function () { isDraggingFallback = false; });

        canvas.addEventListener('click', function (e) {
            var rect = canvas.getBoundingClientRect();
            var clickX = e.clientX - rect.left;
            var clickY = e.clientY - rect.top;

            // Check if user clicked any marker
            var filtered = currentMarkers.filter(function (m) {
                if (activeCategory === 'all') return true;
                var cats = activeCategory.split(',');
                return cats.indexOf(m.category) !== -1;
            });

            for (var i = 0; i < filtered.length; i++) {
                var m = filtered[i];
                var pt = projectGeoToCanvas(m.longitude, m.latitude, canvas.width, canvas.height);
                var dist = Math.hypot(clickX - pt.x, clickY - pt.y);
                if (dist <= 16) {
                    showMarkerDetail(m);
                    return;
                }
            }
        });
    }

    function projectGeoToCanvas(lon, lat, width, height) {
        var minLon = RAMNAD_BOUNDS[0][0];
        var maxLon = RAMNAD_BOUNDS[1][0];
        var minLat = RAMNAD_BOUNDS[0][1];
        var maxLat = RAMNAD_BOUNDS[1][1];

        var normX = (lon - minLon) / (maxLon - minLon);
        var normY = 1 - (lat - minLat) / (maxLat - minLat); // Invert Y for screen coords

        var padding = 24;
        var drawW = (width - padding * 2) * fallbackScale;
        var drawH = (height - padding * 2) * fallbackScale;

        return {
            x: padding + normX * drawW + fallbackOffset.x,
            y: padding + normY * drawH + fallbackOffset.y
        };
    }

    function drawFallbackCanvas() {
        var canvas = document.getElementById('ramnadFallbackCanvas');
        if (!canvas) return;
        var ctx = canvas.getContext('2d');
        if (!ctx) return;

        var w = canvas.width;
        var h = canvas.height;

        ctx.fillStyle = '#0a1120';
        ctx.fillRect(0, 0, w, h);

        // Draw Ramanathapuram Boundary
        if (isBoundaryVisible && window.RAMNAD_BOUNDARY_GEOJSON) {
            ctx.save();
            ctx.strokeStyle = '#ff7a00';
            ctx.lineWidth = 2;
            ctx.fillStyle = 'rgba(255, 122, 0, 0.08)';

            var features = window.RAMNAD_BOUNDARY_GEOJSON.features || [];
            for (var f = 0; f < features.length; f++) {
                var geom = features[f].geometry;
                if (!geom) continue;

                var rings = [];
                if (geom.type === 'Polygon') {
                    rings = geom.coordinates;
                } else if (geom.type === 'MultiPolygon') {
                    for (var mp = 0; mp < geom.coordinates.length; mp++) {
                        rings = rings.concat(geom.coordinates[mp]);
                    }
                }

                for (var r = 0; r < rings.length; r++) {
                    var ring = rings[r];
                    if (!ring || ring.length < 3) continue;

                    ctx.beginPath();
                    for (var p = 0; p < ring.length; p++) {
                        var pt = projectGeoToCanvas(ring[p][0], ring[p][1], w, h);
                        if (p === 0) ctx.moveTo(pt.x, pt.y);
                        else ctx.lineTo(pt.x, pt.y);
                    }
                    ctx.closePath();
                    ctx.fill();
                    ctx.stroke();
                }
            }
            ctx.restore();
        }

        // Draw Markers
        var filtered = currentMarkers.filter(function (m) {
            if (activeCategory === 'all') return true;
            var cats = activeCategory.split(',');
            return cats.indexOf(m.category) !== -1;
        });

        for (var i = 0; i < filtered.length; i++) {
            var m = filtered[i];
            var pt = projectGeoToCanvas(m.longitude, m.latitude, w, h);
            var meta = CATEGORY_ICONS[m.category] || CATEGORY_ICONS.other;

            ctx.save();
            ctx.beginPath();
            ctx.arc(pt.x, pt.y, 8, 0, Math.PI * 2);
            ctx.fillStyle = meta.color;
            ctx.fill();
            ctx.lineWidth = 2;
            ctx.strokeStyle = '#ffffff';
            ctx.stroke();

            ctx.font = '10px sans-serif';
            ctx.fillStyle = '#ffffff';
            ctx.textAlign = 'center';
            ctx.fillText(m.title_ta ? m.title_ta.slice(0, 8) : '', pt.x, pt.y + 18);
            ctx.restore();
        }

        // Draw User Location if available
        if (userLocationCoords) {
            var uPt = projectGeoToCanvas(userLocationCoords[0], userLocationCoords[1], w, h);
            ctx.save();
            ctx.beginPath();
            ctx.arc(uPt.x, uPt.y, 6, 0, Math.PI * 2);
            ctx.fillStyle = '#38bdf8';
            ctx.fill();
            ctx.lineWidth = 2;
            ctx.strokeStyle = '#ffffff';
            ctx.stroke();
            ctx.restore();
        }
    }

    function bindControls() {
        // 2D / 3D Toggle
        var btn3D = document.getElementById('btnMapToggle3D');
        if (btn3D) {
            btn3D.addEventListener('click', function () {
                is3DMode = !is3DMode;
                btn3D.textContent = is3DMode ? '2D வரைபடம்' : '3D நிலப்பரப்பு';
                var badge = document.getElementById('ramnadMapModeBadge');
                if (badge) badge.textContent = is3DMode ? '3D' : '2D';

                if (map) {
                    map.easeTo({
                        pitch: is3DMode ? 45 : 0,
                        duration: 800
                    });
                }
            });
        }

        // Boundary Toggle
        var btnBoundary = document.getElementById('btnMapToggleBoundary');
        if (btnBoundary) {
            btnBoundary.addEventListener('click', function () {
                isBoundaryVisible = !isBoundaryVisible;
                btnBoundary.classList.toggle('active', isBoundaryVisible);
                if (map) {
                    addBoundaryLayer();
                } else if (isFallbackMode) {
                    drawFallbackCanvas();
                }
            });
        }

        // Rotations
        var btnRotLeft = document.getElementById('btnMapRotateLeft');
        if (btnRotLeft) {
            btnRotLeft.addEventListener('click', function () {
                if (map) map.rotateTo(map.getBearing() - 30, { duration: 500 });
            });
        }
        var btnRotRight = document.getElementById('btnMapRotateRight');
        if (btnRotRight) {
            btnRotRight.addEventListener('click', function () {
                if (map) map.rotateTo(map.getBearing() + 30, { duration: 500 });
            });
        }

        // Recenter
        var btnRecenter = document.getElementById('btnMapRecenter');
        if (btnRecenter) {
            btnRecenter.addEventListener('click', function () {
                if (map) {
                    map.flyTo({ center: RAMNAD_CENTER, zoom: 9.2, pitch: is3DMode ? 45 : 0, bearing: -15 });
                } else if (isFallbackMode) {
                    fallbackOffset = { x: 0, y: 0 };
                    fallbackScale = 1;
                    drawFallbackCanvas();
                }
            });
        }

        // User Location (on-demand one-shot)
        var btnMyLoc = document.getElementById('btnMapMyLocation');
        if (btnMyLoc) {
            btnMyLoc.addEventListener('click', function () {
                requestUserLocation();
            });
        }

        // Category Chips
        var chips = document.querySelectorAll('[data-map-cat]');
        for (var i = 0; i < chips.length; i++) {
            chips[i].addEventListener('click', function () {
                for (var j = 0; j < chips.length; j++) chips[j].classList.remove('active');
                this.classList.add('active');
                activeCategory = this.getAttribute('data-map-cat') || 'all';
                renderMarkers();
            });
        }

        // Location Search
        var searchForm = document.getElementById('mapSearchForm');
        var searchInput = document.getElementById('mapSearchInput');
        var searchResults = document.getElementById('mapSearchResults');

        if (searchForm && searchInput) {
            searchForm.addEventListener('submit', function (e) {
                e.preventDefault();
                var q = searchInput.value.trim();
                if (!q) return;

                var api = window.UngalinNanbanApp && window.UngalinNanbanApp.apiFetch
                    ? window.UngalinNanbanApp.apiFetch
                    : function (path) { return window.fetch('https://ungalnanban.onrender.com/api' + path).then(function (r) { return r.json(); }); };

                api('/map/ramanathapuram/search?q=' + encodeURIComponent(q), 'GET', null, null).then(function (res) {
                    if (!searchResults) return;
                    searchResults.innerHTML = '';

                    if (!res || !res.success || !res.data || !res.data.items || res.data.items.length === 0) {
                        searchResults.innerHTML = '<div style="padding:12px;color:var(--text-muted);">' +
                            (window.UngalinNanbanApp && window.UngalinNanbanApp.getLanguage() === 'en'
                                ? 'No locations found in Ramanathapuram.'
                                : 'இராமநாதபுரத்தில் இடங்கள் எதுவும் கிடைக்கவில்லை.') + '</div>';
                        searchResults.style.display = 'block';
                        return;
                    }

                    var items = res.data.items;
                    for (var k = 0; k < items.length; k++) {
                        (function (item) {
                            var row = document.createElement('div');
                            row.className = 'map-search-item';
                            row.innerHTML = '<div><div class="map-search-item-title">' + (item.title_ta || item.title_en) + '</div>' +
                                            '<div class="map-search-item-sub">' + (item.address || item.road_name || '') + '</div></div>' +
                                            '<span style="font-size:1.1rem;">📍</span>';
                            row.addEventListener('click', function () {
                                searchResults.style.display = 'none';
                                flyToCoords(item.longitude, item.latitude);
                                showMarkerDetail({
                                    title_ta: item.title_ta,
                                    title_en: item.title_en,
                                    category: item.category || 'other',
                                    road_name: item.road_name,
                                    address: item.address,
                                    latitude: item.latitude,
                                    longitude: item.longitude,
                                    source_name: item.source || 'Search'
                                });
                            });
                            searchResults.appendChild(row);
                        })(items[k]);
                    }
                    searchResults.style.display = 'block';
                });
            });
        }

        // Close Detail Card
        var btnCloseDetail = document.getElementById('btnCloseMapDetail');
        if (btnCloseDetail) {
            btnCloseDetail.addEventListener('click', function () {
                var card = document.getElementById('mapSelectedMarkerCard');
                if (card) card.style.display = 'none';
            });
        }

        // Report Hazard Form
        var btnOpenReport = document.getElementById('btnOpenMapReport');
        var reportCard = document.getElementById('mapReportFormCard');
        var btnCancelReport = document.getElementById('btnCancelMapReport');
        var reportForm = document.getElementById('mapReportForm');

        if (btnOpenReport && reportCard) {
            btnOpenReport.addEventListener('click', function () {
                openReportForm('new_highway_hazard', null);
            });
        }
        if (btnCancelReport && reportCard) {
            btnCancelReport.addEventListener('click', function () {
                reportCard.style.display = 'none';
            });
        }
        if (reportForm) {
            reportForm.addEventListener('submit', function (e) {
                e.preventDefault();
                submitReport();
            });
        }
    }

    function openReportForm(reportType, targetMarker) {
        var card = document.getElementById('mapReportFormCard');
        if (!card) return;

        var typeSelect = document.getElementById('mapReportType');
        var titleInput = document.getElementById('mapReportTitle');
        var roadInput = document.getElementById('mapReportRoad');
        var latInput = document.getElementById('mapReportLat');
        var lngInput = document.getElementById('mapReportLng');
        var subtypeRow = document.getElementById('mapReportHazardSubtypeRow');

        if (typeSelect) typeSelect.value = reportType;
        if (subtypeRow) subtypeRow.style.display = (reportType === 'new_highway_hazard') ? 'block' : 'none';

        if (targetMarker) {
            if (titleInput) titleInput.value = targetMarker.title_ta || targetMarker.title_en || '';
            if (roadInput) roadInput.value = targetMarker.road_name || targetMarker.address || '';
            if (latInput) latInput.value = targetMarker.latitude;
            if (lngInput) lngInput.value = targetMarker.longitude;
        } else if (userLocationCoords) {
            if (latInput) latInput.value = userLocationCoords[1].toFixed(7);
            if (lngInput) lngInput.value = userLocationCoords[0].toFixed(7);
        }

        card.style.display = 'block';
        card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function submitReport() {
        var typeSelect = document.getElementById('mapReportType');
        var subtypeSelect = document.getElementById('mapReportSubtype');
        var titleInput = document.getElementById('mapReportTitle');
        var roadInput = document.getElementById('mapReportRoad');
        var descInput = document.getElementById('mapReportDesc');
        var latInput = document.getElementById('mapReportLat');
        var lngInput = document.getElementById('mapReportLng');
        var msgEl = document.getElementById('mapReportMsg');

        var payload = {
            report_type: typeSelect ? typeSelect.value : 'new_highway_hazard',
            hazard_subtype: subtypeSelect ? subtypeSelect.value : 'other',
            report_title: titleInput ? titleInput.value.trim() : '',
            road_name: roadInput ? roadInput.value.trim() : '',
            description: descInput ? descInput.value.trim() : '',
            latitude: latInput ? parseFloat(latInput.value) : null,
            longitude: lngInput ? parseFloat(lngInput.value) : null
        };

        if (!payload.latitude || !payload.longitude) {
            if (msgEl) {
                msgEl.className = 'auth-alert error';
                msgEl.textContent = 'Please tap on the map to choose coordinates first.';
                msgEl.style.display = 'block';
            }
            return;
        }

        var authApi = window.UngalinNanbanApp && window.UngalinNanbanApp.authApiFetch
            ? window.UngalinNanbanApp.authApiFetch
            : function (p, m, body) { return window.fetch('https://ungalnanban.onrender.com/api' + p, { method: m, body: JSON.stringify(body) }).then(function (r) { return r.json(); }); };

        authApi('/map/reports', 'POST', payload).then(function (res) {
            if (!msgEl) return;
            if (res && res.success) {
                msgEl.className = 'auth-alert success';
                msgEl.textContent = res.message || 'Report submitted for admin review.';
                msgEl.style.display = 'block';
                setTimeout(function () {
                    var card = document.getElementById('mapReportFormCard');
                    if (card) card.style.display = 'none';
                    if (descInput) descInput.value = '';
                }, 2000);
            } else {
                msgEl.className = 'auth-alert error';
                msgEl.textContent = (res && res.message) ? res.message : 'Error submitting report.';
                msgEl.style.display = 'block';
            }
        });
    }

    function flyToCoords(lon, lat) {
        if (map) {
            map.flyTo({ center: [lon, lat], zoom: 12, pitch: is3DMode ? 45 : 0 });
        } else if (isFallbackMode) {
            // Recenter canvas to target
            fallbackScale = 1.6;
            drawFallbackCanvas();
        }
    }

    function requestUserLocation() {
        if (window.UngalinNanbanNative && typeof window.UngalinNanbanNative.requestMapLocationNative === 'function') {
            try {
                var raw = window.UngalinNanbanNative.requestMapLocationNative();
                var data = JSON.parse(raw);
                if (data.available && data.latitude && data.longitude) {
                    onLocationAcquired(data.latitude, data.longitude);
                }
            } catch (e) {
                console.warn('requestMapLocationNative error', e);
            }
        } else if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(function (pos) {
                onLocationAcquired(pos.coords.latitude, pos.coords.longitude);
            }, function (err) {
                console.warn('Geolocation error', err);
            });
        }
    }

    function onLocationAcquired(lat, lng) {
        userLocationCoords = [lng, lat];

        if (map) {
            if (!userLocationMarker) {
                var el = document.createElement('div');
                el.className = 'ramnad-user-loc-dot';
                userLocationMarker = new maplibregl.Marker({ element: el })
                    .setLngLat([lng, lat])
                    .addTo(map);
            } else {
                userLocationMarker.setLngLat([lng, lat]);
            }
            map.flyTo({ center: [lng, lat], zoom: 11 });
        } else if (isFallbackMode) {
            drawFallbackCanvas();
        }

        if (window.UngalinNanbanApp && window.UngalinNanbanApp.notifyUser) {
            var isTa = (window.UngalinNanbanApp.getLanguage() !== 'en');
            window.UngalinNanbanApp.notifyUser(isTa ? 'உங்கள் இருப்பிடம் வரைபடத்தில் காட்டப்பட்டுள்ளது' : 'Your location is shown on the map');
        }
    }

    function onLocationPermissionResult(granted) {
        if (granted) {
            requestUserLocation();
        } else {
            var banner = document.getElementById('mapStatusBanner');
            if (banner) {
                var isTa = (!window.UngalinNanbanApp || window.UngalinNanbanApp.getLanguage() !== 'en');
                banner.className = 'auth-alert error';
                banner.textContent = isTa
                    ? 'இருப்பிட அனுமதி மறுக்கப்பட்டது. வரைபடத்தை வழக்கம் போல் தொடர்ந்து பயன்படுத்தலாம்.'
                    : 'Location permission denied. You can continue exploring the map manually.';
                banner.style.display = 'block';
                setTimeout(function () { banner.style.display = 'none'; }, 4000);
            }
        }
    }

    document.addEventListener('DOMContentLoaded', init);

    window.RamnadMap = {
        open: open,
        onLocationPermissionResult: onLocationPermissionResult
    };

})();
