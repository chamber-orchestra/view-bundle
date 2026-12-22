--TEST--
UTF-8 boundaries, surrogate pairs, truncation, prefixed strings and dense ASCII escapes match ext/json
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
final class TextRow { public string $text; }
$row = new TextRow();
function checkText(TextRow $row, string $text): void {
    $row->text = $text;
    $expected = json_encode(['data' => [$row]], 15);
    json_decode('{');
    $result = chamger_orchestra_view_try_json([$row], ['text']);
    if ($result !== ($expected === false ? null : $expected)
        || json_last_error() !== ($expected === false ? JSON_ERROR_SYNTAX : JSON_ERROR_NONE)) {
        throw new LogicException('Mismatch on '.bin2hex(substr($text, -12)));
    }
}
foreach (["\xe0\xa0\x80", "\xed\x9f\xbf", "\xee\x80\x80", "\xef\xbf\xbf", "\xf0\x90\x80\x80", "\xf4\x8f\xbf\xbf",
          "\xe0\x9f\xbf", "\xed\xa0\x80", "\xed\xbf\xbf", "\xf0\x8f\xbf\xbf", "\xf4\x90\x80\x80",
          "\xf5\x80\x80\x80", "\u{2028}", "\u{2029}", '語', '🌍'] as $unit) {
    foreach (['', 'SKU-12 / ', '文字', '🌍'] as $prefix) {
        foreach ([13, 63, 64, 255, 256, 257, 1023, 1024, 1025, 4095, 4096, 4097] as $n) {
            checkText($row, substr($prefix.str_repeat($unit, $n), 0, $n));
        }
    }
}
foreach (["\xe1\x80\x80", "\xf1\x80\x80\x80"] as $unit) {
    for ($i = 0; $i < strlen($unit); ++$i) {
        for ($j = 0; $j < 256; ++$j) {
            $value = substr_replace($unit, chr($j), $i, 1);
            checkText($row, 'Product 123 '.$value);
            checkText($row, $value.' / 路線 & 🌍');
        }
    }
}
foreach ([7, 8, 9, 31, 32, 33, 515, 516, 517, 1024] as $n) {
    checkText($row, str_repeat('<', $n).str_repeat('🌍', intdiv(1024 - $n, 4)));
    checkText($row, str_repeat('<', $n));
    checkText($row, str_repeat('<', $n).str_repeat('Я', intdiv(4096 - $n, 2)));
    checkText($row, str_repeat('Я', intdiv(4096 - $n, 2)).str_repeat('<', $n));
}
echo "ok\n";
?>
--EXPECT--
ok
