<?php

return [

    // Master switch for the MCP endpoint (/mcp) that lets Claude edit this site.
    'enabled' => (bool) env('LIVE_EDITOR_ENABLED', true),

    // Kill switch for design overrides: set to false to instantly fall back to
    // the templates and CSS that are in Git.
    'design_enabled' => (bool) env('LIVE_DESIGN_ENABLED', true),

    // Folder holding the OAuth signing keys. On hosting where the project itself
    // is the web root (public_html), they go one level up, out of reach of visitors.
    'key_path' => env('PASSPORT_KEY_PATH') ?: (basename(base_path()) === 'public_html' ? dirname(base_path()).'/private-keys' : null),

    // Design overrides live here, outside Git, so a deploy never overwrites them.
    'design_path' => storage_path('app/private/live-editor'),

    // Only these templates can be edited. Anything else goes through Git.
    'templates' => [
        'site/home', 'site/about', 'site/contact', 'site/faqs', 'site/page',
        'site/privacy', 'site/terms', 'site/partials/contact-form',
        'site/services/index', 'site/services/show',
        'site/projects/index', 'site/projects/show',
        'site/blog/index', 'site/blog/show',
        'site/careers/index', 'site/careers/show',
        'layouts/partials/site-header', 'layouts/partials/site-footer',
        'components/page-header',
    ],

    // Settings that can inject code or redirect enquiries always need approval.
    'protected_settings' => [
        'email', 'google_map_embed', 'robots_txt_extra', 'google_site_verification',
        'google_analytics_id', 'google_tag_manager_id', 'facebook_pixel_id', 'recaptcha_site_key',
    ],

];
