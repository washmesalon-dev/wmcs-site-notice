<?php
// Copy to ONE LEVEL ABOVE the tile folder as social_seo_config.php, ideally outside the web root,
// then fill it in. Never commit the real file. Never paste these values into chat.
return [
    'site'    => 'https://www.washmecarsalon.com',
    'db_path' => '/home/USER/private/social_seo.sqlite',   // outside the web root, writable by PHP

    // Google reviews (Places API key restricted to the Places API). Place ID is not secret.
    'places_api_key' => '',
    'place_id'       => 'ChIJ0T7U3eBcXIYRqFB6dK5D6Mc',

    // Search Console: service account JSON key file (outside web root) whose email you added
    // as a user (Restricted is enough) in Search Console > Settings > Users and permissions.
    'sc_service_account_json' => '/home/USER/private/search-console-reader.json',
    'sc_site'                 => 'https://www.washmecarsalon.com/',

    'alert_email' => '', // optional: emailed if a step fails
];
