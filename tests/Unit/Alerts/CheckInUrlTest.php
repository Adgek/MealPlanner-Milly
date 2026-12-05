<?php

use App\Alerts\CheckIn;

/*
 * What counts as a usable ping URL (MM-10). An empty one is "not set up", which is
 * allowed; anything else has to be a web address the service handed out.
 */

it('takes an empty URL as not set up, not as a problem', function () {
    expect(CheckIn::isSetUp(null))->toBeFalse()
        ->and(CheckIn::isSetUp('  '))->toBeFalse()
        ->and(CheckIn::problemWith('', 'MISSED_POST_PING_URL'))->toBeNull();
});

it('accepts a ping URL', function () {
    expect(CheckIn::isSetUp('https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d'))->toBeTrue()
        ->and(CheckIn::problemWith('https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d', 'MISSED_POST_PING_URL'))->toBeNull()
        ->and(CheckIn::problemWith('http://192.168.1.20:8000/ping/abc', 'MISSED_POST_PING_URL'))->toBeNull();
});

it('names the setting when the URL is a placeholder or not a web address', function () {
    expect(CheckIn::problemWith('https://hc-ping.com/replace-with-your-check', 'MISSED_POST_PING_URL'))
        ->toContain('MISSED_POST_PING_URL in .env is still the placeholder')
        ->and(CheckIn::problemWith('hc-ping.com/abc', 'MISSED_BACKUP_PING_URL'))
        ->toContain('MISSED_BACKUP_PING_URL in .env is not a web address')
        ->and(CheckIn::problemWith('ftp://example.com/x', 'MISSED_POST_PING_URL'))
        ->toContain('is not a web address');
});

it('takes the URL, and its secret path, out of a message', function () {
    $checkIn = new CheckIn('https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d', 'MISSED_POST_PING_URL');

    expect($checkIn->withoutTheUrl('cURL error 6: Could not resolve host: hc-ping.com for https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d'))
        ->toBe('cURL error 6: Could not resolve host: hc-ping.com for <MISSED_POST_PING_URL>')
        ->and($checkIn->withoutTheUrl('POST /5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d failed'))
        ->toBe('POST <MISSED_POST_PING_URL> failed');
});
