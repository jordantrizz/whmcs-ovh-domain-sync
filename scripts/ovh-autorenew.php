<?php
/**
 * Operator CLI for OVH domain auto-renew control.
 *
 * Reads a domain's serviceInfos renew block and, only when explicitly asked
 * with --apply, updates that block through the single permitted write route:
 * PUT /domain/{serviceName}/serviceInfos with "renew" as the only field.
 *
 * Credentials come from the environment only:
 *   OVH_APPLICATION_KEY, OVH_APPLICATION_SECRET, OVH_CONSUMER_KEY, OVH_ENDPOINT
 *
 * Keep this file PHP 7.4 compatible.
 */

/**
 * Entry point.
 *
 * @param array $args command line arguments without the script name
 * @return int exit code
 */
function ovh_autorenew_main($args)
{
    $options = ovh_autorenew_parse_args($args);
    if ($options['error'] !== '') {
        fwrite(STDERR, $options['error'] . "\n\n" . ovh_autorenew_usage());
        return 2;
    }
    if ($options['help']) {
        fwrite(STDOUT, ovh_autorenew_usage());
        return 0;
    }

    try {
        $config = ovh_autorenew_config();
        $client = ovh_autorenew_client($config);
    } catch (\Exception $e) {
        fwrite(STDERR, ovh_autorenew_redact($e->getMessage(), isset($config) ? $config : array()) . "\n");
        return 2;
    }

    if ($options['command'] === 'status') {
        return ovh_autorenew_run_status($client, $config, $options);
    }

    return ovh_autorenew_run_apply($client, $config, $options);
}

/**
 * Usage text.
 *
 * @return string
 */
function ovh_autorenew_usage()
{
    return "Usage:\n"
        . "  php scripts/ovh-autorenew.php status [--json] <domain>...\n"
        . "  php scripts/ovh-autorenew.php apply [--manual|--auto] [--apply] [--dry-run] [--json] <domain>...\n"
        . "  php scripts/ovh-autorenew.php [--manual|--auto] [--apply] [--dry-run] [--json] <domain>...\n\n"
        . "Defaults to a dry run: prints the current block and the exact body it would send,\n"
        . "and writes nothing. Pass --apply to send PUT /domain/{serviceName}/serviceInfos.\n"
        . "Requires OVH_APPLICATION_KEY, OVH_APPLICATION_SECRET, OVH_CONSUMER_KEY and OVH_ENDPOINT.\n"
        . "--manual sets automatic:false, manualPayment:true, deleteAtExpiration:false.\n"
        . "--auto sets automatic:true, manualPayment:false, deleteAtExpiration:false.\n";
}

/**
 * Parse command line arguments.
 *
 * @param array $args
 * @return array command, mode, apply, json, domains, help, error
 */
function ovh_autorenew_parse_args($args)
{
    $options = array(
        'command' => '',
        'mode' => '',
        'apply' => false,
        'dry_run' => false,
        'json' => false,
        'domains' => array(),
        'help' => false,
        'error' => '',
    );
    $positionals = array();
    foreach ($args as $arg) {
        $arg = (string) $arg;
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
        } elseif ($arg === '--manual') {
            if ($options['mode'] !== '' && $options['mode'] !== 'manual') {
                $options['error'] = 'Choose only one of --manual and --auto';
            }
            $options['mode'] = 'manual';
        } elseif ($arg === '--auto') {
            if ($options['mode'] !== '' && $options['mode'] !== 'auto') {
                $options['error'] = 'Choose only one of --manual and --auto';
            }
            $options['mode'] = 'auto';
        } elseif ($arg === '--apply') {
            if ($options['dry_run']) {
                $options['error'] = 'Choose only one of --apply and --dry-run';
            }
            $options['apply'] = true;
        } elseif ($arg === '--dry-run') {
            if ($options['apply']) {
                $options['error'] = 'Choose only one of --apply and --dry-run';
            }
            $options['apply'] = false;
            $options['dry_run'] = true;
        } elseif ($arg === '--json') {
            $options['json'] = true;
        } elseif ($arg !== '' && $arg[0] === '-') {
            $options['error'] = 'Unknown option: ' . $arg;
        } else {
            $positionals[] = $arg;
        }
    }

    if ($options['error'] !== '') {
        return $options;
    }
    if ($options['help']) {
        return $options;
    }

    if ($positionals && in_array($positionals[0], array('status', 'apply'), true)) {
        $options['command'] = array_shift($positionals);
    }

    if ($options['command'] === '') {
        if ($options['mode'] !== '' || $options['apply'] || $options['json']) {
            $options['command'] = 'apply';
        }
    }
    if ($options['command'] === 'status') {
        if ($options['mode'] !== '' || $options['apply'] || $options['dry_run']) {
            $options['error'] = 'status only reads: do not pass --manual, --auto, --apply or --dry-run';
            return $options;
        }
    }
    if ($options['command'] === 'apply' && $options['mode'] === '') {
        $options['error'] = 'apply needs --manual or --auto';
        return $options;
    }
    if ($options['command'] === '') {
        $options['error'] = 'Choose status or apply';
        return $options;
    }
    if (!$positionals) {
        $options['error'] = 'Name at least one domain';
        return $options;
    }

    foreach ($positionals as $rawDomain) {
        $domain = ovh_autorenew_normalize_domain($rawDomain);
        if ($domain === '') {
            $options['error'] = 'Invalid domain name on the command line: ' . $rawDomain;
            return $options;
        }
        $options['domains'][] = $domain;
    }

    return $options;
}

