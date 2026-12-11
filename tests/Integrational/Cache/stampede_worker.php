<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require __DIR__.'/../../../vendor/autoload.php';

use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\LockRegistry;

[, $dir, $counter, $mode] = $argv;

// lock files on a local temp dir (flock is unreliable on some bind-mounted vendor dirs)
touch($dir.'/lock');
LockRegistry::setFiles([$dir.'/lock']);

$pool = new FilesystemAdapter('stampede', 0, $dir);
// Symfony disables the locking wrapper under the CLI SAPI; production FPM has it enabled
$pool->setCallbackWrapper(LockRegistry::compute(...));

if ('psr' === $mode) {
    // hides the Symfony contracts interface: the unprotected PSR-6 path
    $pool = new class($pool) implements CacheItemPoolInterface {
        public function __construct(private readonly FilesystemAdapter $inner)
        {
        }

        public function getItem(string $key): Psr\Cache\CacheItemInterface
        {
            return $this->inner->getItem($key);
        }

        public function getItems(array $keys = []): iterable
        {
            return $this->inner->getItems($keys);
        }

        public function hasItem(string $key): bool
        {
            return $this->inner->hasItem($key);
        }

        public function clear(): bool
        {
            return $this->inner->clear();
        }

        public function deleteItem(string $key): bool
        {
            return $this->inner->deleteItem($key);
        }

        public function deleteItems(array $keys): bool
        {
            return $this->inner->deleteItems($keys);
        }

        public function save(Psr\Cache\CacheItemInterface $item): bool
        {
            return $this->inner->save($item);
        }

        public function saveDeferred(Psr\Cache\CacheItemInterface $item): bool
        {
            return $this->inner->saveDeferred($item);
        }

        public function commit(): bool
        {
            return $this->inner->commit();
        }
    };
}

echo new ViewResponseCache($pool)->get('hot-signature', null, static function () use ($counter): string {
    usleep(500_000);
    file_put_contents($counter, 'x', \FILE_APPEND | \LOCK_EX);

    return '{"ok":true}';
});
