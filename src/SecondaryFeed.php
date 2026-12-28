<?php
declare(strict_types=1);
namespace ZonePilot;

use RuntimeException;

final class SecondaryFeed {
    /** Validate the entire snapshot before any PowerDNS operation is attempted. */
    public static function parse(string $body, string $node): array {
        $feed = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($feed) || ($feed['version'] ?? null) !== 1
            || ($feed['complete'] ?? null) !== true || ($feed['node'] ?? null) !== $node
            || !is_array($feed['zones'] ?? null) || !array_is_list($feed['zones'])) {
            throw new RuntimeException('Invalid feed.');
        }
        $wanted = [];
        foreach ($feed['zones'] as $name) {
            if (!is_string($name) || PowerDns::fqdn($name) !== $name || isset($wanted[$name])) {
                throw new RuntimeException('Invalid or duplicate zone.');
            }
            $wanted[$name] = true;
        }
        return $wanted;
    }
}
