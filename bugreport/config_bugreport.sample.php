<?php   

$bug_config = array(
    'database' => '***',
    'db_host' => '***',

    'db_username' => '***',
    'db_password' => '***',

    'bug_data_directory' => 'bugs',

    // OPTIONAL email notification of new reports
    //'email_bug_to' => '***',
    // OPTIONAL send through the Resend HTTP API instead of PHP mail() (needed in Docker).
    // The email_from domain must be verified in Resend. Each falls back to the
    // environment: RESEND_API_KEY, RESEND_FROM, RESEND_REPLY_TO (Docker: the compose .env).
    //'resend_api_key' => '***',
    //'email_from' => 'ConnectStats <bugreport@connectstats.app>',
    //'email_reply_to' => '***',

    // OPTIONAL limits on uploads, which anyone can send (defaults shown). Past max_uploads_per_hour
    // for one address the upload is refused; past the others the report is taken without its file.
    //'max_uploads_per_hour' => 10,
    //'max_daily_mb' => 2048,      // files kept from the last 24 hours
    //'max_total_mb' => 20480,     // all files kept
    //'min_free_mb' => 5120,       // left free on the disk, which the database may share

);
?>
