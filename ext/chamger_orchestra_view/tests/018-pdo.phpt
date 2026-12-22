--TEST--
PDO rows are consumed once, preserving scalar types and JSON failures
--EXTENSIONS--
chamger_orchestra_view
pdo
pdo_sqlite
--FILE--
<?php
$db = new PDO('sqlite::memory:');
if (PHP_VERSION_ID < 80512) {
    $stmt = $db->query('SELECT 42 AS id');
    if (chamger_orchestra_view_try_pdo($stmt, ['id'=>'int'], 100) !== null || $stmt->fetchColumn() !== 42) {
        throw new LogicException('The fallback needs an untouched cursor.');
    }
    echo "ok\n";
    return;
}
$schema = ['id'=>'int', 'name'=>'?string', 'v'=>'float'];
$stmt = $db->prepare("SELECT 1 AS id, 'a<&🌍' AS name, 1.5 AS v UNION ALL SELECT 2, NULL, 2.5");
for ($i=0;$i<20;++$i) {
    $stmt->execute();
    json_decode('{');
    $body = chamger_orchestra_view_try_pdo($stmt, $schema, 2);
    if ($body !== '{"data":[{"id":1,"name":"a\u003C\u0026\ud83c\udf0d","v":1.5},{"id":2,"v":2.5}]}'
        || json_last_error() !== JSON_ERROR_SYNTAX || $stmt->fetch() !== false) throw new LogicException('body');
    $stmt->closeCursor();
}
$stmt = $db->query('SELECT 1 AS id WHERE 0');
if (chamger_orchestra_view_try_pdo($stmt,['id'=>'int'], 2) !== '{"data":[]}') throw new LogicException('empty');
$stmt = $db->query('SELECT 1 AS id');
if (chamger_orchestra_view_try_pdo($stmt,['id'=>'unknown'], 2) !== null || $stmt->fetchColumn() !== 1) throw new LogicException('consumed');
foreach (["SELECT 1 AS id UNION ALL SELECT 'bad'", "SELECT NULL AS id"] as $sql) {
    try { chamger_orchestra_view_try_pdo($db->query($sql), ['id'=>'int'], 2); throw new LogicException('type'); }
    catch (UnexpectedValueException) {}
}
try { chamger_orchestra_view_try_pdo($db->query("SELECT CAST(X'ff' AS TEXT) AS id"), ['id'=>'string'], 2); throw new LogicException('utf8'); }
catch (JsonException $e) { if ($e->getCode()!==JSON_ERROR_UTF8) throw $e; }
echo "ok\n";
?>
--EXPECT--
ok