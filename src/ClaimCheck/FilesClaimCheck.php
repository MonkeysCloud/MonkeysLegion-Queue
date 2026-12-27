<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\ClaimCheck;

use InvalidArgumentException;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\Visibility;
use RuntimeException;

/** Opt-in storage for payload bytes that should not travel through the queue. */
final readonly class FilesClaimCheck
{
    public function __construct(
        private StorageInterface $storage,
        private int $maxBytes = 16_777_216,
    ) {
        if ($maxBytes < 1 || $maxBytes === PHP_INT_MAX) {
            throw new InvalidArgumentException('Claim check size limit must be positive and below PHP_INT_MAX.');
        }
    }

    public function store(string $payload): string
    {
        if (strlen($payload) > $this->maxBytes) {
            throw new InvalidArgumentException('Claim check payload exceeds the size limit.');
        }

        $id = bin2hex(random_bytes(32));
        if (!$this->storage->put($this->path($id), $payload, ['visibility' => Visibility::Private])) {
            throw new RuntimeException('Could not store the claim check payload.');
        }

        return 'v1.' . $id . '.' . hash('sha256', $payload);
    }

    /** Reads without consuming the object, so another delivery can retry. */
    public function read(string $reference): string
    {
        [$id, $digest] = $this->parse($reference);
        $stream = $this->storage->getStream($this->path($id));
        if ($stream === null) {
            throw new RuntimeException('Claim check payload is missing.');
        }

        try {
            $payload = stream_get_contents($stream, $this->maxBytes + 1);
        } finally {
            fclose($stream);
        }

        if ($payload === false || strlen($payload) > $this->maxBytes) {
            throw new RuntimeException('Could not read claim check payload within the size limit.');
        }
        if (!hash_equals($digest, hash('sha256', $payload))) {
            throw new RuntimeException('Claim check payload checksum mismatch.');
        }

        return $payload;
    }

    /** The caller must ensure no queued or replayable delivery still needs the object. */
    public function delete(string $reference): void
    {
        [$id] = $this->parse($reference);
        if (!$this->storage->delete($this->path($id))) {
            throw new RuntimeException('Could not delete the claim check payload.');
        }
    }

    private function path(string $id): string
    {
        return 'queue-claim-check/v1/' . $id;
    }

    /** @return array{string, string} */
    private function parse(string $reference): array
    {
        if (preg_match('/\Av1\.([a-f0-9]{64})\.([a-f0-9]{64})\z/', $reference, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid claim check reference.');
        }

        return [$matches[1], $matches[2]];
    }
}
