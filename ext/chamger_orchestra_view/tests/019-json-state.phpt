--TEST--
JSON error state is preserved for row helpers and failed object projections across PHP versions
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
final class StateRow {
    public function __construct(public string $label) {}
}
function state(): array {
    return [json_last_error(), json_last_error_msg()];
}
foreach (['{', '[1,', '"'.chr(255).'"'] as $broken) {
    json_decode($broken);
    $prior = state();
    foreach (["<a/>", str_repeat('x', 4097), "\xff", "\xed\xa0\x80"] as $s) {
        $rows = chamger_orchestra_view_try_rows([[$s]], ['label'=>'string'], true, true, true);
        if (state() !== $prior) {
            throw new LogicException('Row projection leaked JSON status');
        }
        if ($rows === null) {
            if (chamger_orchestra_view_try_json(new StateRow($s), ['label']) !== null || state() !== $prior) {
                throw new LogicException('Failed projection leaked JSON status');
            }
        } elseif ($rows !== json_encode(['data'=>[['label'=>$s]]], 15 | JSON_THROW_ON_ERROR)) {
            throw new LogicException('Unexpected encoding');
        }
    }
    $json = chamger_orchestra_view_try_json(new StateRow('ok'), ['label']);
    if ($json !== '{"data":{"label":"ok"}}' || json_last_error() !== JSON_ERROR_NONE) {
        throw new LogicException('Successful projection must clear the error');
    }
}
echo "ok\n";
?>
--EXPECT--
ok
