/**
 * Ungalin Nanban (உங்களின் நண்பன்) - Phase 3 Admin Portal & CRUD Controller
 * Connects every Admin module page to the real PHP REST API & MySQL database.
 */
(function () {
    'use strict';

    // Responsive sidebar toggle
    var sidebar = document.getElementById('adminSidebar');
    var toggleBtn = document.getElementById('sidebarToggleBtn');
    var closeBtn = document.getElementById('sidebarCloseBtn');

    if (toggleBtn && sidebar) {
        toggleBtn.addEventListener('click', function () {
            sidebar.classList.toggle('open');
        });
    }
    if (closeBtn && sidebar) {
        closeBtn.addEventListener('click', function () {
            sidebar.classList.remove('open');
        });
    }

    var ctx = window.UNGALIN_ADMIN_CONTEXT || null;
    if (!ctx || !document.getElementById('crudModuleContainer')) {
        return;
    }

    var state = {
        page: 1,
        limit: 15,
        filters: {},
        items: [],
        editingId: null,
        pendingConfirmCallback: null
    };

    function escapeHtml(val) {
        if (val === null || val === undefined) return '';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function districtOptionsHtml(allowAllLabel) {
        var html = '<option value="">' + escapeHtml(allowAllLabel || '-- Select District --') + '</option>';
        var list = ctx.districts || [];
        for (var i = 0; i < list.length; i++) {
            var d = list[i];
            html += '<option value="' + escapeHtml(d.id) + '">'
                + escapeHtml(d.name_en + ' (' + d.name_ta + ')')
                + '</option>';
        }
        return html;
    }

    /**
     * Module schema definitions for filters, table columns, and Add/Edit forms.
     */
    var MODULE_SCHEMAS = {
        'highway-hazards': {
            endpoint: '/api/admin/hazards',
            itemKey: 'hazard',
            titleSingular: 'Highway Hazard (நெடுஞ்சாலை அபாயம்)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search highway or title...' },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                {
                    name: 'hazard_type',
                    type: 'select',
                    options: [
                        ['', 'All Hazard Types'],
                        ['dangerous_curve', 'Dangerous Curve'],
                        ['tollgate', 'Tollgate'],
                        ['accident_blackspot', 'Accident Blackspot'],
                        ['pothole', 'Pothole'],
                        ['road_construction', 'Road Construction'],
                        ['flooded_road', 'Flooded Road'],
                        ['speed_breaker', 'Speed Breaker'],
                        ['other', 'Other Road Hazard']
                    ]
                },
                {
                    name: 'severity',
                    type: 'select',
                    options: [
                        ['', 'All Severities'],
                        ['low', 'Low'],
                        ['medium', 'Medium'],
                        ['high', 'High'],
                        ['critical', 'Critical']
                    ]
                },
                {
                    name: 'status',
                    type: 'select',
                    options: [
                        ['', 'All Statuses'],
                        ['active', 'Active'],
                        ['inactive', 'Inactive'],
                        ['resolved', 'Resolved']
                    ]
                }
            ],
            columns: ['ID', 'Hazard Title', 'Type', 'Highway / Road', 'District', 'Severity', 'Coordinates', 'Alert Dist.', 'Status', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.title) + '</strong></td>'
                    + '<td>' + escapeHtml(row.hazard_type) + '</td>'
                    + '<td>' + escapeHtml(row.highway_name) + '<br><small>' + escapeHtml(row.road_direction || '') + '</small></td>'
                    + '<td>' + escapeHtml(row.district_name_en + ' (' + row.district_name_ta + ')') + '</td>'
                    + '<td><span class="summary-badge badge-orange">' + escapeHtml(row.severity) + '</span></td>'
                    + '<td><button type="button" class="btn-sm" data-action="map" data-lat="' + escapeHtml(row.latitude) + '" data-lng="' + escapeHtml(row.longitude) + '" data-title="' + escapeHtml(row.title) + '">&#128205; ' + escapeHtml(row.latitude + ', ' + row.longitude) + '</button></td>'
                    + '<td>' + escapeHtml(row.alert_distance_meters) + ' m</td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + renderStandardActions(row, true) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'title', label: 'Hazard Title (தமிழ் / English) *', type: 'text', required: true },
                {
                    name: 'hazard_type',
                    label: 'Hazard Type *',
                    type: 'select',
                    options: [
                        ['dangerous_curve', 'Dangerous Curve (ஆபத்தான வளைவு)'],
                        ['tollgate', 'Tollgate (சுங்கச்சாவடி)'],
                        ['accident_blackspot', 'Accident Blackspot (விபத்துப் பகுதி)'],
                        ['pothole', 'Pothole (சாலை பள்ளம்)'],
                        ['road_construction', 'Road Construction (சாலைப் பணி)'],
                        ['flooded_road', 'Flooded Road (வெள்ளப் பகுதி)'],
                        ['speed_breaker', 'Speed Breaker (வேகத்தடை)'],
                        ['other', 'Other Road Hazard']
                    ]
                },
                { name: 'district_id', label: 'District (Tamil Nadu) *', type: 'district', required: true },
                { name: 'highway_name', label: 'Highway or Road Name (e.g. NH-44 / ECR) *', type: 'text', required: true },
                { name: 'latitude', label: 'Latitude (-90 to 90) *', type: 'number', step: '0.0000001', required: true },
                { name: 'longitude', label: 'Longitude (-180 to 180) *', type: 'number', step: '0.0000001', required: true },
                {
                    name: 'severity',
                    label: 'Severity *',
                    type: 'select',
                    options: [
                        ['low', 'Low'],
                        ['medium', 'Medium'],
                        ['high', 'High'],
                        ['critical', 'Critical']
                    ]
                },
                { name: 'road_direction', label: 'Road Direction', type: 'text', defaultValue: 'Both Directions' },
                { name: 'alert_distance_meters', label: 'Alert Distance (Meters, default 1000m)', type: 'number', defaultValue: '1000' },
                {
                    name: 'status',
                    label: 'Status *',
                    type: 'select',
                    options: [
                        ['active', 'Active'],
                        ['inactive', 'Inactive'],
                        ['resolved', 'Resolved']
                    ]
                },
                { name: 'start_date', label: 'Start Date (Optional)', type: 'date' },
                { name: 'end_date', label: 'End Date (Optional)', type: 'date' },
                { name: 'description', label: 'Description / Voice Alert Notes', type: 'textarea' }
            ]
        },

        'market-prices': {
            endpoint: '/api/admin/market-prices',
            itemKey: 'market_price',
            titleSingular: 'Market Price Record (சந்தை விலை)',
            filters: [
                {
                    name: 'product_name',
                    type: 'select',
                    options: [
                        ['', 'All 5 Supported Products'],
                        ['goat', 'Goat (ஆடு)'],
                        ['cow', 'Cow (மாடு)'],
                        ['chicken', 'Chicken (கோழி)'],
                        ['paddy', 'Paddy (நெல்)'],
                        ['red_chilli', 'Red Chilli (வரமிளகாய்)']
                    ]
                },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                { name: 'market_name', type: 'text', placeholder: 'Filter by market name...' },
                { name: 'price_date', type: 'date' }
            ],
            columns: ['ID', 'Product', 'Market Name', 'District', 'Price (INR)', 'Unit', 'Price Date', 'Verified Source', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.product_name.toUpperCase()) + '</strong></td>'
                    + '<td>' + escapeHtml(row.market_name) + '</td>'
                    + '<td>' + escapeHtml(row.district_name_en + ' (' + row.district_name_ta + ')') + '</td>'
                    + '<td><strong>&#8377;' + escapeHtml(row.price) + '</strong></td>'
                    + '<td>' + escapeHtml(row.unit) + '</td>'
                    + '<td>' + escapeHtml(row.price_date) + '</td>'
                    + '<td>' + escapeHtml(row.source) + '</td>'
                    + '<td>' + renderStandardActions(row, false) + '</td>'
                    + '</tr>';
            },
            fields: [
                {
                    name: 'product_name',
                    label: 'Product Name *',
                    type: 'select',
                    options: [
                        ['goat', 'Goat (ஆடு)'],
                        ['cow', 'Cow (மாடு)'],
                        ['chicken', 'Chicken (கோழி)'],
                        ['paddy', 'Paddy (நெல்)'],
                        ['red_chilli', 'Red Chilli (வரமிளகாய்)']
                    ]
                },
                { name: 'market_name', label: 'Market Name (சந்தை பெயர்) *', type: 'text', required: true },
                { name: 'district_id', label: 'District *', type: 'district', required: true },
                { name: 'price', label: 'Price (INR) *', type: 'number', step: '0.01', required: true },
                {
                    name: 'unit',
                    label: 'Unit *',
                    type: 'select',
                    options: [
                        ['per_kg', 'Per Kg (1 கிலோ)'],
                        ['per_quintal', 'Per Quintal (1 குவிண்டால் / 100 Kg)'],
                        ['per_animal', 'Per Animal (1 உருப்படி / உயிர் எடை)']
                    ]
                },
                { name: 'price_date', label: 'Price Date *', type: 'date', required: true },
                { name: 'source', label: 'Official Source (ஆதாரம்) *', type: 'text', required: true },
                { name: 'notes', label: 'Notes (Optional)', type: 'textarea' }
            ]
        },

        'hospitals': {
            endpoint: '/api/admin/hospitals',
            itemKey: 'hospital',
            titleSingular: 'Veterinary Hospital (கால்நடை மருத்துவமனை)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search hospital name...' },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                {
                    name: 'status',
                    type: 'select',
                    options: [
                        ['', 'All Statuses'],
                        ['active', 'Active'],
                        ['inactive', 'Inactive']
                    ]
                }
            ],
            columns: ['ID', 'Hospital Name', 'Type', 'District', 'Phone', 'Opening Hours', 'Location Map', 'Status', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.hospital_name) + '</strong><br><small>' + escapeHtml(row.address) + '</small></td>'
                    + '<td>' + escapeHtml(row.hospital_type) + '</td>'
                    + '<td>' + escapeHtml(row.district_name_en + ' (' + row.district_name_ta + ')') + '</td>'
                    + '<td>' + escapeHtml(row.phone_number) + '</td>'
                    + '<td>' + escapeHtml(row.opening_hours) + '</td>'
                    + '<td><button type="button" class="btn-sm" data-action="map" data-lat="' + escapeHtml(row.latitude) + '" data-lng="' + escapeHtml(row.longitude) + '" data-title="' + escapeHtml(row.hospital_name) + '">&#128205; Preview Map</button></td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + renderStandardActions(row, true) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'hospital_name', label: 'Hospital Name *', type: 'text', required: true },
                { name: 'hospital_type', label: 'Hospital Type *', type: 'text', defaultValue: 'Government Veterinary Hospital', required: true },
                { name: 'district_id', label: 'District *', type: 'district', required: true },
                { name: 'phone_number', label: 'Phone Number *', type: 'text', required: true },
                { name: 'opening_hours', label: 'Opening Hours (e.g. 24/7 or 8:00 AM - 5:00 PM) *', type: 'text', required: true },
                {
                    name: 'status',
                    label: 'Status *',
                    type: 'select',
                    options: [
                        ['active', 'Active'],
                        ['inactive', 'Inactive']
                    ]
                },
                { name: 'latitude', label: 'Latitude *', type: 'number', step: '0.0000001', required: true },
                { name: 'longitude', label: 'Longitude *', type: 'number', step: '0.0000001', required: true },
                { name: 'address', label: 'Full Address *', type: 'textarea', required: true },
                { name: 'services', label: 'Available Services', type: 'textarea' }
            ]
        },

        'mechanics': {
            endpoint: '/api/admin/mechanics',
            itemKey: 'mechanic',
            titleSingular: 'Mechanic & Roadside Shop (வாகன பழுதுபார்ப்போர்)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search shop or highway...' },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                {
                    name: 'service_type',
                    type: 'select',
                    options: [
                        ['', 'All Service Types'],
                        ['mechanic', 'Mechanic'],
                        ['puncture_shop', 'Puncture Shop'],
                        ['towing', 'Towing Service'],
                        ['fuel_station', 'Fuel Station'],
                        ['other', 'Other Roadside Service']
                    ]
                }
            ],
            columns: ['ID', 'Shop Name', 'Service Type', 'Highway', 'District', 'Phone', 'Hours', 'Map', 'Status', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.shop_name) + '</strong><br><small>' + escapeHtml(row.address) + '</small></td>'
                    + '<td><span class="summary-badge badge-navy">' + escapeHtml(row.service_type) + '</span></td>'
                    + '<td>' + escapeHtml(row.highway_name || '—') + '</td>'
                    + '<td>' + escapeHtml(row.district_name_en + ' (' + row.district_name_ta + ')') + '</td>'
                    + '<td>' + escapeHtml(row.phone_number) + '</td>'
                    + '<td>' + escapeHtml(row.opening_hours) + '</td>'
                    + '<td><button type="button" class="btn-sm" data-action="map" data-lat="' + escapeHtml(row.latitude) + '" data-lng="' + escapeHtml(row.longitude) + '" data-title="' + escapeHtml(row.shop_name) + '">&#128205; Map</button></td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + renderStandardActions(row, true) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'shop_name', label: 'Shop Name *', type: 'text', required: true },
                {
                    name: 'service_type',
                    label: 'Service Type *',
                    type: 'select',
                    options: [
                        ['mechanic', 'Mechanic (வாகன பழுதுபார்ப்போர்)'],
                        ['puncture_shop', 'Puncture Shop (பஞ்சர் கடை)'],
                        ['towing', 'Towing Service (மீட்பு வாகனம்)'],
                        ['fuel_station', 'Fuel Station (பெட்ரோல் பங்க்)'],
                        ['other', 'Other Roadside Service']
                    ]
                },
                { name: 'district_id', label: 'District *', type: 'district', required: true },
                { name: 'highway_name', label: 'Highway or Road Name (e.g. NH-38)', type: 'text' },
                { name: 'phone_number', label: 'Phone Number *', type: 'text', required: true },
                { name: 'opening_hours', label: 'Opening Hours *', type: 'text', defaultValue: '24/7', required: true },
                { name: 'latitude', label: 'Latitude *', type: 'number', step: '0.0000001', required: true },
                { name: 'longitude', label: 'Longitude *', type: 'number', step: '0.0000001', required: true },
                {
                    name: 'status',
                    label: 'Status *',
                    type: 'select',
                    options: [
                        ['active', 'Active'],
                        ['inactive', 'Inactive']
                    ]
                },
                { name: 'address', label: 'Address *', type: 'textarea', required: true }
            ]
        },

        'government-schemes': {
            endpoint: '/api/admin/schemes',
            itemKey: 'scheme',
            titleSingular: 'Government Scheme (அரசு திட்டம்)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search scheme title...' },
                { name: 'department', type: 'text', placeholder: 'Filter by department...' },
                { name: 'district_id', type: 'district', label: 'All Districts / Statewide' },
                {
                    name: 'status',
                    type: 'select',
                    options: [
                        ['', 'All Statuses'],
                        ['published', 'Published'],
                        ['draft', 'Draft'],
                        ['unpublished', 'Unpublished']
                    ]
                }
            ],
            columns: ['ID', 'Scheme Title', 'Department', 'Applicability', 'Verified Date', 'Source', 'Status', 'Actions'],
            renderRow: function (row) {
                var distLabel = row.district_name_en
                    ? (row.district_name_en + ' (' + row.district_name_ta + ')')
                    : 'All 38 TN Districts (Statewide)';
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.scheme_title) + '</strong></td>'
                    + '<td>' + escapeHtml(row.department) + '</td>'
                    + '<td>' + escapeHtml(distLabel) + '</td>'
                    + '<td>' + escapeHtml(row.last_verified_date) + '</td>'
                    + '<td><a href="' + escapeHtml(row.source_url) + '" target="_blank" rel="noopener noreferrer">Official Source &nearr;</a></td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + renderStandardActions(row, false) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'scheme_title', label: 'Scheme Title *', type: 'text', required: true },
                { name: 'department', label: 'Government Department *', type: 'text', required: true },
                { name: 'district_id', label: 'District Applicability (Leave blank for All 38 Districts)', type: 'district', required: false },
                {
                    name: 'status',
                    label: 'Publication Status *',
                    type: 'select',
                    options: [
                        ['draft', 'Draft'],
                        ['published', 'Published (Verified)'],
                        ['unpublished', 'Unpublished']
                    ]
                },
                { name: 'source_url', label: 'Official Verification Source URL (https://...) *', type: 'text', required: true },
                { name: 'last_verified_date', label: 'Last Verified Date *', type: 'date', required: true },
                { name: 'application_url', label: 'Online Application URL (Optional)', type: 'text' },
                { name: 'start_date', label: 'Start Date (Optional)', type: 'date' },
                { name: 'end_date', label: 'End Date (Optional)', type: 'date' },
                { name: 'description', label: 'Scheme Description *', type: 'textarea', required: true },
                { name: 'eligibility', label: 'Eligibility Criteria *', type: 'textarea', required: true },
                { name: 'benefits', label: 'Benefits Provided *', type: 'textarea', required: true }
            ]
        },

        'vaccination-camps': {
            endpoint: '/api/admin/vaccination-camps',
            itemKey: 'camp',
            titleSingular: 'Vaccination Camp (தடுப்பூசி முகாம்)',
            filters: [
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                { name: 'camp_date', type: 'date' },
                { name: 'animal_type', type: 'text', placeholder: 'Filter by animal (Goat/Cow)...' }
            ],
            columns: ['ID', 'Camp Title', 'Animal Type', 'Vaccine', 'District & Venue', 'Date & Time', 'Organizer & Contact', 'Status', 'Actions'],
            renderRow: function (row) {
                var dispStatus = row.display_status || row.status;
                var badgeClass = dispStatus === 'expired' ? 'badge-orange' : 'status-ready';
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.camp_title) + '</strong></td>'
                    + '<td>' + escapeHtml(row.animal_type) + '</td>'
                    + '<td>' + escapeHtml(row.vaccine_name) + '</td>'
                    + '<td>' + escapeHtml(row.district_name_en) + '<br><small>' + escapeHtml(row.venue) + '</small></td>'
                    + '<td>' + escapeHtml(row.camp_date) + '<br><small>' + escapeHtml(row.start_time + ' - ' + row.end_time) + '</small></td>'
                    + '<td>' + escapeHtml(row.organizer) + '<br><small>' + escapeHtml(row.contact_number) + '</small></td>'
                    + '<td><span class="status-pill ' + badgeClass + '">' + escapeHtml(dispStatus.toUpperCase()) + '</span></td>'
                    + '<td>' + renderStandardActions(row, false) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'camp_title', label: 'Camp Title *', type: 'text', required: true },
                { name: 'animal_type', label: 'Animal Type (e.g., Cattle, Goat & Cow) *', type: 'text', required: true },
                { name: 'vaccine_name', label: 'Vaccine or Service Name (e.g., FMD / PPR) *', type: 'text', required: true },
                { name: 'district_id', label: 'District *', type: 'district', required: true },
                { name: 'camp_date', label: 'Camp Date *', type: 'date', required: true },
                { name: 'start_time', label: 'Start Time (HH:MM) *', type: 'time', defaultValue: '09:00', required: true },
                { name: 'end_time', label: 'End Time (HH:MM) *', type: 'time', defaultValue: '16:00', required: true },
                { name: 'contact_number', label: 'Contact Number *', type: 'text', required: true },
                { name: 'organizer', label: 'Organizer Department / Hospital *', type: 'text', required: true },
                {
                    name: 'status',
                    label: 'Status *',
                    type: 'select',
                    options: [
                        ['published', 'Published'],
                        ['cancelled', 'Cancelled'],
                        ['draft', 'Draft']
                    ]
                },
                { name: 'latitude', label: 'Latitude (Optional)', type: 'number', step: '0.0000001' },
                { name: 'longitude', label: 'Longitude (Optional)', type: 'number', step: '0.0000001' },
                { name: 'venue', label: 'Camp Venue Address *', type: 'textarea', required: true }
            ]
        },

        'marketplace': {
            endpoint: '/api/admin/marketplace/listings',
            itemKey: 'listing',
            titleSingular: 'Marketplace Listing (கால்நடை சந்தை பட்டியல்)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search listing or seller...' },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' },
                {
                    name: 'approval_status',
                    type: 'select',
                    options: [
                        ['', 'All Moderation Statuses'],
                        ['pending', 'Pending Approval'],
                        ['approved', 'Approved'],
                        ['rejected', 'Rejected'],
                        ['correction_requested', 'Correction Requested'],
                        ['inactive', 'Inactive']
                    ]
                }
            ],
            columns: ['ID', 'Listing & Animal', 'Price', 'Seller Info', 'District', 'Moderation Status', 'Reason / Notes', 'Moderation Actions'],
            renderRow: function (row) {
                var actHtml = '';
                if (ctx.permissions.can_edit) {
                    actHtml += '<button type="button" class="btn-sm btn-sm-green" data-action="approve-listing" data-id="' + escapeHtml(row.id) + '">&#10003; Approve</button>';
                    actHtml += '<button type="button" class="btn-sm btn-sm-danger" data-action="reject-listing" data-id="' + escapeHtml(row.id) + '" data-status="rejected">&#10005; Reject</button>';
                    actHtml += '<button type="button" class="btn-sm" data-action="reject-listing" data-id="' + escapeHtml(row.id) + '" data-status="correction_requested">Request Correction</button>';
                    actHtml += '<button type="button" class="btn-sm" data-action="reject-listing" data-id="' + escapeHtml(row.id) + '" data-status="inactive">Mark Inactive</button>';
                }
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.title) + '</strong><br><small>' + escapeHtml(row.animal_type.toUpperCase() + (row.breed ? ' • ' + row.breed : '')) + '</small></td>'
                    + '<td><strong>&#8377;' + escapeHtml(row.price) + '</strong></td>'
                    + '<td>' + escapeHtml(row.seller_name) + '<br><small>' + escapeHtml(row.seller_phone) + '</small></td>'
                    + '<td>' + escapeHtml(row.district_name_en + ' (' + row.district_name_ta + ')') + '</td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.approval_status) + '</span></td>'
                    + '<td>' + escapeHtml(row.rejection_reason || '—') + '</td>'
                    + '<td>' + actHtml + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'title', label: 'Listing Title *', type: 'text', required: true },
                {
                    name: 'animal_type',
                    label: 'Animal Type *',
                    type: 'select',
                    options: [
                        ['goat', 'Goat (ஆடு)'],
                        ['cow', 'Cow (மாடு)'],
                        ['other', 'Other Supported Livestock']
                    ]
                },
                { name: 'breed', label: 'Breed (இனம்)', type: 'text' },
                { name: 'age_months', label: 'Age (in Months)', type: 'number' },
                { name: 'price', label: 'Asking Price (INR) *', type: 'number', step: '0.01', required: true },
                { name: 'district_id', label: 'District *', type: 'district', required: true },
                { name: 'seller_name', label: 'Seller Full Name *', type: 'text', required: true },
                { name: 'seller_phone', label: 'Seller Phone Number *', type: 'text', required: true },
                { name: 'description', label: 'Listing Description', type: 'textarea' }
            ]
        },

        'user-reports': {
            endpoint: '/api/admin/reports',
            itemKey: 'report',
            titleSingular: 'User Report (பயனர் புகார்)',
            filters: [
                {
                    name: 'report_type',
                    type: 'select',
                    options: [
                        ['', 'All Report Types'],
                        ['new_highway_hazard', 'New Highway Hazard (3D Map Report)'],
                        ['map_location_correction', 'Map Location Correction'],
                        ['incorrect_highway_hazard', 'Incorrect Highway Hazard'],
                        ['incorrect_market_price', 'Incorrect Market Price'],
                        ['incorrect_hospital_info', 'Incorrect Hospital Info'],
                        ['incorrect_mechanic_info', 'Incorrect Mechanic Info'],
                        ['marketplace_complaint', 'Marketplace Complaint'],
                        ['other', 'Other']
                    ]
                },
                {
                    name: 'status',
                    type: 'select',
                    options: [
                        ['', 'All Statuses'],
                        ['pending', 'Pending'],
                        ['under_review', 'Under Review'],
                        ['resolved', 'Resolved'],
                        ['rejected', 'Rejected']
                    ]
                },
                { name: 'district_id', type: 'district', label: 'All 38 Districts' }
            ],
            columns: ['ID', 'Report Type & Title', 'Description & Coordinates', 'District', 'Admin Response & Notes', 'Status', 'Created', 'Actions'],
            renderRow: function (row) {
                var isMapReport = (row.report_type === 'new_highway_hazard' || row.report_type === 'map_location_correction' || row.report_type === 'incorrect_highway_hazard');
                var coordHtml = (row.latitude && row.longitude)
                    ? '<br><button type="button" class="btn-sm" data-action="map" data-lat="' + escapeHtml(row.latitude) + '" data-lng="' + escapeHtml(row.longitude) + '" data-title="' + escapeHtml(row.report_title || row.report_type) + '">📍 ' + escapeHtml(row.latitude) + ', ' + escapeHtml(row.longitude) + '</button>'
                    : '';
                var actionBtns = '';
                if (ctx.permissions.can_edit) {
                    actionBtns += '<button type="button" class="btn-sm" data-action="edit" data-id="' + escapeHtml(row.id) + '">Respond / Status</button> ';
                    if (isMapReport && row.status !== 'resolved') {
                        actionBtns += '<button type="button" class="btn-sm btn-sm-success" data-action="approve-map-report" data-id="' + escapeHtml(row.id) + '">Approve &amp; Publish to Map</button>';
                    }
                }
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.report_type) + '</strong>' + (row.report_title ? '<br><small>' + escapeHtml(row.report_title) + '</small>' : '') + '</td>'
                    + '<td>' + escapeHtml(row.description) + (row.road_name ? '<br><small>Road: ' + escapeHtml(row.road_name) + '</small>' : '') + coordHtml + '</td>'
                    + '<td>' + escapeHtml(row.district_name_en || '—') + '</td>'
                    + '<td>' + escapeHtml(row.admin_response || '—') + (row.internal_notes ? '<br><small>Internal: ' + escapeHtml(row.internal_notes) + '</small>' : '') + '</td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + escapeHtml(row.created_at) + '</td>'
                    + '<td>' + (actionBtns || '—') + '</td>'
                    + '</tr>';
            },
            fields: [
                {
                    name: 'report_type',
                    label: 'Report Type *',
                    type: 'select',
                    options: [
                        ['new_highway_hazard', 'New Highway Hazard (3D Map Report)'],
                        ['map_location_correction', 'Map Location Correction'],
                        ['incorrect_highway_hazard', 'Incorrect Highway Hazard'],
                        ['incorrect_market_price', 'Incorrect Market Price'],
                        ['incorrect_hospital_info', 'Incorrect Hospital Info'],
                        ['incorrect_mechanic_info', 'Incorrect Mechanic Info'],
                        ['marketplace_complaint', 'Marketplace Complaint'],
                        ['other', 'Other']
                    ]
                },
                { name: 'report_title', label: 'Report Title / Place Name', type: 'text' },
                { name: 'road_name', label: 'Road / Town Name', type: 'text' },
                { name: 'latitude', label: 'Latitude', type: 'number', step: '0.0000001' },
                { name: 'longitude', label: 'Longitude', type: 'number', step: '0.0000001' },
                { name: 'district_id', label: 'District', type: 'district', required: false },
                {
                    name: 'status',
                    label: 'Report Status *',
                    type: 'select',
                    options: [
                        ['pending', 'Pending'],
                        ['under_review', 'Under Review'],
                        ['resolved', 'Resolved'],
                        ['rejected', 'Rejected']
                    ]
                },
                { name: 'description', label: 'Report Description *', type: 'textarea', required: true },
                { name: 'admin_response', label: 'Admin Response (Public)', type: 'textarea' },
                { name: 'internal_notes', label: 'Internal Staff Notes', type: 'textarea' }
            ]
        },

        'staff': {
            endpoint: '/api/admin/staff',
            itemKey: 'staff',
            titleSingular: 'Staff Account (பணியாளர் கணக்கு)',
            filters: [],
            columns: ['ID', 'Full Name', 'Email & Username', 'Role', 'Assigned District', 'Status', 'Last Login', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.full_name) + '</strong></td>'
                    + '<td>' + escapeHtml(row.email) + '<br><small>@' + escapeHtml(row.username) + '</small></td>'
                    + '<td><span class="summary-badge ' + (row.role === 'super_admin' ? 'badge-orange' : 'badge-navy') + '">' + escapeHtml(row.role) + '</span></td>'
                    + '<td>' + escapeHtml(row.district_name_en || 'All Districts') + '</td>'
                    + '<td><span class="status-pill status-ready">' + (row.is_active ? 'Active' : 'Inactive') + '</span></td>'
                    + '<td>' + escapeHtml(row.last_login_at || 'Never') + '</td>'
                    + '<td><button type="button" class="btn-sm" data-action="edit" data-id="' + escapeHtml(row.id) + '">Edit / Permissions</button></td>'
                    + '</tr>';
            },
            fields: [
                { name: 'full_name', label: 'Staff Full Name *', type: 'text', required: true },
                { name: 'email', label: 'Staff Email Address *', type: 'email', required: true },
                { name: 'phone', label: 'Phone Number', type: 'text' },
                {
                    name: 'role',
                    label: 'Staff Role *',
                    type: 'select',
                    options: [
                        ['data_entry_staff', 'Data Entry Staff (தரவு உள்ளீட்டுப் பணியாளர்)'],
                        ['super_admin', 'Super Admin (தலைமை நிர்வாகி)']
                    ]
                },
                { name: 'assigned_district_id', label: 'Assigned District (Optional)', type: 'district', required: false },
                {
                    name: 'is_active',
                    label: 'Account Status',
                    type: 'select',
                    options: [
                        ['1', 'Active'],
                        ['0', 'Deactivated']
                    ]
                },
                { name: 'password', label: 'Password (Min 8 chars, A-Z, a-z, 0-9) *', type: 'password' },
                { name: 'permissions_matrix', label: 'Module Permissions (For Data Entry Staff)', type: 'permissions_matrix' }
            ]
        },

        'audit-logs': {
            endpoint: '/api/admin/audit-logs',
            itemKey: 'log',
            titleSingular: 'Audit Log',
            filters: [
                { name: 'module', type: 'text', placeholder: 'Filter by module...' },
                { name: 'action', type: 'text', placeholder: 'Filter by action...' }
            ],
            columns: ['Log ID', 'Admin', 'Action', 'Module', 'Record ID', 'IP Address', 'Safe Metadata', 'Timestamp'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.admin_name || 'System') + '</strong><br><small>' + escapeHtml(row.admin_email || '') + '</small></td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.action) + '</span></td>'
                    + '<td>' + escapeHtml(row.module || '—') + '</td>'
                    + '<td>' + escapeHtml(row.entity_id || '—') + '</td>'
                    + '<td><code>' + escapeHtml(row.ip_address || '—') + '</code></td>'
                    + '<td><code style="font-size:0.75rem;">' + escapeHtml(row.details_json || '—') + '</code></td>'
                    + '<td>' + escapeHtml(row.created_at) + '</td>'
                    + '</tr>';
            },
            fields: []
        },

        'festival-greetings': {
            endpoint: '/api/admin/festival-greetings',
            itemKey: 'festival_greeting',
            titleSingular: 'Festival Greeting Template (பண்டிகை வாழ்த்து)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search festival name or greeting...' }
            ],
            columns: ['ID', 'Festival Key', 'Festival Name (TA / EN)', 'Configurable Date', 'Greeting Title (TA / EN)', 'Theme', 'Status', 'Actions'],
            renderRow: function (row) {
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><code>' + escapeHtml(row.festival_key) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.festival_name_ta) + '</strong><br><small>' + escapeHtml(row.festival_name_en) + '</small></td>'
                    + '<td><strong>' + escapeHtml(row.festival_date) + '</strong></td>'
                    + '<td>' + escapeHtml(row.greeting_title_ta) + '<br><small>' + escapeHtml(row.greeting_title_en) + '</small></td>'
                    + '<td><span class="summary-badge badge-orange">' + escapeHtml(row.card_theme_color) + '</span></td>'
                    + '<td><span class="status-pill status-ready">' + (Number(row.is_active) === 1 ? 'Active' : 'Inactive') + '</span></td>'
                    + '<td>' + renderStandardActions(row, false) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'festival_key', label: 'Festival Key (e.g. pongal, tamil_new_year, deepavali) *', type: 'text', required: true },
                { name: 'festival_name_ta', label: 'Festival Name (Tamil) *', type: 'text', required: true },
                { name: 'festival_name_en', label: 'Festival Name (English) *', type: 'text', required: true },
                { name: 'festival_date', label: 'Configurable Festival Date (YYYY-MM-DD) *', type: 'date', required: true },
                { name: 'greeting_title_ta', label: 'Greeting Card Title (Tamil) *', type: 'text', required: true },
                { name: 'greeting_title_en', label: 'Greeting Card Title (English) *', type: 'text', required: true },
                { name: 'greeting_message_ta', label: 'Card Message (Tamil) *', type: 'textarea', required: true },
                { name: 'greeting_message_en', label: 'Card Message (English) *', type: 'textarea', required: true },
                { name: 'long_speech_template_ta', label: '~40-Second Spoken Greeting Template (Tamil, use {name}) *', type: 'textarea', required: true },
                { name: 'long_speech_template_en', label: '~40-Second Spoken Greeting Template (English, use {name}) *', type: 'textarea', required: true },
                {
                    name: 'card_theme_color',
                    label: 'Card Branding Theme *',
                    type: 'select',
                    options: [
                        ['orange', 'Orange Branding'],
                        ['green', 'Agriculture Green Branding'],
                        ['navy', 'Dark Navy Branding']
                    ]
                },
                {
                    name: 'is_active',
                    label: 'Active Status *',
                    type: 'select',
                    options: [
                        ['1', 'Active'],
                        ['0', 'Inactive']
                    ]
                }
            ]
        },

        'map-landmarks': {
            endpoint: '/api/admin/map/landmarks',
            itemKey: 'landmark',
            titleSingular: 'Ramanathapuram 3D Map Landmark (இராமநாதபுரம் 3D வரைபட இடம்)',
            filters: [
                { name: 'search', type: 'text', placeholder: 'Search place name, taluk, road...' },
                {
                    name: 'category',
                    type: 'select',
                    options: [
                        ['', 'All Categories'],
                        ['town', 'Town (நகரம்)'],
                        ['village', 'Village (கிராமம்)'],
                        ['hospital', 'Hospital (மருத்துவமனை)'],
                        ['veterinary_hospital', 'Veterinary Hospital (கால்நடை மருத்துவமனை)'],
                        ['mechanic', 'Mechanic (மெக்கானிக்)'],
                        ['petrol_station', 'Petrol Station (பெட்ரோல் நிலையம்)'],
                        ['government_office', 'Government Office (அரசு அலுவலகம்)'],
                        ['highway_landmark', 'Highway Landmark (நெடுஞ்சாலை அடையாளம்)'],
                        ['coastal_landmark', 'Coastal Landmark / Bridge (கடற்கரை / பாலம்)'],
                        ['other', 'Other (மற்றவை)']
                    ]
                },
                {
                    name: 'status',
                    type: 'select',
                    options: [
                        ['', 'All Statuses'],
                        ['active', 'Active'],
                        ['inactive', 'Inactive']
                    ]
                }
            ],
            columns: ['ID', 'Title (Tamil & English)', 'Category', 'Taluk & Road', 'Coordinates (Map)', 'Source & Verified Date', 'Status', 'Actions'],
            renderRow: function (row) {
                var coordBtn = (row.latitude && row.longitude)
                    ? '<button type="button" class="btn-sm" data-action="map" data-lat="' + escapeHtml(row.latitude) + '" data-lng="' + escapeHtml(row.longitude) + '" data-title="' + escapeHtml(row.title_en) + '">📍 ' + escapeHtml(row.latitude) + ', ' + escapeHtml(row.longitude) + '</button>'
                    : '—';
                return '<tr>'
                    + '<td><code>#' + escapeHtml(row.id) + '</code></td>'
                    + '<td><strong>' + escapeHtml(row.title_ta) + '</strong><br><small>' + escapeHtml(row.title_en) + '</small></td>'
                    + '<td><span class="summary-badge badge-navy">' + escapeHtml(row.category) + '</span></td>'
                    + '<td>' + escapeHtml(row.taluk_name || '—') + '<br><small>' + escapeHtml(row.road_name || '') + '</small></td>'
                    + '<td>' + coordBtn + '</td>'
                    + '<td><small>' + escapeHtml(row.source_name || 'Ungalin Nanban Verified GIS') + '<br>Verified: ' + escapeHtml(row.last_verified_date || '—') + '</small></td>'
                    + '<td><span class="status-pill status-ready">' + escapeHtml(row.status) + '</span></td>'
                    + '<td>' + renderStandardActions(row, true) + '</td>'
                    + '</tr>';
            },
            fields: [
                { name: 'district_id', label: 'District *', type: 'district', defaultValue: '21' },
                {
                    name: 'category',
                    label: 'Map Category *',
                    type: 'select',
                    options: [
                        ['town', 'Town (நகரம்)'],
                        ['village', 'Village (கிராமம்)'],
                        ['hospital', 'Hospital (மருத்துவமனை)'],
                        ['veterinary_hospital', 'Veterinary Hospital (கால்நடை மருத்துவமனை)'],
                        ['mechanic', 'Mechanic (மெக்கானிக்)'],
                        ['petrol_station', 'Petrol Station (பெட்ரோல் நிலையம்)'],
                        ['government_office', 'Government Office (அரசு அலுவலகம்)'],
                        ['highway_landmark', 'Highway Landmark (நெடுஞ்சாலை அடையாளம்)'],
                        ['coastal_landmark', 'Coastal Landmark / Bridge (கடற்கரை / பாலம்)'],
                        ['other', 'Other (மற்றவை)']
                    ]
                },
                { name: 'title_ta', label: 'Place Title (Tamil) *', type: 'text', required: true },
                { name: 'title_en', label: 'Place Title (English) *', type: 'text', required: true },
                { name: 'taluk_name', label: 'Taluk Name (e.g. Ramanathapuram, Paramakudi, Rameswaram)', type: 'text' },
                { name: 'road_name', label: 'Road / Highway Name (e.g. NH-87, ECR)', type: 'text' },
                { name: 'contact_phone', label: 'Contact Phone / Emergency Number', type: 'text' },
                { name: 'opening_hours', label: 'Opening Hours (e.g. 24x7, 9 AM - 5 PM)', type: 'text' },
                { name: 'latitude', label: 'Latitude (Decimal, e.g. 9.3639) *', type: 'number', step: '0.0000001', required: true },
                { name: 'longitude', label: 'Longitude (Decimal, e.g. 78.8395) *', type: 'number', step: '0.0000001', required: true },
                { name: 'elevation_meters', label: 'Approx. Elevation (Meters above sea level)', type: 'number', defaultValue: '8' },
                { name: 'source_name', label: 'Data Source / Attribution *', type: 'text', defaultValue: 'OpenStreetMap Contributors (ODbL) & Tamil Nadu Revenue Dept' },
                { name: 'last_verified_date', label: 'Last Verified Date', type: 'date' },
                {
                    name: 'status',
                    label: 'Visibility Status *',
                    type: 'select',
                    options: [
                        ['active', 'Active'],
                        ['inactive', 'Inactive']
                    ]
                },
                { name: 'address', label: 'Address', type: 'textarea' },
                { name: 'description_ta', label: 'Description (Tamil)', type: 'textarea' },
                { name: 'description_en', label: 'Description (English)', type: 'textarea' }
            ]
        }
    };

    var schema = MODULE_SCHEMAS[ctx.currentSection];
    if (!schema) {
        return;
    }

    function renderStandardActions(row, allowToggleStatus) {
        var html = '';
        if (ctx.permissions.can_edit) {
            html += '<button type="button" class="btn-sm" data-action="edit" data-id="' + escapeHtml(row.id) + '">Edit</button>';
            if (allowToggleStatus && row.status) {
                var nextStatus = row.status === 'active' ? 'inactive' : 'active';
                html += '<button type="button" class="btn-sm" data-action="quick-status" data-id="' + escapeHtml(row.id) + '" data-next-status="' + escapeHtml(nextStatus) + '">'
                    + (nextStatus === 'active' ? 'Activate' : 'Deactivate')
                    + '</button>';
            }
        }
        if (ctx.permissions.can_delete) {
            html += '<button type="button" class="btn-sm btn-sm-danger" data-action="delete" data-id="' + escapeHtml(row.id) + '">Delete</button>';
        }
        return html || '—';
    }

    function showBanner(msg, type) {
        var banner = document.getElementById('crudAlertBanner');
        if (!banner) return;
        if (!msg) {
            banner.style.display = 'none';
            return;
        }
        banner.textContent = msg;
        banner.className = 'crud-alert ' + (type === 'error' ? 'error' : 'success');
        banner.style.display = 'block';
    }

    function apiRequest(routePath, method, payload) {
        var url = 'api.php?route=' + encodeURIComponent(routePath);
        if (method === 'GET' && payload) {
            for (var k in payload) {
                if (Object.prototype.hasOwnProperty.call(payload, k) && payload[k] !== '') {
                    url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(payload[k]);
                }
            }
        }

        var opts = {
            method: method,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json; charset=utf-8',
                'X-CSRF-Token': ctx.csrfToken
            },
            credentials: 'same-origin'
        };

        if (payload && method !== 'GET') {
            opts.body = JSON.stringify(payload);
        }

        return window.fetch(url, opts).then(function (res) {
            if (res.status === 401) {
                window.location.href = 'login.php';
            }
            return res.json();
        });
    }

    function buildFilterBar() {
        var bar = document.getElementById('crudFilterBar');
        if (!bar) return;

        if (!schema.filters || schema.filters.length === 0) {
            bar.style.display = 'none';
            return;
        }

        var html = '';
        for (var i = 0; i < schema.filters.length; i++) {
            var f = schema.filters[i];
            if (f.type === 'district') {
                html += '<select class="crud-filter-select" data-filter-name="' + escapeHtml(f.name) + '">'
                    + districtOptionsHtml(f.label || 'All Districts')
                    + '</select>';
            } else if (f.type === 'select') {
                html += '<select class="crud-filter-select" data-filter-name="' + escapeHtml(f.name) + '">';
                for (var j = 0; j < f.options.length; j++) {
                    html += '<option value="' + escapeHtml(f.options[j][0]) + '">' + escapeHtml(f.options[j][1]) + '</option>';
                }
                html += '</select>';
            } else {
                html += '<input type="' + escapeHtml(f.type) + '" class="crud-filter-input" data-filter-name="' + escapeHtml(f.name) + '" placeholder="' + escapeHtml(f.placeholder || '') + '">';
            }
        }

        html += '<button type="button" class="btn-primary-action" id="btnApplyFilters">Filter / தேடு</button>';
        html += '<button type="button" class="btn-secondary" id="btnResetFilters">Reset</button>';
        bar.innerHTML = html;

        var btnApply = document.getElementById('btnApplyFilters');
        var btnReset = document.getElementById('btnResetFilters');

        if (btnApply) {
            btnApply.addEventListener('click', function () {
                collectFiltersAndLoad(1);
            });
        }
        if (btnReset) {
            btnReset.addEventListener('click', function () {
                var inputs = bar.querySelectorAll('[data-filter-name]');
                for (var k = 0; k < inputs.length; k++) {
                    inputs[k].value = '';
                }
                collectFiltersAndLoad(1);
            });
        }
    }

    function collectFiltersAndLoad(pageNumber) {
        state.page = pageNumber || 1;
        state.filters = { page: state.page, limit: state.limit };

        var bar = document.getElementById('crudFilterBar');
        if (bar) {
            var inputs = bar.querySelectorAll('[data-filter-name]');
            for (var i = 0; i < inputs.length; i++) {
                var name = inputs[i].getAttribute('data-filter-name');
                var val = inputs[i].value.trim();
                if (val !== '') {
                    state.filters[name] = val;
                }
            }
        }

        loadData();
    }

    function loadData() {
        var loadingEl = document.getElementById('crudLoadingState');
        var headEl = document.getElementById('crudTableHead');
        var bodyEl = document.getElementById('crudTableBody');
        var pageEl = document.getElementById('crudPaginationBar');

        if (loadingEl) loadingEl.style.display = 'block';

        var headHtml = '<tr>';
        for (var i = 0; i < schema.columns.length; i++) {
            headHtml += '<th>' + escapeHtml(schema.columns[i]) + '</th>';
        }
        headHtml += '</tr>';
        if (headEl) headEl.innerHTML = headHtml;

        apiRequest(schema.endpoint, 'GET', state.filters).then(function (res) {
            if (loadingEl) loadingEl.style.display = 'none';

            if (!res || !res.success) {
                showBanner((res && res.message) ? res.message : 'Error loading records.', 'error');
                return;
            }

            state.items = (res.data && Array.isArray(res.data.items)) ? res.data.items : [];

            if (state.items.length === 0) {
                bodyEl.innerHTML = '<tr><td colspan="' + schema.columns.length + '" style="text-align:center;padding:28px;color:var(--text-muted);">No matching records found in MySQL database.</td></tr>';
            } else {
                var rowsHtml = '';
                for (var j = 0; j < state.items.length; j++) {
                    rowsHtml += schema.renderRow(state.items[j]);
                }
                bodyEl.innerHTML = rowsHtml;
            }

            if (pageEl && res.data && res.data.pagination) {
                var p = res.data.pagination;
                pageEl.innerHTML = '<span>Showing page <strong>' + p.page + '</strong> of <strong>' + p.total_pages + '</strong> (Total records: <strong>' + p.total + '</strong>)</span>'
                    + '<div>'
                    + '<button type="button" class="btn-sm" id="btnPrevPage" ' + (p.page <= 1 ? 'disabled' : '') + '>&larr; Previous</button>'
                    + '<button type="button" class="btn-sm" id="btnNextPage" ' + (p.page >= p.total_pages ? 'disabled' : '') + '>Next &rarr;</button>'
                    + '</div>';

                var prev = document.getElementById('btnPrevPage');
                var next = document.getElementById('btnNextPage');
                if (prev) prev.addEventListener('click', function () { collectFiltersAndLoad(p.page - 1); });
                if (next) next.addEventListener('click', function () { collectFiltersAndLoad(p.page + 1); });
            }
        });
    }

    function openFormModal(editRecord) {
        state.editingId = editRecord ? editRecord.id : null;
        var modal = document.getElementById('crudFormModal');
        var titleEl = document.getElementById('crudFormModalTitle');
        var container = document.getElementById('crudFormFieldsContainer');
        var errBox = document.getElementById('crudModalError');

        if (!modal || !container) return;
        if (errBox) errBox.style.display = 'none';

        titleEl.textContent = (editRecord ? 'Edit ' : 'Add New ') + schema.titleSingular;

        var html = '<div class="form-grid-2">';
        for (var i = 0; i < schema.fields.length; i++) {
            var f = schema.fields[i];
            var val = editRecord && editRecord[f.name] !== undefined && editRecord[f.name] !== null
                ? editRecord[f.name]
                : (f.defaultValue || '');

            if (f.type === 'permissions_matrix') {
                html += '</div>' + renderPermissionsMatrixHtml(editRecord ? editRecord.permissions : null) + '<div class="form-grid-2">';
                continue;
            }

            var fullSpan = (f.type === 'textarea') ? ' style="grid-column: 1 / -1;"' : '';
            html += '<div class="modal-field"' + fullSpan + '>';
            var labelText = f.label;
            if (ctx.currentSection === 'staff' && f.name === 'password' && editRecord) {
                labelText = 'Reset Password (Leave blank to keep existing password)';
            }
            html += '<label>' + escapeHtml(labelText) + '</label>';

            if (f.type === 'district') {
                html += '<select name="' + escapeHtml(f.name) + '">' + districtOptionsHtml('-- Select District --') + '</select>';
            } else if (f.type === 'select') {
                html += '<select name="' + escapeHtml(f.name) + '">';
                for (var j = 0; j < f.options.length; j++) {
                    var selected = (String(val) === String(f.options[j][0])) ? ' selected' : '';
                    html += '<option value="' + escapeHtml(f.options[j][0]) + '"' + selected + '>' + escapeHtml(f.options[j][1]) + '</option>';
                }
                html += '</select>';
            } else if (f.type === 'textarea') {
                html += '<textarea name="' + escapeHtml(f.name) + '" rows="3">' + escapeHtml(val) + '</textarea>';
            } else {
                var stepAttr = f.step ? ' step="' + escapeHtml(f.step) + '"' : '';
                html += '<input type="' + escapeHtml(f.type) + '" name="' + escapeHtml(f.name) + '" value="' + escapeHtml(f.type === 'password' ? '' : val) + '"' + stepAttr + '>';
            }
            html += '</div>';
        }
        html += '</div>';
        container.innerHTML = html;

        // Set selected district value if editing
        if (editRecord) {
            var distSelects = container.querySelectorAll('select');
            for (var k = 0; k < distSelects.length; k++) {
                var sName = distSelects[k].getAttribute('name');
                if (sName && editRecord[sName] !== undefined && editRecord[sName] !== null) {
                    distSelects[k].value = String(editRecord[sName]);
                }
            }
        }

        modal.style.display = 'flex';
    }

    function renderPermissionsMatrixHtml(existingPerms) {
        var mods = ctx.assignableModules || [];
        var html = '<div class="modal-field">'
            + '<label>Assign Granular Module Permissions (Data Entry Staff)</label>'
            + '<table class="perm-matrix-table">'
            + '<thead><tr><th>Module</th><th>View</th><th>Create</th><th>Edit</th><th>Delete</th></tr></thead><tbody>';

        for (var i = 0; i < mods.length; i++) {
            var m = mods[i];
            var p = (existingPerms && existingPerms[m]) ? existingPerms[m] : {
                can_view: (m === 'dashboard'),
                can_create: false,
                can_edit: false,
                can_delete: false
            };
            var isReadOnlyMod = (m === 'audit_logs');

            html += '<tr>'
                + '<td>' + escapeHtml(m) + '</td>'
                + '<td><input type="checkbox" data-perm-mod="' + escapeHtml(m) + '" data-perm-act="can_view" ' + (p.can_view ? 'checked' : '') + '></td>'
                + '<td>' + (isReadOnlyMod ? '—' : '<input type="checkbox" data-perm-mod="' + escapeHtml(m) + '" data-perm-act="can_create" ' + (p.can_create ? 'checked' : '') + '>') + '</td>'
                + '<td>' + (isReadOnlyMod ? '—' : '<input type="checkbox" data-perm-mod="' + escapeHtml(m) + '" data-perm-act="can_edit" ' + (p.can_edit ? 'checked' : '') + '>') + '</td>'
                + '<td>' + (isReadOnlyMod ? '—' : '<input type="checkbox" data-perm-mod="' + escapeHtml(m) + '" data-perm-act="can_delete" ' + (p.can_delete ? 'checked' : '') + '>') + '</td>'
                + '</tr>';
        }

        html += '</tbody></table></div>';
        return html;
    }

    function handleSaveRecord(evt) {
        evt.preventDefault();
        var form = document.getElementById('crudRecordForm');
        var errBox = document.getElementById('crudModalError');
        if (!form) return;

        var payload = {};
        for (var i = 0; i < schema.fields.length; i++) {
            var f = schema.fields[i];
            if (f.type === 'permissions_matrix') {
                var perms = {};
                var checks = form.querySelectorAll('[data-perm-mod]');
                for (var c = 0; c < checks.length; c++) {
                    var mod = checks[c].getAttribute('data-perm-mod');
                    var act = checks[c].getAttribute('data-perm-act');
                    if (!perms[mod]) perms[mod] = {};
                    perms[mod][act] = checks[c].checked;
                }
                payload.permissions = perms;
                continue;
            }

            var input = form.querySelector('[name="' + f.name + '"]');
            if (!input) continue;

            if (ctx.currentSection === 'staff' && f.name === 'password' && state.editingId) {
                if (input.value.trim() !== '') {
                    payload.new_password = input.value;
                }
                continue;
            }

            payload[f.name] = input.value;
        }

        var method = state.editingId ? 'PUT' : 'POST';
        var route = state.editingId ? (schema.endpoint + '/' + state.editingId) : schema.endpoint;

        apiRequest(route, method, payload).then(function (res) {
            if (!res || !res.success) {
                if (errBox) {
                    errBox.textContent = (res && res.message) ? res.message : 'Validation failed.';
                    errBox.style.display = 'block';
                }
                return;
            }

            document.getElementById('crudFormModal').style.display = 'none';
            showBanner(res.message || 'Saved successfully.', 'success');
            loadData();
        });
    }

    function openMapPreview(lat, lng, title) {
        var modal = document.getElementById('mapPreviewModal');
        var titleEl = document.getElementById('mapPreviewTitle');
        var coordsEl = document.getElementById('mapPreviewCoordsText');
        var iframeBox = document.getElementById('mapIframeContainer');
        var extLink = document.getElementById('mapExternalLink');

        if (!modal || !iframeBox) return;

        var latNum = parseFloat(lat);
        var lngNum = parseFloat(lng);
        titleEl.textContent = title || 'Location Preview';
        coordsEl.textContent = 'Latitude: ' + latNum + ' • Longitude: ' + lngNum;

        var bbox = (lngNum - 0.02) + '%2C' + (latNum - 0.02) + '%2C' + (lngNum + 0.02) + '%2C' + (latNum + 0.02);
        var embedUrl = 'https://www.openstreetmap.org/export/embed.html?bbox=' + bbox + '&layer=mapnik&marker=' + latNum + '%2C' + lngNum;
        iframeBox.innerHTML = '<iframe width="100%" height="340" frameborder="0" scrolling="no" src="' + embedUrl + '"></iframe>';
        if (extLink) {
            extLink.href = 'https://www.openstreetmap.org/?mlat=' + latNum + '&mlon=' + lngNum + '#map=15/' + latNum + '/' + lngNum;
        }
        modal.style.display = 'flex';
    }

    function openConfirmDialog(title, message, requireReason, onConfirm) {
        var modal = document.getElementById('confirmDialogModal');
        var titleEl = document.getElementById('confirmDialogTitle');
        var msgEl = document.getElementById('confirmDialogMessage');
        var reasonBox = document.getElementById('confirmReasonContainer');
        var reasonInput = document.getElementById('confirmReasonInput');

        if (!modal) return;

        titleEl.textContent = title;
        msgEl.textContent = message;
        if (reasonBox && reasonInput) {
            reasonBox.style.display = requireReason ? 'block' : 'none';
            reasonInput.value = '';
        }

        state.pendingConfirmCallback = function () {
            var reasonVal = (reasonInput && requireReason) ? reasonInput.value.trim() : '';
            if (requireReason && reasonVal === '') {
                window.alert('Please provide a reason.');
                return;
            }
            modal.style.display = 'none';
            onConfirm(reasonVal);
        };

        modal.style.display = 'flex';
    }

    // Bind global CRUD buttons & delegated table actions
    var btnOpenCreate = document.getElementById('btnOpenCreateModal');
    if (btnOpenCreate) {
        btnOpenCreate.addEventListener('click', function () {
            openFormModal(null);
        });
    }

    var formEl = document.getElementById('crudRecordForm');
    if (formEl) {
        formEl.addEventListener('submit', handleSaveRecord);
    }

    var closeFormBtns = ['btnCloseFormModal', 'btnCancelFormModal'];
    for (var i = 0; i < closeFormBtns.length; i++) {
        var b = document.getElementById(closeFormBtns[i]);
        if (b) {
            b.addEventListener('click', function () {
                document.getElementById('crudFormModal').style.display = 'none';
            });
        }
    }

    var closeMapBtns = ['btnCloseMapModal', 'btnCloseMapFooter'];
    for (var m = 0; m < closeMapBtns.length; m++) {
        var mb = document.getElementById(closeMapBtns[m]);
        if (mb) {
            mb.addEventListener('click', function () {
                document.getElementById('mapPreviewModal').style.display = 'none';
            });
        }
    }

    var closeConfirmBtns = ['btnCloseConfirmModal', 'btnCancelConfirmModal'];
    for (var c = 0; c < closeConfirmBtns.length; c++) {
        var cb = document.getElementById(closeConfirmBtns[c]);
        if (cb) {
            cb.addEventListener('click', function () {
                document.getElementById('confirmDialogModal').style.display = 'none';
            });
        }
    }

    var btnExecConfirm = document.getElementById('btnExecuteConfirmModal');
    if (btnExecConfirm) {
        btnExecConfirm.addEventListener('click', function () {
            if (typeof state.pendingConfirmCallback === 'function') {
                state.pendingConfirmCallback();
            }
        });
    }

    var tableBody = document.getElementById('crudTableBody');
    if (tableBody) {
        tableBody.addEventListener('click', function (evt) {
            var target = evt.target.closest('[data-action]');
            if (!target) return;

            var action = target.getAttribute('data-action');
            var id = target.getAttribute('data-id');

            if (action === 'map') {
                openMapPreview(
                    target.getAttribute('data-lat'),
                    target.getAttribute('data-lng'),
                    target.getAttribute('data-title')
                );
                return;
            }

            var record = null;
            for (var r = 0; r < state.items.length; r++) {
                if (String(state.items[r].id) === String(id)) {
                    record = state.items[r];
                    break;
                }
            }

            if (action === 'edit' && record) {
                openFormModal(record);
            } else if (action === 'quick-status' && record) {
                var nextSt = target.getAttribute('data-next-status');
                apiRequest(schema.endpoint + '/' + id, 'PUT', { status: nextSt }).then(function (res) {
                    showBanner(res.message || 'Status updated.', res.success ? 'success' : 'error');
                    loadData();
                });
            } else if (action === 'delete') {
                openConfirmDialog(
                    'Confirm Delete / Archive',
                    'Are you sure you want to delete or archive record #' + id + '?',
                    false,
                    function () {
                        apiRequest(schema.endpoint + '/' + id, 'DELETE', {}).then(function (res) {
                            showBanner(res.message || 'Record deleted.', res.success ? 'success' : 'error');
                            loadData();
                        });
                    }
                );
            } else if (action === 'approve-listing') {
                openConfirmDialog(
                    'Approve Marketplace Listing',
                    'Approve listing #' + id + ' for public visibility?',
                    false,
                    function () {
                        apiRequest('/api/admin/marketplace/listings/' + id + '/approve', 'POST', {}).then(function (res) {
                            showBanner(res.message || 'Listing approved.', res.success ? 'success' : 'error');
                            loadData();
                        });
                    }
                );
            } else if (action === 'reject-listing') {
                var targetStatus = target.getAttribute('data-status') || 'rejected';
                openConfirmDialog(
                    'Update Moderation Status (' + targetStatus + ')',
                    'Provide a clear reason for the seller:',
                    true,
                    function (reasonText) {
                        apiRequest('/api/admin/marketplace/listings/' + id + '/reject', 'POST', {
                            status: targetStatus,
                            reason: reasonText
                        }).then(function (res) {
                            showBanner(res.message || 'Listing updated.', res.success ? 'success' : 'error');
                            loadData();
                        });
                    }
                );
            } else if (action === 'approve-map-report') {
                openConfirmDialog(
                    'Approve & Publish Map Report to 3D Map',
                    'Approve report #' + id + ' and publish this verified location/hazard directly to the Ramanathapuram 3D Map?',
                    false,
                    function () {
                        apiRequest('/api/admin/reports/' + id + '/approve-map-report', 'POST', {
                            admin_response: 'Verified and published to Ramanathapuram 3D Map.'
                        }).then(function (res) {
                            showBanner(res.message || 'Report approved and published to 3D Map.', res.success ? 'success' : 'error');
                            loadData();
                        });
                    }
                );
            }
        });
    }

    function loadMapLayersSection() {
        var layersBody = document.getElementById('adminMapLayersBody');
        if (!layersBody || ctx.currentSection !== 'map-landmarks') return;

        apiRequest('/api/admin/map/layers', 'GET', {}).then(function (res) {
            if (!res || !res.success || !res.data || !Array.isArray(res.data.items)) {
                layersBody.innerHTML = '<tr><td colspan="6">Unable to load map layers.</td></tr>';
                return;
            }
            var items = res.data.items;
            var html = '';
            for (var i = 0; i < items.length; i++) {
                var l = items[i];
                var enabled = Number(l.is_enabled) === 1;
                html += '<tr>'
                    + '<td><code>' + escapeHtml(l.layer_key) + '</code></td>'
                    + '<td><strong>' + escapeHtml(l.layer_name_ta) + '</strong><br><small>' + escapeHtml(l.layer_name_en) + '</small></td>'
                    + '<td><small>' + escapeHtml(l.data_source_name || '') + '</small><br><code>' + escapeHtml(l.license_name || '') + '</code><br><small>' + escapeHtml(l.attribution_text || '') + '</small></td>'
                    + '<td><span class="status-pill ' + (enabled ? 'status-ready' : '') + '">' + (enabled ? 'Enabled' : 'Disabled') + '</span></td>'
                    + '<td><small>' + escapeHtml(l.updated_at || '—') + '</small></td>'
                    + '<td>'
                    + (ctx.permissions.can_edit
                        ? '<button type="button" class="btn-sm" data-layer-id="' + escapeHtml(l.id) + '" data-layer-next="' + (enabled ? '0' : '1') + '" data-layer-source="' + escapeHtml(l.data_source_name || '') + '">' + (enabled ? 'Disable Layer' : 'Enable Layer') + '</button>'
                        : '—')
                    + '</td>'
                    + '</tr>';
            }
            layersBody.innerHTML = html;
        });

        layersBody.addEventListener('click', function (evt) {
            var btn = evt.target.closest('[data-layer-id]');
            if (!btn) return;
            var layerId = btn.getAttribute('data-layer-id');
            var nextVal = Number(btn.getAttribute('data-layer-next'));
            var srcName = btn.getAttribute('data-layer-source');

            apiRequest('/api/admin/map/layers/' + layerId, 'PUT', {
                is_enabled: nextVal,
                data_source_name: srcName
            }).then(function (res) {
                showBanner(res.message || 'Map layer updated.', res.success ? 'success' : 'error');
                loadMapLayersSection();
            });
        });
    }

    buildFilterBar();
    collectFiltersAndLoad(1);
    loadMapLayersSection();
})();
