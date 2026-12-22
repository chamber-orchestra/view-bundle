--TEST--
Long JSON_HEX strings match ext/json across vector boundaries and the escape budget
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;

abstract class BindView extends \stdClass {
    public function __construct(object $source) {}
}

final class Target extends BindView {
    public string $text;
}

final class Source {
    public string $text;
}

$row = new Source();
$lengths = [
    15, 16, 31, 32, 63, 64, 65, 95, 127, 128, 129, 255, 256, 257,
    511, 512, 1023, 1024, 1025, 2047, 2048, 2049, 4095, 4096, 4097,
];
$tokens = [
    str_repeat('<', 31), str_repeat('<', 32), str_repeat('<', 33),
    'x', '////////', '/////////', "\x08\x1d\x1f\x10\x0b\x0c\x0d\x02",
    "\n", "\r", "\x00", "\xff", "\x7f", "\xc2\xa0", '"', '\\', '/', '>', '<',
    "'", '&', '<&>', '/\'"', '\\\\/', '\\\\//', "\n'", "/\xff", '😀',
];
foreach ($lengths as $len) {
    $base = str_repeat('q', $len);
    foreach ($tokens as $token) {
        $width = strlen($token);
        $positions = [0, 1, 7, 8, 14, 15, 16, 30, 31, 32, 62, 63, 64, 127, 255, intdiv($len, 2), $len - $width];
        foreach (array_unique($positions) as $at) {
            if ($at + $width > $len) {
                continue;
            }
            $row->text = substr_replace($base, $token, $at, $width);
            $expected = json_encode(['data' => [$row]], 15);
            if ($expected === false) {
                $expected = null;
                json_decode('{');
            }
            if (chamger_orchestra_view_try_json([$row], ['text']) !== $expected
                || chamger_orchestra_view_try_map_json([$row], Target::class, ['text']) !== $expected
                || chamger_orchestra_view_try_map_chunk([$row], Target::class, ['text'], true, true) !== $expected
                || ($expected === null && json_last_error() !== JSON_ERROR_SYNTAX)) {
                throw new \LogicException(sprintf('offset %d of %d, token %s', $at, $len, bin2hex($token)));
            }
        }
    }
}
echo "ok\n";
?>
--EXPECT--
ok
