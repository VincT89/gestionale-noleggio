<?php

return [
    'max_rental_days' => 365,
    'per_page' => 12,
    'show_segment_filter' => (bool) env('AMD_RENT_SHOW_SEGMENT_FILTER', false),
    'group_segments_by_renter' => (bool) env('AMD_RENT_GROUP_SEGMENTS_BY_RENTER', false),
    // Host only, without protocol or path. Empty keeps the local /cerca-auto entry point.
    'domain' => env('AMD_RENT_DOMAIN') ?: null,
    'management_url' => env('AMD_RENT_MANAGEMENT_URL') ?: env('APP_URL', 'http://localhost'),
    'contact_mobile' => env('AMD_RENT_CONTACT_MOBILE') ?: '+39 351 347 8280',
    'contact_email' => env('AMD_RENT_CONTACT_EMAIL') ?: 'info@amdmobility.it',
    'contact_phone' => env('AMD_RENT_CONTACT_PHONE') ?: '+39 080 8590091',
    'privacy_url' => env('AMD_RENT_PRIVACY_URL'),
    'legal_notice' => env('AMD_RENT_LEGAL_NOTICE'),
];
