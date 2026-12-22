--TEST--
Unsupported mappings decline before any assignment, callback, or lazy initialization
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
class FromRow {
    public int $id = 7;
    public string $title = 'test';
    public static string $shared = 'x';
}
class Row {
    public ?int $id = null;
    public ?string $title = null;
    public static string $shared = 'y';
}
function decline($out, $in, $names = ['id','title']) {
    if (chamger_orchestra_view_try_bind($out, $in, $names) || $out->id !== null) {
        throw new Exception('Partially processed an unsupported plan');
    }
}
$in = new FromRow();
foreach ([['id', 'missing'], ['id', 1], ['id', 'shared'], array_fill(0, 129, 'id')] as $names) {
    decline(new Row(), $in, $names);
}
decline(new Row(), new class {
    public int $id = 1;
    private string $title = 'secret';
});
decline(new Row(), new class {
    public int $id = 1;
    public string $title { get => throw new Exception('hook invoked'); }
});
decline(new class {
    public ?int $id = null;
    public private(set) ?string $title = null;
}, $in);
decline(new class {
    public ?int $id = null;
    public readonly string $title;
}, $in);
decline(new class {
    public ?int $id = null;
    public ?int $title = null;
}, $in);
decline(new Row(), (new ReflectionClass(FromRow::class))->newLazyGhost(static fn() => throw new Exception('initialized')));
$out = new Row();
$alias = &$out->title;
decline($out, $in);
$in2 = new FromRow();
unset($in2->title);
decline(new Row(), $in2);
$ref = &$in->title;
decline(new Row(), $in);
echo "ok\n";
?>
--EXPECT--
ok
