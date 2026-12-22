--TEST--
Two-byte UTF-8 and printable ASCII agree with ext/json including invalid tails and control characters
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
final class Word { public string $text; }
$word=new Word();
function verify(Word $word, string $s): void {
    $word->text=$s;
    $expected=json_encode(['data'=>[$word]],15);
    if (false===$expected) json_decode('{');
    $actual=chamger_orchestra_view_try_json([$word],['text']);
    if ($actual!==($expected===false?null:$expected)
        || ($expected===false && json_last_error()!==JSON_ERROR_SYNTAX)) throw new LogicException('JSON mismatch');
}
foreach ([7,8,9,15,16,31,32,63,64,65,255,256,257,511,512,1023,1024,1025] as $n) {
    $prefix=substr(str_repeat('Я',intdiv($n-2,2)).'x',0,$n-2);
    foreach (["\xc0\x80","\xdf\xbf","\xc2\x80","й","\xc2","\xf0\x9f",'雪','🌍',"\u{2029}"] as $s)verify($word,$prefix.$s);
    foreach (range(0,255) as $c)verify($word,$prefix.chr($c).'0');
}
foreach (range(0xc0,0xdf) as $lead)foreach (range(0,255) as $tail) {
    verify($word,chr($lead).chr($tail).' text '.chr($lead).chr($tail));
    verify($word,'Товар '.chr($lead).chr($tail));
}
verify($word,str_repeat('Я',512));
verify($word,'Товар <синий> & "красный" / зелёный');
foreach ([7,8,9,32,1022] as $n) {
    verify($word,'Я'.str_repeat('<',$n).str_repeat('ю',intdiv(1022-$n,2)));
}
verify($word,'Я'.str_repeat("\x7f",1022));
echo "ok\n";
?>
--EXPECT--
ok
