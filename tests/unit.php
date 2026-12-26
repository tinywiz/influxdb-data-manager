<?php
declare(strict_types=1);

require __DIR__ . '/testlib.php';

$tmp = sys_get_temp_dir() . '/idm-unit-' . bin2hex(random_bytes(5));
mkdir($tmp, 0770, true);
putenv('APP_DATA_DIR=' . $tmp);
putenv('APP_KEY=unit-test-key-not-for-production');
putenv('APP_DISABLE_LEGACY_IMPORT=true');
putenv('APP_TIMEZONE=UTC');
require __DIR__ . '/../src/bootstrap.php';
Legacy::importIfNeeded();

TestRunner::$suite = 'UNIT';
echo "UNIT TESTS\n";

TestRunner::test('RFC3339 nanosecond round trip and offsets', function (): void {
    t_same(0, rfc3339_to_ns('1970-01-01T00:00:00Z'));
    t_same('1970-01-01T00:00:00.000000001Z', ns_to_rfc3339(1));
    t_same('1969-12-31T23:59:59.999999999Z', ns_to_rfc3339(-1));
    t_same(rfc3339_to_ns('2026-01-15T10:00:00.123456789Z'), rfc3339_to_ns('2026-01-15T11:00:00.123456789+01:00'));
    t_same('2026-01-15T10:00:00.123456789Z', validate_rfc3339('2026-01-15T11:00:00.123456789+01:00'));
    t_same('1677-09-21T00:12:44.000000000Z', ns_to_rfc3339(rfc3339_to_ns('1677-09-21T00:12:44.000000000Z')));
    t_same('2262-04-11T23:47:16.854775806Z', ns_to_rfc3339(rfc3339_to_ns('2262-04-11T23:47:16.854775806Z')));
    t_throws(fn() => validate_rfc3339('2026-13-40T10:00:00Z'), InvalidArgumentException::class);
    t_throws(fn() => validate_rfc3339('2026-01-15T10:00:00'), InvalidArgumentException::class, 'RFC3339');
    t_throws(fn() => validate_rfc3339("2026-01-15T10:00:00Z\n|> drop()"), InvalidArgumentException::class);
});

TestRunner::test('time range validation rejects inverted and oversized ranges', function (): void {
    [$s, $e] = validate_time_range('2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z');
    t_same('2026-01-01T00:00:00.000000000Z', $s);
    t_throws(fn() => validate_time_range('2026-02-01T00:00:00Z', '2026-01-01T00:00:00Z'), InvalidArgumentException::class, 'före');
    t_throws(fn() => validate_time_range('2024-01-01T00:00:00Z', '2026-01-01T00:00:00Z'), InvalidArgumentException::class, 'för stort');
    t_same('-30d', validate_lookback('-30d'));
    t_throws(fn() => validate_lookback('-30d) |> drop()'), InvalidArgumentException::class);
});

TestRunner::test('Flux string quoting neutralises injection characters', function (): void {
    $q = flux_quote("a\"b\\c\nd");
    t_same('"a\\"b\\\\c\\nd"', $q);
    t_not_contains("\n", $q);
    t_contains('\\\\', $q);
});

TestRunner::test('Line protocol escaping and all field types', function (): void {
    $line = line_protocol_point(
        'meas, 1',
        ['zone' => 'x=y', 'host' => 'a b'],
        [
            ['field' => 'temp value', 'value' => 21.5, 'type' => 'float'],
            ['field' => 'message', 'value' => "he said \"hi\"\nnext", 'type' => 'string'],
            ['field' => 'n', 'value' => -5, 'type' => 'int'],
            ['field' => 'u', 'value' => '18446744073709551615', 'type' => 'uint'],
            ['field' => 'ok', 'value' => 'true', 'type' => 'bool'],
        ],
        1000000000
    );
    t_contains('meas\\,\\ 1,host=a\\ b,zone=x\\=y ', $line);
    t_contains('temp\\ value=21.5', $line);
    t_contains('message="he said \\"hi\\"\\nnext"', $line);
    t_contains('n=-5i', $line);
    t_contains('u=18446744073709551615u', $line);
    t_contains('ok=true', $line);
    t_true(str_ends_with($line, ' 1000000000'));
    t_throws(fn() => line_protocol_field_value('abc', 'float'), InvalidArgumentException::class);
    t_throws(fn() => line_protocol_field_value('1.5', 'int'), InvalidArgumentException::class);
    t_throws(fn() => line_protocol_field_value('-1', 'uint'), InvalidArgumentException::class);
    t_throws(fn() => line_protocol_field_value('maybe', 'bool'), InvalidArgumentException::class);
    t_throws(fn() => line_protocol_field_value(['x'], 'string'), InvalidArgumentException::class);
});

