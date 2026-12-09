<?php
/**
 * OVH Sync: a read-only WHMCS registrar module for OVHcloud domains.
 *
 * Reads expiry dates, status and nameservers from the OVH API so WHMCS
 * Domain Sync keeps them current. It never registers, renews, transfers or
 * changes anything at OVH.
 *
 * Keep this file PHP 7.4 compatible: WHMCS 8.x still runs on PHP 7.4.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Module metadata WHMCS reads to list the registrar.
 *
 * @return array
 */
function ovhsync_MetaData()
{
    return array(
        'DisplayName' => 'OVH Sync (read-only)',
        'APIVersion' => '1.1',
    );
}

/**
 * Settings screen. D4: one OVH account per install, ovh-ca by default.
 *
 * @return array
 */
function ovhsync_getConfigArray()
{
    return array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'OVH Sync (read-only)',
        ),
        'Description' => array(
            'Type' => 'System',
            'Value' => 'Reads expiry dates, status and nameservers from the OVH API. '
                . 'Read-only: renewals, transfers and changes stay manual at OVH.',
        ),
        'Endpoint' => array(
            'FriendlyName' => 'Endpoint',
            'Type' => 'dropdown',
            'Options' => array(
                'ovh-ca' => 'OVHcloud Canada (ovh-ca)',
                'ovh-eu' => 'OVHcloud Europe (ovh-eu)',
                'ovh-us' => 'OVHcloud US (ovh-us)',
            ),
            'Default' => 'ovh-ca',
            'Description' => 'The OVH API region of the account that holds the domains',
        ),
        'ApplicationKey' => array(
            'FriendlyName' => 'Application Key',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'From the OVH API application',
        ),
        'ApplicationSecret' => array(
            'FriendlyName' => 'Application Secret',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'From the OVH API application',
        ),
        'ConsumerKey' => array(
            'FriendlyName' => 'Consumer Key',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'Read-only rights: GET /domain and GET /domain/*',
        ),
        'DebugLogging' => array(
            'FriendlyName' => 'Debug logging',
            'Type' => 'yesno',
            'Description' => 'Add full OVH responses to the module log (secrets stay redacted)',
        ),
    );
}

/**
 * Test Connection on the settings page: a signed GET /domain.
 *
 * @param array $params
 * @return array
 */
function ovhsync_TestConnection($params)
{
    $result = ovhsync_ApiGet($params, '/domain', 'TestConnection');
    if ($result['ok']) {
        return array('success' => true);
    }

    $errorMsg = 'OVH API test failed: ' . $result['error'];

    return array(
        'success' => false,
        'error' => ovhsync_Redact($params, $errorMsg),
    );
}

/**
 * Domain Sync: expiry date and status from GET /domain/{domain}/serviceInfos.
 *
 * ok maps to active, expired to expired; any other status returns the expiry
 * date only and is logged. A 404 returns an error for a person to check
 * (typo, wrong account, API problem) and never marks the domain as gone.
 *
 * @param array $params
 * @return array
 */
function ovhsync_Sync($params)
{
    $domain = ovhsync_Domain($params);
    if ($domain === '') {
        return array('error' => 'No domain name in the WHMCS parameters');
    }

    $result = ovhsync_ApiGet($params, '/domain/' . rawurlencode($domain) . '/serviceInfos', 'Sync');
    if (!$result['ok']) {
        if ($result['code'] === 404) {
            return array('error' => 'OVH has no domain ' . $domain . ' in this account (HTTP 404). '
                . 'Check the spelling, the OVH account and the endpoint; the domain status was left unchanged.');
        }
        return array('error' => 'OVH sync failed: ' . $result['error']);
    }

    $expiry = ovhsync_Expiry($result['data']);
    if ($expiry === '') {
        return array('error' => 'OVH serviceInfos returned no valid expiration date for ' . $domain);
    }

    $status = isset($result['data']['status']) ? (string) $result['data']['status'] : '';
    if ($status === 'ok') {
        return array('expirydate' => $expiry, 'active' => true, 'expired' => false);
    }
    if ($status === 'expired') {
        return array('expirydate' => $expiry, 'active' => false, 'expired' => true);
    }

    ovhsync_Log($params, 'Sync unmapped status', array('domain' => $domain), 'OVH status "' . $status . '" has no mapping; returned the expiry date only', $result['data']);

    return array('expirydate' => $expiry);
}

