--TEST--
Raw Elasticsearch projects scalars in schema order, validates ignored values and returns the exact hits span
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
$schema = ['name'=>'string','score'=>'?float','id'=>'string','price'=>'int','active'=>'bool'];
$paths = ['id'=>['_id'],'active'=>['_source','active'],'price'=>['fields','n'],'score'=>['_score'],'name'=>['_source','brand','name']];
$hit = ['_id'=>'007', '_score'=>1.25, '_source'=>['active'=>false,'brand'=>['name'=>"雪 🎉 & <x>\"\n"]], 'fields'=>['n'=>[-4]], 'ignored'=>[1.1, true, null, ['key'=>'s']]];
$row = ['name'=>$hit['_source']['brand']['name'],'score'=>1.25,'id'=>'007','price'=>-4,'active'=>false];
function attempt($raw,$schema,$paths) {
    json_decode('{');
    $result = chamger_orchestra_view_try_elasticsearch_json($raw,$schema,$paths);
    if (json_last_error() !== JSON_ERROR_SYNTAX) throw new LogicException('JSON state');
    return $result;
}
foreach ([0, JSON_UNESCAPED_UNICODE, JSON_PRETTY_PRINT] as $flags) {
    foreach ([0,2,137] as $n) {
        $hits = json_encode(array_fill(0,$n,$hit),$flags);
        $pre = '{"_shards":{"failed":0},"timed_out":false,"hits":{"total":45, "hits": ';
        $raw = $pre.$hits.' }, "aggregations":{"brands":[1,2,3]}}';
        $expected = [json_encode(['data'=>array_fill(0,$n,$row)],15),strlen($pre),strlen($hits)];
        $indexed = chamger_orchestra_view_try_elasticsearch_json($raw, $schema, $paths, true);
        if (array_slice($indexed, 0, 3) !== $expected || count($indexed[3]) !== 2*$n) throw new LogicException('wrong index');
        for ($i=0; $i<$n; ++$i) {
            $slice = substr($raw, $indexed[3][2*$i], $indexed[3][2*$i+1]);
            if (json_decode($slice,true,512,JSON_THROW_ON_ERROR) !== $hit) throw new LogicException('wrong hit boundary');
        }
        if ($expected !== attempt($raw,$schema,$paths)) throw new LogicException('wrong result');
    }
}
foreach (['1.00','-0.0','1e-7','1e+5','9223372036854775808'] as $number) {
    $raw = '{"hits":{"hits":[{"_score":'.$number.'}]}}';
    if (attempt($raw,['n'=>'float'],['n'=>['_score']])[0] !== json_encode(['data'=>[['n'=>json_decode($number)]]])) throw new LogicException('number');
}
foreach (['', '{}','{"hits":{"hits":[{}]}}', $raw.'0', '{"hits":{"hits":[]},"error":false}', '{"hits":{"hits":[]},"timed_out":true}', '{"hits":{"hits":[]},"_shards":{"failed":1}}', '{"hits":{"hits":[]},"hits":{}}', '{"hits":{"hits":[]},"unused":[1,]}', '{"hits":{"hits":[]},"x":"\udfff"}', '{"hits":{"hits":[]},"x":"'."\xff".'"}'] as $bad) {
    if (null !== attempt($bad,$schema,$paths)) throw new LogicException('accepted invalid input');
}
echo "ok\n";
?>
--EXPECT--
ok
