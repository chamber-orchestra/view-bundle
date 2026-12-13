<?php

declare(strict_types=1);

namespace Benchmark;

require_once \dirname(__DIR__).'/vendor/autoload.php';

use ChamberOrchestra\ViewBundle\Attribute\Type;
use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\Serializer\Normalizer\ViewNormalizer;
use ChamberOrchestra\ViewBundle\Utils\BindUtils;
use ChamberOrchestra\ViewBundle\View\AutoCacheSignatureTrait;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\CachedBindView;
use ChamberOrchestra\ViewBundle\View\CachedView;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\SourceCacheSignatureInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Cache-strategy cost profile: "no cache" vs AutoCacheSignatureTrait vs a key taken from the source version,
 * for a 5-field payload and a 100-element collection, cold and warm, on ArrayAdapter / filesystem / Redis.
 *
 * Not a PHPBench class (no "Bench.php" suffix, it prints its own table). Reports per scenario:
 * View builds per request, serializations per request (cache misses), hit ratio, p50/p95 latency in microseconds.
 * Operation counts are exact; latencies are wall-clock and noisy (Docker, shared host).
 *
 *   php benchmark/CachedViewCostProfile.php [requests=300] [redis-dsn=redis://127.0.0.1:6379/13]
 *
 * Redis is optional (skipped when unreachable); only its own namespace is cleared, never the whole server.
 */
final class CostCounters
{
    public static int $builds = 0;
    public static int $serializations = 0;
}

class CostEntity
{
    public string $name = 'John Doe';
    public int $age = 30;
    public string $email = 'john@example.com';
    public string $phone = '555-1234';
    public string $address = '123 Main St';

    public function __construct(public int $id = 1, public int $version = 1)
    {
    }
}

class CostItemView extends BindView implements SourceCacheSignatureInterface
{
    public ?string $name = null;
    public ?int $age = null;
    public ?string $email = null;
    public ?string $phone = null;
    public ?string $address = null;

    public function __construct(object $object)
    {
        ++CostCounters::$builds;
        parent::__construct($object);
    }

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CostEntity);

        return 'item_'.$source->id.'_'.$source->version;
    }
}

class CostList
{
    /**
     * @param list<CostEntity> $items
     */
    public function __construct(public array $items, public int $version = 1)
    {
    }
}

/** Eagerly bound collection view (same JSON shape as the versioned one): the build happens before any key exists. */
class CostEagerListView extends BindView
{
    #[Type(CostItemView::class)]
    public ?IterableView $items = null;
}

/** Same, signed by hashing every built element. */
class CostAutoListView extends CostEagerListView implements CacheableViewInterface
{
    use AutoCacheSignatureTrait;
}

/** Collection signed by one source version: a hit builds nothing. */
class CostVersionedListView extends CachedBindView
{
    #[Type(CostItemView::class)]
    public ?IterableView $items = null;

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CostList);

        return 'list_'.$source->version;
    }
}

final class CachedViewCostProfile
{
    private Serializer $serializer;

    public function __construct(private readonly int $requests)
    {
        BindView::setBindUtils(new BindUtils('cost-profile'));
        $this->serializer = new Serializer(
            [new CustomNormalizer(), new ViewNormalizer(new ViewMetadataFactory()), new ObjectNormalizer()],
            [new JsonEncoder()],
        );
    }

    /**
     * @return array<string, array<string, float|int|string>>
     */
    public function run(string $adapterName, ?\Psr\Cache\CacheItemPoolInterface $pool): array
    {
        $rows = [];
        foreach (['5 fields' => 1, '100 items' => 100] as $payload => $size) {
            $entities = array_map(static fn (int $id): CostEntity => new CostEntity($id), range(1, $size));
            $list = new CostList($entities);
            foreach (['none', 'auto', 'version'] as $strategy) {
                foreach (['cold', 'warm'] as $state) {
                    $rows[] = $this->measure($adapterName, $payload, $strategy, $state, $size, $entities, $list, $pool);
                }
            }
        }

        return $rows;
    }

