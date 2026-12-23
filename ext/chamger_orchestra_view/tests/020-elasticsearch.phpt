--TEST--
Elasticsearch hits go directly to a complete JSON response, with strict scalar selection and no partial output
--EXTENSIONS--
chamger_orchestra_view
--FILE--
<?php
function verifyHits(array $hits, array $schema, array $paths, ?string $expected): void {
    json_decode('{');
    $actual = chamger_orchestra_view_try_elasticsearch($hits, $schema, $paths);
    if ($actual !== $expected || json_last_error() !== JSON_ERROR_SYNTAX) {
        throw new LogicException('Unexpected projection or JSON error state');
    }
}
$schema = ['key'=>'string', 'label'=>'string', 'price'=>'int', 'rank'=>'?float', 'name'=>'?string', 'active'=>'bool'];
$paths = ['key'=>['_id'], 'label'=>['_source','title'], 'price'=>['fields','price.raw'], 'rank'=>['_score'], 'name'=>['_source','brand','name'], 'active'=>['_source','active']];
$hit = ['_id'=>'01','_score'=>0.5,'_source'=>['title'=>'雪 & <a>', 'active'=>false, 'private'=>'secret'], 'fields'=>['price.raw'=>[0]]];
$row = ['key'=>'01','label'=>'雪 & <a>', 'price'=>0, 'rank'=>0.5, 'active'=>false];
$other = $hit;
$other['_source']['brand'] = ['name'=>'A', 'cost'=>123];
$other['_score'] = null;
$b = ['key'=>'01','label'=>'雪 & <a>', 'price'=>0, 'name'=>'A', 'active'=>false];
verifyHits([$hit,$other,$hit],$schema,$paths,json_encode(['data'=>[$row,$b,$row]],15));
verifyHits([['_source'=>[]]],['a'=>'?int'],['a'=>['_source','a']],'{"data":[[]]}');
foreach ([null, 3, [], ['_id'=>1]+$hit, ['_source'=>['title'=>"\xff",'active'=>true]]+$hit,
          ['_score'=>INF]+$hit, ['fields'=>['price.raw'=>[1,2]]]+$hit, ['fields'=>['price.raw'=>[1=>2]]]+$hit] as $bad) {
    verifyHits([$hit,$bad],$schema,$paths,null);
}
foreach ([[], [1=>'_id'], ['_routing'], ['_id','x'], ['_source'], ['_source',null], ['_source',''], ['fields']] as $bad) {
    verifyHits([$hit],$schema,['key'=>$bad]+$paths,null);
}
verifyHits([$hit],$schema,[],null);
verifyHits([['_source'=>['sizes'=>[42]]]],['n'=>'int'],['n'=>['_source','sizes','0']],'{"data":[{"n":42}]}');
verifyHits([['_source'=>['x'=>false]]],['a'=>'?string'],['a'=>['_source','x','y']],null);
verifyHits([['fields'=>['n'=>[null]]]],['n'=>'?int'],['n'=>['fields','n']],'{"data":[[]]}');
$ref = 'ok';
verifyHits([['_source'=>['x'=>&$ref]]],['x'=>'string'],['x'=>['_source','x']],null);
verifyHits([$hit],['key'=>'string'],['wrong'=>['_id']],null);
verifyHits([2=>$hit],$schema,$paths,null);
$wide = $selectors = [];
for ($i=0;$i<129;$i++) {
    $wide["f$i"] = 'string';
    $selectors["f$i"] = ['_id'];
}
verifyHits([$hit],$wide,$selectors,null);
echo "ok\n";
?>
--EXPECT--
ok