/**
 * Normalize and validate one explicitly named domain (D4: no wildcard).
 *
 * @param string $domain
 * @return string normalized domain or '' when invalid
 */
function ovh_autorenew_normalize_domain($domain)
{
    $domain = strtolower(trim((string) $domain));
    if ($domain === '' || strlen($domain) > 253) {
        return '';
    }
    if (preg_match('/[*?\/\\\\\s]/', $domain)) {
        return '';
    }
    if (!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $domain)) {
        return '';
    }
    if (strpos($domain, '..') !== false || strpos($domain, '.-') !== false || strpos($domain, '-.') !== false) {
        return '';
    }

    return $domain;
}

/**
 * Read the four credentials from the environment only (D3).
 *
 * @return array key, secret, consumer, endpoint
 * @throws \RuntimeException on a missing or invalid variable
 */
function ovh_autorenew_config()
{
    $names = array(
        'key' => 'OVH_APPLICATION_KEY',
        'secret' => 'OVH_APPLICATION_SECRET',
        'consumer' => 'OVH_CONSUMER_KEY',
        'endpoint' => 'OVH_ENDPOINT',
    );
    $config = array();
    foreach ($names as $field => $name) {
        $value = getenv($name);
        if ($value === false || trim((string) $value) === '') {
            throw new \RuntimeException('Missing required environment variable: ' . $name);
        }
        $config[$field] = trim((string) $value);
    }

    $endpoint = $config['endpoint'];
    if (!in_array($endpoint, array('ovh-ca', 'ovh-eu', 'ovh-us'), true)
        && !preg_match('#^https?://[^\s]+$#i', $endpoint)) {
        throw new \RuntimeException('Unknown OVH_ENDPOINT; use ovh-ca, ovh-eu or ovh-us');
    }

    return $config;
}

/**
 * Build the OVH client from the module's vendored library, with a guard that
 * only permits the reads and the single renew write route.
 *
 * @param array $config
 * @return \Ovh\Api
 * @throws \RuntimeException when the vendor library is missing
 */
function ovh_autorenew_client($config)
{
    $autoload = dirname(__DIR__) . '/modules/registrars/ovhsync/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new \RuntimeException('The module vendor folder is missing; run composer install or reinstall the module files');
    }
    require_once $autoload;

    $stack = \GuzzleHttp\HandlerStack::create();
    $stack->push(function (callable $handler) {
        return function ($request, array $options) use ($handler) {
            ovh_autorenew_guard_request($request);
            return $handler($request, $options);
        };
    });

    $http = new \GuzzleHttp\Client(array(
        'handler' => $stack,
        'timeout' => 20,
        'connect_timeout' => 10,
        'http_errors' => true,
    ));

    return new \Ovh\Api(
        $config['key'],
        $config['secret'],
        $config['endpoint'],
        $config['consumer'],
        $http
    );
}

/**
 * Guard every outbound request before it reaches the network.
 *
 * GET is limited to /auth/time and serviceInfos; the only write is the PUT
 * to serviceInfos with a validated renew body.
 *
 * @param \Psr\Http\Message\RequestInterface $request
 * @return void
 * @throws \RuntimeException on any other route or an invalid body
 */
