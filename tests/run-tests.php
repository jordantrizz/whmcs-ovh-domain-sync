<?php
/**
 * Offline tests for the ovhsync module: no WHMCS, no OVH credentials.
 *
 * Usage: php tests/run-tests.php <mock-base-url> <request-log-file>
 * tests/run.sh starts the mock API and calls this.
 */

if ($argc < 3) {
    fwrite(STDERR, "usage: php tests/run-tests.php <mock-base-url> <request-log-file>\n");
    exit(2);
}
$mockBase = rtrim($argv[1], '/');
$requestLog = $argv[2];

require __DIR__ . '/fixtures.php';
require __DIR__ . '/whmcs-stubs.php';

define('OVHSYNC_ENDPOINT_OVERRIDE', $mockBase . '/1.0');
require dirname(__DIR__) . '/modules/registrars/ovhsync/ovhsync.php';

$failures = 0;
$passes = 0;

function check($name, $ok, $detail = '')
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "PASS  $name\n";
    } else {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? ": $detail" : '') . "\n";
    }
}

function params($overrides = array())
{
    return array_merge(array(
        'Endpoint' => 'ovh-ca',
        'ApplicationKey' => FIXTURE_APP_KEY,
        'ApplicationSecret' => FIXTURE_APP_SECRET,
        'ConsumerKey' => FIXTURE_CONSUMER,
        'DebugLogging' => '',
    ), $overrides);
}

function domain_params($domain, $overrides = array())
{
    list($sld, $tld) = explode('.', $domain, 2);
    return params(array_merge(array('sld' => $sld, 'tld' => $tld, 'domainname' => $domain), $overrides));
}