    /**
     * @param list<CostEntity> $entities
     *
     * @return array<string, float|int|string>
     */
    private function measure(string $adapter, string $payload, string $strategy, string $state, int $size, array $entities, CostList $list, ?\Psr\Cache\CacheItemPoolInterface $pool): array
    {
        $cache = new ViewResponseCache('none' === $strategy ? null : $pool);
        $pool?->clear();
        // request(): what a controller + ViewSubscriber do for one request
        $request = function () use ($strategy, $size, $entities, $list, $cache): string {
            $produce = function (object $view): string {
                ++CostCounters::$serializations;

                return $this->serializer->serialize(new DataView($view), 'json', ['json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS]);
            };

            return match ($strategy) {
                // no pool: the cache layer is transparent and always produces
                'none' => $cache->get('x', null, fn (): string => $produce(1 === $size ? new CostItemView($entities[0]) : new CostEagerListView($list))),
                // views are built first, the key is hashed from their values
                'auto' => (function () use ($size, $entities, $list, $cache, $produce): string {
                    $view = 1 === $size ? new CostAutoSingle($entities[0]) : new CostAutoListView($list);

                    return $cache->get($view->getCacheSignature(), null, fn (): string => $produce($view));
                })(),
                // key from the source version: a hit builds nothing
                default => (function () use ($size, $entities, $list, $cache, $produce): string {
                    $descriptor = 1 === $size ? new CachedView($entities[0], CostItemView::class) : null;
                    $bindList = 1 === $size ? null : new CostVersionedListView($list);
                    $signature = ($descriptor ?? $bindList)->getCacheSignature();

                    return $cache->get($signature, null, fn (): string => $produce($descriptor?->createView() ?? $bindList));
                })(),
            };
        };

        if ('warm' === $state) {
            $request();
        }
        CostCounters::$builds = CostCounters::$serializations = 0;
        $times = [];
        $reference = null;
        for ($i = 0; $i < $this->requests; ++$i) {
            if ('cold' === $state) {
                $pool?->clear(); // outside the timer: only miss + store is measured
            }
            $start = hrtime(true);
            $json = $request();
            $times[] = (hrtime(true) - $start) / 1000;
            $reference ??= $json;
            if ($json !== $reference) {
                throw new \LogicException('JSON differs between requests');
            }
        }
        sort($times);

        return [
            'adapter' => $adapter, 'payload' => $payload, 'strategy' => $strategy, 'state' => $state,
            'builds/req' => CostCounters::$builds / $this->requests,
            'serializations/req' => CostCounters::$serializations / $this->requests,
            'hit ratio' => round(1 - CostCounters::$serializations / $this->requests, 3),
            'p50 us' => round($times[(int) floor(0.50 * ($this->requests - 1))], 1),
            'p95 us' => round($times[(int) floor(0.95 * ($this->requests - 1))], 1),
            'sha' => substr(md5($reference), 0, 8),
        ];
    }
}

class CostAutoSingle extends CostItemView implements CacheableViewInterface
{
    use AutoCacheSignatureTrait;
}

if (isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $requests = (int) ($argv[1] ?? 300);
    $dsn = $argv[2] ?? 'redis://127.0.0.1:6379/13';
    $profile = new CachedViewCostProfile($requests);

    $pools = [
        'array' => new ArrayAdapter(),
        'filesystem' => new FilesystemAdapter('cost_profile', 0, sys_get_temp_dir().'/view_bundle_cost_profile'),
    ];
    try {
        $client = RedisAdapter::createConnection($dsn, ['timeout' => 0.5]);
        $client->ping();
        $pools['redis'] = new RedisAdapter($client, 'cost_profile_'.getmypid(), 3600);
    } catch (\Throwable $e) {
        fwrite(\STDERR, "redis skipped: {$e->getMessage()}\n");
    }

    $rows = [];
    foreach ($pools as $name => $pool) {
        $rows = [...$rows, ...$profile->run($name, $pool)];
        $pool->clear(); // own namespace only
    }
    printf("%-10s %-10s %-8s %-5s %10s %10s %9s %9s %9s %s\n", 'adapter', 'payload', 'strategy', 'state', 'builds/req', 'serial/req', 'hit ratio', 'p50 us', 'p95 us', 'sha');
    foreach ($rows as $r) {
        printf("%-10s %-10s %-8s %-5s %10.2f %10.2f %9.3f %9.1f %9.1f %s\n", $r['adapter'], $r['payload'], $r['strategy'], $r['state'], $r['builds/req'], $r['serializations/req'], $r['hit ratio'], $r['p50 us'], $r['p95 us'], $r['sha']);
    }
}
