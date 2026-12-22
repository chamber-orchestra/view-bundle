--TEST--
Only the selected public typed properties are copied, with normal Zend value ownership
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
class Input {
    public int $id = 7;
    public string $title = 'original';
    public array $tags = ['test'];
    public ?string $empty = null;
    public string $other = 'untouched';
}
class Output {
    public int $id;
    public ?string $title = 'manual';
    public ?array $tags = null;
    public ?string $empty;
    public ?string $other = null;
}
$in = new Input();
$out = new Output();
var_dump(chamger_orchestra_view_try_bind($out, $in, ['id','title','tags','empty']));
$in->tags[0] = 'changed';
var_dump($out->id, $out->title, $out->tags[0], $out->empty, $out->other);
?>
--EXPECT--
bool(true)
int(7)
string(6) "manual"
string(4) "test"
NULL
NULL
