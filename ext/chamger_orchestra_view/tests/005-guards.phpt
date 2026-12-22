--TEST--
Collection and scalar helpers reject references, lazy objects, mixed classes and partial output
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
namespace ChamberOrchestra\ViewBundle\View;
abstract class BindView extends \stdClass {
    public function __construct(object $source) { $this->tags = $source->tags; }
}
class Output extends BindView { public array $tags; }
class Input { public array $tags = [0]; public int $id = 1; }
$a = new Input();
$b = new Input();
$first = new Output($a);
$many = \chamger_orchestra_view_try_bind_many($first, [$a, $b, $b], ['tags']);
$many[1]->tags[] = 1;
var_dump($many[2]->tags === [0] && $b->tags === [0]);
$lazy = (new \ReflectionClass(Input::class))->newLazyGhost(static function () { throw new \LogicException(); });
var_dump(\chamger_orchestra_view_try_bind_many($first, [$a, $lazy], ['tags']));
var_dump(\chamger_orchestra_view_try_normalize([$a, $lazy], ['id']));
var_dump(\chamger_orchestra_view_try_json([$a, $lazy], ['id']));
$readonly = new readonly class(123) {
    public function __construct(public int $id) {}
};
var_dump(\chamger_orchestra_view_try_json($readonly, ['id']) === '{"data":{"id":123}}');
$ref = &$b->id;
var_dump(\chamger_orchestra_view_try_normalize([$a, $b], ['id']));
var_dump(\chamger_orchestra_view_try_json([$a, $b], ['id']));
var_dump(\chamger_orchestra_view_try_normalize([$a], array_fill(0, 129, 'id')));
var_dump(\chamger_orchestra_view_try_json([$a], ['id', 1]));
json_decode('{');
var_dump(\chamger_orchestra_view_try_json([$a, $b], ['id']) === null && json_last_error() === JSON_ERROR_SYNTAX);
var_dump(\chamger_orchestra_view_try_json($a, ['id']) === '{"data":{"id":1}}' && json_last_error() === JSON_ERROR_NONE);
?>
--EXPECT--
bool(true)
NULL
NULL
NULL
bool(true)
NULL
NULL
NULL
NULL
bool(true)
bool(true)
