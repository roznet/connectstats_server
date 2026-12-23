<?php

include_once( dirname( __DIR__, 1 ) ) . '/api/sql_helper.php';

include_once( __DIR__ . '/review.php' );

class BugReport
{
    function __construct()
    {
        include('config_bugreport.php');

        $this->sql = new sql_helper($bug_config);
        $this->bug_data_directory = $bug_config['bug_data_directory'];
        if (isset($bug_config['email_bug_to'])) {
            $this->email_bug_to = $bug_config['email_bug_to'];
        } else {
            $this->email_bug_to = NULL;
        }
        // Optional: send through the Resend HTTP API (no local MTA needed, e.g. in Docker).
        // Config keys win, then the environment (RESEND_* in the compose .env).
        // Without a key, PHP mail() is used as before.
        $this->resend_api_key = $bug_config['resend_api_key'] ?? (getenv('RESEND_API_KEY') ?: NULL);
        $this->email_from = $bug_config['email_from'] ?? (getenv('RESEND_FROM') ?: 'ConnectStats <bugreport@connectstats.app>');
        // Used when the reporter left no email address.
        $this->default_reply_to = $bug_config['email_reply_to'] ?? (getenv('RESEND_REPLY_TO') ?: NULL);

        // Debug output (queries, request values) is for the command line only, never the web page
        $this->debug = false;
        if ($this->debug) {
            $this->sql->verbose = true;
            print('<pre>DEBUG START' . PHP_EOL);
        }

        if (!$this->sql->table_exists('gc_app_status')) {
            $this->sql->create_or_alter('gc_app_status', array(
                'status_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
                'state' => "ENUM( 'ok', 'disabled', 'message' )",
                'message' => 'TEXT',
            ));
            $this->sql->create_or_alter('gc_minimum_version', array(
                'version_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
                'app_minimum_version' => 'VARCHAR(32)',
                'system_minimum_version' => 'VARCHAR(32)',
                'message' => 'TEXT',
            ));
        }
        $row = $this->sql->query_first_row('SELECT * FROM gc_minimum_version ORDER BY version_id DESC LIMIT 1');

        if( isset( $row['app_minimum_version'] ) ){
            $this->minimum_app_version = $row['app_minimum_version'];
            $this->minimum_system_version = $row['system_minimum_version'];
            $this->minimum_version_message = $row['message'];
        }else{
            $this->minimum_app_version = '1.0';
            $this->minimum_system_version = '1.0';
            $this->minimum_version_message = NULL;
        }
        $row = $this->sql->query_first_row('SELECT * FROM gc_app_status ORDER BY status_id DESC LIMIT 1');

        if( isset( $row['state'] ) ){
            $this->disabled = ($row['state'] == 'disabled');
            $this->message  = $row['message'];
            $this->state    = $row['state'];
            $this->message_date = $row['ts'];
        }else{
            $this->disabled = false;
            $this->message = NULL;
            $this->state = 'ok';
        }
        $this->new_id = NULL;
        $this->common_id = -1;
        // Used in the email subject: letters and spaces only
        $this->application = preg_replace('/[^A-Za-z ]/', '', (string)$this->get_or_post('applicationName', 'ConnectStats')) ?: 'ConnectStats';
        $this->update_token = NULL;

        $this->error = NULL;
        // Why the upload wasn't taken at all, or why its file wasn't kept: said on the page
        $this->refused = NULL;
        $this->file_refused = NULL;

        // Anyone can upload, and the files share a disk with the database
        $this->max_uploads_per_hour = intval($bug_config['max_uploads_per_hour'] ?? 10);
        $this->max_daily_mb = intval($bug_config['max_daily_mb'] ?? 2048);
        $this->max_total_mb = intval($bug_config['max_total_mb'] ?? 20480);
        $this->min_free_mb = intval($bug_config['min_free_mb'] ?? 5120);

        $this->fields = array(
            'id' => 'INT',
            'filename' => 'VARCHAR(256)',
            'platformString' => 'VARCHAR(256)',
            'applicationName' => 'VARCHAR(256)',
            'systemName' => 'VARCHAR(256)',
            'systemVersion' => 'VARCHAR(256)',
            'description' => 'TEXT',
            'version' => 'VARCHAR(256)',
            'email' => 'VARCHAR(256)',
            'commonid' => 'VARCHAR(256)',
            'filesize' => 'INT',
            'updatetime' => 'DATETIME'
        );

        if (!$this->sql->table_exists('gc_bugreports')) {
            $this->sql->create_or_alter('gc_bugreports', $this->fields, true);
            $this->sql->ensure_field('gc_bugreports', 'replied', 'DATETIME');
        }
        $this->updated = false;

        if ($this->debug) {
            $this->sql->verbose = true;
            print('DEBUG END</pre>' . PHP_EOL);
        }
    }

