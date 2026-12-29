<?php
/**
 *  Local Docker development config (docker-compose.yml mounts it as api/config.php).
 *  Dummy secrets only: the DB is local and Garmin's user-id endpoint is mocked.
 *  Never use this file on a server. Production config is mounted from outside the repo.
 *
 *  Keep each value on one line as 'key' => 'value', : setup/connectstats_test/config.py
 *  parses this file with a regex.
 */

$api_config = array(
    'database' => 'connectstats_dev',
    'db_queue' => 'connectstats_queue',

    'db_host' => 'db',
    'db_username' => 'connectstats',
    'db_password' => 'devpassword',

    'consumerKey' => 'local-consumer-key',
    'consumerSecret' => 'local-consumer-secret',
    'serviceKey' => 'local-service-key',
    'serviceKeySecret' => 'local-service-secret',

    // Mock of Garmin's user id endpoint, served by the app container (docker/dev/mock).
    'url_user_id' => 'http://app/mock/garmin/user_id.php',
    // callbackURLs in the tests point at the Garmin mock
    'garmin_callback_origins' => array( 'http://app', 'https://apis.garmin.com', 'https://healthapi.garmin.com' ),
    'url_user_registration' => 'http://app/mock/garmin/user_registration.php',

    // Garmin OAuth 2.0, mocked (docker/dev/mock/garmin/oauth2.php). Login on, as after the conversion.
    'oauth2ClientId' => 'local-oauth2-client-id',
    'oauth2ClientSecret' => 'local-oauth2-client-secret',
    'garmin_login' => 'oauth2',
    'url_oauth2_token' => 'http://app/mock/garmin/oauth2.php?op=token',
    'url_oauth2_exchange' => 'http://app/mock/garmin/oauth2.php?op=exchange',
    'url_oauth2_user_id' => 'http://app/mock/garmin/oauth2.php?op=user_id',
    'url_oauth2_user_permissions' => 'http://app/mock/garmin/oauth2.php?op=permissions',
    'url_oauth2_user_registration' => 'http://app/mock/garmin/oauth2.php?op=registration',
    // Garmin activity backfill, mocked (docker/dev/mock/garmin/backfill.php); paced 2 s apart for the tests
    'url_oauth2_backfill_activities' => 'http://app/mock/garmin/backfill.php',
    'backfill_pace_seconds' => 2,
    // Health backfill, same mock: the type's name is appended
    'url_oauth2_backfill_health' => 'http://app/mock/garmin/backfill.php?type=',

    // Who may pair with the MCP service: the first user test.py full registers, to try it by hand, and the
    // users of the MCP tests (setup/test_mcp_db.php, setup/connectstats_test/test_mcp.py). Differs from CS_MCP_ALLOWED_USERS
    // in .env.sample on purpose: 990304 is only here and 990303 only there, to test each list alone
    'mcp_allowed_users' => array( 990207, 990301, 990302, 990304 ),
    // Who is offered the health switch: the users of setup/connectstats_test/test_health_app.py, and test_mcp.py's
    'health_allowed_users' => array( 990306, 990307, 990301 ),
    // Who may ask for the best efforts of their last 12 months: one of the two users of
    // setup/connectstats_test/test_efforts_app.py, and the first user test.py full registers, to try it by hand
    'efforts_history_allowed_users' => array( 990227, 990207 ),
    // Everybody may delete their account (setup/connectstats_test/test_account_deletion.py)
    'account_deletion_allowed_users' => 'all',
    'mcp_url' => 'http://localhost:8090/mcp',

    'tmp' => '/var/www/tmp',
    'log' => '/var/www/log',
    's3_cache_local' => '/var/www/tmp/s3_cache',

    // FIT files stored on local disk instead of S3.
    'save_to_s3_bucket' => 'localhost:/var/www/data/assets',

    // Workers are owned by the worker container, never spawned by web requests.
    'queue_autostart' => false,
    'queue_count' => 2,
    // short, so `test.py full` can check that a stuck task is stopped
    'queue_task_timeout' => 10,

    // No push notifications, weather queries or S3 writes.
    'sandbox' => true,

    'ignore_activities_months_threshold' => 12,
    'ignore_fitextract_hours_threshold' => 24*5,
);
?>
