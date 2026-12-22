<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Cache;

use Psr\Log\LoggerInterface;

/** @internal */
final class CacheWriteFailureReporter
{
    private int $nextWarning = 0;

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function report(): void
    {
        $now = \time();
        if ($now < $this->nextWarning) {
            return;
        }

        $this->nextWarning = $now + 60;
        try {
            $this->logger->warning('Failed to save a view cache entry.', []);
        } catch (\Throwable) {
            // The cache and the log may share a full disk. Still return the computed payload.
        }
    }
}
