<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Beziworld\Ksef\Exceptions\KsefException;

/**
 * Encrypted package of a batch session.
 *
 * The invoices are zipped, the ZIP is split binary into parts of at most
 * 100 MB (before encryption) and every part is encrypted with AES-256-CBC
 * using the session key and IV. KSeF accepts at most 50 parts and 5 GB.
 */
final readonly class BatchPackage
{
    public const int MAX_PART_SIZE = 100_000_000;

    public const int MAX_PARTS = 50;

    public const int MAX_PACKAGE_SIZE = 5_000_000_000;

    /**
     * @param list<array{ordinalNumber: int, content: string}> $parts Encrypted parts.
     * @param array<string, string> $invoiceHashes Base64 SHA-256 of every invoice keyed by its file name in the ZIP.
     */
    private function __construct(
        public int $size,
        public string $hash,
        public array $parts,
        #[\SensitiveParameter]
        public string $symmetricKey,
        public string $initializationVector,
        public array $invoiceHashes,
    ) {}

    /**
     * @param array<array-key, string> $invoices Invoice XML documents; string keys are used as file names.
     * @param int $partSize Maximum size of one part before encryption.
     */
    public static function create(array $invoices, int $partSize = self::MAX_PART_SIZE): self
    {
        if ($invoices === []) {
            throw new KsefException('A batch package needs at least one invoice.');
        }

        $files = [];
        $hashes = [];
        $number = 0;

        foreach ($invoices as $name => $xml) {
            $number++;
            $file = is_string($name) && $name !== '' ? (str_ends_with(strtolower($name), '.xml') ? $name : $name . '.xml') : sprintf('invoice-%05d.xml', $number);

            if (isset($files[$file])) {
                throw new KsefException(sprintf('The batch package already contains a file named "%s".', $file));
            }

            $files[$file] = $xml;
            $hashes[$file] = Crypto::sha256($xml);
        }

        $zip = Zip::create($files);
        $size = strlen($zip);
        $partSize = max(1, min($partSize, self::MAX_PART_SIZE));
        $count = (int) ceil($size / $partSize);

        if ($size > self::MAX_PACKAGE_SIZE || $count > self::MAX_PARTS) {
            throw new KsefException('The batch package exceeds the KSeF limits (50 parts of 100 MB, 5 GB in total); split the invoices into several batches.');
        }

        $key = random_bytes(32);
        $iv = random_bytes(16);
        $parts = [];

        // Equal parts, as in the official clients: ceil(size / count) bytes each.
        $length = (int) ceil($size / $count);

        for ($index = 0; $index < $count; $index++) {
            $parts[] = ['ordinalNumber' => $index + 1, 'content' => Crypto::aesEncrypt(substr($zip, $index * $length, $length), $key, $iv)];
        }

        return new self($size, Crypto::sha256($zip), $parts, $key, $iv, $hashes);
    }

    /**
     * The batchFile section of the request that opens the batch session.
     *
     * @return array<string, mixed>
     */
    public function batchFile(): array
    {
        return [
            'fileSize' => $this->size,
            'fileHash' => $this->hash,
            'fileParts' => array_map(static fn(array $part): array => [
                'ordinalNumber' => $part['ordinalNumber'],
                'fileSize' => strlen($part['content']),
                'fileHash' => Crypto::sha256($part['content']),
            ], $this->parts),
        ];
    }
}
