<?php
/**
 * ARS → Gmail API (OAuth2) for ars.holidayhomes@gmail.com: send mail and save drafts, with attachments.
 * Plain curl, no Google library. Two private files live in storage/ (git-ignored, never served):
 *   storage/gmail_client.json   the OAuth client downloaded from Google Cloud (web application)
 *   storage/gmail/gmail_token.json   the refresh token, written once when someone clicks Allow (folder denied by .htaccess)
 * Scope: gmail.compose (drafts and send) and gmail.readonly (Sync from Gmail, Show thread). Every action is written to ars_renewal_log.
 */

const AGM_SCOPE = 'https://www.googleapis.com/auth/gmail.compose https://www.googleapis.com/auth/gmail.readonly';
const AGM_FROM = 'ars.holidayhomes@gmail.com';
/** Test emails can only ever go here. */
const AGM_TEST_TO = 'ars.holidayhomes@gmail.com';

function agm_storage(): string
{
    $dir = dirname(__DIR__, 3) . '/storage';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

/**
 * The Google OAuth client. On live: two lines in includes/config.php (kept out of git):
 *   define('ARS_GMAIL_CLIENT_ID', '...');   define('ARS_GMAIL_CLIENT_SECRET', '...');
 * Locally the downloaded storage/gmail_client.json is used when those lines are missing.
 */
function agm_client(): array
{
    if (defined('ARS_GMAIL_CLIENT_ID') && defined('ARS_GMAIL_CLIENT_SECRET') && ARS_GMAIL_CLIENT_ID !== '' && ARS_GMAIL_CLIENT_SECRET !== '') {
        return ['client_id' => ARS_GMAIL_CLIENT_ID, 'client_secret' => ARS_GMAIL_CLIENT_SECRET, 'redirect_uris' => []];
    }
    $file = agm_storage() . '/gmail_client.json';
    if (!is_file($file)) {
        throw new RuntimeException('Gmail is not set up: add ARS_GMAIL_CLIENT_ID and ARS_GMAIL_CLIENT_SECRET to includes/config.php.');
    }
    $j = json_decode((string)file_get_contents($file), true);
    $w = $j['web'] ?? null;
    if (!$w || empty($w['client_id']) || empty($w['client_secret'])) {
        throw new RuntimeException('storage/gmail_client.json is not a "Web application" OAuth client.');
    }
    return $w;
}

/** The address Google sends the person back to: gmail_callback.php next to this module, on whatever host is in use. */
function agm_redirect_uri(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/gmail_callback.php';
}

/**
 * The refresh token lives in storage/gmail/, which gets its own deny-all .htaccess: storage/ sits inside public_html
 * and has no deny rule, so a token there could be downloaded by URL.
 */
function agm_token_file(): string
{
    $dir = agm_storage() . '/gmail';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    if (!is_file($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    $file = $dir . '/gmail_token.json';
    $old = agm_storage() . '/gmail_token.json';
    if (!is_file($file) && is_file($old)) {
        rename($old, $file);
    }
    return $file;
}

function agm_token(): ?array
{
    $file = agm_token_file();
    return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: null) : null;
}

function agm_connected(): bool
{
    $t = agm_token();
    return !empty($t['refresh_token']);
}

function agm_save_token(array $t): void
{
    $file = agm_token_file();
    file_put_contents($file, json_encode($t), LOCK_EX);
    @chmod($file, 0600);
}

/** One HTTPS call. $body: array = form-encoded, string = raw JSON. Returns [status, decoded]. */
function agm_http(string $method, string $url, $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $out = curl_exec($ch);
    if ($out === false) {
        $err = curl_error($ch);
        throw new RuntimeException('Google did not answer: ' . $err);
    }
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string)$out, true) ?: []];
}

/** True when Google refused only because too many calls came in a short time (nothing was processed). */
function agm_is_rate_limited(int $st, array $r): bool
{
    if ($st === 429) {
        return true;
    }
    $msg = strtolower((string)($r['error']['message'] ?? ''));
    $reason = strtolower((string)($r['error']['errors'][0]['reason'] ?? ''));
    return $st === 403 && (strpos($msg, 'quota') !== false || strpos($msg, 'rate limit') !== false
        || in_array($reason, ['ratelimitexceeded', 'userratelimitexceeded', 'quotaexceeded'], true));
}