    function process()
    {
        if ($this->debug) {
            $this->build_debug_row();
        }

        if (isset($_FILES['file'])) {
            // this is the first stage when bug report is send with the bug report files
            $this->save_bugreport();
        } else if (isset($_GET['id'])) {
            // This is the second stage, when the form is submitted with the existing id and text information
            $this->update_bugreport();
        }
    }

    function status(){
        $this->row = array();
        foreach ($this->fields as $field => $type) {
            if (isset($_GET[$field])) {
                if( $this->debug ){
                    printf('DEBUG extracting $row[%s] = %s' . PHP_EOL, $field, $_GET[$field]);
                }
                $this->row[$field] = $_GET[$field];
            }
        }

        if( $this->is_outdated_version() ){
            return [ 'status' => 0, 'message' => $this->minimum_version_message, 'app_minimum_version' => $this->minimum_app_version, 'system_minimum_version' => $this->minimum_system_version ];
        }elseif( $this->disabled ){
            return [ 'status' => 0, 'message' => $this->message, 'date' => $this->message_date ];
        }else{
            return [ 'status' => 1 ];
        }
    }
    
    function get_or_post($key, $default = NULL)
    {
        if (isset($_POST[$key])) {
            return ($_POST[$key]);
        } else if (isset($_GET[$key])) {
            return ($_GET[$key]);
        }
        return $default;
    }


    function update_bugreport()
    {
        // Display control
        if (isset($_GET['id'])) {
            $this->new_id = intval($_GET['id']);
            // Only the uploader got the report's token (in the form's action URL)
            $current = $this->sql->query_first_row(sprintf('SELECT update_token FROM gc_bugreports WHERE id = %d', $this->new_id));
            $given = $_GET['t'] ?? '';
            if (empty($current['update_token']) || !is_string($given) || !hash_equals($current['update_token'], $given)) {
                $this->new_id = NULL;
                return;
            }
            $this->update_token = $given;
            if (isset($_POST['description']) && $_POST['description']) {

                $this->row = array('description' =>  $_POST['description'], 'id' => $this->new_id);
                if (isset($_POST['email']) && $_POST['email']) {
                    $this->row['email'] = $_POST['email'];
                }
                $this->sql->insert_or_update('gc_bugreports', $this->row, array('id'));
                $this->updated = true;
            }
        }
    }


    function is_outdated_version()
    {
        return (isset($this->row['version']) && version_compare($this->row['version'], $this->minimum_app_version) == -1);
    }


    function saved_file_name( $name ){
       $file_dir = strftime("%Y/%m", $this->update_time);
       return sprintf( '%s/%s', $file_dir, $name );
    }

    function saved_file_full_path( $name ){
        // Names are built here (YYYY/MM/bugreport_..._N.zip) or read back from the table: never
        // let one leave the bug data directory
        if (!preg_match('#^[0-9]{4}/[0-9]{2}/[A-Za-z0-9_.-]+$#', (string)$name)) {
            return '';
        }
        $full_file_path = sprintf('%s/%s', $this->bug_data_directory, $name);
        $upload_dir = dirname( $full_file_path );
        if (!is_dir($upload_dir)) {
            if (!mkdir($upload_dir, 0777, true)) {
                die( 'Internal misconfiguration, cannot save file' );
            }
        }
        return $full_file_path;
    }
    
