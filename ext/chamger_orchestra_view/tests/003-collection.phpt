--TEST--
Collection binding preserves defaults, independent objects and order, and declines mixed rows
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass {
    public function __construct(object $source) { $this->id = $source->id; }
}
class Output extends BindView {public int $id;public string $text='kept';}
class Custom extends Output {public function __construct(object $source){parent::__construct($source);}}
class Input {public function __construct(public int $id, public string $text='ignore'){}}
$a=new Input(1);$b=new Input(2);$first=new Output($a);
$rows=\chamger_orchestra_view_try_bind_many($first,[8=>$a,13=>$b,'last'=>$b],['id','text']);
var_dump($rows[0]===$first,$rows[1]!==$rows[2],$rows[2]->id,$rows[1]->text);
var_dump(\chamger_orchestra_view_try_bind_many($first,[$a,new \stdClass()],['id']));
var_dump(\chamger_orchestra_view_try_bind_many(new Custom($a),[$a,$b],['id']));
var_dump(\chamger_orchestra_view_try_bind_many($first,[],['id']));
unset($b->id);
var_dump(\chamger_orchestra_view_try_bind_many($first,[$a,$b],['id']));
?>
--EXPECT--
bool(true)
bool(true)
int(2)
string(4) "kept"
NULL
NULL
NULL
NULL
