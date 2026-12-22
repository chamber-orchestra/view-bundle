--TEST--
Every byte, JSON control character, multibyte sequence and integer extreme agrees with ext/json
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass {public function __construct(object $source) {}}
class Target extends BindView {public string $text;public int $i;public bool $ok;public ?float $value;}
class Row {public function __construct(public string $text,public int $i,public bool $ok,public ?float $value){}}
$names=['text','i','ok','value'];
foreach (['','©','漢字','😀',"\u{2028}","\u{2029}",str_repeat('a',4096),...array_map(chr(...),range(0,255))] as $i=>$byte) {
    $row=new Row(str_repeat('x',$i%65).$byte.'z',($i%2?PHP_INT_MIN:PHP_INT_MAX),$i%2===1,($i%3===0?-0.0:0.125));
    $expected=json_encode(['data'=>[$row]],15);
    if ($expected===false) $expected=null;
    if ($expected!==\chamger_orchestra_view_try_json([$row],$names)
        || $expected!==\chamger_orchestra_view_try_map_json([$row],Target::class,$names)
        || $expected!==\chamger_orchestra_view_try_map_chunk([$row],Target::class,$names,true,true)) {
        throw new \RuntimeException("mismatch $i");
    }
}
echo "ok\n";
?>
--EXPECT--
ok