/**
 * Transfer Sync for pending incoming transfers.
 *
 * completed only when serviceInfos shows the domain active (ok) in the
 * account; a 404 or any other status returns nothing, which WHMCS reads as
 * still pending. No OVH signal is known that means a failed transfer, so this
 * never returns failed.
 *
 * @param array $params
 * @return array
 */
function ovhsync_TransferSync($params)
{
    $domain = ovhsync_Domain($params);
    if ($domain === '') {
        return array('error' => 'No domain name in the WHMCS parameters');
    }

    $result = ovhsync_ApiGet($params, '/domain/' . rawurlencode($domain) . '/serviceInfos', 'TransferSync');
    if (!$result['ok']) {
        if ($result['code'] === 404) {
            return array();
        }
        return array('error' => 'OVH transfer check failed: ' . $result['error']);
    }

    $status = isset($result['data']['status']) ? (string) $result['data']['status'] : '';
    $expiry = ovhsync_Expiry($result['data']);
    if ($status === 'ok' && $expiry !== '') {
        return array('completed' => true, 'expirydate' => $expiry);
    }

    ovhsync_Log($params, 'TransferSync still pending', array('domain' => $domain), 'OVH status "' . $status . '"; left as pending', $result['data']);

    return array();
}

/**
 * Nameservers (read-only) from GET /domain/{domain}/nameServer and
 * GET /domain/{domain}/nameServer/{id}, as ns1 to ns5.
 *
 * @param array $params
 * @return array
 */
function ovhsync_GetNameservers($params)
{
    $domain = ovhsync_Domain($params);
    if ($domain === '') {
        return array('error' => 'No domain name in the WHMCS parameters');
    }

    try {
        $client = ovhsync_Client($params, 'GetNameservers');
    } catch (\Exception $e) {
        return array('error' => 'OVH nameserver lookup failed: ' . ovhsync_Redact($params, $e->getMessage()));
    }

    $base = '/domain/' . rawurlencode($domain) . '/nameServer';
    $list = ovhsync_ApiGet($params, $base, 'GetNameservers', $client);
    if (!$list['ok']) {
        return array('error' => 'OVH nameserver lookup failed: ' . $list['error']);
    }
    if (!is_array($list['data']) || !$list['data']) {
        return array('error' => 'OVH lists no nameservers for ' . $domain);
    }

    $nameservers = array();
    foreach (array_slice(array_values($list['data']), 0, 5) as $index => $id) {
        $entry = ovhsync_ApiGet($params, $base . '/' . rawurlencode((string) $id), 'GetNameservers', $client);
        if (!$entry['ok']) {
            return array('error' => 'OVH nameserver lookup failed: ' . $entry['error']);
        }
        $nameservers['ns' . ($index + 1)] = isset($entry['data']['host']) ? (string) $entry['data']['host'] : '';
    }

    return $nameservers;
}

/**
 * D2: renewals stay manual at OVH. The error makes WHMCS submit a manual
 * renewal task for the admin instead of renewing anything.
 *
 * @param array $params
 * @return array
 */
function ovhsync_RenewDomain($params)
{
    return array('error' => 'Manual renewal required at OVH');
}

/**
 * The domain name WHMCS passes, lowercased and in ASCII (punycode) form.
 *
 * @param array $params
 * @return string
 */
function ovhsync_Domain($params)
{
    if (!empty($params['domainname'])) {
        $domain = (string) $params['domainname'];
    } elseif (!empty($params['sld']) && !empty($params['tld'])) {
        $domain = $params['sld'] . '.' . ltrim((string) $params['tld'], '.');
    } else {
        return '';
    }

    $domain = strtolower(trim($domain));
    if (preg_match('/[^\x20-\x7e]/', $domain) && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($domain, 0, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $domain = $ascii;
        }
    }

    return $domain;
}

/**
 * The Y-m-d expiry date from a serviceInfos response, or '' when absent.
 *
 * @param mixed $data
 * @return string
 */
function ovhsync_Expiry($data)
{
    if (!is_array($data) || !isset($data['expiration']) || !is_string($data['expiration'])) {
        return '';
    }
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})/', $data['expiration'], $match)) {
        return '';
    }

    return $match[1];
}

