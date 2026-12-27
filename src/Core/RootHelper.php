<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Aufruf eines root-Helfers, der einen JSON-Auftrag über die Standardeingabe nimmt und mit JSON antwortet:
 * entweder Daten oder {"error": Kennung, "detail": Text}. Die Kennung wird hier übersetzt (<prefix>.error.<kennung>).
 */
final class RootHelper
{
    /**
     * @param array<string, mixed> $auftrag
     * @param list<string> $kennungen Fehler, für die es einen Text gibt
     * @return array<string, mixed>
     */
    public static function call(string $helfer, array $auftrag, string $prefix, array $kennungen, int $sekunden = 60): array
    {
        if (!is_executable($helfer)) {
            throw new RuntimeException(t('helper.missing', ['name' => basename($helfer)]));
        }
        $r = ProcessRunner::run(['sudo', '-n', $helfer], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], $sekunden, 4194304,
            t('helper.no_answer', ['name' => basename($helfer)]), json_encode($auftrag, JSON_THROW_ON_ERROR));
        $daten = json_decode(trim($r['output']), true);
        if (!is_array($daten)) {
            throw new RuntimeException(t('helper.no_answer', ['name' => basename($helfer)]) . ' ' . mb_substr(mb_scrub(trim($r['output'])), 0, 300));
        }
        if (isset($daten['error'])) {
            $kennung = in_array($daten['error'], $kennungen, true) ? $daten['error'] : 'request';
            throw new RuntimeException(trim(t($prefix . '.error.' . $kennung, ['detail' => mb_substr((string) ($daten['detail'] ?? ''), 0, 500)])));
        }

        return $daten;
    }
}
