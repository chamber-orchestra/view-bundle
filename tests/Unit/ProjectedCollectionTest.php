<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\ViewBundle\Serializer\JsonCollectionStream;
use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\Serializer\NativeProjection;
use ChamberOrchestra\ViewBundle\Serializer\Normalizer\ViewNormalizer;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use ChamberOrchestra\ViewBundle\View\ProjectedCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Serializer;

final class ProjectedCollectionTest extends TestCase
{
    private NativeProjection $projection;
    private Serializer $serializer;

    protected function setUp(): void
    {
        $metadata = new ViewMetadataFactory();
        $this->projection = new NativeProjection($metadata);
        $this->serializer = new Serializer([new CustomNormalizer(), new ViewNormalizer($metadata)], [new JsonEncoder()]);
    }

    public function testDirectProjectionMatchesFallback(): void
    {
        $rows = [9 => new Source674(1, '<😃>'), 'x' => new Source674(2, null)];
        $view = new DataView(new ProjectedCollection($rows, Item674::class));
        $expected = $this->serializer->serialize(new DataView(new IterableView($rows, Item674::class)), 'json', ['json_encode_options' => 15]);
        self::assertSame($expected, $this->serializer->serialize($view, 'json', ['json_encode_options' => 15]));
        self::assertSame(\function_exists('chamger_orchestra_view_try_map_json') ? $expected : null, $this->projection->tryJson($view));
        self::assertNull($this->projection->tryJson(new DataView(new ProjectedCollection([...$rows, new Source674('3', 's')], Item674::class))));
        self::assertNull($this->projection->tryJson(new DataView(new ProjectedCollection([new CustomSource674()], Item674::class))));
        self::assertNull($this->projection->tryJson(new DataView(new ProjectedCollection($rows, CustomItem674::class))));
    }

    public function testChildProjectionMatchesSerializerAndRejectsSubclasses(): void
    {
        $parent = new Parent674(new Item674(new Source674(3, 'nested')));
        $value = $this->serializer->normalize($parent, 'json');
        $expected = \json_encode(['data' => $value], 15);
        $native = \function_exists('chamger_orchestra_view_try_map_json');
        self::assertSame($native ? $value : null, $this->projection->tryNormalize($parent));
        self::assertSame($native ? $expected : null, $this->projection->tryJson(new DataView($parent)));
        $parent->item = new CustomItem674(new Source674(4, null));
        self::assertNull($this->projection->tryJson(new DataView($parent)));
    }

    public function testStreamIsBoundedAndPreservesDuplicateKeys(): void
    {
        $stream = new JsonCollectionStream($this->serializer, $this->projection);
        $seen = 0;
        $rows = (static function () use (&$seen) {
            for ($i = 0; $i < 7; ++$i) {
                ++$seen;
                yield 0 => new Source674($i, $i % 2 ? 'x' : null);
            }
        })();
        $chunks = $stream->chunks($rows, Item674::class, 3);
        self::assertSame(0, $seen);
        $first = $chunks->current();
        self::assertSame(3, $seen);
        $expected = $this->serializer->serialize(new DataView(new IterableView(\array_map(static fn (int $i) => new Source674($i, $i % 2 ? 'x' : null), \range(0, 6)), Item674::class)), 'json', ['json_encode_options' => 15]);
        self::assertStringStartsWith('{"data":[', $first);
        self::assertSame($expected, \implode('', \iterator_to_array($chunks, false)));
        self::assertSame('{"data":[]}', \implode('', \iterator_to_array($stream->chunks([], Item674::class))));
        $response = $stream->response([new Source674(9, 'end')], Item674::class);
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        \ob_start();
        $response->sendContent();
        self::assertSame('{"data":[{"id":9,"title":"end"}]}', \ob_get_clean());
    }

    public function testSubscriberUsesBoundProjectionAfterAConstructorFallback(): void
    {
        $serializer = $this->serializer;
        if (\extension_loaded('chamger_orchestra_view')) {
            $serializer = $this->createMock(\Symfony\Component\Serializer\SerializerInterface::class);
            $serializer->expects(self::never())->method('serialize');
        }
        $subscriber = new \ChamberOrchestra\ViewBundle\EventSubscriber\ViewSubscriber($serializer, null, $this->projection);
        $collection = new ProjectedCollection([new Source674(1, null), new Source674(2, 'x')], CustomItem674::class);
        CustomItem674::$calls = 0;
        $event = new \Symfony\Component\HttpKernel\Event\ViewEvent(
            $this->createStub(\Symfony\Component\HttpKernel\HttpKernelInterface::class),
            new \Symfony\Component\HttpFoundation\Request(),
            \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
            $collection
        );
        $subscriber($event);
        self::assertSame(2, CustomItem674::$calls);
        self::assertSame('{"data":[{"id":1},{"id":2,"title":"x"}]}', $event->getResponse()->getContent());
    }

