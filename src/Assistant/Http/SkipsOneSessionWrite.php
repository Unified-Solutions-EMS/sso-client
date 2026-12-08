<?php

namespace Unified\SsoClient\Assistant\Http;

use Illuminate\Session\Store;
use SessionHandlerInterface;

/**
 * Stands in for a session's storage for the rest of one request: the write
 * Laravel makes when the request ends is dropped, and the real storage is
 * put back. See KeepSessionWritesOfOtherRequests.
 */
class SkipsOneSessionWrite implements SessionHandlerInterface
{
    public function __construct(private Store $session, private SessionHandlerInterface $storage) {}

    public function write(string $id, string $data): bool
    {
        $this->session->setHandler($this->storage);

        return true;
    }

    public function open(string $path, string $name): bool
    {
        return $this->storage->open($path, $name);
    }

    public function close(): bool
    {
        return $this->storage->close();
    }

    public function read(string $id): string|false
    {
        return $this->storage->read($id);
    }

    public function destroy(string $id): bool
    {
        return $this->storage->destroy($id);
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->storage->gc($max_lifetime);
    }
}