/** The message shown when Gmail refuses: plain words for the busy case, Google's own text otherwise. */
function agm_error_text(int $st, array $r): string
{
    if (agm_is_rate_limited($st, $r)) {
        return 'Gmail is busy right now (Google allows only so many requests a minute). Nothing was lost. Please wait a minute and try again.';
    }
    return 'Gmail said no (' . $st . '): ' . ($r['error']['message'] ?? 'unknown error');
}

/** Like agm_http, but when Google says "too many requests" waits a little and tries once more. */
function agm_http_retry(string $method, string $url, $body = null, array $headers = []): array
{
    [$st, $r] = agm_http($method, $url, $body, $headers);
    if (agm_is_rate_limited($st, $r)) {
        sleep(20);
        [$st, $r] = agm_http($method, $url, $body, $headers);
    }
    return [$st, $r];
}

function agm_auth_url(string $state): string
{
    $c = agm_client();
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $c['client_id'], 'redirect_uri' => agm_redirect_uri(), 'response_type' => 'code',
        'scope' => AGM_SCOPE, 'access_type' => 'offline', 'prompt' => 'consent',
        'login_hint' => AGM_FROM, 'state' => $state,
    ]);
}

/** After "Allow": swaps the code for tokens and keeps the refresh token. */
function agm_exchange_code(string $code): void
{
    $c = agm_client();
    [$st, $r] = agm_http('POST', 'https://oauth2.googleapis.com/token', [
        'code' => $code, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
        'redirect_uri' => agm_redirect_uri(), 'grant_type' => 'authorization_code',
    ]);
    if ($st !== 200 || empty($r['refresh_token'])) {
        throw new RuntimeException('Google refused the code: ' . ($r['error_description'] ?? $r['error'] ?? 'no refresh token returned'));
    }
    agm_save_token(['refresh_token' => $r['refresh_token'], 'access_token' => $r['access_token'] ?? '',
        'expires_at' => time() + (int)($r['expires_in'] ?? 0) - 60, 'scope' => (string)($r['scope'] ?? ''), 'saved_at' => date('c')]);
}

function agm_access_token(): string
{
    $t = agm_token();
    if (empty($t['refresh_token'])) {
        throw new RuntimeException('Gmail is not connected yet. Click "Connect Gmail" first.');
    }
    if (!empty($t['access_token']) && ($t['expires_at'] ?? 0) > time()) {
        return $t['access_token'];
    }
    $c = agm_client();
    [$st, $r] = agm_http('POST', 'https://oauth2.googleapis.com/token', [
        'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
        'refresh_token' => $t['refresh_token'], 'grant_type' => 'refresh_token',
    ]);
    if ($st !== 200 || empty($r['access_token'])) {
        throw new RuntimeException('Gmail login expired, connect Gmail again (' . ($r['error_description'] ?? $r['error'] ?? $st) . ').');
    }
    $t['access_token'] = $r['access_token'];
    $t['expires_at'] = time() + (int)($r['expires_in'] ?? 3600) - 60;
    agm_save_token($t);
    return $t['access_token'];
}

/**
 * The raw email (MIME) with attachments, built with PHPMailer without sending it.
 * $attachments: [['path' => ..., 'name' => ...]]
 */
function agm_build_mime(string $to, string $subject, string $html, array $attachments = []): string
{
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    $m = new \PHPMailer\PHPMailer\PHPMailer(true);
    $m->CharSet = 'UTF-8';
    $m->setFrom(AGM_FROM, 'ARS Holiday Homes');
    $m->addAddress($to);
    $m->Subject = $subject;
    $m->isHTML(true);
    $m->Body = $html;
    $m->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $html))));
    foreach ($attachments as $a) {
        $m->addAttachment($a['path'], $a['name'] ?? '');
    }
    $m->preSend();
    return $m->getSentMIMEMessage();
}

function agm_b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function agm_api(string $method, string $path, array $json): array
{
    [$st, $r] = agm_http_retry($method, 'https://gmail.googleapis.com/gmail/v1/users/me/' . $path, json_encode($json),
        ['Authorization: Bearer ' . agm_access_token(), 'Content-Type: application/json']);
    if ($st < 200 || $st >= 300) {
        throw new RuntimeException(agm_error_text($st, $r));
    }
    return $r;
}

/** Sends the email now. Returns the Gmail message id. */
function agm_send(string $to, string $subject, string $html, array $attachments = []): string
{
    $r = agm_api('POST', 'messages/send', ['raw' => agm_b64url(agm_build_mime($to, $subject, $html, $attachments))]);
    $GLOBALS['AGM_LAST_THREAD'] = (string)($r['threadId'] ?? '');
    return (string)($r['id'] ?? '');
}

