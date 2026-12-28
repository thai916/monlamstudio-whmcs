<?php
/**
 * Billing due date for WordPress sites: contract v1 (pure logic, no WHMCS, no database).
 *   php tests/billing_due/run.php
 */
define('WHMCS', true);
require dirname(__DIR__) . '/quick_pay/unit/harness.php';
require dirname(__DIR__, 2) . '/modules/addons/monlam_studio_whmcs/features/billing_due/lib/Contract.php';

use MonlamStudioWhmcs\BillingDue\Contract;

group('Domain');
t('normalises stored domains', function () {
    foreach (['Example.org', 'www.example.org', 'https://www.Example.org:8443/path?x#y', ' example.org. ', 'http://example.org'] as $in) {
        eq('example.org', Contract::normaliseDomain($in), $in);
    }
    eq('sub.example.org', Contract::normaliseDomain('sub.example.org'));
    eq('wwwexample.org', Contract::normaliseDomain('wwwexample.org'));
    eq('', Contract::normaliseDomain(''));
});

group('Request');
$good = ['v' => 1, 'domain' => 'example.org', 'ts' => 1767000000, 'sig' => str_repeat('a', 64)];
t('accepts a well-formed request', function () use ($good) {
    eq(['domain' => 'example.org', 'ts' => 1767000000, 'sig' => $good['sig']], Contract::parse(json_encode($good)));
});
t('rejects anything malformed', function () use ($good) {
    foreach (['', '[]', 'null', '1', '"x"', '{', '{"v":1}'] as $body) {
        eq(null, Contract::parse($body), $body);
    }
    $bad = [['v' => 2], ['v' => '1'], ['v' => true], ['ts' => '1767000000'], ['ts' => 1.5], ['sig' => 5], ['sig' => null], ['domain' => ['a']], ['domain' => ''],
        ['domain' => 'Example.org'], ['domain' => 'www.example.org'], ['domain' => 'example.org:80'], ['domain' => 'example.org/x'], ['domain' => 'https://example.org'],
        ['domain' => "example.org\n"], ['domain' => 'exa%mple.org'], ['domain' => 'example.org.'], ['domain' => str_repeat('a', 254)]];
    foreach ($bad as $change) {
        eq(null, Contract::parse(json_encode(array_merge($good, $change))), json_encode($change));
    }
});
t('time window is 300 seconds either way, inclusive', function () {
    eq([true, true, false, false], [Contract::isFresh(700, 1000), Contract::isFresh(1300, 1000), Contract::isFresh(699, 1000), Contract::isFresh(1301, 1000)]);
    eq([false, false], [Contract::isFresh(PHP_INT_MAX, 1000), Contract::isFresh(PHP_INT_MIN, 1000)]);
});
t('signature is hex HMAC-SHA256 of domain, line feed, ts with the key as text', function () {
    $key = str_repeat('0123456789abcdef', 4);
    // computed independently: printf 'example.org\n1767000000' | openssl dgst -sha256 -hmac <key>
    $expected = 'ac9494e01b1888a29566f4a65d56ff23ae75260d35e20f3cd99b39f76458111c';
    eq($expected, Contract::sign('example.org', 1767000000, $key));
    ok(Contract::verify('example.org', 1767000000, $expected, $key));
    ok(!Contract::verify('example.org', 1767000001, $expected, $key));
    ok(!Contract::verify('example.com', 1767000000, $expected, $key));
    ok(!Contract::verify('example.org', 1767000000, '', $key));
    ok(!Contract::verify('example.org', 1767000000, Contract::sign('example.org', 1767000000, ''), ''), 'an unreadable key never verifies');
});

group('Due date');
t('no due date for free, one-time and empty dates', function () {
    foreach ([['0000-00-00', 'Annually'], ['', 'Annually'], [null, 'Annually'], ['2027-02-30', 'Annually'], ['2027-01-15', 'Free Account'], ['2027-01-15', 'One Time'], ['2027-01-15', 'onetime']] as $c) {
        eq(null, Contract::dueDate($c[0], $c[1]), json_encode($c));
    }
    eq('2027-01-15', Contract::dueDate('2027-01-15', 'Annually'));
    eq('2027-01-15', Contract::dueDate('2027-01-15 00:00:00', 'Monthly'));
});
t('days are calendar days, negative when overdue', function () {
    eq([18, 0, -1, 366], [Contract::daysUntil('2027-01-15', '2026-12-28'), Contract::daysUntil('2026-12-28', '2026-12-28'),
        Contract::daysUntil('2026-12-27', '2026-12-28'), Contract::daysUntil('2029-01-01', '2028-01-01')]);
});
t('show follows the mode and its window', function () {
    eq([true, true], [Contract::show('always', 900), Contract::show('always', null)]);
    eq([true, false, true, false], [Contract::show('1_month', 31), Contract::show('1_month', 32), Contract::show('1_month', -5), Contract::show('1_month', null)]);
    eq([true, false], [Contract::show('2_months', 62), Contract::show('2_months', 63)]);
    eq([false, false], [Contract::show('off', 1), Contract::show('nonsense', 1)]);
});

group('Monthly services');
t('in the window modes a monthly service is shown only while an invoice is unpaid', function () {
    foreach (['1_month', '2_months'] as $mode) {
        eq([false, true, false], [Contract::show($mode, 20, 'Monthly', false), Contract::show($mode, 20, 'Monthly', true), Contract::show($mode, 90, 'Monthly', true)], $mode);
        foreach (['Quarterly', 'Semi-Annually', 'Annually'] as $cycle) {
            ok(Contract::show($mode, 20, $cycle, false), "$mode $cycle");
        }
    }
    eq([true, false], [Contract::show('always', 20, 'Monthly', false), Contract::show('off', 20, 'Monthly', true)]);
});
finish();
