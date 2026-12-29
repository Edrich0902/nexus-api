<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'spotify' => [
        'client_id' => env('SPOTIFY_CLIENT_ID'),
        'client_secret' => env('SPOTIFY_CLIENT_SECRET'),
        'redirect' => env('SPOTIFY_REDIRECT_URI', 'http://127.0.0.1:80/spotify/callback'),
        'frontend_redirect' => env('SPOTIFY_FRONTEND_REDIRECT', 'http://nexus.test/spotify'),
        'listening' => [
            'engage_progress_ms' => (int) env('SPOTIFY_LISTEN_ENGAGE_MS', 30_000),
            'engage_ratio' => (float) env('SPOTIFY_LISTEN_ENGAGE_RATIO', 0.25),
            'full_listen_ratio' => (float) env('SPOTIFY_LISTEN_FULL_RATIO', 0.5),
            'light_weight' => (float) env('SPOTIFY_LISTEN_LIGHT_WEIGHT', 0.5),
            'full_weight' => (float) env('SPOTIFY_LISTEN_FULL_WEIGHT', 1.0),
            'feature_retry_minutes' => (int) env('SPOTIFY_LISTEN_FEATURE_RETRY_MIN', 60),
            'auto_queue_min_upcoming' => (int) env('SPOTIFY_AUTO_QUEUE_MIN', 3),
            'auto_queue_batch' => (int) env('SPOTIFY_AUTO_QUEUE_BATCH', 2),
            // How far back "this listening session" looks for recommendation seeds.
            'session_window_minutes' => (int) env('SPOTIFY_LISTEN_SESSION_WINDOW_MIN', 45),
        ],
    ],

    'reccobeats' => [
        'base_url' => env('RECCOBEATS_BASE_URL', 'https://api.reccobeats.com'),
        'timeout' => (int) env('RECCOBEATS_TIMEOUT', 12),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'app_id' => env('GITHUB_APP_ID'),
        'private_key' => env('GITHUB_PRIVATE_KEY'),
        'redirect' => env('GITHUB_REDIRECT_URI', 'http://127.0.0.1:80/github/callback'),
        'frontend_redirect' => env('GITHUB_FRONTEND_REDIRECT', 'http://nexus.test/github'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Upstream provider rate gates (protect remote APIs)
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'sportsdb' => [
            'max_attempts' => (int) env('SPORTSDB_RATE_MAX', 20),
            'decay_seconds' => (int) env('SPORTSDB_RATE_DECAY', 60),
            // Never park a queue worker sleeping on SportsDB — jobs release instead.
            'max_wait_seconds' => (int) env('SPORTSDB_RATE_MAX_WAIT', 0),
        ],
        'spotify' => [
            'max_attempts' => (int) env('SPOTIFY_RATE_MAX', 90),
            'decay_seconds' => (int) env('SPOTIFY_RATE_DECAY', 60),
            // Fail fast after a 429 exhaust so recommendation fan-out cannot park for 90s.
            'max_wait_seconds' => (int) env('SPOTIFY_RATE_MAX_WAIT', 2),
        ],
        'reccobeats' => [
            'max_attempts' => (int) env('RECCOBEATS_RATE_MAX', 30),
            'decay_seconds' => (int) env('RECCOBEATS_RATE_DECAY', 60),
            // Allow a short wait instead of failing recs immediately after a features call.
            'max_wait_seconds' => (int) env('RECCOBEATS_RATE_MAX_WAIT', 8),
        ],
        'github' => [
            'max_attempts' => (int) env('GITHUB_RATE_MAX', 50),
            'decay_seconds' => (int) env('GITHUB_RATE_DECAY', 60),
        ],
        'openf1' => [
            // Free tier ~30 req/min — stay under and fail-fast in jobs.
            'max_attempts' => (int) env('OPENF1_RATE_MAX', 25),
            'decay_seconds' => (int) env('OPENF1_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('OPENF1_RATE_MAX_WAIT', 0),
        ],
        'mealdb' => [
            'max_attempts' => (int) env('MEALDB_RATE_MAX', 30),
            'decay_seconds' => (int) env('MEALDB_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('MEALDB_RATE_MAX_WAIT', 5),
        ],
        'openbrewerydb' => [
            'max_attempts' => (int) env('OPENBREWERYDB_RATE_MAX', 60),
            'decay_seconds' => (int) env('OPENBREWERYDB_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('OPENBREWERYDB_RATE_MAX_WAIT', 5),
        ],
        'openlibrary' => [
            'max_attempts' => (int) env('OPENLIBRARY_RATE_MAX', 40),
            'decay_seconds' => (int) env('OPENLIBRARY_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('OPENLIBRARY_RATE_MAX_WAIT', 5),
        ],
        'cloudinary' => [
            'max_attempts' => (int) env('CLOUDINARY_RATE_MAX', 60),
            'decay_seconds' => (int) env('CLOUDINARY_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('CLOUDINARY_RATE_MAX_WAIT', 5),
        ],
        'unsplash' => [
            'max_attempts' => (int) env('UNSPLASH_RATE_MAX', 40),
            'decay_seconds' => (int) env('UNSPLASH_RATE_DECAY', 60),
            'max_wait_seconds' => (int) env('UNSPLASH_RATE_MAX_WAIT', 2),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // Interactions + legacy model catalogue share this host.
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        // Per HTTP call; AnalyseDrinkJob timeout is 180s across the model cascade.
        'timeout' => (int) env('GEMINI_TIMEOUT', 45),
        'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT', 8),
        'budget_timezone' => env('GEMINI_BUDGET_TZ', 'UTC'),
        'queue' => env('GEMINI_QUEUE', 'default'),
        // Seconds to skip a model after it times out or returns 5xx, so later
        // jobs do not each wait out the same stalled model.
        'unhealthy_cooldown' => (int) env('GEMINI_UNHEALTHY_COOLDOWN', 300),
        // Free-tier order: the two Flash Lite models answer a label analysis in
        // ~5s with 500 RPD each; 3.8 Flash (~20 RPD, ~15s) is the last resort.
        // Hosted Gemma 4 was dropped: 30s+ per call and frequent 503s on images.
        'cascade' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GEMINI_CASCADE',
                'gemini-3.5-flash-lite,gemini-3.1-flash-lite,gemini-3.8-flash',
            )),
        ))),
        // rpm/rpd mirror the project's free-tier limits in AI Studio so the
        // router moves on before Google starts returning 429s.
        'models' => [
            'gemini-3.5-flash-lite' => [
                'label' => 'Gemini 3.5 Flash Lite',
                'rpm' => 15,
                'rpd' => 500,
                'supports_vision' => true,
            ],
            'gemini-3.1-flash-lite' => [
                'label' => 'Gemini 3.1 Flash Lite',
                'rpm' => 15,
                'rpd' => 500,
                'supports_vision' => true,
            ],
            'gemini-3.8-flash' => [
                'label' => 'Gemini 3.8 Flash',
                'rpm' => 5,
                'rpd' => 20,
                'supports_vision' => true,
                // Rejects 'minimal' with a 400; 'low' is its lightest level.
                'thinking_level' => 'low',
            ],
        ],
        // Analysis is label reading + recall, not reasoning: keep thinking to a
        // minimum for speed (3.8 Flash spent ~670 thought tokens / 15s by default).
        // A model entry may set its own 'thinking_level' to override this.
        'thinking_level' => env('GEMINI_THINKING_LEVEL', 'minimal'),
    ],

    'mealdb' => [
        'api_key' => env('MEALDB_API_KEY', '1'),
        'base_url' => env('MEALDB_BASE_URL', 'https://www.themealdb.com/api/json/v1'),
        'timeout' => (int) env('MEALDB_TIMEOUT', 12),
        'cache_seconds' => (int) env('MEALDB_CACHE_SEC', 86400),
    ],

    'openbrewerydb' => [
        'base_url' => env('OPENBREWERYDB_BASE_URL', 'https://api.openbrewerydb.org/v1'),
        'timeout' => (int) env('OPENBREWERYDB_TIMEOUT', 12),
        'cache_seconds' => (int) env('OPENBREWERYDB_CACHE_SEC', 86400),
    ],

    'openlibrary' => [
        'base_url' => env('OPENLIBRARY_BASE_URL', 'https://openlibrary.org'),
        'covers_base_url' => env('OPENLIBRARY_COVERS_BASE_URL', 'https://covers.openlibrary.org'),
        'timeout' => (int) env('OPENLIBRARY_TIMEOUT', 15),
        'search_cache_seconds' => (int) env('OPENLIBRARY_SEARCH_CACHE_SEC', 3600),
        'work_cache_seconds' => (int) env('OPENLIBRARY_WORK_CACHE_SEC', 86400),
        'user_agent' => env('OPENLIBRARY_USER_AGENT', 'NexusHub/1.0 (personal library; local-dev)'),
    ],

    'openf1' => [
        'base_url' => env('OPENF1_BASE_URL', 'https://api.openf1.org/v1'),
        'timeout' => (int) env('OPENF1_TIMEOUT', 20),
        'sync' => [
            'rate_limit_release_seconds' => (int) env('OPENF1_RATE_RELEASE', 45),
            // Free tier locks the whole API during live sessions — release jobs for later.
            'live_lockout_release_seconds' => (int) env('OPENF1_LIVE_LOCKOUT_RELEASE', 1800),
            'queue' => env('OPENF1_SYNC_QUEUE', 'default'),
            // Minutes after session end before treating data as historical (free tier).
            'live_buffer_minutes' => (int) env('OPENF1_LIVE_BUFFER_MIN', 35),
            // Keep location sparse — enough for a scrubbable map without OOMing the worker/browser.
            'location_hz' => (float) env('OPENF1_LOCATION_HZ', 0.25),
            'car_data_hz' => (float) env('OPENF1_CAR_DATA_HZ', 1.0),
            // Per-driver windows (single car is small enough for multi-minute slices).
            'telemetry_chunk_seconds' => (int) env('OPENF1_TELEMETRY_CHUNK_SEC', 180),
            'replay_max_drivers' => (int) env('OPENF1_REPLAY_MAX_DRIVERS', 6),
            // Must exceed one SyncF1ReplayJob timeout so a live worker is not marked failed.
            'replay_stale_pending_seconds' => (int) env('OPENF1_REPLAY_STALE_SEC', 900),
        ],
    ],

    'sportsdb' => [
        'api_key' => env('SPORTSDB_API_KEY', '123'),
        'base_url' => env('SPORTSDB_BASE_URL', 'https://www.thesportsdb.com/api/v1/json'),
        'leagues' => [
            'football' => [
                ['id' => 4328, 'name' => 'Premier League'],
                ['id' => 4331, 'name' => 'Bundesliga'],
                ['id' => 4334, 'name' => 'Ligue 1'],
                ['id' => 4335, 'name' => 'La Liga'],
                ['id' => 4429, 'name' => 'FIFA World Cup'],
            ],
            'tennis' => [
                ['id' => 4464, 'name' => 'ATP World Tour'],
                ['id' => 4517, 'name' => 'WTA Tour'],
            ],
            'rugby' => [
                ['id' => 4714, 'name' => 'Six Nations Championship'],
                ['id' => 4446, 'name' => 'United Rugby Championship'],
                ['id' => 4986, 'name' => 'Rugby Championship'],
                ['id' => 4574, 'name' => 'Rugby World Cup'],
                ['id' => 5852, 'name' => 'Nations Championship'],
                ['id' => 5479, 'name' => 'Rugby Union International Friendlies'],
                ['id' => 4550, 'name' => 'European Rugby Champions Cup'],
                ['id' => 5069, 'name' => 'Currie Cup'],
                ['id' => 4414, 'name' => 'English Prem Rugby'],
                ['id' => 4430, 'name' => 'French Top 14'],
                ['id' => 4551, 'name' => 'Super Rugby'],
            ],
            'golf' => [
                ['id' => 4425, 'name' => 'PGA Tour'],
                ['id' => 4426, 'name' => 'European Tour'],
            ],
            'darts' => [
                ['id' => 4554, 'name' => 'PDC Darts'],
            ],
            'field-hockey' => [
                ['id' => 4558, 'name' => 'Mens FIH Pro League'],
                ['id' => 4559, 'name' => 'Euro Hockey League'],
                ['id' => 4560, 'name' => 'Hockey World Cup'],
                ['id' => 4585, 'name' => 'Olympics Field Hockey'],
            ],
            'cricket' => [
                ['id' => 4460, 'name' => 'Indian Premier League'],
                ['id' => 4461, 'name' => 'ICC Cricket World Cup'],
                ['id' => 4462, 'name' => 'ICC T20 World Cup'],
                ['id' => 4463, 'name' => 'Big Bash League'],
                ['id' => 5255, 'name' => 'SA20'],
            ],
        ],
        'major_keywords' => [
            'tennis' => [
                'Australian Open',
                'French Open',
                'Roland Garros',
                'Wimbledon',
                'US Open',
                'U.S. Open',
            ],
            'golf' => [
                'Masters Tournament',
                'Masters',
                'PGA Championship',
                'U.S. Open',
                'US Open',
                'The Open Championship',
                'Open Championship',
                'British Open',
            ],
        ],
        'sport_api_names' => [
            'football' => 'Soccer',
            'tennis' => 'Tennis',
            'rugby' => 'Rugby',
            'golf' => 'Golf',
            'darts' => 'Darts',
            'field-hockey' => 'Field Hockey',
            'cricket' => 'Cricket',
        ],
        /*
         * Optional ESPN keyless scoreboard paths keyed by TheSportsDB league ID
         * for live score polling (sports:sync-live).
         */
        'espn_paths' => [
            // Football
            4328 => 'soccer/eng.1',
            4331 => 'soccer/ger.1',
            4334 => 'soccer/fra.1',
            4335 => 'soccer/esp.1',
            4429 => 'soccer/fifa.world',
            // Rugby
            4714 => 'rugby/180659',
            4446 => 'rugby/270557',
            4986 => 'rugby/244293',
            4574 => 'rugby/164205',
            5479 => 'rugby/289234',
            4550 => 'rugby/271937',
            5069 => 'rugby/270555',
            4414 => 'rugby/267979',
            4430 => 'rugby/270559',
            4551 => 'rugby/242041',
            // Tennis
            4464 => 'tennis/atp',
            4517 => 'tennis/wta',
            // Golf
            4425 => 'golf/pga',
            4426 => 'golf/eur',
            // Cricket
            4460 => 'cricket/8048',
            4461 => 'cricket/8039',
            4462 => 'cricket/8604',
            4463 => 'cricket/8044',
            5255 => 'cricket/8055',
        ],
        /*
         * Sync jobs stay micro-batched — free SportsDB + small Docker workers
         * OOM when a single job holds large payloads or waits on rate limits.
         */
        'sync' => [
            'fixture_chunk_size' => (int) env('SPORTSDB_FIXTURE_CHUNK', 1),
            'fixture_chain_delay_seconds' => (int) env('SPORTSDB_FIXTURE_CHAIN_DELAY', 1),
            // Fallback release when the local gate has no window to wait out.
            'rate_limit_release_seconds' => (int) env('SPORTSDB_RATE_RELEASE', 45),
            // How long a sync job keeps retrying through rate limits before failing.
            'retry_window_minutes' => (int) env('SPORTSDB_RETRY_WINDOW', 30),
            'queue' => env('SPORTSDB_SYNC_QUEUE', 'default'),
            'max_next_events' => (int) env('SPORTSDB_MAX_NEXT_EVENTS', 10),
            'max_past_events' => (int) env('SPORTSDB_MAX_PAST_EVENTS', 10),
            'max_day_events' => (int) env('SPORTSDB_MAX_DAY_EVENTS', 40),
            'result_text_max' => (int) env('SPORTSDB_RESULT_TEXT_MAX', 1200),
            'day_lookback' => [
                'football' => 1,
                'rugby' => 4,
                'golf' => 2,
                'tennis' => 2,
                'darts' => 1,
                'field-hockey' => 1,
                'cricket' => 2,
            ],
        ],
    ],

    /*
     * Firebase Cloud Messaging (HTTP v1). FCM_CREDENTIALS is a path to the
     * service account JSON, the JSON itself, or base64 of it. Unset = push off.
     */
    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS'),
        'queue' => env('PUSH_QUEUE', 'default'),
    ],

    /*
     * Native app (nexus-mobile). OAuth flows started from the app may only
     * return to these exact URL prefixes.
     */
    'mobile' => [
        'oauth_return_allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MOBILE_OAUTH_RETURN_ALLOWLIST', 'nexus://oauth')),
        ))),
        'min_version' => [
            'ios' => env('MOBILE_MIN_VERSION_IOS', '1.0.0'),
            'android' => env('MOBILE_MIN_VERSION_ANDROID', '1.0.0'),
        ],
        'latest_version' => env('MOBILE_LATEST_VERSION', '1.0.0'),
        'features' => [
            'capture' => (bool) env('MOBILE_FEATURE_CAPTURE', true),
            'push' => (bool) env('MOBILE_FEATURE_PUSH', true),
            'live_activities' => (bool) env('MOBILE_FEATURE_LIVE_ACTIVITIES', true),
        ],
    ],

];
