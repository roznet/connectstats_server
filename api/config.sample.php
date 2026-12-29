<?php
/**
 *  MIT Licence
 *
 *  Copyright (c) 2019 Brice Rosenzweig.
 *
 *  Permission is hereby granted, free of charge, to any person obtaining a copy
 *  of this software and associated documentation files (the "Software"), to deal
 *  in the Software without restriction, including without limitation the rights
 *  to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 *  copies of the Software, and to permit persons to whom the Software is
 *  furnished to do so, subject to the following conditions:
 *  
 *  The above copyright notice and this permission notice shall be included in all
 *  copies or substantial portions of the Software.
 *  
 *  THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 *  IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 *  FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 *  AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 *  LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 *  OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 *  SOFTWARE.
 *  
 *
 *  Configuration to use for the server
 */

$api_config = array(
    // The name of the database to use in mysql server
    'database' => '',

    // The Consumer Key and Secret provided by Garmin Heatlh API
    'consumerKey' => '',
    'consumerSecret' => '',

    // A Service Key and Secret that need to be consistent between
    // The server and a client used to issue maintenance/system call
	'serviceKey' => '',
	'serviceKeySecret' => '',

    // The configuration to access the mysql server
	'db_host' => '',
	'db_username' => '',
	'db_password' => '',

    // The database to use to manage the queue
    'db_queue' => '',

    // The url to use for call back to the Garmin Health API
    // These are parameter to a test server can use alternative url
	'url_user_id' => 'https://healthapi.garmin.com/wellness-api/rest/user/id',
	'url_user_registration' => 'https://healthapi.garmin.com/wellness-api/rest/user/registration',

    // Garmin OAuth 2.0 (designs/oauth2-migration.md). Issued by Garmin when the app is converted.
    // Without the secret, OAuth 2.0 login and token refresh are off.
    //'oauth2ClientId' => '',
    //'oauth2ClientSecret' => '',
    // 'basic' sends the client credentials as a Basic header to the token endpoint, otherwise as fields
    //'oauth2ClientAuth' => 'body',
    // New logins use OAuth 2.0 when 'oauth2' (and oauth2ClientId is set): /api/status/api tells the app
    //'garmin_login' => 'oauth2',
    // Garmin's URLs are the defaults (lib/GarminOAuth2.php); set these only for a mock
    //'url_oauth2_token' => '', 'url_oauth2_exchange' => '', 'url_oauth2_user_id' => '',
    //'url_oauth2_user_permissions' => '', 'url_oauth2_user_registration' => '',

    // Garmin webhooks (api/garmin/activities, file, deregistration) are not signed by Garmin.
    // With a secret here, the push URLs registered in the Garmin developer portal must end with
    // /<secret> (e.g. https://connectstats.app/prod/api/garmin/file/<secret>), else 403. The portal
    // drops query strings; .htaccess turns the last segment into ?k=<secret>. Letters and digits only.
    // Deploy with it empty first, change the portal, then set it. Make one: openssl rand -hex 32
    //'garmin_webhook_secret' => '',
    // callbackURLs from webhooks are only fetched (with the user's Garmin credentials) from
    // these scheme://host[:port]. Default: https://apis.garmin.com and https://healthapi.garmin.com
    //'garmin_callback_origins' => array( 'https://apis.garmin.com', 'https://healthapi.garmin.com' ),

    // OPTIONAL Config
    // Days without using the app after which FIT files are no longer extracted (no session, weather or
    // efforts) and no push is sent (default 180). The files themselves are always downloaded
    //'active_user_days' => 180,
    // A path to a tmp directory to use, in case the default directory can't be used
    // For permissions issues. by default save in 'tmp'  in current dir
    'tmp' => 'tmp',
    // OPTIONAL Config for keeping log files
    'log' => 'log',
    // OPTIONAL local read cache for S3 files (must exist). Docker: '/var/www/tmp/s3_cache'
    //'s3_cache_local' => '/var/www/tmp/s3_cache',

    // OPTIONAL key to Visual Crossing, to store the weather of recent activities (designs/weather-integration.md)
    //'visualCrossingKey' => '',
    // OPTIONAL sources, asked in this order until one has data. Default: both with a visualCrossingKey,
    // none without. Open-Meteo needs no key, but its free service is for non-commercial use, with attribution
    //'weather_sources' => array( 'visualCrossing', 'openMeteo' ),


    // OPTIONAL Url to the server to do an incremental backup of
    //'url_backup_source' => '',
		
    // OPTIONAL name of the s3 bucket to save data into
    //          if of the form 'localhost:/path/to/dir', the data will be saved on a local disk
    //          if not provided the data will be saved in the mysql db (not recommended)
    'save_to_s3_bucket' => '',

    // OPTIONAL name of an s3 bucket to backup data from. This is used by backup script in setup
    //'backup_from_s3_bucket' => '',

    // Keys for S3 access, and the bucket's region: requests go to that region's host, over https
    's3_access_key' => '',
    's3_secret_key'=> '',
    's3_region'=>'',

    // FIT files of activities older than this are not downloaded (summaries are always stored).
    // Except those of a user's initial backfill, downloaded at any age
    'ignore_activities_months_threshold' => 12,
    // No weather query for activities older than this (the FIT extract itself runs at any age)
    'ignore_fitextract_hours_threshold' => 24*5,

    // Garmin backfill (designs/backfill.md). A new user's login asks Garmin for
    // this many days of history (default 90, 0 turns it off)
    //'backfill_initial_days' => 90,
    // Days per Garmin request (default 30: Garmin refuses longer ranges)
    //'backfill_window_days' => 30,
    // Seconds between two requests of the same user (default 120)
    //'backfill_pace_seconds' => 120,
    // A user counts as new this many days after they first logged in (default 7)
    //'backfill_new_user_days' => 7,
    // Garmin's backfill endpoint (default https://apis.garmin.com/wellness-api/rest/backfill/activities)
    //'url_oauth2_backfill_activities' => 'https://apis.garmin.com/wellness-api/rest/backfill/activities',

    // Garmin health data (designs/health-mcp.md, "Health ingestion"). Stored only for users whose
    // flag is on (health_settings, connectstats/health.php). Name of Garmin's health permission
    // in /user/permissions (default HEALTH_EXPORT, our mock's guess: check it after the first
    // real login). Storing depends on the flag alone; without this permission the app is told
    // 'needs_permission' and no health history is asked for.
    //'health_permission' => 'HEALTH_EXPORT',
    // Who is offered the health switch in the app: a list of cs_user_id, as numbers, or 'all'. Default: nobody.
    // A user whose flag is on sees it anyway, so that they can turn it off.
    //'health_allowed_users' => array( ),
    // Who may ask for the best efforts of their last 12 months in the app (designs/best-efforts.md, "Who may
    // ask"): a list of cs_user_id, as numbers, or 'all'. Default: nobody. New files have theirs for every user
    // whatever this says. It is an off switch too: without a user, their request waits until they are back.
    //'efforts_history_allowed_users' => array( ),
    // Who is offered to delete their account in the app (designs/user-deletion.md, "From the app"): a list of
    // cs_user_id, as numbers, or 'all'. Default: nobody. First check that the crontab the worker
    // runs (CRONTAB) has `delete_requested.php --run`, as docker/worker/crontab does: without it a request is stored, and nothing is deleted.
    //'account_deletion_allowed_users' => array( ),
    // Garmin's health backfill endpoint, the type's name is appended (default below)
    //'url_oauth2_backfill_health' => 'https://apis.garmin.com/wellness-api/rest/backfill/',

    // Who may connect Claude to their data through the MCP service (designs/mcp-auth.md): a list
    // of cs_user_id, as numbers. Default: nobody. The MCP service has its own copy, which it
    // checks at every call: CS_MCP_ALLOWED_USERS (docker-compose.mcp.yml)
    //'mcp_allowed_users' => array( ),
    // The address the app shows, to add in Claude (default below)
    //'mcp_url' => 'https://mcp.connectstats.app/mcp',

    // OPTIONAL a date to ignore any activities before that date in any processing
    //'ignore_activities_date_threshold' => 1575158293,

    // OPTIONAL (default true): when a task is queued, also start missing queue workers
    // from the current process. Set to false when a separate process owns the workers
    // (the Docker `worker` container), so web requests only add tasks.
    //'queue_autostart' => false,
    // OPTIONAL number of queue workers (default 5)
    //'queue_count' => 5,
    // OPTIONAL seconds before a running task is stopped, with its child processes
    // (default, and maximum: queue_timeout - 30, so the worker isn't killed first)
    //'queue_task_timeout' => 270,

    // OPTIONAL (default false): for test boxes running on a copy of real data.
    // Skips push notifications, weather queries and S3 writes/deletes (S3 reads still work).
    //'sandbox' => true,

    // OPTIONAL push notifications through APNs (designs/notifications.md). Without apn_url, no push.
    //'apn_url' => 'https://api.push.apple.com',
    //'apn_url_sandbox' => 'https://api.sandbox.push.apple.com', // devices registered as 'sandbox' (debug builds)
    //'apn_keyfile' => '/etc/connectstats/AuthKey_XXXXXXXXXX.p8',
    //'apn_keyid' => 'XXXXXXXXXX',
    //'apn_teamid' => 'XXXXXXXXXX',
    //'apn_bundleid' => 'net.ro-z.connectstats',
    // minutes after the summary before pushing an activity whose FIT never came (default 10)
    //'notification_fallback_minutes' => 10,
    // activities that started longer ago than this never push, so backfills stay quiet (default 48)
    //'notification_max_age_hours' => 48,
    // APNs keeps an undelivered push this long (default 24)
    //'notification_expiration_hours' => 24,
    // with 'sandbox' => true, still send pushes (test box with its own APNs setup)
    //'apn_allow_in_sandbox' => false,

);
?>
