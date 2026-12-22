--TEST--
All byte values around vector boundaries agree with ext/json, including invalid UTF-8 and tail bytes
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
class Row { public string $v; }
$r = new Row();
foreach ([15,16,17,31,32,33,63,64,65,96,127,128,129,255,256,257,512] as $n) {
    foreach (array_unique([0,1,7,14,15,16,$n-2,$n-1]) as $at) {
        if ($at >= $n) continue;
        for ($b=0;$b<=255;++$b) {
            $r->v=str_repeat('x',$n);
            $r->v[$at]=chr($b);
            $expected=json_encode(['data'=>[$r]],15);
            $actual=chamger_orchestra_view_try_json([$r],['v']);
            if (($expected===false?null:$expected)!==$actual) throw new LogicException("$n/$at/$b");
        }
    }
}
echo "ok\n";
?>
--EXPECT--
ok