    public function testRawRowsAreNeverPublicViewProperties(): void
    {
        $source = new Source674(1, 'private');
        $collection = new ProjectedCollection([$source], Item674::class);
        self::assertSame([], \get_object_vars($collection));
        self::assertSame([], new ViewMetadataFactory()->getMetadata(ProjectedCollection::class)->properties);
    }

    public function testStreamFallsBackPerBatchAndDoesNotFinishOnFailure(): void
    {
        $stream = new JsonCollectionStream($this->serializer, $this->projection);
        $rows = [new Source674(1, null), new CustomSource674()];
        self::assertSame('{"data":[{"id":1},{"id":1,"title":"safe"}]}', \implode('', \iterator_to_array($stream->chunks($rows, Item674::class, 1), false)));
        $rows[1] = new Source674(2, "\xff");
        $chunks = $stream->chunks($rows, Item674::class, 1);
        self::assertSame('{"data":[{"id":1}', $chunks->current());
        $this->expectException(\Symfony\Component\Serializer\Exception\NotEncodableValueException::class);
        $chunks->next();
    }

    public function testNativeChunkMatchesFallbackAcrossBatchBoundaries(): void
    {
        $stream = new JsonCollectionStream($this->serializer, $this->projection);
        $rows = [new Source674(1, null), new Source674(2, '<héllo>'), new Source674(3, "a\0b")];
        $expected = $this->serializer->serialize(new DataView(new IterableView($rows, Item674::class)), 'json', ['json_encode_options' => 15]);
        foreach ([1, 2, 3, 4] as $batch) {
            self::assertSame($expected, \implode('', \iterator_to_array($stream->chunks($rows, Item674::class, $batch))));
        }
        self::assertSame(\function_exists('chamger_orchestra_view_try_map_chunk') ? $expected : null, $this->projection->tryChunk($rows, Item674::class, true, true));
        self::assertNull($this->projection->tryChunk([new CustomSource674()], Item674::class, true, false));
    }

    public function testRepeatedProjectionRechecksTheMapperAndExactFields(): void
    {
        $mapper = new \ChamberOrchestra\ViewBundle\Utils\BindUtils();
        $source = new Source674(1, 'one');
        $expected = \function_exists('chamger_orchestra_view_try_map_json');
        BindView::setBindUtils($mapper);
        try {
            $rows = [$source];
            $collection = new DataView(new ProjectedCollection($rows, Item674::class));
            self::assertSame($expected ? '{"data":[{"id":1,"title":"one"}]}' : null, $this->projection->tryJson($collection));
            $field = 'title';
            $fields = ['id', &$field];
            self::assertSame($expected, $mapper->canProject(Item674::class, $source, $fields));
            $field = 'other';
            self::assertFalse($mapper->canProject(Item674::class, $source, $fields));
            self::assertFalse($mapper->canProject(Item674::class, $source, ['title', 'id']));
            self::assertNull($this->projection->tryChunk([new CustomSource674()], Item674::class, true, true));
            $source->title = null;
            self::assertSame($expected ? '{"data":[{"id":1}]}' : null, $this->projection->tryJson($collection));
            BindView::setBindUtils(new class extends \ChamberOrchestra\ViewBundle\Utils\BindUtils {});
            self::assertNull($this->projection->tryJson($collection));
            BindView::setBindUtils($mapper);
            self::assertSame($expected ? '{"data":[{"id":1}]}' : null, $this->projection->tryJson($collection));
        } finally {
            BindView::setBindUtils(null);
        }
    }

    public function testInvalidBatchSizeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonCollectionStream($this->serializer, $this->projection)->response([], Item674::class, 0);
    }
}

class Source674
{
    public function __construct(public int|string $id, public ?string $title)
    {
    }
}
class CustomSource674 extends Source674
{
    public function __construct()
    {
        parent::__construct(1, 'redacted');
    }

    public function getTitle(): string
    {
        return 'safe';
    }
}
class Item674 extends BindView implements NativeScalarViewInterface
{
    public int $id;
    public ?string $title = null;
}
final class CustomItem674 extends Item674
{
    public static int $calls = 0;

    public function __construct(object $source)
    {
        ++self::$calls;
        parent::__construct($source);
    }
}
final class Parent674 implements NativeScalarViewInterface
{
    public function __construct(public ?Item674 $item)
    {
    }
}
