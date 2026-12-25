<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Einzelne DNS-Einträge ergänzen und löschen, gemeinsam für DnsController und REST-API.
 * Ob das Konto die Zone bedienen darf, prüft der Aufrufer (CustomerAccess).
 */
final class DnsActions
{
    public static function addRecord(PowerDns $api, string $zone, string $type, string $name, string $content, string $ttl): void
    {
        $type = strtoupper(trim($type));
        $record = DnsRecords::recordName($zone, trim($name));
        $seconds = DnsRecords::ttl($ttl === '' ? DnsRecords::TTL_DEFAULT : $ttl);
        $value = in_array($type, DnsRecords::TYPES, true) ? DnsRecords::content($type, $content) : null;
        if ($record === null || $seconds === null || $value === null) {
            throw new RuntimeException(t('dns.invalid_record'));
        }

        $current = self::contentsOf($api->zone($zone), $record, $type);
        $contents = $current['contents'];
        if (!in_array($value, $contents, true)) {
            $contents[] = $value;
        }
        $api->patch($zone, [DnsRecords::ersetzen($record, $type, $current['ttl'] ?? $seconds, $contents)]);
        AuditLog::record('dns_record_changed', $record . ' ' . $type);
    }

    /**
     * Einen Wert ersetzen, in einem Schritt: Löschen und neu anlegen ließe die Zone
     * dazwischen ohne Eintrag. Name und bisheriger Inhalt genau so, wie die Zone sie
     * führt. Die TTL gilt für alle Werte dieses Namens und Typs.
     */
    public static function updateRecord(PowerDns $api, string $zone, string $type, string $name, string $content,
        string $newContent, string $ttl): void
    {
        $type = strtoupper(trim($type));
        $seconds = DnsRecords::ttl($ttl === '' ? DnsRecords::TTL_DEFAULT : $ttl);
        $value = in_array($type, DnsRecords::TYPES, true) ? DnsRecords::content($type, $newContent) : null;
        if ((!str_ends_with($name, '.' . $zone) && $name !== $zone) || $seconds === null || $value === null) {
            throw new RuntimeException(t('dns.invalid_record'));
        }

        $contents = self::replaced(self::contentsOf($api->zone($zone), $name, $type)['contents'], $content, $value);
        if ($contents === null) {
            throw new RuntimeException(t('dns.record_missing'));
        }
        $api->patch($zone, [DnsRecords::ersetzen($name, $type, $seconds, $contents)]);
        AuditLog::record('dns_record_changed', $name . ' ' . $type);
    }

    /**
     * @param list<string> $contents
     * @return list<string>|null null, wenn es den bisherigen Wert nicht mehr gibt
     */
    public static function replaced(array $contents, string $old, string $new): ?array
    {
        if (!in_array($old, $contents, true)) {
            return null;
        }

        return array_values(array_unique(array_map(static fn (string $c): string => $c === $old ? $new : $c, $contents)));
    }

    /** Name und Inhalt genau so, wie die Zone sie führt. */
    public static function deleteRecord(PowerDns $api, string $zone, string $type, string $name, string $content): void
    {
        $type = strtoupper(trim($type));
        if ((!str_ends_with($name, '.' . $zone) && $name !== $zone) || !in_array($type, DnsRecords::TYPES, true)) {
            throw new RuntimeException(t('dns.invalid_record'));
        }

        $current = self::contentsOf($api->zone($zone), $name, $type);
        if (!in_array($content, $current['contents'], true)) {
            throw new RuntimeException(t('dns.record_missing'));
        }
        $rest = array_values(array_filter($current['contents'], static fn (string $c): bool => $c !== $content));
        $api->patch($zone, [$rest === []
            ? DnsRecords::loeschen($name, $type)
            : DnsRecords::ersetzen($name, $type, $current['ttl'] ?? DnsRecords::TTL_DEFAULT, $rest)]);
        AuditLog::record('dns_record_changed', $name . ' ' . $type);
    }

    /**
     * @param list<array<string, mixed>> $rrsets
     * @return array{contents: list<string>, ttl: ?int}
     */
    public static function contentsOf(array $rrsets, string $name, string $type): array
    {
        foreach ($rrsets as $rrset) {
            if (($rrset['name'] ?? '') === $name && ($rrset['type'] ?? '') === $type) {
                return ['contents' => array_map(static fn (mixed $r): string => (string) ($r['content'] ?? ''),
                    array_values((array) ($rrset['records'] ?? []))), 'ttl' => (int) ($rrset['ttl'] ?? 0) ?: null];
            }
        }

        return ['contents' => [], 'ttl' => null];
    }
}
