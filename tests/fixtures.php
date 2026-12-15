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
 * The renew block and possibleRenewPeriod drive the operator CLI tests.
 *
 * @return array
 */
function fixture_domains()
{
    return array(
        'active.example' => array(
            'expiration' => '2027-07-08',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(
                101 => 'ns-a.dns.example',
                102 => 'ns-b.dns.example',
            ),
        ),
        'lapsed.example' => array(
            'expiration' => '2026-12-07',
            'status' => 'expired',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(201 => 'ns-a.dns.example'),
        ),
        'oddstate.example' => array(
            'expiration' => '2027-03-01',
            'status' => 'unPaid',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(301 => 'ns-a.dns.example'),
        ),
        'incoming.example' => array(
            'expiration' => '2027-11-14',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(401 => 'ns-a.dns.example'),
        ),
        'many-ns.example' => array(
            'expiration' => '2027-01-06',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(
                501 => 'ns1.dns.example',
                502 => 'ns2.dns.example',
                503 => 'ns3.dns.example',
                504 => 'ns4.dns.example',
                505 => 'ns5.dns.example',
                506 => 'ns6.dns.example',
            ),
        ),
        'auto-renew.example' => array(
            'expiration' => '2027-08-01',
            'status' => 'ok',
            'renewalType' => 'automaticV2012',
            'possibleRenewPeriod' => array(12, 24),
            'renew' => array('automatic' => true, 'manualPayment' => false, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(601 => 'ns-a.dns.example'),
        ),
        'manual.example' => array(
            'expiration' => '2027-09-02',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12, 24),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nameservers' => array(701 => 'ns-a.dns.example'),
        ),
        'deletion.example' => array(
            'expiration' => '2027-10-03',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => true),
            'nameservers' => array(801 => 'ns-a.dns.example'),
        ),
        'renew-period.example' => array(
            'expiration' => '2027-11-04',
            'status' => 'ok',
            'renewalType' => 'automaticV2012',
            'possibleRenewPeriod' => array(12, 24),
            'renew' => array('automatic' => true, 'manualPayment' => false, 'forced' => false, 'period' => 24, 'deleteAtExpiration' => false),
            'nameservers' => array(901 => 'ns-a.dns.example'),
        ),
        'bad-period.example' => array(
            'expiration' => '2027-12-05',
            'status' => 'ok',
            'renewalType' => 'automaticV2012',
            'possibleRenewPeriod' => array(12, 24),
            'renew' => array('automatic' => true, 'manualPayment' => false, 'forced' => false, 'period' => 6, 'deleteAtExpiration' => false),
            'nameservers' => array(1001 => 'ns-a.dns.example'),
        ),
        'noneditable.example' => array(
            'expiration' => '2028-01-06',
            'status' => 'ok',
            'renewalType' => 'manual',
            'possibleRenewPeriod' => array(12),
            'renew' => array('automatic' => false, 'manualPayment' => true, 'forced' => false, 'period' => 12, 'deleteAtExpiration' => false),
            'nonEditableRenew' => true,
            'nameservers' => array(1101 => 'ns-a.dns.example'),
        ),
    );
}