TestRunner::test('ValueTransformer arithmetic, integer rules and conversions', function (): void {
    $r = ValueTransformer::apply(21.5, 'float', 'multiply', '2', '');
    t_same(43.0, $r['value']);
    t_same('float', $r['type']);
    $r = ValueTransformer::apply(10, 'int', 'add', '5', '');
    t_same(15, $r['value']);
    t_same('int', $r['type']);
    t_throws(fn() => ValueTransformer::apply(10, 'int', 'multiply', '1.25', ''), InvalidArgumentException::class, 'heltal');
    $r = ValueTransformer::apply(10, 'int', 'multiply', '1.25', 'float');
    t_same(12.5, $r['value']);
    t_same('float', $r['type']);
    $r = ValueTransformer::apply(10, 'int', 'multiply', '1.5', '');
    t_same(15, $r['value'], 'whole-number results stay integer');
    t_throws(fn() => ValueTransformer::apply(5, 'float', 'divide', '0', ''), InvalidArgumentException::class, 'noll');
    t_throws(fn() => ValueTransformer::apply(5, 'uint', 'subtract', '10', ''), InvalidArgumentException::class, 'negativt');
    t_throws(fn() => ValueTransformer::apply('offline', 'string', 'multiply', '2', ''), InvalidArgumentException::class, 'Numeriska');
    $r = ValueTransformer::apply('42', 'string', 'convert', null, 'int');
    t_same(42, $r['value']);
    t_same('int', $r['type']);
    $r = ValueTransformer::apply(true, 'bool', 'convert', null, 'string');
    t_same('true', $r['value']);
    t_throws(fn() => ValueTransformer::apply('abc', 'string', 'convert', null, 'int'), InvalidArgumentException::class);
    $r = ValueTransformer::apply('21.5', 'string', 'set', '21.5', 'float');
    t_same(21.5, $r['value']);
    $r = ValueTransformer::apply('anything', 'string', 'set', '', 'string');
    t_same('', $r['value']);
});

TestRunner::test('Flux annotated CSV parser handles repeated tables and typed values', function (): void {
    $csv = "#datatype,string,long,dateTime:RFC3339Nano,string,string,double,string\n" .
        "#group,false,false,true,true,true,false,true\n" .
        "#default,_result,,,,,,\n" .
        ",result,table,_time,_measurement,_field,_value,host\n" .
        ",,0,2026-01-15T10:00:00.000000000Z,temperature,value,21.5,a\n" .
        "#datatype,string,long,dateTime:RFC3339Nano,string,string,long,string\n" .
        ",result,table,_time,_measurement,_field,_value,host\n" .
        ",,1,2026-01-15T10:00:00.000000000Z,energy,count,7,b\n" .
        "#datatype,string,long,dateTime:RFC3339Nano,string,string,string,string\n" .
        ",result,table,_time,_measurement,_field,_value,host\n" .
        ",,2,2026-01-15T10:00:00.000000000Z,temperature,note,\"a,b\",c\n" .
        "#datatype,string,long,dateTime:RFC3339Nano,string,string,boolean,string\n" .
        ",result,table,_time,_measurement,_field,_value,host\n" .
        ",,3,2026-01-15T10:00:00.000000000Z,devices,active,true,d\n";
    $records = FluxCsv::parseRecords($csv);
    t_same(4, count($records), 'repeated header rows must not become data');
    t_same(21.5, $records[0]['value']);
    t_same('float', $records[0]['type']);
    t_same(['host' => 'a'], $records[0]['tags']);
    t_same(7, $records[1]['value']);
    t_same('int', $records[1]['type']);
    t_same('a,b', $records[2]['value']);
    t_same(true, $records[3]['value']);
    t_same('bool', $records[3]['type']);
    t_same('2026-01-15T10:00:00.000000000Z', $records[0]['time']);
    $records = FluxCsv::parseRecords(str_replace(',double,string', ',unsignedLong,string', $csv));
    // Change only the first table's value datatype header; numeric value still parses.
    t_true($records !== []);
    t_throws(fn() => FluxCsv::parseRows("#datatype,string\n#error,boom here\n"), InfluxException::class, 'boom');
    t_same([], FluxCsv::parseRecords(''));
});

