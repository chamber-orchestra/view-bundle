--TEST--
Elasticsearch cursor projection preserves exact sort tokens, validates lookahead and reverses only visible hits
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
function page($json, $limit, $reverse = false) {
    json_decode('{');
    $result = chamger_orchestra_view_try_elasticsearch_page($json, ['label'=>'string'], ['label'=>['_source','name']], $limit, $reverse);
    if (json_last_error() !== JSON_ERROR_SYNTAX) throw new LogicException('JSON state');
    return $result;
}
$names = ['<&"🐘', 'b', '最後', 'private'];
$sorts = ['[ 18446744073709551615, "abc" ]', '[-123, 2.50e-6, null]', '[true,false,"x\u0061"]', '[4]'];
$items = [];
foreach ($names as $i => $name) {
    $items[] = '{"_source":{"name":'.json_encode($name, JSON_UNESCAPED_UNICODE).',"hidden":"secret","sort":[0]},"sort": '.$sorts[$i].' }';
}
$before = '{"hits":{"total":{"value":9,"relation":"eq"},"hits": ';
$after = '},"pit_id":"do-not-expose","aggregations":{"a":[1,2]}}';
foreach ([0,1,2,3,4] as $n) {
    $list = '[ '.implode(" ,\n", array_slice($items, 0, $n)).' ]';
    $raw = $before.$list.$after;
    $visible = min($n, 3);
    foreach ([false, true] as $reverse) {
        $value = page($raw, 3, $reverse);
        $rows = array_map(fn ($name) => ['label'=>$name], array_slice($names, 0, $visible));
        $expected = json_encode(['data'=>$reverse ? array_reverse($rows) : $rows],15);
        if (null === $value || count($value) !== 7 || $value[0] !== $expected) throw new LogicException('wrong projection');
        if (substr($raw, $value[1], $value[2]) !== $list || count($value[3]) !== 2*$n) throw new LogicException('wrong list index');
        foreach (array_slice($items, 0, $n) as $i => $item) {
            if (substr($raw, $value[3][2*$i], $value[3][2*$i+1]) !== $item) throw new LogicException('wrong hit offsets');
        }
        if (array_slice($value,4) !== [$n ? $sorts[0] : null, $sorts[$visible-1] ?? null, $n>3 ? $sorts[3] : null]) throw new LogicException('lost sort precision');
    }
}
$single = '{"_source":{"name":"a"}}';
$first = $before.'['.$single;
$end = ']'.$after;
if (array_slice(page($first.$end,PHP_INT_MAX),4) !== [null,null,null]) throw new LogicException('numbered page');
if (page($first.',{"sort":[123]}'.$end,1)[6] !== '[123]') throw new LogicException('projected lookahead');
foreach (['',$first.$end.'x', $first.',{},{}'.$end, $first.',{"x":[1,]}'.$end, $first.',{"x":"\udfff"}'.$end, $first.',{"sort":{} }'.$end,
          $first.',{"sort":[1],"sort":[2]}'.$end, $first.',{"sort":[[1]]}'.$end, $first.',{"sort":[1,]}'.$end,
          '{"hits":{"hits":[]},"terminated_early":true}', '{"hits":{"hits":[]},"_shards":{"failed":1}}', '{"hits":{"hits":[]},"timed_out":true}'] as $bad) {
    if (null !== page($bad, 1, true)) throw new LogicException('accepted invalid input');
}
if (page($first.$end,0) !== null || page($first.$end,-1) !== null) throw new LogicException('invalid limit');
echo "ok\n";
?>
--EXPECT--
ok