function ovh_autorenew_guard_request($request)
{
    $method = strtoupper($request->getMethod());
    $path = $request->getUri()->getPath();
    if (!preg_match('#^/1\.0(/.*)$#', $path, $match)) {
        throw new \RuntimeException('Refused an unexpected OVH API path');
    }
    $route = $match[1];

    if ($method === 'GET') {
        if (!preg_match('#^/(?:auth/time|domain/[^/]+/serviceInfos)$#', $route)) {
            throw new \RuntimeException('Refused an unexpected OVH read route');
        }
        return;
    }
    if ($method === 'PUT') {
        $body = (string) $request->getBody();
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Refused a write with a non-JSON body');
        }
        $error = ovh_autorenew_validate_write($route, $decoded);
        if ($error !== '') {
            throw new \RuntimeException($error);
        }
        return;
    }

    throw new \RuntimeException('Refused an unsupported OVH request method');
}

/**
 * Validate the only permitted write: serviceInfos renew, never deletion.
 *
 * @param string $route path below /1.0, e.g. /domain/example.com/serviceInfos
 * @param array $body decoded JSON body
 * @return string error message, or '' when valid
 */
function ovh_autorenew_validate_write($route, $body)
{
    if (!is_string($route) || !preg_match('#^/domain/[^/]+/serviceInfos$#', $route)) {
        return 'Refused a write outside /domain/{serviceName}/serviceInfos';
    }
    if (!is_array($body) || array_keys($body) !== array('renew') || !is_array($body['renew'])) {
        return 'Refused a write: renew must be the only field';
    }
    $renew = $body['renew'];
    $expected = array('automatic', 'manualPayment', 'forced', 'period', 'deleteAtExpiration');
    if (array_keys($renew) !== $expected) {
        return 'Refused a write: the renew block must contain exactly automatic, manualPayment, forced, period and deleteAtExpiration';
    }
    if (!is_bool($renew['automatic']) || !is_bool($renew['manualPayment']) || !is_bool($renew['forced']) || !is_bool($renew['deleteAtExpiration'])) {
        return 'Refused a write: renew flags must be booleans';
    }
    if (!is_int($renew['period']) || $renew['period'] <= 0) {
        return 'Refused a write: renew period must be a positive integer';
    }
    if ($renew['deleteAtExpiration'] !== false) {
        return 'Refused a write: deleteAtExpiration:true would delete the domain at expiry; it is never written';
    }
    if ($renew['automatic'] === $renew['manualPayment']) {
        return 'Refused a write: automatic and manualPayment must be opposites';
    }

    return '';
}

/**
 * Read one domain's serviceInfos.
 *
 * @param \Ovh\Api $client
 * @param string $domain
 * @param array $config
 * @return array ok, code, data, error
 */
function ovh_autorenew_get_infos($client, $domain, $config)
{
    try {
        $data = $client->get('/domain/' . rawurlencode($domain) . '/serviceInfos');
        return array('ok' => true, 'code' => 200, 'data' => $data, 'error' => '');
    } catch (\Exception $e) {
        return ovh_autorenew_error_result($e, $domain, $config);
    }
}

/**
 * Send the single permitted write and return the API response.
 *
 * @param \Ovh\Api $client
 * @param string $domain
 * @param array $body
 * @param array $config
 * @return array ok, code, data, error
 */
function ovh_autorenew_put_infos($client, $domain, $body, $config)
{
    $route = '/domain/' . rawurlencode($domain) . '/serviceInfos';
    $error = ovh_autorenew_validate_write($route, $body);
    if ($error !== '') {
        return array('ok' => false, 'code' => 0, 'data' => null, 'error' => $error);
    }
    try {
        $data = $client->put($route, $body);
        return array('ok' => true, 'code' => 200, 'data' => $data, 'error' => '');
    } catch (\Exception $e) {
        return ovh_autorenew_error_result($e, $domain, $config);
    }
}

/**
 * Turn an API exception into a redacted result with a helpful 404 message.
 *
 * @param \Exception $e
 * @param string $domain
 * @param array $config
 * @return array
 */
function ovh_autorenew_error_result($e, $domain, $config)
{
    $code = 0;
    $message = $e->getMessage();
    if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
        $response = $e->getResponse();
        $code = (int) $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);
        if (is_array($body) && isset($body['message']) && is_string($body['message'])) {
            $message = $body['message'];
        }
    }
    if ($code === 404) {
        $error = 'OVH has no domain ' . $domain . ' at this endpoint (HTTP 404). Check the spelling, '
            . 'the OVH account and the region of OVH_ENDPOINT';
    } elseif ($code !== 0) {
        $error = 'HTTP ' . $code . ': ' . $message;
    } else {
        $error = $message;
    }

    return array(
        'ok' => false,
        'code' => $code,
        'data' => null,
        'error' => ovh_autorenew_redact($error, $config),
    );
}