/**
 * Build the OVH client for one WHMCS call.
 *
 * The vendored ovh/ovh library signs each request with the $1$ scheme and
 * reads GET /auth/time once per client to correct clock drift. A Guzzle
 * middleware refuses any method other than GET and logs every HTTP call,
 * /auth/time included, through logModuleCall().
 *
 * @param array $params
 * @param string $action
 * @return \Ovh\Api
 * @throws \RuntimeException on missing settings or library
 */
function ovhsync_Client($params, $action)
{
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new \RuntimeException('The module vendor folder is missing; reinstall the ovhsync module files');
    }
    require_once $autoload;

    foreach (array('ApplicationKey' => 'Application Key', 'ApplicationSecret' => 'Application Secret', 'ConsumerKey' => 'Consumer Key') as $field => $label) {
        if (!isset($params[$field]) || trim((string) $params[$field]) === '') {
            throw new \RuntimeException($label . ' is empty in the module settings');
        }
    }

    $endpoint = ovhsync_Endpoint($params);

    $stack = \GuzzleHttp\HandlerStack::create();
    $stack->push(function (callable $handler) use ($params, $action) {
        return function ($request, array $options) use ($handler, $params, $action) {
            if ($request->getMethod() !== 'GET') {
                throw new \RuntimeException('Refused a non-GET OVH request: this module is read-only');
            }

            return $handler($request, $options)->then(
                function ($response) use ($params, $action, $request) {
                    ovhsync_LogHttp($params, $action, $request, $response, null);
                    return $response;
                },
                function ($reason) use ($params, $action, $request) {
                    $response = null;
                    if ($reason instanceof \GuzzleHttp\Exception\RequestException && $reason->hasResponse()) {
                        $response = $reason->getResponse();
                    }
                    ovhsync_LogHttp($params, $action, $request, $response, $reason);
                    throw $reason;
                }
            );
        };
    });

    $http = new \GuzzleHttp\Client(array(
        'handler' => $stack,
        'timeout' => 20,
        'connect_timeout' => 10,
        'http_errors' => true,
    ));

    return new \Ovh\Api(
        trim((string) $params['ApplicationKey']),
        trim((string) $params['ApplicationSecret']),
        $endpoint,
        trim((string) $params['ConsumerKey']),
        $http
    );
}

/**
 * The endpoint name from the settings (D4: ovh-ca when unset).
 *
 * OVHSYNC_ENDPOINT_OVERRIDE exists for the offline test harness only, which
 * points the module at a local mock API. WHMCS never defines it.
 *
 * @param array $params
 * @return string
 * @throws \RuntimeException on an unknown endpoint
 */
function ovhsync_Endpoint($params)
{
    if (defined('OVHSYNC_ENDPOINT_OVERRIDE')) {
        return (string) constant('OVHSYNC_ENDPOINT_OVERRIDE');
    }

    $endpoint = isset($params['Endpoint']) && $params['Endpoint'] !== '' ? (string) $params['Endpoint'] : 'ovh-ca';
    if (!in_array($endpoint, array('ovh-ca', 'ovh-eu', 'ovh-us'), true)) {
        throw new \RuntimeException('Unknown endpoint "' . $endpoint . '"; choose ovh-ca, ovh-eu or ovh-us');
    }

    return $endpoint;
}

/**
 * Signed read-only GET against the OVH API.
 *
 * Pass a client to reuse one /auth/time drift reading across several calls.
 *
 * @param array $params
 * @param string $path
 * @param string $action
 * @param \Ovh\Api|null $client
 * @return array ok, code (HTTP status, 0 when none), data, error
 */
function ovhsync_ApiGet($params, $path, $action, $client = null)
{
    try {
        if ($client === null) {
            $client = ovhsync_Client($params, $action);
        }
        $data = $client->get($path);

        return array('ok' => true, 'code' => 200, 'data' => $data, 'error' => '');
    } catch (\GuzzleHttp\Exception\RequestException $e) {
        $code = 0;
        $message = $e->getMessage();
        if ($e->hasResponse()) {
            $code = (int) $e->getResponse()->getStatusCode();
            $body = json_decode((string) $e->getResponse()->getBody(), true);
            if (is_array($body) && isset($body['message']) && is_string($body['message'])) {
                $message = $body['message'];
            }
        }
        $error = ($code ? 'HTTP ' . $code . ': ' : '') . $message;
    } catch (\Exception $e) {
        $code = 0;
        $error = $e->getMessage();
        // Transfer errors were logged by the middleware; log the rest here.
        if (!($e instanceof \GuzzleHttp\Exception\TransferException)) {
            ovhsync_Log($params, $action, array('path' => $path), $error, null);
        }
    }

    return array('ok' => false, 'code' => $code, 'data' => null, 'error' => ovhsync_Redact($params, $error));
}

