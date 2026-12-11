<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Cache;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Real concurrent PHP processes against a shared filesystem pool.
 */
final class ViewResponseCacheStampedeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/view-stampede-'.\bin2hex(\random_bytes(4));
        \mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testConcurrentMissesProduceThePayloadOnce(): void
    {
        $outputs = $this->runWorkers('contracts', 4);

        self::assertSame(['{"ok":true}'], \array_values(\array_unique($outputs)));
        self::assertSame(1, $this->produced(), 'Only one process may produce the payload');
    }

    public function testUnprotectedPsrPoolStillWorksButMayProduceRepeatedly(): void
    {
        $outputs = $this->runWorkers('psr', 4);

        self::assertSame(['{"ok":true}'], \array_values(\array_unique($outputs)));
        self::assertGreaterThanOrEqual(1, $this->produced());
    }

    /**
     * @return list<string>
     */
    private function runWorkers(string $mode, int $count): array
    {
        $processes = [];
        for ($i = 0; $i < $count; ++$i) {
            $processes[] = [
                \proc_open([\PHP_BINARY, __DIR__.'/stampede_worker.php', $this->dir, $this->dir.'/counter', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes),
                $pipes,
            ];
        }

        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $outputs[] = (string) \stream_get_contents($pipes[1]);
            self::assertSame('', \stream_get_contents($pipes[2]));
            \proc_close($process);
        }

        return $outputs;
    }

    private function produced(): int
    {
        return \strlen((string) \file_get_contents($this->dir.'/counter'));
    }
}
