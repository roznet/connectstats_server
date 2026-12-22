<?php
/*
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
 */

/*
 * 
 */


include_once( dirname( __DIR__, 1 ) ) . '/api/sql_helper.php';
include( 'config_bugreport.php' );
include( 'bugreport.php' );

// Before any output, for the status code
$bugreport = new BugReport();
$bugreport->process();
if( $bugreport->refused ){
    http_response_code( $bugreport->refused == 'too_many' ? 429 : 503 );
}

?>
<!DOCTYPE html>
<html lang="en">
	<head>
		<meta charset="utf-8" />
		<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
		<meta name="color-scheme" content="light dark" />
		<title>ConnectStats Bug Report</title>
		<style>
		 :root {
			 --bg: #f2f2f7;
			 --card: #ffffff;
			 --text: #000000;
			 --secondary: #6c6c70;
			 --separator: rgba(60, 60, 67, 0.18);
			 --field: #f2f2f7;
			 --accent: #3583f3;
			 --accent-pressed: #2a6fd6;
			 --warning: #ff9500;
			 --success: #34c759;
		 }
		 @media (prefers-color-scheme: dark) {
			 :root {
				 --bg: #000000;
				 --card: #1c1c1e;
				 --text: #ffffff;
				 --secondary: #98989f;
				 --separator: rgba(84, 84, 88, 0.6);
				 --field: #2c2c2e;
				 --accent: #4a93f7;
				 --accent-pressed: #3583f3;
				 --warning: #ff9f0a;
				 --success: #30d158;
			 }
		 }
		 * { box-sizing: border-box; }
		 html { -webkit-text-size-adjust: 100%; }
		 body {
			 margin: 0;
			 padding: 16px max(16px, env(safe-area-inset-right)) 32px max(16px, env(safe-area-inset-left));
			 background: var(--bg);
			 color: var(--text);
			 font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
			 font-size: 17px;
			 line-height: 1.4;
		 }
		 .page { max-width: 560px; margin: 0 auto; }
		 h1 {
			 font-size: 28px;
			 font-weight: 700;
			 letter-spacing: 0.01em;
			 margin: 8px 4px 16px;
		 }
		 h2 { font-size: 20px; font-weight: 600; margin: 0 0 8px; }
		 h3 { font-size: 17px; font-weight: 600; margin: 0 0 6px; }
		 p { margin: 0 0 10px; }
		 p:last-child { margin-bottom: 0; }
		 a { color: var(--accent); text-decoration: none; }
		 a:active { opacity: 0.6; }
		 .card {
			 background: var(--card);
			 border-radius: 12px;
			 padding: 14px 16px;
			 margin-bottom: 20px;
		 }
		 .card.warning { border-left: 4px solid var(--warning); }
		 .card.success { border-left: 4px solid var(--success); }
		 .section-label {
			 display: block;
			 font-size: 13px;
			 text-transform: uppercase;
			 letter-spacing: 0.03em;
			 color: var(--secondary);
			 margin: 0 16px 6px;
		 }
		 .footnote {
			 font-size: 13px;
			 color: var(--secondary);
			 margin: -14px 16px 20px;
		 }
		 .remark, .notes { font-size: 15px; color: var(--secondary); }
		 .remark b { color: var(--text); }
		 textarea, input[type=email] {
			 display: block;
			 width: 100%;
			 margin: 0;
			 padding: 0;
			 border: 0;
			 background: transparent;
			 color: var(--text);
			 font: inherit;
			 outline: none;
			 -webkit-appearance: none;
			 appearance: none;
		 }
		 textarea { min-height: 140px; resize: vertical; }
		 ::placeholder { color: var(--secondary); opacity: 0.7; }
		 .field.card { padding: 12px 16px; }
		 .field.card:focus-within { box-shadow: 0 0 0 2px var(--accent); }
		 .buttonbox {
			 display: block;
			 width: 100%;
			 margin: 4px 0 0;
			 padding: 14px;
			 border: 0;
			 border-radius: 12px;
			 background: var(--accent);
			 color: #ffffff;
			 font: inherit;
			 font-weight: 600;
			 text-transform: capitalize;
			 cursor: pointer;
			 -webkit-appearance: none;
			 appearance: none;
		 }
		 .buttonbox:active { background: var(--accent-pressed); }
		 .buttonbox:disabled { opacity: 0.5; }
		 .description { white-space: pre-wrap; word-wrap: break-word; }
		 .status-note { font-size: 13px; color: var(--secondary); text-align: center; margin: 0 16px; }
		</style>
	</head>
	<body>
		<div class="page">
		<h1>Bug Report</h1>

		<?php
		//----------OUTPUT Bug description text---------------------------------------//
		function output_bug_description($bugreport){
		?>
		<span class="section-label">Your bug description</span>
		<div class="card"><p class="description"><?php print htmlspecialchars( stripcslashes($bugreport->row['description']) )?></p></div>
		<?php
		}

		//----------OUTPUT Main Message ConnectStats---------------------------------------//
		function output_connectstats_main(){
		?>
		<div class="card remark">
			<p>Please fill in the form below to report your issue.</p>
			<p>Please also check the <a href="https://ro-z.net/blog/connectstats/troubleshoot/">troubleshooting section</a> of the help.</p>
			<p>You can follow on the <a href="https://ro-z.net/blog">blog</a>, on twitter <a href="https://twitter.com/connectstats">@connectstats</a> or on <a href="https://www.facebook.com/Connectstats/">facebook</a> for updates on new issues.</p>
		</div>
		<?php
		}

		//----------OUTPUT Disabled Message ConnectStats---------------------------------------//
		function output_connectstats_disabled($bugreport){
		?>
		<div class="card warning">
			<h2>Attention</h2>
			<p><?php print( $bugreport->message ) ?></p>
			<p class="remark">Bug reporting was disabled on <?php print( $bugreport->message_date ) ?> and will be re-enabled when the situation is resolved.</p>
			<p class="remark">You can get updates on the <a href="https://ro-z.net/blog">blog</a>, follow on twitter <a href="https://twitter.com/ConnectStats">@connectstats</a> or on <a href="https://www.facebook.com/Connectstats/">facebook</a>.</p>
		</div>
		<?php
		}

		//----------OUTPUT Upload refused ---------------------------------------//
		function output_refused(){
		?>
		<div class="card warning">
			<h2>Please try again later</h2>
			<p>Reports can't be received right now, usually because too many were sent in a short time. Please send yours again in an hour.</p>
		</div>
		<?php
		}

		//----------OUTPUT File not kept ---------------------------------------//
		function output_file_refused(){
		?>
		<div class="card warning">
			<p>The log files could not be saved, but you can still describe the issue below.</p>
		</div>
		<?php
		}

		//----------OUTPUT Outdated Version ---------------------------------------//
		function output_outdated_version($bugreport){
		?>
		<div class="card warning">
			<h2>Please update ConnectStats</h2>
			<p>You are using an outdated version of ConnectStats (<?php print( htmlspecialchars( (string)$bugreport->row['version'] ) )?>).
			You need to update to a version more recent than <?php print( $bugreport->minimum_app_version ) ?>.</p>
			<?php
			if(  $bugreport->minimum_version_message ){
				printf( '<p>%s</p>', $bugreport->minimum_version_message );
			}
			if( isset( $bugreport->row['systemVersion'] ) && version_compare( $bugreport->row['systemVersion'], $bugreport->minimum_system_version ) == -1 ){
			?>
			<p>Your iOS version <?php print( htmlspecialchars( (string)$bugreport->row['systemVersion'] ) )?> is also too old for the latest version of ConnectStats.
			It requires at the minimum iOS <?php print( $bugreport->minimum_system_version )?>.</p>
			<?php
			}
			?>
			<p class="remark">You can find more information on the <a href="https://ro-z.net/blog">blog</a>.</p>
		</div>
		<?php
		}

		//----------OUTPUT Form---------------------------------------//
		// The app reads #commonid, and its test app looks for the submit input exactly as written
		function output_form($bugreport){
		?>
		<form id="form1" name="form1" method="post" action="?id=<?php print intval( $bugreport->new_id )?>&amp;t=<?php print htmlspecialchars( (string)$bugreport->update_token )?>" onsubmit="document.getElementById('submit_button').disabled = 1;">
			<label class="section-label" for="textarea">Description of the bug</label>
			<div class="card field">
				<textarea class="textbox" name="description" id="textarea" rows="6" placeholder="What happened, and what did you expect?"></textarea>
			</div>
			<label class="section-label" for="email">Email (optional)</label>
			<div class="card field">
				<input name="email" id="email" class="textbox" type="email" autocomplete="email" placeholder="you@example.com" />
			</div>
			<p class="footnote">Only needed if you would like a reply about this bug.</p>
			<input type="hidden" id="commonid" value="<?php print( intval( $bugreport->common_id ) )?>" />
			<input type="hidden" name="applicationName" id="applicationName" value="<?php print( htmlspecialchars( $bugreport->application ) )?>" />
			<input type="submit" class="buttonbox" value="submit" id="submit_button"/>
		</form>
		<?php
		}
		//---------- START OF HTML ---------------------------------------//

		if( $bugreport->updated ){
			print( '<div class="card success"><h2>Thank you!</h2>' );
			if( !$bugreport->has_valid_email() ){
				print( "<p class=\"remark\">You don't appear to have included an email so I won't be able to get back to you, even if I am able to help you.</p>" );
			}else{
				print( '<p class="remark">Your report was received.</p>' );
			}
			print( '</div>' );
			output_bug_description($bugreport);
			$bugreport->send_email_if_necesssary();
		}else{
			if( $bugreport->refused ){
				output_refused();
			}elseif( $bugreport->is_outdated_version() ){
				output_outdated_version($bugreport);
			}elseif($bugreport->disabled){
				output_connectstats_disabled($bugreport);
			}else{
				if( $bugreport->file_refused ){
					output_file_refused();
				}
				output_connectstats_main();
				output_form($bugreport);
			}
		}
		?>
		</div>
	</body>
</html>
