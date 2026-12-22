--TEST--
Stream fragments have exactly one envelope across batches and reject unsafe rows atomically
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass {public function __construct(object $source) {}}
class Target extends BindView { public ?string $s; public int $id; }
class Row {public function __construct(public ?string $s, public int $id) {}}
$a = new Row("ok", PHP_INT_MIN);
$b = new Row(null, PHP_INT_MAX);
$c = new Row("<'\"&/😃", 0);
function chunk(array $items, bool $first, bool $last): ?string {
    return \chamger_orchestra_view_try_map_chunk($items, Target::class, ['s', 'id'], $first, $last);
}
$expected = json_encode(['data'=>[['s'=>'ok','id'=>PHP_INT_MIN],['id'=>PHP_INT_MAX],['s'=>$c->s,'id'=>0]]],15);
var_dump(chunk([$a],true,false).chunk([$b],false,false).chunk([$c],false,true) === $expected);
var_dump(chunk([$a,$b,$c],true,true) === $expected);
var_dump(chunk([$a,$b,$c],true,false).']}' === $expected);
json_decode('{');
var_dump(chunk([$a,new Row("\xff",2)],false,true), json_last_error()===JSON_ERROR_SYNTAX);
var_dump(chunk([],true,true));
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
NULL
bool(true)
NULL
