<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Unit\ClaimCheck;

use InvalidArgumentException;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\Driver\MemoryDriver;
use MonkeysLegion\Files\Visibility;
use MonkeysLegion\Queue\ClaimCheck\FilesClaimCheck;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FilesClaimCheckTest extends TestCase
{
    public function testBinaryPayloadIsPrivateAndCanBeRetriedUntilExplicitDeletion(): void
    {
        $storage = new MemoryDriver(Visibility::Public);
        $claims = new FilesClaimCheck($storage, 4);
        $payload = "\x00\xFFok";
        $ref = $claims->store($payload);
        self::assertSame(132, strlen($ref));
        self::assertNotSame($ref, $claims->store($payload));
        self::assertSame($payload, $claims->read($ref));
        self::assertSame(Visibility::Private, $storage->visibility($this->path($ref)));
        self::assertSame('', $claims->read($claims->store('')));
        $claims->delete($ref);
        $claims->delete($ref);
        $this->expectExceptionMessage('payload is missing');
        $claims->read($ref);
    }

    public function testRejectsMalformedReferenceBeforeContactingStorage(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::never())->method('getStream');
        $this->expectException(InvalidArgumentException::class);
        (new FilesClaimCheck($storage))->read('v1../../secret');
    }

    public function testRejectsOversizedWriteBeforeContactingStorage(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::never())->method('put');
        $this->expectException(InvalidArgumentException::class);
        (new FilesClaimCheck($storage, 1))->store('ab');
    }

    public function testDetectsChangedContents(): void
    {
        $storage = new MemoryDriver();
        $claims = new FilesClaimCheck($storage, 4);
        $ref = $claims->store('abcd');
        $storage->put($this->path($ref), 'dcba');
        $this->expectExceptionMessage('checksum mismatch');
        $claims->read($ref);
    }

    public function testOversizedReadClosesTheStream(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, 'abcd');
        rewind($stream);
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('getStream')->willReturn($stream);
        $ref = 'v1.' . str_repeat('a', 64) . '.' . hash('sha256', 'abcd');
        $this->expectExceptionMessage('within the size limit');
        try {
            (new FilesClaimCheck($storage, 3))->read($ref);
        } finally {
            self::assertFalse(is_resource($stream));
        }
    }

    public function testFailedStoreDoesNotReturnAReference(): void
    {
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('put')->willReturn(false);
        $this->expectException(RuntimeException::class);
        (new FilesClaimCheck($storage))->store('a');
    }

    private function path(string $ref): string
    {
        return 'queue-claim-check/v1/' . explode('.', $ref)[1];
    }
}
