<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Schreibt ein ZIP-Archiv aus schon geöffneten Dateien.
 *
 * ZipArchive öffnet jede Datei erst beim Schließen und über ihren Pfad. In einem Ordner, in dem auch die Webseite
 * schreiben darf, ließe sie sich bis dahin gegen eine Verknüpfung tauschen, etwa auf die Datenbank des Panels, und läge
 * dann im Archiv. Hier wird aus der Datei gelesen, die SafeFiles geöffnet und geprüft hat.
 *
 * Ohne ZIP64: höchstens 65535 Einträge und knapp 4 GB. Das Panel setzt seine Grenzen darunter.
 */
final class ZipWriter
{
    public const MAX_ENTRIES = 50000;
    public const MAX_BYTES = 2147483648;

    private string $directory = '';
    private int $entries = 0;
    private int $offset = 0;
    private int $total = 0;

    /** @param resource $target beschreibbar und durchsuchbar */
    public function __construct(private $target)
    {
    }

    /** @param resource $source */
    public function file(string $name, $source, int $modified): void
    {
        $start = $this->offset;
        $this->local($name, 8, $modified);
        $crc = hash_init('crc32b');
        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
        $size = 0;
        $packed = 0;
        while (!feof($source)) {
            $bytes = fread($source, 262144);
            if ($bytes === false) {
                throw new RuntimeException(t('zip.read_failed', ['name' => $name]));
            }
            $size += strlen($bytes);
            $this->total += strlen($bytes);
            if ($this->total > self::MAX_BYTES) {
                throw new RuntimeException(t('zip.too_large', ['size' => bytes_text(self::MAX_BYTES)]));
            }
            hash_update($crc, $bytes);
            $packed += $this->write((string) deflate_add($deflate, $bytes, ZLIB_NO_FLUSH));
        }
        $packed += $this->write((string) deflate_add($deflate, '', ZLIB_FINISH));
        $sum = (int) hexdec(hash_final($crc));
        // Prüfsumme und Größen stehen erst jetzt fest
        fseek($this->target, $start + 14);
        fwrite($this->target, pack('VVV', $sum, $packed, $size));
        fseek($this->target, $this->offset);
        $this->entry($name, 8, $modified, $sum, $packed, $size, 0100644, $start);
    }

    public function directory(string $name, int $modified): void
    {
        $start = $this->offset;
        $name = rtrim($name, '/') . '/';
        $this->local($name, 0, $modified);
        $this->entry($name, 0, $modified, 0, 0, 0, 0040755, $start);
    }

    public function finish(): void
    {
        $start = $this->offset;
        $this->write($this->directory);
        $this->write(pack('VvvvvVVv', 0x06054b50, 0, 0, $this->entries, $this->entries, strlen($this->directory), $start, 0));
        fflush($this->target);
    }

    private function local(string $name, int $method, int $modified): void
    {
        if (++$this->entries > self::MAX_ENTRIES) {
            throw new RuntimeException(t('zip.too_many', ['count' => self::MAX_ENTRIES]));
        }
        // 0x0800: Namen sind UTF-8
        $this->write(pack('VvvvVVVVvv', 0x04034b50, 20, 0x0800, $method, self::dos($modified), 0, 0, 0, strlen($name), 0) . $name);
    }

    private function entry(string $name, int $method, int $modified, int $crc, int $packed, int $size, int $mode, int $start): void
    {
        $this->directory .= pack('VvvvvVVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0x0800, $method, self::dos($modified), $crc, $packed, $size,
            strlen($name), 0, 0, 0, 0, $mode << 16, $start) . $name;
    }

    private function write(string $bytes): int
    {
        if ($bytes !== '' && fwrite($this->target, $bytes) !== strlen($bytes)) {
            throw new RuntimeException(t('zip.write_failed'));
        }
        $this->offset += strlen($bytes);

        return strlen($bytes);
    }

    private static function dos(int $time): int
    {
        $d = getdate(max($time, 315532800));

        return (($d['year'] - 1980) << 25) | ($d['mon'] << 21) | ($d['mday'] << 16) | ($d['hours'] << 11) | ($d['minutes'] << 5) | ($d['seconds'] >> 1);
    }
}
