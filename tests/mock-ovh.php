<?php
/**
 * Mock OVH API for the offline test harness: a router for `php -S`.
 *
 * Implements only the read-only endpoints the module uses, checks the
 * X-Ovh-Signature $1$ value against the fixture credentials, and records
 * every request (method, path, body length) as one JSON line in the file
 * named by MOCK_OVH_REQUEST_LOG.
 *
 * Environment:
 *   MOCK_OVH_REQUEST_LOG   request log file (required)
 *   MOCK_OVH_TIME_OFFSET   seconds the mock clock runs ahead of the host (default 0)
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
    )) . "\n", FILE_APPEND | LOCK_EX);
}

function mock_reply($status, $data)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

if ($method !== 'GET') {
    mock_reply(405, array('message' => 'Mock OVH API is read-only'));
}
if (strpos($path, '/1.0/') !== 0) {
    mock_reply(404, array('message' => 'Unknown API version'));
}
$route = substr($path, 4);

// Unauthenticated: the module reads it to correct clock drift.
if ($route === '/auth/time') {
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

$domains = fixture_domains();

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
        mock_reply(200, array(
            'domain' => $name,
            'expiration' => $domain['expiration'],
            'status' => $domain['status'],
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
        ));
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
