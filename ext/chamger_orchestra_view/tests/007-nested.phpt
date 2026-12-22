--TEST--
Nested opt-in projection uses the exact child type, declared field order and bounded depth
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
class Child {public int $id=10;public string $extra='do not include';}
class Sub extends Child {}
class ParentRow {public function __construct(public ?Child $child){}}
$rows=[new ParentRow(null),new ParentRow(new Child())];
$fields=[['child',Child::class,['id']]];
$expected=[[],['child'=>['id'=>10]]];
var_dump(chamger_orchestra_view_try_json($rows,$fields)===json_encode(['data'=>$expected],15));
var_dump(chamger_orchestra_view_try_normalize($rows,$fields)===$expected);
$rows[]=new ParentRow(new Sub());
var_dump(chamger_orchestra_view_try_json($rows,$fields));
var_dump(chamger_orchestra_view_try_normalize($rows,$fields));
class LoopRow {public LoopRow $next;}
$loop=new LoopRow();$loop->next=$loop;
$plan=[];for($i=0;$i<12;$i++)$plan=[['next',LoopRow::class,$plan]];
var_dump(chamger_orchestra_view_try_json($loop,$plan));
var_dump(chamger_orchestra_view_try_normalize($loop,$plan));
var_dump(chamger_orchestra_view_try_json($loop,[['next',LoopRow::class,'bogus']]));
?>
--EXPECT--
bool(true)
bool(true)
NULL
NULL
NULL
NULL
NULL
