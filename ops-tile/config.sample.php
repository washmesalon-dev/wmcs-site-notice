<?php
// Copy to ONE LEVEL ABOVE the tile folder as social_seo_config.php, ideally outside the web root,
// then fill it in. Never commit the real file. Never paste these values into chat.
return [
    'site'    => 'https://www.washmecarsalon.com',
    'db_path' => '/home/USER/private/social_seo.sqlite',   // outside the web root, writable by PHP

    // Google reviews (Places API key restricted to the Places API). Place ID is not secret.
    'places_api_key' => '',
    'place_id'       => 'ChIJ0T7U3eBcXIYRqFB6dK5D6Mc',

    // Search Console: OAuth client (Desktop app type) + a refresh token for the Google account
    // that is a verified user of this Search Console property. Run oauth_authorize.php once,
    // from your own computer (not the server), to get the refresh token -- see README.md.
    // This project's Google Cloud org blocks service-account key file creation, so this uses
    // the account's own OAuth consent instead of a service-account JSON key.
    'sc_oauth_client_id'     => '',   // from Google Cloud Console > APIs & Services > Credentials
    'sc_oauth_client_secret' => '',   // same place; keep this file private
    'sc_oauth_refresh_token' => '',   // printed once by oauth_authorize.php
    'sc_site'                => 'https://www.washmecarsalon.com/',

    'alert_email' => '', // optional: emailed if a step fails
];
