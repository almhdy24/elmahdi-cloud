import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_auth.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_backup.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', token = 'd' * 64;
  final store = <String, List<int>>{};
  final versions = <String, int>{};
  final calls = <String>[];
  var state = 'ok', corrupt = false;
  final mock = MockClient((r) async {
    final part = r.url.path.split('/apps/demo/backup/').last;
    calls.add(part);
    check(r.method == 'POST' && r.headers['X-Project-Key'] == pub && r.headers['Authorization'] == 'Bearer $token', 'headers on every call');
    final j = jsonDecode(r.body) as Map;
    if (state == 'denied') return http.Response('{"ok":false,"code":"denied"}', 403);
    if (state == 'html') return http.Response('<html>', 502);
    String info(String name, int v, List<int> data) => jsonEncode({'name': name, 'version': v, 'label': 'L', 'bytes': data.length, 'checksum': sha256.convert(data).toString(), 'created': 1766102400});
    switch (part) {
      case 'put':
        check(r.headers['Idempotency-Key']!.length >= 8, 'idempotency key on put');
        final data = base64.decode(j['payload'] as String);
        check(sha256.convert(data).toString() == j['checksum'], 'the client sends the right checksum');
        final name = j['name'] as String, current = versions[name] ?? 0;
        if (j.containsKey('expected_version') && j['expected_version'] != current) {
          return http.Response(jsonEncode({'ok': false, 'code': 'version_conflict', 'details': {'current_version': current}}), 409);
        }
        if (data.length > 1000) return http.Response('{"ok":false,"code":"backup_too_large"}', 413);
        versions[name] = current + 1;
        store['$name/${current + 1}'] = data;
        return http.Response('{"ok":true,"kept":1,"backup":${info(name, current + 1, data)}}', 200);
      case 'get':
        final name = j['name'] as String, v = (j['version'] as int?) ?? versions[name];
        final data = store['$name/$v'];
        if (data == null) return http.Response('{"ok":false,"code":"backup_not_found"}', 404);
        final body = jsonDecode(info(name, v!, data)) as Map;
        body['payload'] = base64.encode(corrupt ? [...data.sublist(1), 0] : data);
        return http.Response(jsonEncode({'ok': true, 'backup': body}), 200);
      case 'list':
        return http.Response(jsonEncode({'ok': true, 'backups': [jsonDecode(info('default', 2, [1, 2]))], 'limits': {'enabled': true, 'max_bytes': 1000, 'versions': 3, 'user_quota': 5000, 'used': 2}}), 200);
      case 'delete':
        return http.Response('{"ok":true,"removed":${j.containsKey('version') ? 1 : 2}}', 200);
    }
    return http.Response('{"ok":false,"code":"unknown_action"}', 404);
  });
  final auth = CloudAuth(project: 'demo', environment: 'prod', app: 'demo', publicKey: pub, client: mock,
      session: CloudSession('u1', token, 'e' * 64, DateTime.now().millisecondsSinceEpoch ~/ 1000 + 900));
  final backup = CloudBackup(auth, project: 'demo', app: 'demo', client: mock);
  final data = utf8.encode('opaque \u0000 bytes عربي');
  var saved = await backup.put(data, name: 'settings', label: '1.0.0', expectedVersion: 0);
  check(saved.version == 1 && saved.bytes == data.length && saved.checksum == sha256.convert(data).toString(), 'put');
  saved = await backup.put([9, 9], name: 'settings', expectedVersion: 1);
  check(saved.version == 2, 'put with the current version');
  try {
    await backup.put([1], name: 'settings', expectedVersion: 1);
    check(false, 'expected a conflict');
  } on CloudError catch (e) {
    check(e.isVersionConflict && e.isConflict && e.currentVersion == 2, 'version conflict carries the current version');
  }
  final blob = await backup.get(name: 'settings', version: 1);
  check(utf8.decode(blob.bytes) == utf8.decode(data) && blob.info.version == 1, 'get verifies and returns the bytes');
  check((await backup.get(name: 'settings')).info.version == 2, 'newest by default');
  try {
    await backup.get(name: 'nope');
    check(false, 'expected not found');
  } on CloudError catch (e) {
    check(e.isBackupNotFound, 'not found');
  }
  corrupt = true;
  try {
    await backup.get(name: 'settings');
    check(false, 'expected an integrity error');
  } on BackupIntegrityError {}
  corrupt = false;
  try {
    await backup.put(List.filled(1001, 1), name: 'big');
    check(false, 'expected too large');
  } on CloudError catch (e) {
    check(e.isBackupTooLarge, 'server size limit surfaces as a typed error');
  }
  final l = await backup.list();
  check(l.backups.single.version == 2 && l.limits.maxBytes == 1000 && l.limits.enabled && l.limits.used == 2, 'list and limits');
  check(await backup.delete(name: 'settings', version: 1) == 1 && await backup.delete(name: 'settings') == 2, 'delete');
  // validation before the network
  final before = calls.length;
  await backup.put(List.filled(CloudBackup.hardCap, 1), name: 'cap').then((_) => null, onError: (_) => null);   // reaches the server (it refuses > 1000 here)
  check(calls.length == before + 1, 'exactly the hard cap is sent');
  final sent = calls.length;
  for (final bad in <Future<Object?> Function()>[
    () => backup.put(List.filled(CloudBackup.hardCap + 1, 1)),
    () => backup.put([]),
    () => backup.put([1], name: '../x'),
    () => backup.put([1], name: ''),
    () => backup.put([1], name: 'a' * 65),
    () => backup.put([1], label: 'l' * 65),
    () => backup.put([1], label: 'bell\x07'),
    () => backup.put([1], expectedVersion: -1),
    () => backup.get(name: 'a b'),
    () => backup.get(version: 0),
    () => backup.delete(name: ''),
    () => backup.list(name: '../x'),
  ]) {
    try {
      await bad();
      check(false, 'expected an ArgumentError');
    } on ArgumentError {}
  }
  check(calls.length == sent, 'invalid input never reaches the network');
  await backup.put([1], name: 'a' * 64, label: 'l' * 64);
  state = 'denied';
  try {
    await backup.get();
    check(false, 'expected denied');
  } on CloudError catch (e) {
    check(e.isBackupNotAllowed, 'denied');
  }
  state = 'html';
  try {
    await backup.get();
    check(false, 'expected invalid_response');
  } on CloudError catch (e) {
    check(e.code == 'invalid_response' && e.retryable, 'proxy page');
  }
  final signedOut = CloudBackup(CloudAuth(project: 'demo', environment: 'prod', app: 'demo', publicKey: pub, client: mock), project: 'demo', app: 'demo', client: mock);
  try {
    await signedOut.list();
    check(false, 'expected unauthorized');
  } on CloudError catch (e) {
    check(e.status == 401, 'no session: 401 before any request');
  }
  print('PASS sdk backup: put, versions, expected_version, checksum both ways, integrity error, typed errors, validation before the network');
}
