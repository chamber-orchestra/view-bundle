--TEST--
Scalar projection and JSON preserve field order, null omission, empty rows, and JSON encoding flags
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
class Output {public function __construct(public ?string $title=null,public ?float $price=null,public ?bool $on=null){} private string $private='secret';}
$rows=[new Output('Привет <>&"\'/',-0.0,false),new Output(),new Output('0',1.5,true)];
$fields=['on','title','price'];
$expected=[['on'=>false,'title'=>$rows[0]->title,'price'=>-0.0],[],['on'=>true,'title'=>'0','price'=>1.5]];
var_dump(chamger_orchestra_view_try_normalize($rows,$fields)===$expected);
var_dump(chamger_orchestra_view_try_json($rows,$fields)===json_encode(['data'=>$expected],15));
var_dump(chamger_orchestra_view_try_json($rows[1],$fields)==='{"data":[]}');
var_dump(chamger_orchestra_view_try_normalize($rows[0],['private']));
var_dump(chamger_orchestra_view_try_json([new Output("\xff")],$fields));
var_dump(chamger_orchestra_view_try_json([new Output(null,INF)],$fields));
var_dump(chamger_orchestra_view_try_json([$rows[0],new stdClass()],$fields));
var_dump(chamger_orchestra_view_try_json([5=>$rows[0]],$fields));
var_dump(chamger_orchestra_view_try_json($rows[0],['on','on']));
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
NULL
NULL
NULL
NULL
NULL
NULL
