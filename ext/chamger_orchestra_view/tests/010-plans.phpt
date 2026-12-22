--TEST--
Reusing a mapped schema never retains row values or trusts a changed class, field list or type
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass { public function __construct(object $source) {} }
class A extends BindView { public int $id; public ?string $name; }
class B extends BindView { public ?string $name = 'fixed'; public int $id; }
class Input { public function __construct(public int $id, public ?string $name) {} }
class Other { public ?string $name = 'other'; public int $id = 12; }
function run(object $row, array $fields, string $class, ?array $expected): void {
    $json = \chamger_orchestra_view_try_map_json([$row], $class, $fields);
    if ($json !== ($expected === null ? null : json_encode(['data'=>[$expected]], 15))) {
        throw new \LogicException('stale projection');
    }
}
$fields = ['id','name'];
for ($i=0; $i<150; ++$i) {
    $a = new Input($i, 'row'.$i);
    $weak = \WeakReference::create($a);
    run($a,$fields,A::class,['id'=>$i,'name'=>'row'.$i]);
    run($a,array_reverse($fields),A::class,['name'=>'row'.$i,'id'=>$i]);
    run($a,$fields,B::class,['id'=>$i,'name'=>'fixed']);
    run($a,$fields,A::class,['id'=>$i,'name'=>'row'.$i]);
    run(new Other(),$fields,A::class,['id'=>12,'name'=>'other']);
    run($a,['id','id'],A::class,null);
    run($a,['id','nonexistent'],A::class,null);
    run($a,['id',null],A::class,null);
    $copy=$fields;
    $ref=&$copy[1];
    run($a,$copy,A::class,null);
    unset($ref);
    $a->name=null;
    run($a,$fields,A::class,['id'=>$i]);
    $a->name="\xff";
    json_decode('{');
    $result=\chamger_orchestra_view_try_map_chunk([$a],A::class,$fields,true,true);
    if ($result!==null || json_last_error()!==JSON_ERROR_SYNTAX) throw new \LogicException('JSON error');
    unset($a);
    if ($weak->get()!==null) throw new \LogicException('retained a source');
}
echo "ok\n";
?>
--EXPECT--
ok
