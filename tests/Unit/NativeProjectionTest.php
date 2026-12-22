<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\ViewBundle\EventSubscriber\ViewSubscriber;
use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\Serializer\NativeProjection;
use ChamberOrchestra\ViewBundle\Serializer\Normalizer\ViewNormalizer;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final class NativeProjectionTest extends TestCase
{
    public function testMappedRowsAndBytesMatchSymfony(): void
    {
        $metadata = new ViewMetadataFactory();
        $projection = new NativeProjection($metadata);
        $plain = new Serializer([new CustomNormalizer(), new ViewNormalizer($metadata)], [new JsonEncoder()]);
        $accelerated = new Serializer([new CustomNormalizer(), new ViewNormalizer($metadata, null, $projection)], [new JsonEncoder()]);
        $rows = [4 => new NativeInput(1, "<&>/'\"\nПривет😃", -0.0), 'last' => new NativeInput(null, null, null)];
        $list = new IterableView($rows, NativeItem::class);
        self::assertSame([0, 1], \array_keys($list->entries));
        self::assertNotSame($list->entries[0], $list->entries[1]);
        $enabled = \extension_loaded('chamger_orchestra_view');
        foreach ([$list, ...$list->entries] as $item) {
            $view = new DataView($item, 201, ['X-View' => 'yes']);
            $expected = $plain->serialize($view, 'json', ['json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS]);
            self::assertSame($plain->normalize($item, 'json'), $accelerated->normalize($item, 'json'));
            self::assertSame($enabled ? $plain->normalize($item, 'json') : null, $projection->tryNormalize($item));
            self::assertSame($enabled ? $expected : null, $projection->tryJson($view));
            $event = new ViewEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $view);
            $serializer = $accelerated;
            if ($enabled) {
                $serializer = $this->createMock(SerializerInterface::class);
                $serializer->expects(self::never())->method('serialize');
            }
            (new ViewSubscriber($serializer, null, $projection))($event);
            self::assertSame(201, $event->getResponse()->getStatusCode());
            self::assertSame('yes', $event->getResponse()->headers->get('X-View'));
            self::assertSame($expected, $event->getResponse()->getContent());
        }
    }

    public function testFallbackDoesNotBypassCustomBehavior(): void
    {
        $projection = new NativeProjection(new ViewMetadataFactory());
        $row = new NativeInput(1, 's', 1.0);
        $item = new NativeItem($row);
        $list = new IterableView([$row, $row], NativeItem::class);
        $list->entries[1] = new class implements NativeScalarViewInterface {
            public int $other = 2;
        };
        self::assertNull($projection->tryNormalize($list));
        self::assertNull($projection->tryJson(new DataView($list)));
        self::assertNull($projection->tryJson(new class($item) extends DataView {}));
        self::assertNull($projection->tryJson(new DataView(new CountingItem($row))));
        $mixed = new class implements NativeScalarViewInterface {
            public array $items = [1];
        };
        self::assertNull($projection->tryJson(new DataView($mixed)));
        self::assertNull($projection->tryJson(new DataView($item), \JSON_PRETTY_PRINT));
        $item->label = "\xff";
        self::assertNull($projection->tryJson(new DataView($item)));
        $item->label = 'ok';
        $item->amount = \INF;
        self::assertNull($projection->tryJson(new DataView($item)));
        $hooked = new class implements NativeScalarViewInterface {
            public int $count = 0;
            public int $value { get => ++$this->count; }
        };
        self::assertNull($projection->tryNormalize($hooked));
        self::assertSame(0, $hooked->count);
    }

    public function testExplicitSerializerContextKeepsScalarCallbacks(): void
    {
        $metadata = new ViewMetadataFactory();
        $normalizer = new ViewNormalizer($metadata, null, new NativeProjection($metadata));
        $inner = $this->createMock(NormalizerInterface::class);
        $inner->expects(self::once())->method('normalize')->willReturn('filtered');
        $normalizer->setNormalizer($inner);
        $item = new NativeItem(new NativeInput(null, 'sensitive', null));
        self::assertSame(['label' => 'filtered'], $normalizer->normalize($item, 'json', ['json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS]));
    }

    public function testLateCoercionAndCustomConstructors(): void
    {
        $a = new NativeInput(5, 'a', 2.0);
        $rows = [$a, $a, new NativeInput('8', null, null), $a];
        $list = new IterableView($rows, NativeItem::class);
        self::assertSame([5, 5, 8, 5], \array_column($list->entries, 'id'));
        CountingItem::$calls = 0;
        $list = new IterableView($rows, CountingItem::class);
        self::assertCount(4, $list->entries);
        self::assertSame(4, CountingItem::$calls);
    }
}

final class NativeInput
{
    public function __construct(public int|string|null $id, public ?string $label, public ?float $amount)
    {
    }
}

final class NativeItem extends BindView implements NativeScalarViewInterface
{
    public ?int $id = null;
    public ?string $label = null;
    public ?float $amount = null;
    private string $internal = 'hidden';
}

final class CountingItem extends BindView
{
    public static int $calls = 0;
    public ?int $id = null;

    public function __construct(object $object)
    {
        ++self::$calls;
        parent::__construct($object);
    }
}
