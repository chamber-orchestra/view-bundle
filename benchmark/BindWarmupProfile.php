<?php

declare(strict_types=1);

namespace Benchmark;

require_once \dirname(__DIR__).'/vendor/autoload.php';

use ChamberOrchestra\ViewBundle\CacheWarmer\BindUtilsCacheWarmer;

/**
 * Compare modes on one class list: every fifth view declares a source, the rest is unannotated.
 * Class creation, payload inspection and cleanup are outside the measured warmUp() call.
 *
 *   php benchmark/BindWarmupProfile.php [views=100] [iterations=7]
 */
final class WarmupProfileSource
{
    public string $name = 'example';
    public int $count = 1;
}

$count = \max(1, (int) ($argv[1] ?? 100));
$iterations = \max(1, (int) ($argv[2] ?? 7));
$classes = [];
for ($i = 0; $i < $count; ++$i) {
    $class = 'BindWarmupProfileView'.$i;
    $attribute = 0 === $i % 5 ? '#[\\ChamberOrchestra\\ViewBundle\\Attribute\\BindsFrom(\\Benchmark\\WarmupProfileSource::class)] ' : '';
    eval('namespace Benchmark; '.$attribute.'class '.$class.' extends \\ChamberOrchestra\\ViewBundle\\View\\View { public ?string $name = null; public ?int $count = null; }');
    $classes[] = __NAMESPACE__.'\\'.$class;
}

$directory = \sys_get_temp_dir().'/view_warmup_profile_'.\bin2hex(\random_bytes(8));
\mkdir($directory);
$measurements = ['all' => [], 'declared' => []];
$counts = $bytes = [];

try {
    for ($iteration = 0; $iteration < $iterations; ++$iteration) {
        // Alternate order to avoid always giving the second mode a warmer PHP process.
        foreach (0 === $iteration % 2 ? ['all', 'declared'] : ['declared', 'all'] as $mode) {
            $warmer = new BindUtilsCacheWarmer($classes, '', 'profile-'.$mode.'-'.$iteration, $mode);
            $start = \hrtime(true);
            $files = $warmer->warmUp($directory);
            $measurements[$mode][] = (\hrtime(true) - $start) / 1e6;
            $counts[$mode] = \count(require $files[0]);
            $bytes[$mode] = \filesize($files[0]);
            \unlink($files[0]);
        }
    }

    \printf("PHP %s; %d classes; %d iterations; same source list, every fifth class annotated\n", \PHP_VERSION, $count, $iterations);
    \printf("%-10s %10s %12s %14s\n", 'mode', 'pairs', 'bytes', 'median ms');
    foreach ($measurements as $mode => $times) {
        \sort($times);
        $middle = \intdiv(\count($times), 2);
        $median = 0 === \count($times) % 2 ? ($times[$middle - 1] + $times[$middle]) / 2 : $times[$middle];
        \printf("%-10s %10d %12d %14.3f\n", $mode, $counts[$mode], $bytes[$mode], $median);
    }
} finally {
    \array_map(unlink(...), \glob($directory.'/*'));
    \rmdir($directory);
}
