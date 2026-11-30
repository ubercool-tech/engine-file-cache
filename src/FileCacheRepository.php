<?php

namespace Engine\Cache\File;

use Engine\Cache\Contract\CacheableInterface;
use Engine\Cache\Contract\CacheableTypeRegistryInterface;
use Engine\Cache\Contract\CacheRepositoryInterface;
use Engine\Cache\File\Exception\FileCacheException;
use FilesystemIterator;
use UnexpectedValueException;

readonly class FileCacheRepository implements CacheRepositoryInterface
{
    private const FILE_EXTENSION = 'json';

    public function __construct(
        private string $storageDirectoryPath,
        private CacheableTypeRegistryInterface $cacheableTypeRegistry,
    )
    {
    }

    /**
     * @throws FileCacheException
     */
    public function getByKey(string $cacheKey): ?CacheableInterface
    {
        $cacheRecord = $this->getRecordFromPath($this->getCacheFilePath($cacheKey));

        if (
            $cacheRecord === null
            || ($cacheRecord['key'] ?? null) !== $cacheKey
            || !isset($cacheRecord['expiresAt'])
            || (int) $cacheRecord['expiresAt'] <= time()
        ) {
            return null;
        }

        $cacheableType = $this->cacheableTypeRegistry->getByName((string) ($cacheRecord['type'] ?? ''));

        if ($cacheableType === null) {
            return null;
        }

        $blueprintClass = $cacheableType->getBlueprintClass();

        if (!is_a($blueprintClass, CacheableInterface::class, true)) {
            return null;
        }

        if (!is_array($cacheRecord['value'] ?? null)) {
            return null;
        }

        return $blueprintClass::fromArray($cacheRecord['value']);
    }

    /**
     * @throws FileCacheException
     */
    public function set(
        string $cacheKey,
        CacheableInterface $cacheValue,
        int $ttl = 3600,
    ): void
    {
        $this->ensureStorageDirectory();

        $payload = json_encode(
            [
                'key' => $cacheKey,
                'type' => $cacheValue->getCachedItemType()->getName(),
                'expiresAt' => time() + $ttl,
                'value' => $cacheValue->toArray(),
            ],
        );

        if ($payload === false) {
            return;
        }

        if (
            file_put_contents(
                filename: $this->getCacheFilePath($cacheKey),
                data: $payload,
                flags: LOCK_EX,
            ) === false
        ) {
            throw new FileCacheException(
                message: 'Failed to write cache file.',
                sourceClass: self::class,
                context: [
                    'cacheKey' => $cacheKey,
                    'storageDirectoryPath' => $this->storageDirectoryPath,
                ],
            );
        }
    }

    /**
     * @throws FileCacheException
     */
    public function delete(string $cacheKey): void
    {
        $cacheFilePath = $this->getCacheFilePath($cacheKey);

        if (!is_file($cacheFilePath)) {
            return;
        }

        if (!unlink($cacheFilePath)) {
            throw new FileCacheException(
                message: 'Failed to delete cache file.',
                sourceClass: self::class,
                context: [
                    'cacheKey' => $cacheKey,
                    'cacheFilePath' => $cacheFilePath,
                ],
            );
        }
    }

    /**
     * @throws FileCacheException
     */
    public function clear(): void
    {
        foreach ($this->getCacheFilePaths() as $cacheFilePath) {
            if (!unlink($cacheFilePath)) {
                throw new FileCacheException(
                    message: 'Failed to delete cache file.',
                    sourceClass: self::class,
                    context: [
                        'cacheFilePath' => $cacheFilePath,
                    ],
                );
            }
        }
    }

    /**
     * @throws FileCacheException
     */
    public function clearExpired(): int
    {
        $deletedCount = 0;

        foreach ($this->getCacheFilePaths() as $cacheFilePath) {
            $cacheRecord = $this->getRecordFromPath($cacheFilePath);

            if (
                $cacheRecord === null
                || !isset($cacheRecord['expiresAt'])
                || (int) $cacheRecord['expiresAt'] > time()
            ) {
                continue;
            }

            if (!unlink($cacheFilePath)) {
                throw new FileCacheException(
                    message: 'Failed to delete expired cache file.',
                    sourceClass: self::class,
                    context: [
                        'cacheFilePath' => $cacheFilePath,
                    ],
                );
            }

            ++$deletedCount;
        }

        return $deletedCount;
    }

    /**
     * @throws FileCacheException
     */
    private function ensureStorageDirectory(): void
    {
        if (is_dir($this->storageDirectoryPath)) {
            return;
        }

        if (
            !mkdir(
                directory: $this->storageDirectoryPath,
                permissions: 0775,
                recursive: true,
            )
            && !is_dir($this->storageDirectoryPath)
        ) {
            throw new FileCacheException(
                message: 'Failed to create cache storage directory.',
                sourceClass: self::class,
                context: [
                    'storageDirectoryPath' => $this->storageDirectoryPath,
                ],
            );
        }
    }

    private function getCacheFilePath(string $cacheKey): string
    {
        return rtrim($this->storageDirectoryPath, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . hash('sha256', $cacheKey)
            . '.'
            . self::FILE_EXTENSION;
    }

    /**
     * @return string[]
     *
     * @throws FileCacheException
     */
    private function getCacheFilePaths(): array
    {
        $this->ensureStorageDirectory();

        try {
            $fileIterator = new FilesystemIterator(
                directory: $this->storageDirectoryPath,
                flags: FilesystemIterator::SKIP_DOTS,
            );
        } catch (UnexpectedValueException $exception) {
            throw new FileCacheException(
                message: 'Failed to read cache storage directory.',
                sourceClass: self::class,
                previous: $exception,
                context: [
                    'storageDirectoryPath' => $this->storageDirectoryPath,
                ],
            );
        }

        $cacheFilePaths = [];

        foreach ($fileIterator as $cacheFile) {
            if (!$cacheFile->isFile() || $cacheFile->getExtension() !== self::FILE_EXTENSION) {
                continue;
            }

            $cacheFilePaths[] = $cacheFile->getPathname();
        }

        return $cacheFilePaths;
    }

    private function getRecordFromPath(string $cacheFilePath): ?array
    {
        if (!is_file($cacheFilePath)) {
            return null;
        }

        $recordContent = file_get_contents($cacheFilePath);

        if ($recordContent === false) {
            return null;
        }

        $cacheRecord = json_decode($recordContent, true);

        if (!is_array($cacheRecord)) {
            return null;
        }

        return $cacheRecord;
    }
}