/**
 * Log one HTTP exchange with the secret, consumer key and signature redacted.
 *
 * @param array $params
 * @param string $action
 * @param \Psr\Http\Message\RequestInterface $request
 * @param \Psr\Http\Message\ResponseInterface|null $response
 * @param mixed $reason
 * @return void
 */
function ovhsync_LogHttp($params, $action, $request, $response, $reason)
{
    $headers = array();
    foreach ($request->getHeaders() as $name => $values) {
        $headers[$name] = strcasecmp($name, 'X-Ovh-Signature') === 0 ? '***' : implode(', ', $values);
    }

    $requestLog = array(
        'method' => $request->getMethod(),
        'url' => (string) $request->getUri(),
        'headers' => $headers,
        'applicationSecret' => '***',
        'consumerKey' => '***',
    );

    $debug = ovhsync_Debug($params);
    $processed = null;
    if ($response !== null) {
        $body = (string) $response->getBody();
        $response->getBody()->rewind();
        $status = (int) $response->getStatusCode();
        // Errors always keep OVH's message; successful bodies only in debug mode.
        if ($debug || $status >= 400) {
            $responseLog = 'HTTP ' . $status . "\n" . $body;
            $processed = json_decode($body, true);
        } else {
            $responseLog = 'HTTP ' . $status . ' (' . strlen($body) . ' bytes; turn on Debug logging for the body)';
        }
    } else {
        $responseLog = $reason instanceof \Exception ? $reason->getMessage() : 'No response';
    }

    ovhsync_Log($params, $action . ' ' . $request->getMethod() . ' ' . $request->getUri()->getPath(), $requestLog, $responseLog, $processed);
}

/**
 * logModuleCall() wrapper: every value passes through ovhsync_Redact().
 *
 * @param array $params
 * @param string $action
 * @param mixed $request
 * @param mixed $response
 * @param mixed $processed
 * @return void
 */
function ovhsync_Log($params, $action, $request, $response, $processed)
{
    if (!function_exists('logModuleCall')) {
        return;
    }

    logModuleCall(
        'ovhsync',
        $action,
        ovhsync_Redact($params, $request),
        ovhsync_Redact($params, $response),
        ovhsync_Redact($params, $processed),
        ovhsync_Secrets($params)
    );
}

/**
 * Whether the Debug logging setting is on.
 *
 * @param array $params
 * @return bool
 */
function ovhsync_Debug($params)
{
    return isset($params['DebugLogging']) && in_array($params['DebugLogging'], array('on', 'yes', '1', 1, true), true);
}

/**
 * Replace the application secret and consumer key with *** in any value.
 *
 * @param array $params
 * @param mixed $value
 * @return mixed
 */
function ovhsync_Redact($params, $value)
{
    $secrets = ovhsync_Secrets($params);
    if (!$secrets) {
        return $value;
    }
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = ovhsync_Redact($params, $item);
        }
        return $value;
    }
    if (is_string($value)) {
        return str_replace($secrets, '***', $value);
    }

    return $value;
}

/**
 * The values to hide in logs and errors: application secret and consumer key,
 * both as stored and trimmed (the client sends the trimmed value).
 *
 * @param array $params
 * @return string[]
 */
function ovhsync_Secrets($params)
{
    $secrets = array();
    foreach (array('ApplicationSecret', 'ConsumerKey') as $field) {
        if (!isset($params[$field])) {
            continue;
        }
        foreach (array((string) $params[$field], trim((string) $params[$field])) as $value) {
            if ($value !== '' && !in_array($value, $secrets, true)) {
                $secrets[] = $value;
            }
        }
    }
    // Longest first so a trimmed value never leaves stray whitespace behind.
    usort($secrets, function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    return $secrets;
}
