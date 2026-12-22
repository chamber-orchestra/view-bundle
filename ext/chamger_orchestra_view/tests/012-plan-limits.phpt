--TEST--
Large encoded keys, slots above 127 and duplicate fields keep the same output and fallback
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass { public function __construct(object $source) {} }
$long = str_repeat('x', 4200);
$names = [...array_map(fn($i)=>"f$i",range(0,131)), $long];
$decl = implode('',array_map(fn($n)=>'public int $'.$n.';', $names));
eval('namespace '.__NAMESPACE__.'; class Row {'.$decl.'} class Target extends BindView {'.$decl.'}');
$r = new Row();
foreach ($names as $i=>$key) $r->$key=$i;
foreach ([['f127','f128'],['f129','f128'],array_slice($names,4,128),[$long,'f1'],['f64','f0']] as $fields) {
    $expected=[];
    foreach ($fields as $name) $expected[$name]=$r->$name;
    for ($j=0;$j<3;$j++) {
        $json = \chamger_orchestra_view_try_map_json([$r],Target::class,$fields);
        if ($json!==json_encode(['data'=>[$expected]],15)) throw new \LogicException('projection');
        $dup=$fields;
        $dup[1]=$dup[0];
        if (\chamger_orchestra_view_try_map_json([$r],Target::class,$dup)!==null) throw new \LogicException('duplicate');
    }
}
echo "ok\n";
?>
--EXPECT--
ok
