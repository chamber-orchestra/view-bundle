--TEST--
Source objects to JSON without materializing Views, strict fallback and defaults
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass {public function __construct(object $source){throw new \Exception();}}
class Item extends BindView {public int $id;public ?string $title=null;public bool $flag=false;}
class Custom extends Item {public function __construct(object $source){}}
class Row {public function __construct(public int|string $id,public ?string $title=null,public bool $flag=true){}}
$a=new Row(1,'<foo>');$b=new Row(2);$bad=new Row('3');
$names=['id','title','flag'];
var_dump(\chamger_orchestra_view_try_map_json(['x'=>$a,5=>$b],Item::class,$names)===json_encode(['data'=>[['id'=>1,'title'=>'<foo>','flag'=>false],['id'=>2,'flag'=>false]]],15));
foreach ([[$a,$bad],[$a,new \stdClass()],[$a,new Row(1,"\xff")]] as $rows) {
    var_dump(\chamger_orchestra_view_try_map_json($rows,Item::class,$names));
}
var_dump(\chamger_orchestra_view_try_map_json([$a],Custom::class,$names));
var_dump(\chamger_orchestra_view_try_map_json([$a],Item::class,['id','id']));
var_dump(\chamger_orchestra_view_try_map_json([$a],Item::class,['missing']));
?>
--EXPECT--
bool(true)
NULL
NULL
NULL
NULL
NULL
NULL
