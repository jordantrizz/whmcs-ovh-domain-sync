<?php
/**
 * Shared fixtures for the mock OVH API and the test runner.
 *
 * Placeholder credentials and reserved .example names only: nothing here is
 * a real key, client domain or nameserver.
 */

define('FIXTURE_APP_KEY', 'fixture-app-key');
define('FIXTURE_APP_SECRET', 'fixture-app-secret-value');
define('FIXTURE_CONSUMER', 'fixture-consumer-value');

/**
 * Domains in the mock account, keyed by name.
 *
 * Nameservers are keyed by OVH id; the API lists the ids, then each id's host.
 *
 * @return array
 */
function fixture_domains()
{
    return array(
        'active.example' => array(
            'expiration' => '2027-07-08',
            'status' => 'ok',
            'nameservers' => array(
                101 => 'ns-a.dns.example',
                102 => 'ns-b.dns.example',
            ),
        ),
        'lapsed.example' => array(
            'expiration' => '2026-12-07',
            'status' => 'expired',
            'nameservers' => array(201 => 'ns-a.dns.example'),
        ),
        'oddstate.example' => array(
            'expiration' => '2027-03-01',
            'status' => 'unPaid',
            'nameservers' => array(301 => 'ns-a.dns.example'),
        ),
        'incoming.example' => array(
            'expiration' => '2027-11-14',
            'status' => 'ok',
            'nameservers' => array(401 => 'ns-a.dns.example'),
        ),
        'many-ns.example' => array(
            'expiration' => '2027-01-06',
            'status' => 'ok',
            'nameservers' => array(
                501 => 'ns1.dns.example',
                502 => 'ns2.dns.example',
                503 => 'ns3.dns.example',
                504 => 'ns4.dns.example',
                505 => 'ns5.dns.example',
                506 => 'ns6.dns.example',
            ),
        ),
    );
}