function requests()
{
    global $requestLog;
    $rows = array();
    if (is_file($requestLog)) {
        foreach (file($requestLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $rows[] = json_decode($line, true);
        }
    }
    return $rows;
}

/**
 * The logged request, response and processed data, without replaceVars
 * (which by design hold the values WHMCS masks).
 */
function logged_text()
{
    $rows = array();
    foreach (whmcs_stub_log() as $entry) {
        unset($entry['replaceVars']);
        $rows[] = $entry;
    }
    return show($rows);
}

function show($value)
{
    return json_encode($value, JSON_UNESCAPED_SLASHES);
}

// --- Settings -------------------------------------------------------------

$config = ovhsync_getConfigArray();
check('config: FriendlyName and Description are System fields',
    isset($config['FriendlyName']['Type'], $config['Description']['Type'])
    && $config['FriendlyName']['Type'] === 'System' && $config['Description']['Type'] === 'System');
check('config: Endpoint dropdown ovh-ca/ovh-eu/ovh-us, default ovh-ca',
    isset($config['Endpoint']) && $config['Endpoint']['Type'] === 'dropdown'
    && array_keys($config['Endpoint']['Options']) === array('ovh-ca', 'ovh-eu', 'ovh-us')
    && $config['Endpoint']['Default'] === 'ovh-ca', show(isset($config['Endpoint']) ? $config['Endpoint'] : null));
check('config: Application Key is text',
    isset($config['ApplicationKey']) && $config['ApplicationKey']['Type'] === 'text');
check('config: Application Secret and Consumer Key are password fields',
    isset($config['ApplicationSecret'], $config['ConsumerKey'])
    && $config['ApplicationSecret']['Type'] === 'password' && $config['ConsumerKey']['Type'] === 'password');
check('config: Debug logging is yesno',
    isset($config['DebugLogging']) && $config['DebugLogging']['Type'] === 'yesno');
check('config: exactly the agreed fields',
    array_keys($config) === array('FriendlyName', 'Description', 'Endpoint', 'ApplicationKey', 'ApplicationSecret', 'ConsumerKey', 'DebugLogging'),
    show(array_keys($config)));
$meta = ovhsync_MetaData();
check('metadata: DisplayName and APIVersion', !empty($meta['DisplayName']) && !empty($meta['APIVersion']));

// --- Defined functions ----------------------------------------------------

$defined = get_defined_functions();
$moduleFunctions = array();
foreach ($defined['user'] as $fn) {
    if (strpos($fn, 'ovhsync_') === 0) {
        $moduleFunctions[] = substr($fn, 8);
    }
}
$writeFunctions = array('registerdomain', 'transferdomain', 'savenameservers', 'getcontactdetails', 'savecontactdetails',
    'geteppcode', 'registernameserver', 'modifynameserver', 'deletenameserver', 'getregistrarlock', 'saveregistrarlock',
    'getdns', 'savedns', 'idprotecttoggle', 'requestdelete', 'releasedomain', 'getemailforwarding', 'saveemailforwarding',
    'resendirtpverificationemail', 'checkavailability', 'getdomainsuggestions');
$found = array_intersect($writeFunctions, $moduleFunctions);
check('functions: no registrar write function besides RenewDomain', !$found, show(array_values($found)));
foreach (array('getconfigarray', 'testconnection', 'sync', 'transfersync', 'getnameservers', 'renewdomain', 'metadata') as $fn) {
    check("functions: ovhsync_$fn defined", in_array($fn, $moduleFunctions, true));
}

// --- Test Connection and clock drift --------------------------------------

whmcs_stub_reset();
$before = count(requests());
$result = ovhsync_TestConnection(params());
check('TestConnection: success with valid credentials', $result === array('success' => true), show($result));
$new = array_slice(requests(), $before);
$paths = array_map(function ($r) { return $r['path']; }, $new);
check('clock drift: GET /auth/time precedes the signed GET /domain', $paths === array('/1.0/auth/time', '/1.0/domain'), show($paths));
check('logging: every HTTP call logged (auth/time and domain)', count(whmcs_stub_log()) === 2, (string) count(whmcs_stub_log()));

// Negative control: the mock clock runs ahead, so a host-clock timestamp is refused.
$ts = time();
$url = $mockBase . '/1.0/domain';
$sig = '$1$' . sha1(FIXTURE_APP_SECRET . '+' . FIXTURE_CONSUMER . '+GET+' . $url . '++' . $ts);
$ctx = stream_context_create(array('http' => array('method' => 'GET', 'ignore_errors' => true, 'header' =>
    "X-Ovh-Application: " . FIXTURE_APP_KEY . "\r\nX-Ovh-Consumer: " . FIXTURE_CONSUMER . "\r\nX-Ovh-Timestamp: $ts\r\nX-Ovh-Signature: $sig\r\n")));
$raw = file_get_contents($url, false, $ctx);
check('clock drift: mock refuses an uncorrected host timestamp (control)', strpos((string) $raw, 'QUERY_TIME_OUT') !== false, (string) $raw);

whmcs_stub_reset();
$result = ovhsync_TestConnection(params(array('ApplicationSecret' => 'wrong-secret-value-xyz')));
check('TestConnection: bad secret fails', isset($result['success']) && $result['success'] === false && !empty($result['error']), show($result));
check('TestConnection: failure message carries the OVH reason', isset($result['error']) && strpos($result['error'], 'Invalid signature') !== false, show($result));
check('TestConnection: failure message has no secret or consumer key',
    isset($result['error']) && strpos($result['error'], 'wrong-secret-value-xyz') === false && strpos($result['error'], FIXTURE_CONSUMER) === false);
$logged = logged_text();
check('redaction: failed call logs contain neither secret nor consumer key',
    strpos($logged, 'wrong-secret-value-xyz') === false && strpos($logged, FIXTURE_CONSUMER) === false);
check('redaction: logs show *** in place of the secrets', strpos($logged, '***') !== false);
$replaceVarsOk = true;
foreach (whmcs_stub_log() as $entry) {
    $replaceVarsOk = $replaceVarsOk && in_array('wrong-secret-value-xyz', $entry['replaceVars'], true) && in_array(FIXTURE_CONSUMER, $entry['replaceVars'], true);
}
check('redaction: logModuleCall replaceVars lists secret and consumer key', $replaceVarsOk && whmcs_stub_log());

whmcs_stub_reset();
$result = ovhsync_TestConnection(params(array('ConsumerKey' => '  ' . FIXTURE_CONSUMER . '  ')));
check('TestConnection: surrounding whitespace in keys is trimmed', $result === array('success' => true), show($result));
check('redaction: trimmed consumer key never logged', strpos(logged_text(), FIXTURE_CONSUMER) === false && whmcs_stub_log());

$before = count(requests());
$result = ovhsync_TestConnection(params(array('ConsumerKey' => '')));
check('TestConnection: empty consumer key fails without calling OVH',
    $result['success'] === false && strpos($result['error'], 'Consumer Key') !== false && count(requests()) === $before, show($result));

// --- Sync -----------------------------------------------------------------

whmcs_stub_reset();
$result = ovhsync_Sync(domain_params('active.example'));
check('Sync: ok maps to active', $result === array('expirydate' => '2027-07-08', 'active' => true, 'expired' => false), show($result));
check('logging: debug off logs a size summary, not the body', strpos(logged_text(), '"status"') === false);

$result = ovhsync_Sync(domain_params('lapsed.example'));
check('Sync: expired maps to expired', $result === array('expirydate' => '2026-12-07', 'active' => false, 'expired' => true), show($result));

whmcs_stub_reset();
$result = ovhsync_Sync(domain_params('oddstate.example'));
check('Sync: unknown status returns the expiry date only', $result === array('expirydate' => '2027-03-01'), show($result));
$actions = array_map(function ($e) { return $e['action']; }, whmcs_stub_log());
check('Sync: unknown status is logged', in_array('Sync unmapped status', $actions, true), show($actions));

$result = ovhsync_Sync(domain_params('missing.example'));
check('Sync: 404 returns an error', isset($result['error']) && strpos($result['error'], '404') !== false, show($result));
check('Sync: 404 never sets transferredAway, active or expired',
    !array_key_exists('transferredAway', $result) && !array_key_exists('active', $result) && !array_key_exists('expired', $result), show($result));

whmcs_stub_reset();
$result = ovhsync_Sync(domain_params('active.example', array('DebugLogging' => 'on')));
check('logging: debug on logs the response body', strpos(logged_text(), '2027-07-08') !== false);

$result = ovhsync_Sync(params(array('sld' => 'Active', 'tld' => 'example')));
check('Sync: builds the domain from sld and tld, lowercased', isset($result['expirydate']) && $result['expirydate'] === '2027-07-08', show($result));

// --- TransferSync ---------------------------------------------------------

$result = ovhsync_TransferSync(domain_params('incoming.example'));
check('TransferSync: active domain is completed with expiry', $result === array('completed' => true, 'expirydate' => '2027-11-14'), show($result));
$result = ovhsync_TransferSync(domain_params('pending.example'));
check('TransferSync: 404 is still pending (empty result)', $result === array(), show($result));
$result = ovhsync_TransferSync(domain_params('oddstate.example'));
check('TransferSync: non-ok status stays pending, never failed', $result === array(), show($result));
$result = ovhsync_TransferSync(domain_params('incoming.example', array('ApplicationSecret' => 'wrong-secret-value-xyz')));
check('TransferSync: API error is an error, not failed', isset($result['error']) && !isset($result['failed']), show($result));

// --- GetNameservers -------------------------------------------------------

$before = count(requests());
$result = ovhsync_GetNameservers(domain_params('active.example'));
check('GetNameservers: ns1/ns2 from the nameServer endpoints', $result === array('ns1' => 'ns-a.dns.example', 'ns2' => 'ns-b.dns.example'), show($result));
$authTimes = count(array_filter(array_slice(requests(), $before), function ($r) { return $r['path'] === '/1.0/auth/time'; }));
check('GetNameservers: one /auth/time reading for all its calls', $authTimes === 1, (string) $authTimes);
$result = ovhsync_GetNameservers(domain_params('many-ns.example'));
check('GetNameservers: caps at ns1..ns5', array_keys($result) === array('ns1', 'ns2', 'ns3', 'ns4', 'ns5')
    && $result['ns5'] === 'ns5.dns.example', show($result));
$result = ovhsync_GetNameservers(domain_params('missing.example'));
check('GetNameservers: 404 returns an error', isset($result['error']), show($result));

// --- RenewDomain ----------------------------------------------------------

$before = count(requests());
$result = ovhsync_RenewDomain(domain_params('active.example'));
check('RenewDomain: returns the manual renewal error', $result === array('error' => 'Manual renewal required at OVH'), show($result));
check('RenewDomain: makes no OVH call', count(requests()) === $before);

// --- Read-only guarantee --------------------------------------------------

$before = count(requests());
$refused = false;
try {
    ovhsync_Client(params(), 'guard-test')->post('/domain/active.example/renew', array('probe' => 1));
} catch (\Exception $e) {
    $refused = strpos($e->getMessage(), 'non-GET') !== false;
}
check('read-only: the client refuses a non-GET verb before sending', $refused);
$new = array_slice(requests(), $before);
$sentNonGet = array_filter($new, function ($r) { return $r['method'] !== 'GET'; });
check('read-only: the refused verb never reached the API', !$sentNonGet, show(array_values($sentNonGet)));

$all = requests();
$verbs = array_values(array_unique(array_map(function ($r) { return $r['method']; }, $all)));
$bodies = array_filter($all, function ($r) { return $r['bodyLength'] !== 0; });
check('read-only: every request the mock saw was GET', count($all) > 0 && $verbs === array('GET'), show($verbs));
check('read-only: no request carried a body', !$bodies, show(array_values($bodies)));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
