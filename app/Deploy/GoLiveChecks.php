<?php

namespace App\Deploy;

use App\Slack\PlanPostMessage;

/**
 * What `milly:doctor` judges about the machine at home (MM-10), as plain values in
 * and sentences out, so each judgement is unit-tested without a container.
 *
 * Every check returns the problems it found, each a sentence a person can act on.
 * An empty list is a pass.
 */
final class GoLiveChecks
{
    /** The password .env.example ships, which nobody should be running on. */
    public const DEV_DB_PASSWORD = 'milly-dev-password';

    public const DEV_DB_ROOT_PASSWORD = 'milly-dev-root-password';

    /**
     * Is the app on the home network or the household's tailnet, and only there, and
     * do the Slack links point at it?
     *
     * A Tailscale address (100.64.0.0/10) is allowed: the household chose to reach the
     * app over Tailscale, with no login, after MM-10 (docs/decisions.md). Anything else
     * that is not a home-network address is not.
     *
     * @return array<int, string>
     */
    public static function address(string $appUrl, string $bindAddress, string $appPort): array
    {
        $problems = [];
        $bindAddress = trim($bindAddress);
        $host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        $urlPort = (string) (parse_url($appUrl, PHP_URL_PORT) ?? (str_starts_with(strtolower($appUrl), 'https:') ? 443 : 80));

        if ($bindAddress === '' || $bindAddress === '0.0.0.0' || $bindAddress === '::') {
            $problems[] = 'The web port is published on every network this machine is on (APP_BIND_ADDRESS is not set). '
                .'Set APP_BIND_ADDRESS in .env to its address on the home network or on Tailscale, so the app is not reachable on any other: '
                .'a guest network, or the internet over IPv6.';
        } elseif (! self::isHomeNetworkAddress($bindAddress) && ! self::isTailnetAddress($bindAddress)) {
            $problems[] = "APP_BIND_ADDRESS is {$bindAddress}, which is neither a home-network address (192.168.x.x, 10.x.x.x or 172.16-31.x.x) nor a Tailscale one (100.64-127.x.x). "
                .'There is no login, so the app must only be published on the home network or the household\'s tailnet.';
        }

        if ($host === '' || $host === 'localhost' || str_starts_with($host, '127.') || $host === '[::1]') {
            $problems[] = "APP_URL is {$appUrl}, so the link in each Slack post opens the phone's own address, not this machine. "
                .'Set it to http://<this machine\'s LAN address>:'.$appPort.'.';
        } elseif (filter_var($host, FILTER_VALIDATE_IP) !== false && ! self::isHomeNetworkAddress($host) && ! self::isTailnetAddress($host)) {
            $problems[] = "APP_URL points at {$host}, which is neither a home-network nor a Tailscale address. There is no login, so the link should be the address the app is published on.";
        } elseif (filter_var($bindAddress, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP) !== false
            && $bindAddress !== '0.0.0.0' && $host !== $bindAddress) {
            $problems[] = "APP_URL points at {$host} but the port is published on {$bindAddress}, so the links in the Slack posts lead nowhere. Make them the same address.";
        }

        if ($host !== '' && $urlPort !== trim($appPort)) {
            $problems[] = "APP_URL uses port {$urlPort} but the app is published on port {$appPort}. Make them the same, so the links work.";
        }

        return $problems;
    }

    /**
     * Where the app can be reached from, in words, for `milly:doctor`.
     */
    public static function reach(string $bindAddress): string
    {
        return match (true) {
            self::isTailnetAddress($bindAddress) => 'devices on your tailnet, at home or away. Keep Tailscale Funnel off for this port, and limit it to the household\'s devices in the Tailscale ACLs.',
            self::isHomeNetworkAddress($bindAddress) => 'devices on the home wifi only.',
            default => 'every network this machine is on.',
        };
    }

    /**
     * A Tailscale address, from 100.64.0.0/10.
     */
    public static function isTailnetAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && PlanPostMessage::isTailnetHost($address);
    }

    /**
     * A private (RFC 1918) IPv4 address: what a home router hands out.
     */
    public static function isHomeNetworkAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false
            && ! str_starts_with($address, '127.');
    }

    /**
     * Are the database passwords the household's own?
     *
     * @return array<int, string>
     */
    public static function databasePasswords(?string $password, ?string $rootPassword): array
    {
        $problems = [];

        if (trim((string) $password) === '' || $password === self::DEV_DB_PASSWORD) {
            $problems[] = 'DB_PASSWORD is still the development password from .env.example. The README, "Changing a secret", says how to change it on a database that already has data.';
        }

        if ($rootPassword !== null && (trim($rootPassword) === '' || $rootPassword === self::DEV_DB_ROOT_PASSWORD)) {
            $problems[] = 'DB_ROOT_PASSWORD is still the development password from .env.example. The README, "Changing a secret", says how to change it.';
        }

        return $problems;
    }

    /**
     * Is the app showing its insides on an error? With no login, anyone on the wifi
     * would see them.
     *
     * @return array<int, string>
     */
    public static function debug(bool $debug, string $environment): array
    {
        $problems = [];

        if ($debug) {
            $problems[] = 'APP_DEBUG is true, so an error page shows the app\'s insides to anyone on the wifi. Set APP_DEBUG=false in .env.';
        }

        if ($environment !== 'production') {
            $problems[] = "APP_ENV is {$environment}. Set APP_ENV=production in .env, so a destructive command like `make fresh` asks before it wipes the household's data.";
        }

        return $problems;
    }
}
