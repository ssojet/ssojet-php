<?php

declare(strict_types=1);

return [
    /*
    | Your SSOJet tenant host (e.g. "acme.auth.ssojet.com"). Set `issuer`
    | instead when you use a custom domain or a non-default issuer URL.
    */
    'domain' => env('SSOJET_DOMAIN'),
    'issuer' => env('SSOJET_ISSUER'),

    'client_id' => env('SSOJET_CLIENT_ID'),
    'client_secret' => env('SSOJET_CLIENT_SECRET'),

    /*
    | Must be registered in the SSOJet dashboard. Defaults to the URL of the
    | callback route below.
    */
    'redirect_uri' => env('SSOJET_REDIRECT_URI'),

    'scope' => env('SSOJET_SCOPE', 'openid profile email offline_access'),

    // Extra authorization parameters, e.g. ['connection' => '...'].
    'authorization_params' => [],

    // Where SSOJet sends the user after logout, once SSOJet supports RP-initiated logout.
    'post_logout_redirect_uri' => env('SSOJET_POST_LOGOUT_REDIRECT_URI'),

    // Clock tolerance for ID token validation, in seconds.
    'leeway' => 60,

    /*
    | Cache store for discovery, signing keys and the Management API token.
    | null uses the default store. It must be private to this application.
    */
    'cache_store' => env('SSOJET_CACHE_STORE'),

    'routes' => [
        'enabled' => true,
        'prefix' => 'auth',
        'middleware' => ['web'],
        'login' => 'login',       // GET  /auth/login?returnTo=/dashboard
        'callback' => 'callback', // GET  /auth/callback
        'logout' => 'logout',     // POST /auth/logout[?returnTo=/] (CSRF-protected by the web group)
    ],

    // Same-origin path users land on after login (when no returnTo) and after logout.
    'home' => '/',

    // Refresh the access token in the `ssojet.auth` middleware when it has expired.
    // If it cannot be refreshed, the user is signed out.
    'refresh_tokens' => true,

    /*
    | Management API credentials (a machine-to-machine application). Leave
    | empty if you do not use SSOJet\Management\ManagementClient.
    */
    'management' => [
        'client_id' => env('SSOJET_MANAGEMENT_CLIENT_ID'),
        'client_secret' => env('SSOJET_MANAGEMENT_CLIENT_SECRET'),
        'api_url' => env('SSOJET_MANAGEMENT_API_URL', 'https://api.ssojet.com/api/v1'),
        'scope' => env('SSOJET_MANAGEMENT_SCOPE', 'sys_owner'),
    ],
];