/**
 * Hide the application key, secret and consumer key in any message.
 *
 * @param string $message
 * @param array $config
 * @return string
 */
function ovh_autorenew_redact($message, $config)
{
    $secrets = array();
    foreach (array('key', 'secret', 'consumer') as $field) {
        if (!isset($config[$field])) {
            continue;
        }
        foreach (array((string) $config[$field], trim((string) $config[$field])) as $value) {
            if ($value !== '' && !in_array($value, $secrets, true)) {
                $secrets[] = $value;
            }
        }
    }
    usort($secrets, function ($a, $b) {
        return strlen($b) - strlen($a);
    });
    if ($secrets) {
        $message = str_replace($secrets, '***', (string) $message);
    }

    return (string) $message;
}

/**
 * status <domain>...
 *
 * @param \Ovh\Api $client
 * @param array $config
 * @param array $options
 * @return int
 */
function ovh_autorenew_run_status($client, $config, $options)
{
    $results = array();
    $failed = false;
    foreach ($options['domains'] as $domain) {
        $infos = ovh_autorenew_get_infos($client, $domain, $config);
        if (!$infos['ok']) {
            $failed = true;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'error' => $infos['error'],
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $infos['error'] . "\n");
            }
            continue;
        }
        $data = is_array($infos['data']) ? $infos['data'] : array();
        $renew = isset($data['renew']) && is_array($data['renew']) ? $data['renew'] : null;
        $delete = is_array($renew) && isset($renew['deleteAtExpiration']) && $renew['deleteAtExpiration'] === true;
        $result = array(
            'ok' => true,
            'domain' => $domain,
            'expiration' => isset($data['expiration']) ? (string) $data['expiration'] : '',
            'renewalType' => isset($data['renewalType']) ? (string) $data['renewalType'] : '',
            'renew' => $renew,
            'willBeDeletedAtExpiry' => $delete,
        );
        $results[] = $result;
        if (!$options['json']) {
            $line = 'status ' . $domain
                . ': expiration=' . $result['expiration']
                . ' renewalType=' . ($result['renewalType'] !== '' ? $result['renewalType'] : 'unknown')
                . ' renew=' . ovh_autorenew_json($renew);
            if ($delete) {
                $line .= ' WARNING: deleteAtExpiration is true; will be deleted at expiry';
            }
            fwrite(STDOUT, $line . "\n");
        }
    }

    if ($options['json']) {
        fwrite(STDOUT, ovh_autorenew_json($results, true) . "\n");
    }

    return $failed ? 1 : 0;
}

/**
 * apply --manual|--auto <domain>...
 *
 * @param \Ovh\Api $client
 * @param array $config
 * @param array $options
 * @return int
 */
