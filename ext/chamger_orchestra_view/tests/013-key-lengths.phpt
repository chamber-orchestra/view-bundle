--TEST--
Encoded property names at word boundaries preserve bytes, order and null omission
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass { public function __construct(object $source) {} }
$names = ['цена','商品','ændring'];
foreach ([...range(1,34),63,64,65,127,128,255] as $length) {
    $names[] = str_repeat('x', $length);
}
$defs = implode('',array_map(fn($key) => 'public ?int $'.$key.';', $names));
eval('namespace '.__NAMESPACE__.'; class Row {'.$defs.'} class Out extends BindView {'.$defs.'}');
$row = new Row();
for ($i=0;$i<20;++$i) {
    $data=[];
    foreach ($names as $j=>$name) {
        $row->$name=($i+$j)%5 ? $i-$j : null;
        if ($row->$name!==null) $data[$name]=$row->$name;
    }
    $json=json_encode(['data'=>[$data]],15|JSON_THROW_ON_ERROR);
    if ($json!==\chamger_orchestra_view_try_map_json([$row],Out::class,$names)
        || $json!==\chamger_orchestra_view_try_json([$row],$names)) throw new \LogicException('mismatch');
}
echo "ok\n";
?>
--EXPECT--
ok
