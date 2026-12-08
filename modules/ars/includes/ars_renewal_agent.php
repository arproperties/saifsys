<?php
/**
 * ARS → Settings → Renewal agent: the line to Reem.
 *
 * saifsys only draws the screen. The renewal agent (its settings, its daily scan, reminders, weekly summary and the
 * history) lives in the Reem app, server/arsRenewals.js, reached through Reem's door for saifsys:
 * /api/from-saifsys/ars-renewals. Nothing is stored in the saifsys database and no rule is decided here.
 *
 * includes/config.php needs two lines of its own, kept apart from REEM_URL on purpose (a copy on a PC
 * may point REEM_URL at the live Reem; this screen changes settings, so it never falls back to it):
 *   define('ARS_REEM_URL', 'https://...');     the Reem app's address, no path
 *   define('ARS_REEM_DOOR_KEY', '...');        the same value as SAIFSYS_DOOR_KEY in that Reem's .env
 *
 * Reem is told who is at the screen by their HR employee code; Reem decides what they may do.
 */

const ARA_REEM_PATH = '/api/from-saifsys/ars-renewals';

/** Reem said no, or did not answer. The message is fit to show. */
class AraError extends RuntimeException
{
}

function ara_configured(): bool
{
    return defined('ARS_REEM_URL') && ARS_REEM_URL !== '' && defined('ARS_REEM_DOOR_KEY') && ARS_REEM_DOOR_KEY !== '';
}

/** The HR employee code of a saifsys login, or '' when it has no employee record. */
function ara_employee_code(PDO $conn, int $userId): string
{
    $stmt = $conn->prepare('SELECT e.employee_code FROM `user` u
        JOIN employees e ON e.id = u.employee_id OR e.user_id = u.id
        WHERE u.id = ? ORDER BY (e.id = u.employee_id) DESC LIMIT 1');
    $stmt->execute([$userId]);
    return trim((string)($stmt->fetchColumn() ?: ''));
}

/** One call to Reem's ARS renewals, as the person with this employee code. */
function ara_reem(string $code, string $method, string $path, ?array $json = null, int $timeout = 20): array
{
    if (!ara_configured()) {
        throw new AraError('The renewal agent is not connected to Reem yet: ARS_REEM_URL and ARS_REEM_DOOR_KEY are missing from config.php.');
    }
    // Reem knows the person by their HR employee code: without one, say so here rather than ask Reem with a blank.
    if (trim($code) === '') {
        throw new AraError('Your saifsys login has no employee record, so Reem cannot tell who you are. Ask HR to link your login to an employee.');
    }
    $headers =['X-Saifsys-Key: ' . ARS_REEM_DOOR_KEY, 'X-Saifsys-Employee: ' . $code, 'Accept: application/json'];
    $ch = curl_init(rtrim(ARS_REEM_URL, '/') . ARA_REEM_PATH . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    if ($body === false) {
        error_log('ars renewal agent: Reem did not answer: ' . curl_error($ch));
        throw new AraError('Reem did not answer. Try again in a moment.');
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode((string)$body, true);
    if ($status < 200 || $status >= 300) {
        $msg = is_array($data) && is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : "Reem answered with an error ($status).";
        throw new AraError($msg);
    }
    if (!is_array($data)) {
        throw new AraError('Reem\'s answer could not be read.');
    }
    return $data;
}

/** "05 Dec 2026 09:00" in Dubai time, from a Reem epoch. */
function ara_when($epoch): string
{
    if (!$epoch) {
        return '';
    }
    $d = new DateTime('@' . (int)$epoch);
    $d->setTimezone(new DateTimeZone('Asia/Dubai'));
    return $d->format('d M Y H:i');
}