function ovh_autorenew_run_apply($client, $config, $options)
{
    $results = array();
    $failed = false;
    foreach ($options['domains'] as $domain) {
        $infos = ovh_autorenew_get_infos($client, $domain, $config);
        if (!$infos['ok']) {
            $failed = true;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'error' => $infos['error'],
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $infos['error'] . "\n");
            }
            continue;
        }
        $data = is_array($infos['data']) ? $infos['data'] : array();
        $current = isset($data['renew']) && is_array($data['renew']) ? $data['renew'] : null;
        if ($current === null) {
            $failed = true;
            $error = 'OVH serviceInfos returned no renew block for ' . $domain;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => null,
                'error' => $error,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $error . "\n");
            }
            continue;
        }

        $period = ovh_autorenew_period($data, $current);
        if ($period === null) {
            $failed = true;
            $error = 'OVH serviceInfos returned no usable possibleRenewPeriod for ' . $domain;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => $current,
                'error' => $error,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $error . "\n");
            }
            continue;
        }

        $manual = $options['mode'] === 'manual';
        $target = array(
            'automatic' => !$manual,
            'manualPayment' => $manual,
            'forced' => false,
            'period' => $period,
            'deleteAtExpiration' => false,
        );
        $body = array('renew' => $target);
        $route = '/domain/' . rawurlencode($domain) . '/serviceInfos';
        $guard = ovh_autorenew_validate_write($route, $body);
        if ($guard !== '') {
            $failed = true;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => $current,
                'error' => $guard,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $guard . "\n");
            }
            continue;
        }

        if (ovh_autorenew_renew_matches($current, $target)) {
            $results[] = array(
                'ok' => true,
                'domain' => $domain,
                'action' => 'unchanged',
                'current' => $current,
                'body' => $body,
                'result' => $current,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'unchanged ' . $domain . ': renew=' . ovh_autorenew_json($current) . "\n");
            }
            continue;
        }

        if (!$options['apply']) {
            $results[] = array(
                'ok' => true,
                'domain' => $domain,
                'action' => 'dry-run',
                'current' => $current,
                'body' => $body,
                'result' => null,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'dry-run ' . $domain . ': current=' . ovh_autorenew_json($current)
                    . ' body=' . ovh_autorenew_json($body) . "\n");
            }
            continue;
        }

        $put = ovh_autorenew_put_infos($client, $domain, $body, $config);
        if (!$put['ok']) {
            $failed = true;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => $current,
                'body' => $body,
                'error' => $put['error'],
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $put['error'] . "\n");
            }
            continue;
        }

        $readback = ovh_autorenew_get_infos($client, $domain, $config);
        if (!$readback['ok']) {
            $failed = true;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => $current,
                'body' => $body,
                'error' => 'Write sent, but read-back failed: ' . $readback['error'],
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': Write sent, but read-back failed: ' . $readback['error'] . "\n");
            }
            continue;
        }
        $rbData = is_array($readback['data']) ? $readback['data'] : array();
        $rbRenew = isset($rbData['renew']) && is_array($rbData['renew']) ? $rbData['renew'] : null;
        if ($rbRenew === null || !ovh_autorenew_renew_matches($rbRenew, $target)) {
            $failed = true;
            $error = 'Read-back does not match the requested renew block for ' . $domain;
            $results[] = array(
                'ok' => false,
                'domain' => $domain,
                'action' => 'error',
                'current' => $current,
                'body' => $body,
                'result' => $rbRenew,
                'error' => $error,
            );
            if (!$options['json']) {
                fwrite(STDOUT, 'error ' . $domain . ': ' . $error . ' result=' . ovh_autorenew_json($rbRenew) . "\n");
            }
            continue;
        }

        $results[] = array(
            'ok' => true,
            'domain' => $domain,
            'action' => 'applied',
            'current' => $current,
            'body' => $body,
            'result' => $rbRenew,
        );
        if (!$options['json']) {
            fwrite(STDOUT, 'applied ' . $domain . ': body=' . ovh_autorenew_json($body)
                . ' result=' . ovh_autorenew_json($rbRenew) . "\n");
        }
    }

    if ($options['json']) {
        fwrite(STDOUT, ovh_autorenew_json($results, true) . "\n");
    }

    return $failed ? 1 : 0;
}

/**
 * Pick the renewal period from possibleRenewPeriod, keeping the current one
 * when it is still valid.
 *
 * @param array $serviceInfos
 * @param array $current renew block
 * @return int|null
 */
function ovh_autorenew_period($serviceInfos, $current)
{
    $possible = array();
    if (isset($serviceInfos['possibleRenewPeriod']) && is_array($serviceInfos['possibleRenewPeriod'])) {
        foreach ($serviceInfos['possibleRenewPeriod'] as $value) {
            if (is_int($value) && $value > 0) {
                $possible[] = $value;
            } elseif (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                $possible[] = (int) $value;
            }
        }
    }
    $currentPeriod = isset($current['period']) && is_int($current['period']) && $current['period'] > 0
        ? $current['period'] : null;
    if ($possible) {
        if ($currentPeriod !== null && in_array($currentPeriod, $possible, true)) {
            return $currentPeriod;
        }
        return $possible[0];
    }
    if ($currentPeriod !== null) {
        return $currentPeriod;
    }

    return null;
}

/**
 * Whether a renew block already matches the target fields exactly.
 *
 * @param array $renew
 * @param array $target
 * @return bool
 */
function ovh_autorenew_renew_matches($renew, $target)
{
    foreach ($target as $key => $value) {
        if (!array_key_exists($key, $renew) || $renew[$key] !== $value) {
            return false;
        }
    }

    return true;
}

/**
 * JSON encoding helper.
 *
 * @param mixed $value
 * @param bool $pretty
 * @return string
 */
function ovh_autorenew_json($value, $pretty = false)
{
    $flags = JSON_UNESCAPED_SLASHES;
    if ($pretty) {
        $flags |= JSON_PRETTY_PRINT;
    }
    $encoded = json_encode($value, $flags);

    return $encoded === false ? 'null' : $encoded;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(ovh_autorenew_main(array_slice($argv, 1)));
}
