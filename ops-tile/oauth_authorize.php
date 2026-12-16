<?php
declare(strict_types=1);
/**
 * One-time Search Console OAuth authorization (run this ONCE, from your own computer,
 * never on the IONOS server). It obtains a refresh token for sc_oauth_refresh_token in
 * social_seo_config.php, without ever creating or downloading a service-account key file
 * (this project's Google Cloud org policy blocks that).
 *
 * Requires PHP CLI on your own computer (same php8.x that runs locally; on Windows/macOS
 * install PHP or use the one bundled with XAMPP/MAMP/Laravel Herd -- any PHP 8.x works).
 *
 * Usage:
 *   php oauth_authorize.php <client_id> <client_secret>
 *
 * client_id and client_secret come from Google Cloud Console > APIs & Services > Credentials
 * > your "Desktop app" OAuth client. Pass them as arguments here -- never paste them into
 * chat, and this script does not write them anywhere.
 *
 * What happens:
 *   1. This script starts a listener on 127.0.0.1 (a random free port) and prints a Google
 *      sign-in URL.
 *   2. Open that URL in your own browser and sign in with the Google account that is a
 *      verified user of the washmecarsalon.com Search Console property (the same account
 *      you added as a test user on the OAuth consent screen).
 *   3. After you approve, Google redirects your browser back to 127.0.0.1 and this script
 *      catches the authorization code, exchanges it for tokens, and prints the refresh token.
 *   4. Copy that refresh token into social_seo_config.php's sc_oauth_refresh_token value,
 *      on the server, yourself. Do not paste it into chat.
 *
 * The refresh token does not expire from mere time (only if revoked, unused for 6 months,
 * or the OAuth consent screen is later reconfigured), so this is normally a one-time step.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from a command line (php oauth_authorize.php ...), not a browser.\n");
    exit(1);
}

$clientId = $argv[1] ?? '';
$clientSecret = $argv[2] ?? '';
if ($clientId === '' || $clientSecret === '') {
    fwrite(STDERR, "Usage: php oauth_authorize.php <client_id> <client_secret>\n");
    exit(1);
}

// Find a free loopback port.
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($sock === false) {
    fwrite(STDERR, "Could not open a local port: $errstr ($errno)\n");
    exit(1);
}
$name = stream_socket_get_name($sock, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
$redirectUri = "http://127.0.0.1:$port/";

$scope = 'https://www.googleapis.com/auth/webmasters.readonly';
$authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'scope' => $scope,
    'access_type' => 'offline',   // request a refresh token
    'prompt' => 'consent',        // force one even if previously granted
]);

echo "\nOpen this URL in your own browser and sign in with the Search Console account:\n\n";
echo "$authUrl\n\n";
echo "Waiting for you to approve (listening on $redirectUri) ...\n";

// Accept exactly one connection.
stream_set_timeout($sock, 300); // 5 minutes to complete sign-in
$conn = @stream_socket_accept($sock, 300);
if ($conn === false) {
    fwrite(STDERR, "Timed out waiting for the browser redirect. Run the script again.\n");
    exit(1);
}

$request = '';
while (!feof($conn)) {
    $line = fgets($conn, 8192);
    if ($line === false || $line === "\r\n" || $line === "\n") { break; }
    $request .= $line;
}
$firstLine = strtok($request, "\r\n") ?: '';
$code = null;
if (preg_match('#^GET\s+/\?([^\s]*)\s#', $firstLine . ' ', $m) || preg_match('#^GET\s+/\?([^\s]*)#', $firstLine, $m)) {
    parse_str($m[1], $qs);
    $code = $qs['code'] ?? null;
    $err = $qs['error'] ?? null;
}

$html = isset($code)
    ? '<html><body style="font-family:sans-serif"><h2>Signed in.</h2><p>You can close this window and go back to the terminal.</p></body></html>'
    : '<html><body style="font-family:sans-serif"><h2>Something went wrong.</h2><p>Close this window and check the terminal.</p></body></html>';
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nContent-Length: " . strlen($html) . "\r\nConnection: close\r\n\r\n" . $html);
fclose($conn);
fclose($sock);

if (!isset($code)) {
    fwrite(STDERR, "No authorization code received" . (isset($err) ? " (error: $err)" : '') . ". Run the script again.\n");
    exit(1);
}

// Exchange the code for tokens.
$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'code' => $code,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
    ]),
    CURLOPT_TIMEOUT => 20,
]);
$body = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);

$tok = json_decode((string)$body, true);
if ($httpCode !== 200 || empty($tok['refresh_token'])) {
    fwrite(STDERR, "Token exchange failed (HTTP $httpCode): " . (string)$body . "\n");
    fwrite(STDERR, "\nIf there is no refresh_token in the response, Google may have already issued\n");
    fwrite(STDERR, "one for this account+app and is withholding a new one. Go to\n");
    fwrite(STDERR, "https://myaccount.google.com/connections, remove access for \"WMCS SEO Reader\",\n");
    fwrite(STDERR, "then run this script again.\n");
    exit(1);
}

echo "\nSuccess. Refresh token (copy this ONE line into social_seo_config.php's\n";
echo "sc_oauth_refresh_token value, on the server, then delete it from your terminal\n";
echo "history -- never paste it into chat):\n\n";
echo $tok['refresh_token'] . "\n\n";
echo "Also set sc_oauth_client_id and sc_oauth_client_secret in the same config file\n";
echo "to the values you passed to this script.\n";