    /** Who uploads, for the limit: a keyed hash, so that no address is stored. An IPv6 caller is its /64 */
    function sender()
    {
        $address = (string)@inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
        if (strlen($address) == 16) {
            $address = substr($address, 0, 8);
        }
        return hash_hmac('sha256', $address, 'bugreport' . $this->sql->db_password);
    }

    /** Counts this upload. False when its sender had enough of them in the last hour */
    function within_upload_limit()
    {
        if (!$this->sql->table_exists('gc_bug_uploads')) {
            $this->sql->create_or_alter('gc_bug_uploads', array(
                'upload_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
                'sender' => 'CHAR(64)',
            ));
        }
        $this->sql->execute_query('DELETE FROM gc_bug_uploads WHERE ts < NOW() - INTERVAL 1 HOUR');
        $sender = $this->sender();
        $row = $this->sql->query_first_row(sprintf("SELECT COUNT(*) AS n FROM gc_bug_uploads WHERE sender = '%s'", $sender));
        if (intval($row['n'] ?? 0) >= $this->max_uploads_per_hour) {
            return false;
        }
        $this->sql->execute_query(sprintf("INSERT INTO gc_bug_uploads (sender) VALUES ('%s')", $sender));
        return true;
    }

    /** Why this file can't be kept, NULL when it can. The report itself is taken either way */
    function why_not_keep($path, $size)
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return 'not a zip file';
        }
        $zip->close();

        $mb = 1024 * 1024;
        $since = $this->sql->value_to_sqldatetime($this->update_time - 24 * 3600);
        $used = $this->sql->query_first_row(sprintf("SELECT SUM(filesize) AS total, SUM(IF(updatetime > '%s', filesize, 0)) AS daily FROM gc_bugreports WHERE filesize IS NOT NULL", $since));
        if (!$used) {
            return 'space used unknown';
        }
        if ($used['daily'] + $size > $this->max_daily_mb * $mb) {
            return 'too many files in 24 hours';
        }
        if ($used['total'] + $size > $this->max_total_mb * $mb) {
            return 'space for bug reports is full';
        }
        $free = disk_free_space($this->bug_data_directory);
        if ($free === false || $free - $size < $this->min_free_mb * $mb) {
            return 'disk almost full';
        }
        return NULL;
    }

    function save_bugreport()
    {
        // One upload at a time: the id is the highest plus one, and the limits are counted
        $lock = $this->sql->query_first_row("SELECT GET_LOCK('bugreport_upload', 20) AS ok");
        if (intval($lock['ok'] ?? 0) != 1) {
            $this->refused = 'busy';
            return;
        }
        try {
            if ($this->within_upload_limit()) {
                $this->save_upload();
            } else {
                error_log('bugreport: upload refused, too many from one address');
                $this->refused = 'too_many';
            }
        } finally {
            $this->sql->query_first_row("SELECT RELEASE_LOCK('bugreport_upload')");
        }
    }

    private function save_upload()
    {
        if (is_dir($this->bug_data_directory) && isset($_FILES['file'])) {
            
            $this->sql->ensure_field('gc_bugreports', 'version', 'VARCHAR(256)');
            $this->sql->ensure_field('gc_bugreports', 'commonid', 'VARCHAR(256)');
            $this->sql->ensure_field('gc_bugreports', 'applicationName', 'VARCHAR(256)');
            $this->sql->ensure_field('gc_bugreports', 'filesize', 'INT');
            $this->sql->ensure_field('gc_bugreports', 'update_token', 'VARCHAR(64)');
            // The column list was read before: without this a column just added is left out of the row
            $this->sql->init_tableInfo(true);

            $this->update_time = time();
            
            $file = $_FILES['file'];
            $error = $file['error'];
            $this->new_id = $this->sql->max_value('gc_bugreports', 'id') + 1;
            $kept = false;

            if ($error == UPLOAD_ERR_OK) {
                $this->file_refused = $this->why_not_keep($file['tmp_name'], intval($file['size']));
            }
            if ($this->file_refused) {
                error_log(sprintf('bugreport: file of report %d not kept: %s', $this->new_id, $this->file_refused));
                $saved_file_name = sprintf('ERROR: not kept, %s', $this->file_refused);
            } else if ($error == UPLOAD_ERR_OK) {
                $tmp_name = $file["tmp_name"];
                $saved_file_name = $this->saved_file_name( sprintf("bugreport_%s_%d.zip", strftime("%Y%m%d", $this->update_time), $this->new_id) );
                $v = move_uploaded_file($tmp_name, $this->saved_file_full_path( $saved_file_name ));
                $kept = $v;
                if (!$v) {
                    $saved_file_name = sprintf('ERROR: Failed to save %s to %s', $tmp_name, $saved_file_name);
                }
            } else {
                $saved_file_name = sprintf('ERROR: Failed to upload (error=%s)', $error);
            }

            $this->update_token = bin2hex(random_bytes(16));
            $row = array('id' => $this->new_id, 'update_token' => $this->update_token);
            // Only what the app describes comes from the request: id, filename, filesize and
            // updatetime are the server's. The description and email come with the form: clean.php
            // deletes the files of reports without them, so an upload alone must not set them
            foreach (array('platformString', 'applicationName', 'systemName', 'systemVersion', 'version', 'commonid') as $field) {
                if (isset($_POST[$field]) && is_string($_POST[$field])) {
                    $row[$field] = substr($_POST[$field], 0, 256);
                }
            }
            if (isset($row['commonid'])) {
                $row['commonid'] = intval($row['commonid']);
            }
            if (!isset($row['applicationName'])) {
                $row['applicationName'] = 'ConnectStats';
            }
            if ($saved_file_name) {
                $row['filename'] = $saved_file_name;
            }
            if ($kept) {
                $row['filesize'] = intval($file['size']);
            }
            $row['updatetime'] = $this->sql->value_to_sqldatetime($this->update_time);
            if (!isset($row['commonid']) || $row['commonid'] <= 0) {
                $this->common_id = $this->new_id;
                $row['commonid'] = $this->common_id;
            } else {
                $this->common_id = $row['commonid'];
            }
            $this->sql->insert_or_update('gc_bugreports', $row);
            $this->row = $row;
        }
    }

    function has_valid_email()
    {
        return (isset($this->row['email']) && strpos($this->row['email'], '@') !== false);
    }

    /**
     * Send a plain-text email. Uses the Resend HTTP API when 'resend_api_key' is
     * configured (the 'email_from' domain must be verified in Resend), otherwise mail().
     * Returns true on success.
     */
    function send_email($to, $subject, $msg, $reply_to = NULL)
    {
        // The reporter's address is typed by hand: an invalid one must not lose the notification
        // (Resend rejects the whole email, 422). It is still in the message body.
        if ($reply_to && !filter_var($reply_to, FILTER_VALIDATE_EMAIL)) {
            $reply_to = NULL;
        }
        $reply_to = $reply_to ?: ($this->default_reply_to ?? NULL);
        if ($this->resend_api_key) {
            $payload = array(
                'from' => $this->email_from,
                'to' => array_map('trim', explode(',', $to)),
                'subject' => $subject,
                'text' => $msg,
            );
            if ($reply_to) {
                $payload['reply_to'] = $reply_to;
            }
            $ch = curl_init('https://api.resend.com/emails');
            curl_setopt_array($ch, array(
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => array(
                    'Authorization: Bearer ' . $this->resend_api_key,
                    'Content-Type: application/json',
                ),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
            ));
            $response = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($status < 200 || $status >= 300) {
                error_log(sprintf('bugreport: Resend failed (HTTP %d): %s', $status, $response === false ? curl_error($ch) : $response));
                return false;
            }
            return true;
        }

        $headers = 'From: ' . $this->email_from . "\r\n";
        if ($reply_to) {
            $headers .= 'Reply-To: ' . $reply_to . "\r\n";
        }
        return mail($to, $subject, $msg, $headers);
    }

    /**
     * Admin link to one report, for the notification email: same host and directory as this
     * request, a single slash after the host (a '//' path makes Safari ask for the Basic auth
     * password again on every page), and without the reporter's update token.
     */
    function list_url($id)
    {
        $dir = rtrim(dirname(strtok($_SERVER['REQUEST_URI'] ?? '/', '?')), '/');
        return sprintf('https://%s%s/list?id=%d', $_SERVER['HTTP_HOST'], $dir, intval($id));
    }

    /** True once per report: the form can be sent again and again, the email can't */
    function claim_notification()
    {
        $this->sql->ensure_field('gc_bugreports', 'notified', 'DATETIME');
        return $this->sql->execute_query(sprintf('UPDATE gc_bugreports SET notified = NOW() WHERE id = %d AND notified IS NULL', $this->new_id))
            && $this->sql->connection->affected_rows > 0;
    }

    function send_email_if_necesssary()
    {
        // Report/email control
        if ($this->updated && $this->claim_notification()) {
            try {
                $row = $this->sql->query_first_row(sprintf("SELECT * FROM gc_bugreports WHERE id = %d", intval($this->new_id)));
                $this->update_time =  strtotime( $row['updatetime'] );
                $msg = sprintf(
                    "Description: %s\nEmail: %s\nVersion: %s\nPlatform: %s\n",
                    ReportReview::visible($row['description']),
                    ReportReview::visible_line($row['email']),
                    ReportReview::visible_line($row['version']),
                    ReportReview::visible_line(implode(' ', array($row['systemName'], $row['systemVersion'], $row['platformString'])))
                );

                if (isset($row['filename'])) {
                    $saved_file_path = $this->saved_file_full_path( $row['filename'] );
                    if( is_readable( $saved_file_path ) ){
                        $z = new ZipArchive();

                        if ($z->open($saved_file_path)) {
                            if ($z->numFiles > 1) {
                                for ($i = 0; $i < $z->numFiles; $i++) {
                                    $info = $z->statIndex($i);
                                    $fn = ReportReview::visible_line($info['name']);
                                    $sz = $info['size'];
                                    if( $sz > 1048576 ){
                                        $sz = number_format( $sz/1048576,2). ' MB';
                                    }else{
                                        $sz = number_format( $sz/1024, 2 ). ' KB';
                                    }
                                    $msg .= sprintf("File: %s ($sz)" . PHP_EOL, $fn, $sz);
                                }
                            }
                        }
                    } else {
                        $msg .= sprintf("File: %s" . PHP_EOL, $row['filename']);
                    }
                } else {
                    $msg .= 'File: none' . PHP_EOL;
                }
                $subject = $this->application . " BugReport";
                $reply_to = NULL;
                if (strpos($row['email'] ?? '', '@') === false) {
                    $subject = "$this->application Anonymous BugReport";
                } else {
                    $reply_to = $row['email'];
                }
                $msg .= sprintf('Bug report: %s', $this->list_url($this->new_id));
                if ($this->email_bug_to) {
                    if (!$this->send_email($this->email_bug_to, $subject, $msg, $reply_to)) {
                        // Not sent: sending the form again may
                        $this->sql->execute_query(sprintf('UPDATE gc_bugreports SET notified = NULL WHERE id = %d', $this->new_id));
                        print('<div class="card warning"><p>Failed to email! Please go to the <a href="https://ro-z.net">web site</a> or twitter <a href="https://twitter.com/connectstats">@connectstats</a> to report.</p></div>' . PHP_EOL);
                    } else {
                        print('<p class="status-note">Email sent!</p>');
                    }
                }
            } catch (Exception $e) {
                print ' ';
            }
        }
    }

    function build_debug_row()
    {
        if ($this->debug) {
            $this->row = array();
            foreach ($this->fields as $field => $type) {
                if (isset($_GET[$field])) {
                    printf( 'DEBUG extracting $row[%s] = %s'.PHP_EOL, $field, $_GET[$field] );
                    $this->row[$field] = $_GET[$field];
                }
            }
        }
    }
}

?>
