<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Beziworld\Ksef\Exceptions\KsefException;

/**
 * Minimal in-memory ZIP writer for batch session packages.
 *
 * Entries are deflated when ext-zlib is available and stored otherwise.
 * ZIP64 is not written, so the archive and each entry must stay below 4 GiB;
 * KSeF itself limits a batch package to 5 GB and an invoice to a few MB.
 */
final class Zip
{
    private const int LIMIT = 0xFFFFFFFF;

    /**
     * @param array<array-key, string> $files Contents keyed by the entry name (PHP turns numeric names into integer keys).
     */
    public static function create(array $files): string
    {
        $archive = '';
        $directory = '';
        $deflate = function_exists('gzdeflate');

        foreach ($files as $name => $content) {
            $name = (string) $name;
            $compressed = $deflate ? gzdeflate($content, 6) : false;
            $method = $compressed !== false ? 8 : 0;
            $data = $compressed !== false ? $compressed : $content;
            $crc = crc32($content);
            $offset = strlen($archive);

            if ($offset > self::LIMIT || strlen($content) > self::LIMIT) {
                throw new KsefException('The batch package exceeds the 4 GiB ZIP limit; split the invoices into several batches.');
            }

            // Version 2.0, UTF-8 file names (bit 11), DOS time 00:00 on 1980-01-01.
            $common = pack('vvvvvVVVvv', 20, 0x0800, $method, 0, 0x21, $crc, strlen($data), strlen($content), strlen($name), 0);

            $archive .= "PK\x03\x04" . $common . $name . $data;
            $directory .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        }

        if (strlen($archive) > self::LIMIT) {
            throw new KsefException('The batch package exceeds the 4 GiB ZIP limit; split the invoices into several batches.');
        }

        return $archive . $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($directory), strlen($archive), 0);
    }
}
