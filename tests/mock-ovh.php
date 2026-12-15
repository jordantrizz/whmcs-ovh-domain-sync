<?php
/**
 * Mock OVH API for the offline test harness: a router for `php -S`.
 *
 * Implements the read-only endpoints the module uses plus exactly one write
 * route, PUT /1.0/domain/{domain}/serviceInfos. Every other verb and every
 * other write path is refused. It checks the X-Ovh-Signature $1$ value
 * against the fixture credentials and records every request (method, path,
 * body length, body) as one JSON line in the file named by
 * MOCK_OVH_REQUEST_LOG.
 *
 * Environment:
 *   MOCK_OVH_REQUEST_LOG   request log file (required)
 *   MOCK_OVH_TIME_OFFSET   seconds the mock clock runs ahead of the host (default 0)
 *   MOCK_OVH_STATE_FILE    JSON state file for writes (optional; defaults to fixtures)
 *
 * All names are fixtures: reserved .example domains and placeholder keys.
 */

require __DIR__ . '/fixtures.php';

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
$path = parse_url($uri, PHP_URL_PATH);
$body = file_get_contents('php://input');
$now = time() + (int) getenv('MOCK_OVH_TIME_OFFSET');

$logFile = getenv('MOCK_OVH_REQUEST_LOG');
if ($logFile) {
    file_put_contents($logFile, json_encode(array(
        'method' => $method,
        'path' => $path,
        'bodyLength' => strlen((string) $body),
        'body' => (string) $body,
    )) . "\n", FILE_APPEND | LOCK_EX);
}

function mock_reply($status, $data)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function mock_state_file()
{
    $file = getenv('MOCK_OVH_STATE_FILE');
    return $file ? $file : '';
}

function mock_domains()
{
    $file = mock_state_file();
    if ($file !== '' && is_file($file)) {
        $decoded = json_decode((string) file_get_contents($file), true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return fixture_domains();
}

function mock_save_domains($domains)
{
    $file = mock_state_file();
    if ($file !== '') {
        file_put_contents($file, json_encode($domains), LOCK_EX);
    }
}

function mock_service_infos($name, $domain)
{
    return array(
        'domain' => $name,
        'expiration' => $domain['expiration'],
        'status' => $domain['status'],
        'renewalType' => isset($domain['renewalType']) ? $domain['renewalType'] : 'manual',
        'possibleRenewPeriod' => isset($domain['possibleRenewPeriod']) ? $domain['possibleRenewPeriod'] : array(12),
        'renew' => $domain['renew'],
    );
}

if ($method !== 'GET' && $method !== 'PUT') {
    mock_reply(405, array('message' => 'Mock OVH API only accepts GET and the single serviceInfos PUT route'));
}
if (strpos($path, '/1.0/') !== 0) {
    mock_reply(404, array('message' => 'Unknown API version'));
}
$route = substr($path, 4);

// Unauthenticated: the module reads it to correct clock drift.
if ($route === '/auth/time') {
    if ($method !== 'GET') {
        mock_reply(405, array('message' => 'Mock OVH API only serves /auth/time as GET'));
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo $now;
    exit;
}

$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$application = isset($headers['x-ovh-application']) ? $headers['x-ovh-application'] : '';
$consumer = isset($headers['x-ovh-consumer']) ? $headers['x-ovh-consumer'] : '';
$timestamp = isset($headers['x-ovh-timestamp']) ? $headers['x-ovh-timestamp'] : '';
$signature = isset($headers['x-ovh-signature']) ? $headers['x-ovh-signature'] : '';

if ($application !== FIXTURE_APP_KEY) {
    mock_reply(403, array('errorCode' => 'INVALID_KEY', 'message' => 'Invalid application key'));
}
if ($consumer !== FIXTURE_CONSUMER) {
    mock_reply(403, array('errorCode' => 'INVALID_CREDENTIAL', 'message' => 'This credential does not exist'));
}
if (!ctype_digit((string) $timestamp) || abs((int) $timestamp - $now) > 30) {
    mock_reply(400, array('errorCode' => 'QUERY_TIME_OUT', 'message' => 'Query out of time'));
}

$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$url = 'http://' . $host . $uri;
$expected = '$1$' . sha1(FIXTURE_APP_SECRET . '+' . FIXTURE_CONSUMER . '+' . $method . '+' . $url . '+' . $body . '+' . $timestamp);
if (!hash_equals($expected, (string) $signature)) {
    mock_reply(400, array('errorCode' => 'INVALID_SIGNATURE', 'message' => 'Invalid signature'));
}

if ($method === 'PUT') {
    if (!preg_match('#^/domain/([^/]+)/serviceInfos$#', $route, $m)) {
        mock_reply(405, array('message' => 'Mock OVH API only permits the serviceInfos write route'));
    }
    $name = rawurldecode($m[1]);
    $domains = mock_domains();
    if (!isset($domains[$name])) {
        mock_reply(404, array('message' => 'The requested object (domain = ' . $name . ') does not exist'));
    }
    if (!empty($domains[$name]['nonEditableRenew'])) {
        mock_reply(400, array('message' => 'The renew block is not editable for this domain'));
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded) || array_keys($decoded) !== array('renew') || !is_array($decoded['renew'])) {
        mock_reply(400, array('message' => 'The serviceInfos write must contain only renew'));
    }
    $renew = $decoded['renew'];
    $keys = array('automatic', 'manualPayment', 'forced', 'period', 'deleteAtExpiration');
    if (array_keys($renew) !== $keys) {
        mock_reply(400, array('message' => 'The renew block must contain automatic, manualPayment, forced, period and deleteAtExpiration'));
    }
    if (!is_bool($renew['automatic']) || !is_bool($renew['manualPayment']) || !is_bool($renew['forced']) || !is_bool($renew['deleteAtExpiration'])) {
        mock_reply(400, array('message' => 'Renew flags must be booleans'));
    }
    if (!is_int($renew['period']) || $renew['period'] <= 0) {
        mock_reply(400, array('message' => 'Renew period must be a positive integer'));
    }
    if ($renew['deleteAtExpiration'] !== false) {
        mock_reply(400, array('message' => 'Refusing deleteAtExpiration:true'));
    }
    $domains[$name]['renew'] = $renew;
    mock_save_domains($domains);
    mock_reply(200, mock_service_infos($name, $domains[$name]));
}

$domains = mock_domains();

if ($route === '/domain') {
    mock_reply(200, array_keys($domains));
}

if (preg_match('#^/domain/([^/]+)(/serviceInfos|/nameServer(?:/(\d+))?)?$#', $route, $m)) {
    $name = rawurldecode($m[1]);
    if (!isset($domains[$name])) {
        mock_reply(404, array('message' => 'The requested object (domain = ' . $name . ') does not exist'));
    }
    $domain = $domains[$name];
    $sub = isset($m[2]) ? $m[2] : '';

    if ($sub === '') {
        mock_reply(200, array('domain' => $name, 'expirationDate' => $domain['expiration'], 'state' => 'ok', 'nameServerType' => 'external'));
    }
    if ($sub === '/serviceInfos') {
        mock_reply(200, mock_service_infos($name, $domain));
    }
    if ($sub === '/nameServer') {
        mock_reply(200, array_keys($domain['nameservers']));
    }
    $id = (int) $m[3];
    if (!isset($domain['nameservers'][$id])) {
        mock_reply(404, array('message' => 'The requested object (id = ' . $id . ') does not exist'));
    }
    mock_reply(200, array('id' => $id, 'host' => $domain['nameservers'][$id]));
}

mock_reply(404, array('message' => 'Not implemented by the mock'));