/** Saves the email as a draft in the Gmail Drafts folder. Returns the draft id. */
function agm_draft(string $to, string $subject, string $html, array $attachments = []): string
{
    $r = agm_api('POST', 'drafts', ['message' => ['raw' => agm_b64url(agm_build_mime($to, $subject, $html, $attachments))]]);
    $GLOBALS['AGM_LAST_THREAD'] = (string)($r['message']['threadId'] ?? '');
    return (string)($r['id'] ?? '');
}

/** The send history: ars_renewal_log. */
function agm_ensure_tables(PDO $conn): void
{
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NULL,
        action VARCHAR(20) NOT NULL COMMENT 'test_send, test_draft, draft, send',
        to_email VARCHAR(190) NOT NULL,
        subject VARCHAR(255) NOT NULL,
        attachment_name VARCHAR(255) NULL,
        gmail_id VARCHAR(100) NULL,
        status VARCHAR(10) NOT NULL COMMENT 'ok or failed',
        error TEXT NULL,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company (company_id, created_at),
        KEY idx_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function agm_log(PDO $conn, int $companyId, ?int $bookingId, string $action, string $to, string $subject, ?string $attachment, ?string $gmailId, ?string $error, ?int $userId): void
{
    agm_ensure_tables($conn);
    $conn->prepare('INSERT INTO ars_renewal_log (company_id, booking_id, action, to_email, subject, attachment_name, gmail_id, status, error, created_by)
        VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$companyId, $bookingId, $action, $to, $subject, $attachment, $gmailId, $error === null ? 'ok' : 'failed', $error, $userId]);
}

/** Sends a draft that is already in Gmail (after staff looked at it). Returns the Gmail message id. */
function agm_send_draft(string $draftId): string
{
    $r = agm_api('POST', 'drafts/send', ['id' => $draftId]);
    return (string)($r['id'] ?? '');
}

/** True when the saved login was approved with the read-only permission too. */
function agm_can_read(): bool
{
    $t = agm_token();
    return !empty($t['refresh_token']) && str_contains((string)($t['scope'] ?? ''), 'gmail.readonly');
}

/** A GET on the Gmail API. */
function agm_get(string $path, array $query = []): array
{
    [$st, $r] = agm_http_retry('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/' . $path . ($query ? '?' . preg_replace('/%5B\d+%5D=/', '=', http_build_query($query)) : ''),
        null, ['Authorization: Bearer ' . agm_access_token()]);
    if ($st < 200 || $st >= 300) {
        throw new RuntimeException(agm_error_text($st, $r));
    }
    return $r;
}

/** The text of an email (plain parts, or html with tags removed) from a messages.get "full" payload. */
function agm_body_text(array $part): string
{
    $out = '';
    if (!empty($part['body']['data']) && in_array($part['mimeType'] ?? '', ['text/plain', 'text/html'], true)) {
        $t = base64_decode(strtr($part['body']['data'], '-_', '+/')) ?: '';
        $out .= ($part['mimeType'] === 'text/html') ? html_entity_decode(strip_tags($t)) : $t;
    }
    foreach ($part['parts'] ?? [] as $p) {
        $out .= ' ' . agm_body_text($p);
    }
    return $out;
}

function agm_header(array $msg, string $name): string
{
    foreach ($msg['payload']['headers'] ?? [] as $h) {
        if (strcasecmp($h['name'], $name) === 0) {
            return (string)$h['value'];
        }
    }
    return '';
}

/** The thread of the email sent or drafted last in this request. */
function agm_last_thread(): string
{
    return (string)($GLOBALS['AGM_LAST_THREAD'] ?? '');
}

/** A Gmail conversation as [['from','at','text'], ...], oldest first, with the quoted older mail cut off. */
function agm_thread_messages(string $threadId): array
{
    $th = agm_get('threads/' . rawurlencode($threadId), ['format' => 'full']);
    $out = [];
    foreach ($th['messages'] ?? [] as $m) {
        $text = str_replace("\r", '', agm_body_text($m['payload'] ?? []));
        $text = preg_split('/\n\s*On .{5,120}wrote:\s*\n/s', $text)[0];
        $text = preg_replace('/^>.*$/m', '', $text);
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text));
        $out[] = ['from' => agm_header($m, 'From'), 'at' => (int)round(((int)$m['internalDate']) / 1000), 'text' => mb_substr($text, 0, 2500)];
    }
    usort($out, static fn($a, $b) => $a['at'] <=> $b['at']);
    return $out;
}
