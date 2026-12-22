--TEST--
Scalar rows enforce their schema before returning a JSON fragment
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
function verifyRows(array $rows, array $fields, bool $numeric, ?string $expected): void {
    foreach ([true, false] as $first) foreach ([true, false] as $last) {
        json_decode('{');
        $json = chamger_orchestra_view_try_rows($rows, $fields, $numeric, $first, $last);
        $want = $expected === null ? null : ($first ? '{"data":[' : ',').$expected.($last ? ']}' : '');
        if ($json !== $want || json_last_error() !== JSON_ERROR_SYNTAX) {
            throw new LogicException('Unexpected result');
        }
    }
}
$fields = ['id'=>'int', 'a<&'=>'?string', 'flag'=>'bool', 'amount'=>'float'];
$a = [PHP_INT_MAX, null, false, -0.0];
$b = [0, 'А / 雪 🌍', true, 0.2];
$x = array_combine(array_keys($fields), $a);
$y = array_combine(array_keys($fields), $b);
$ref = json_encode(array_filter($x, static fn ($v) => null !== $v), 15).','.json_encode($y, 15);
verifyRows([$a,$b], $fields, true, $ref);
verifyRows([$x,array_reverse($y,true)], $fields, false, $ref);
verifyRows([['n'=>null]], ['n'=>'?int'], false, '[]');
foreach ([[], [1], [1,null,1,0.0], ['0',null,false,0.0], [1,null,true,NAN], [1,"\xff",true,1.0],
          [1,[],false,0.0], [1,new stdClass(),false,0.0], [1,null,true,0.0,'extra'], [1=>1,2=>null,3=>false,4=>0.0],
          [1=>null,0=>1,2=>false,3=>0.0], false] as $bad) {
    verifyRows([$a, $bad], $fields, true, null);
}
verifyRows([$x, ['id'=>0,'private'=>'x','flag'=>true,'amount'=>0.0]], $fields, false, null);
verifyRows([], $fields, true, null);
foreach ([[], ['int'], ['x'=>''], ['x'=>'??int'], ['x'=>'int'."\0"], ['x'=>false], ["\xff"=>'int']] as $bad) {
    verifyRows([[1]], $bad, true, null);
}
foreach ([128,129] as $n) {
    $wide = [];
    for ($i=0; $i<$n; ++$i) $wide['f'.$i] = 'int';
    verifyRows([range(1,$n)], $wide, true, $n===128 ? json_encode(array_combine(array_keys($wide),range(1,$n))) : null);
}
echo "ok\n";
?>
--EXPECT--
ok