TestRunner::test('Import CSV with JSON tags and extra tag columns', function (): void {
    $csv = "time,measurement,field,value,type,tags,zone\n" .
        "2026-01-15T10:00:00Z,temperature,value,21.5,float,\"{\"\"host\"\":\"\"a\"\"}\",north\n" .
        "2026-01-15T10:00:00Z,temperature,label,hello,,,north\n";
    $rows = ImportParser::parse('csv', $csv);
    t_same(2, count($rows));
    t_same(21.5, $rows[0]['value']);
    t_same(['host' => 'a', 'zone' => 'north'], $rows[0]['tags']);
    t_same('string', $rows[1]['type']);
    t_same('hello', $rows[1]['value']);
    t_throws(fn() => ImportParser::parse('csv', "time,measurement,field\n2026-01-15T10:00:00Z,a,b\n"), InvalidArgumentException::class, 'value');
    t_throws(fn() => ImportParser::parse('csv', "time,measurement,field,value,type\nbad,a,b,1,float\n"), InvalidArgumentException::class, 'rad 2');
});

TestRunner::test('Import JSON rows and point objects plus duplicate detection', function (): void {
    $json = json_encode([
        ['time' => '2026-01-15T10:00:00Z', 'measurement' => 'm', 'field' => 'f', 'value' => 1.5, 'tags' => ['host' => 'a']],
        ['time' => '2026-01-15T10:00:00Z', 'measurement' => 'm', 'field' => 'flag', 'value' => true, 'type' => 'bool'],
    ]);
    $rows = ImportParser::parse('json', $json);
    t_same('float', $rows[0]['type']);
    t_same('bool', $rows[1]['type']);
    $points = json_encode([
        ['time' => '2026-01-15T10:00:00Z', 'measurement' => 'm', 'tags' => ['host' => 'a'],
            'fields' => ['f' => ['value' => 2, 'type' => 'int'], 's' => 'x']],
    ]);
    $rows = ImportParser::parse('json', $points);
    t_same(2, count($rows));
    t_same('int', $rows[0]['type']);
    t_same('string', $rows[1]['type']);
    $dup = json_encode([
        ['time' => '2026-01-15T10:00:00Z', 'measurement' => 'm', 'field' => 'f', 'value' => 1, 'type' => 'int'],
        ['time' => '2026-01-15T10:00:00Z', 'measurement' => 'm', 'field' => 'f', 'value' => 2, 'type' => 'int'],
    ]);
    t_throws(fn() => ImportParser::groupWrites(ImportParser::parse('json', $dup)), InvalidArgumentException::class, 'flera gånger');
    t_throws(fn() => ImportParser::parse('json', '{bad json'), InvalidArgumentException::class, 'JSON');
    t_throws(fn() => ImportParser::parse('xml', '<x/>'), InvalidArgumentException::class, 'csv eller json');
});

TestRunner::test('Point key is independent of tag order and delete predicate is quoted', function (): void {
    $a = QueryService::pointKey('2026-01-15T10:00:00.000000000Z', 'm', ['host' => 'a', 'zone' => 'b']);
    $b = QueryService::pointKey('2026-01-15T10:00:00.000000000Z', 'm', ['zone' => 'b', 'host' => 'a']);
    t_same($a, $b);
    t_true($a !== QueryService::pointKey('2026-01-15T10:00:01.000000000Z', 'm', ['host' => 'a', 'zone' => 'b']));
    $pred = OperationService::buildDeletePredicate('weird "measurement"', ['host' => 'a"b', 'zone code' => 'x\\y']);
    t_contains('_measurement="weird \\"measurement\\""', $pred);
    t_contains('host="a\\"b"', $pred);
    t_contains('"zone code"="x\\\\y"', $pred);
    t_contains(' AND ', $pred);
});

