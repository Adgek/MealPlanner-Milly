<?php

use App\Deploy\GoLiveChecks;

/*
 * What `milly:doctor` judges about the machine at home (MM-10). Plain values in,
 * sentences out.
 */

describe('the address', function () {
    it('passes a LAN-bound port with the Slack links pointing at it', function () {
        expect(GoLiveChecks::address('http://192.168.1.50:8000', '192.168.1.50', '8000'))->toBe([]);
    });

    it('says when the port is published on every network', function () {
        expect(GoLiveChecks::address('http://192.168.1.50:8000', '0.0.0.0', '8000'))
            ->toHaveCount(1)
            ->and(GoLiveChecks::address('http://192.168.1.50:8000', '', '8000')[0])
            ->toContain('published on every network');
    });

    it('says when the port is bound to an address outside the home network', function () {
        // A Tailscale address: reachable from wherever the tailnet is.
        expect(GoLiveChecks::address('http://100.87.88.85:8000', '100.87.88.85', '8000'))
            ->toHaveCount(2)
            ->and(GoLiveChecks::address('http://100.87.88.85:8000', '100.87.88.85', '8000')[0])
            ->toContain('100.87.88.85, which is not a home-network address');
    });

    it('says when the Slack links would open the phone itself', function () {
        $problems = GoLiveChecks::address('http://localhost:8000', '192.168.1.50', '8000');

        expect($problems)->toHaveCount(1)
            ->and($problems[0])->toContain("opens the phone's own address");
    });

    it('says when the links and the port disagree, as after a router change', function () {
        expect(GoLiveChecks::address('http://192.168.1.50:8000', '192.168.0.23', '8000')[0])
            ->toContain('APP_URL points at 192.168.1.50 but the port is published on 192.168.0.23')
            ->and(GoLiveChecks::address('http://192.168.1.50:8080', '192.168.1.50', '8000')[0])
            ->toContain('APP_URL uses port 8080 but the app is published on port 8000');
    });

    it('takes a host name for the links at its word', function () {
        expect(GoLiveChecks::address('http://milly.lan:8000', '192.168.1.50', '8000'))->toBe([]);
    });

    it('knows the home-network ranges', function () {
        expect(GoLiveChecks::isHomeNetworkAddress('192.168.1.50'))->toBeTrue()
            ->and(GoLiveChecks::isHomeNetworkAddress('10.0.0.8'))->toBeTrue()
            ->and(GoLiveChecks::isHomeNetworkAddress('172.20.1.1'))->toBeTrue()
            ->and(GoLiveChecks::isHomeNetworkAddress('172.32.1.1'))->toBeFalse()
            ->and(GoLiveChecks::isHomeNetworkAddress('100.87.88.85'))->toBeFalse()
            ->and(GoLiveChecks::isHomeNetworkAddress('8.8.8.8'))->toBeFalse()
            ->and(GoLiveChecks::isHomeNetworkAddress('127.0.0.1'))->toBeFalse()
            ->and(GoLiveChecks::isHomeNetworkAddress('fd00::1'))->toBeFalse();
    });
});

describe('the secrets and safety', function () {
    it('says when the database passwords are the development ones', function () {
        expect(GoLiveChecks::databasePasswords('milly-dev-password', 'milly-dev-root-password'))->toHaveCount(2)
            ->and(GoLiveChecks::databasePasswords('a-real-one', 'another-real-one'))->toBe([])
            ->and(GoLiveChecks::databasePasswords('', 'another-real-one')[0])->toContain('DB_PASSWORD');
    });

    it('wants debug pages off and production on', function () {
        expect(GoLiveChecks::debug(false, 'production'))->toBe([])
            ->and(GoLiveChecks::debug(true, 'production')[0])->toContain('APP_DEBUG is true')
            ->and(GoLiveChecks::debug(false, 'local')[0])->toContain('APP_ENV is local');
    });
});
