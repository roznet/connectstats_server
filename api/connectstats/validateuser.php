<?php 

include_once('../shared.php' );

$process = new GarminProcess();

if( isset( $_GET['token_id'] ) ){
    $token_id = intval($_GET['token_id']);

    $process->authenticate_header($token_id);

    $rv = $process->validate_user($token_id);
    // if we have user id, check if necessary to register notification
    if( isset( $rv['cs_user_id'] ) ){
        $process->notification_register($rv['cs_user_id'], $_GET);
    }

    if( $rv ){
        // Whether the app can offer Connect Claude (designs/api-endpoints.md)
        $rv += $process->mcp_for_app( $token_id );
        // Garmin health: off, on, or on without Garmin's permission. Absent: not offered
        $rv += $process->health_for_app( $rv['cs_user_id'] ?? 0 );
        // Deleting the account from the app. Absent: not offered
        $rv += $process->account_deletion_for_app( $rv );
    }

    print( json_encode( $rv ) );
}

?>