TestRunner::test('Credential encryption and password backup envelope', function (): void {
    $enc = Crypto::encrypt('super-secret-token');
    t_true($enc !== 'super-secret-token');
    t_not_contains('super-secret-token', base64_decode($enc, true) ?: '');
    t_same('super-secret-token', Crypto::decrypt($enc));
    t_throws(fn() => Crypto::decrypt(substr($enc, 0, -4) . 'AAAA'), RuntimeException::class);
    $enc2 = Crypto::encrypt('different');
    t_true($enc !== $enc2, 'nonce must be random');

    $envelope = Crypto::encryptWithPassword('top secret', 'correct horse battery');
    t_same('argon2id13', $envelope['kdf']);
    t_not_contains('top secret', json_encode($envelope));
    t_same('top secret', Crypto::decryptWithPassword($envelope, 'correct horse battery'));
    t_throws(fn() => Crypto::decryptWithPassword($envelope, 'wrong password'), InvalidArgumentException::class);
    t_throws(fn() => Crypto::encryptWithPassword('x', 'short'), InvalidArgumentException::class);
});

TestRunner::test('Database schema, users, roles and last-admin protection', function (): void {
    t_true(Database::pdo()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn() !== false);
    t_same(3, (int)Database::pdo()->query('PRAGMA user_version')->fetchColumn());
    t_true(Database::pdo()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='rebuild_jobs'")->fetchColumn() !== false);
    t_true(Auth::setupRequired());
    $id = Auth::createUser('admin', 'correct-horse-battery', 'admin');
    t_same(1, $id);
    t_true(!Auth::setupRequired());
    t_throws(fn() => Auth::createUser('admin', 'another-long-pass', 'editor'), ApiException::class, 'upptaget');
    t_throws(fn() => Auth::createUser('x', 'short', 'admin'), InvalidArgumentException::class);
    t_throws(fn() => Auth::createUser('validname', 'another-long-pass', 'superuser'), InvalidArgumentException::class);
    t_same(1, count(Auth::listUsers()));
    t_throws(fn() => Auth::updateUser($id, 'viewer'), ApiException::class, 'administratör');
    $id2 = Auth::createUser('admin2', 'another-long-pass', 'admin');
    Auth::updateUser($id, 'editor');
    t_same('editor', Auth::findUser($id)['role']);
    t_throws(fn() => Auth::deleteUser($id2), ApiException::class, 'administratör');
    Auth::createUser('admin3', 'another-long-pass', 'admin');
    Auth::deleteUser($id2);
    t_same(null, Auth::findUser($id2));
    $field = (new PDO('sqlite:' . Database::path()))->query('SELECT password_hash FROM users WHERE id=' . $id)->fetchColumn();
    t_true(str_starts_with((string)$field, '$argon2id$') || str_starts_with((string)$field, '$2y$'));
    t_true(password_verify('correct-horse-battery', (string)$field));
});

TestRunner::test('Connections encrypt tokens and never expose them in lists', function (): void {
    $id = ConnectionService::save(['name' => 'Local', 'url' => 'http://127.0.0.1:8086/', 'org' => 'test-org', 'token' => 'tok-123']);
    $list = ConnectionService::listForUser(1);
    t_same(1, count($list));
    t_same($id, $list[0]['id']);
    t_same('http://127.0.0.1:8086', $list[0]['url']);
    t_true(!array_key_exists('token', $list[0]));
    t_true(!array_key_exists('token_enc', $list[0]));
    $row = ConnectionService::get($id);
    t_true($row['token_enc'] !== 'tok-123');
    t_not_contains('tok-123', (string)$row['token_enc']);
    t_same('tok-123', ConnectionService::tokenFor($row));
    ConnectionService::save(['id' => $id, 'name' => 'Local', 'url' => 'http://127.0.0.1:8086', 'org' => 'test-org', 'token' => '']);
    t_same('tok-123', ConnectionService::tokenFor(ConnectionService::get($id)), 'blank token keeps old');
    ConnectionService::save(['id' => $id, 'name' => 'Local', 'url' => 'http://127.0.0.1:8086', 'org' => 'test-org', 'token' => 'tok-new']);
    t_same('tok-new', ConnectionService::tokenFor(ConnectionService::get($id)));
    t_throws(fn() => ConnectionService::validateUrl('javascript:alert(1)'), InvalidArgumentException::class);
    t_throws(fn() => ConnectionService::validateUrl('http://user:pass@example.com'), InvalidArgumentException::class);
    t_throws(fn() => ConnectionService::validateUrl('http://example.com/?x=1'), InvalidArgumentException::class);
    t_same(1, ConnectionService::activeId(1));
    t_throws(fn() => ConnectionService::save(['name' => 'Bad', 'url' => 'ftp://x', 'org' => 'o', 'token' => 't']), InvalidArgumentException::class);
});

TestRunner::test('Encrypted settings backup hides secrets and decrypts to the right payload', function (): void {
    $json = BackupService::exportEncrypted('backup-passphrase');
    t_not_contains('tok-new', $json);
    t_not_contains('admin', $json);
    t_not_contains('test-org', $json);
    $envelope = json_decode($json, true);
    t_same('influxdb-data-manager-backup', $envelope['format']);
    $plain = Crypto::decryptWithPassword($envelope['encrypted_payload'], 'backup-passphrase');
    $payload = json_decode($plain, true);
    t_same('influxdb-data-manager-settings', $payload['format']);
    t_same('tok-new', $payload['connections'][0]['token']);
    t_same('test-org', $payload['connections'][0]['org']);
    t_true(count($payload['users']) >= 1);
    t_throws(fn() => BackupService::restore($json, 'wrong-passphrase'), InvalidArgumentException::class);
    t_throws(fn() => BackupService::restore('{"format":"nope"}', 'backup-passphrase'), InvalidArgumentException::class);

    // A backup made by schema v1 (release 1.0.0) must still restore.
    $legacyPayload = $payload;
    $legacyPayload['schema_version'] = 1;
    $legacyEnvelope = $envelope;
    $legacyEnvelope['encrypted_payload'] = Crypto::encryptWithPassword(
        json_encode($legacyPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'backup-passphrase'
    );
    $restored = BackupService::restore(json_encode($legacyEnvelope), 'backup-passphrase');
    t_same(true, $restored['logout_required']);
    t_same(0, (int)Database::pdo()->query('SELECT COUNT(*) FROM rebuild_jobs')->fetchColumn());
});

TestRunner::test('Schema v1 database upgrades to v3 and creates rebuild_jobs', function () use ($tmp): void {
    $path = $tmp . '/schema-v1-upgrade.sqlite';
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA user_version = 1');
    $migration = new ReflectionMethod(Database::class, 'migrate');
    $migration->invoke(null, $pdo);
    t_same(3, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
    t_true($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='rebuild_jobs'")->fetchColumn() !== false);
    $columns = array_column($pdo->query('PRAGMA table_info(rebuild_jobs)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    t_true(in_array('field_map', $columns, true));
});

TestRunner::test('Schema v2 rebuild job migrates its field into field_map', function () use ($tmp): void {
    $path = $tmp . '/schema-v2-upgrade.sqlite';
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE rebuild_jobs (id TEXT PRIMARY KEY, field TEXT NOT NULL, target_type TEXT NOT NULL)');
    $pdo->exec("INSERT INTO rebuild_jobs VALUES ('job1', 'reading', 'float'), ('job2', '', '')");
    $pdo->exec('PRAGMA user_version = 2');
    $migration = new ReflectionMethod(Database::class, 'migrate');
    $migration->invoke(null, $pdo);
    t_same(3, (int)$pdo->query('PRAGMA user_version')->fetchColumn());
    $rows = $pdo->query('SELECT id, field_map FROM rebuild_jobs ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    t_same(['reading' => 'float'], json_decode((string)$rows['job1'], true));
    t_same([], json_decode((string)$rows['job2'], true));
});

TestRunner::test('English localization catalog translates messages, HTML and attributes', function (): void {
    $prop = new ReflectionProperty(I18n::class, 'current');
    $old = $prop->getValue();
    $prop->setValue(null, 'en');
    try {
        t_same('Explore', t('Utforska'));
        t_same('Invalid value for Field.', I18n::translate('Ogiltigt värde för {label}.', ['label' => 'Field']));
        t_same('Explore', I18n::forClient()['Utforska'] ?? null);
        $html = I18n::localizeHtml(
            '<!doctype html><html lang="sv"><head><meta charset="utf-8"><title>Logga in</title></head><body>'
            . '<button aria-label="Stäng">Utforska</button><pre>Utforska</pre></body></html>'
        );
        t_contains('<html lang="en">', $html);
        t_contains('>Explore</button>', $html);
        t_contains('aria-label="Close"', $html);
        t_contains('<pre>Utforska</pre>', $html);
    } finally {
        $prop->setValue(null, $old);
    }
    t_same('Utforska', t('Utforska'));
});

t_rmdir_recursive($tmp);
TestRunner::summary();
