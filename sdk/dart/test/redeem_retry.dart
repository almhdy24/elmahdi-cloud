// B4: a redeem whose reply was lost must not end in "the code is wrong". The SDK sends an Idempotency-Key derived from the
// code and the installation (the server replays the stored answer), and on invalid_invite it checks the license before failing.
import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', inst = 'c' * 64, code = 'lic_${'d' * 48}';
  final keys = <String?>[];
  var redeemed = false, lose = true;
  final grant = {'ok': true, 'features': ['pro'], 'server_time': 1000, 'grants': [{'id': 'l1'}]};
  final mock = MockClient((r) async {
    final part = r.url.path.split('/licenses/').last;
    if (part == 'redeem') {
      keys.add(r.headers['Idempotency-Key']);
      if (lose) { lose = false; redeemed = true; throw http.ClientException('connection reset'); }   // done, reply lost
      // A server without the stored reply (or another installation) would say the code is spent.
      return http.Response(jsonEncode({'ok': false, 'code': 'invalid_invite'}), 403);
    }
    if (part == 'check') return http.Response(jsonEncode(redeemed ? grant : {'ok': true, 'features': [], 'server_time': 1000, 'grants': []}), 200);
    return http.Response('{"ok":false,"code":"unknown_action"}', 404);
  });
  final app = CloudLicenses(project: 'demo', app: 'demo', publicKey: pub, installationKey: inst, client: mock);
  try { await app.redeem(code); check(false, 'the lost reply surfaces as a network error'); } on http.ClientException { /* expected */ }
  final access = await app.redeem(code);
  check(access.allows('pro') && access.grants.length == 1, 'the retry ends with the license, not invalid_invite');
  final expected = sha256.convert(utf8.encode('ec-redeem-v1\u0000$code\u0000$inst')).toString();
  check(keys.length == 2 && keys[0] == expected && keys[1] == expected, 'same Idempotency-Key on both attempts: $keys');
  // A code that really is wrong still fails, after the check finds no license.
  redeemed = false;
  try { await app.redeem('lic_${'e' * 48}'); check(false, 'a wrong code fails'); } on CloudError catch (e) { check(e.code == 'invalid_invite', 'wrong code keeps its error'); }
  // The fallback check() failing (503, a reply that cannot be read, a network error) must not hide invalid_invite.
  for (final broken in <http.Response Function()>[
    () => http.Response('{"ok":false,"code":"unavailable"}', 503),
    () => http.Response('{"ok":true,"features":[],"server_time":1}', 200),   // no grants: LicenseAccess cannot be built
    () => throw http.ClientException('connection reset'),
  ]) {
    final flaky = MockClient((r) async {
      final part = r.url.path.split('/licenses/').last;
      if (part == 'redeem') return http.Response(jsonEncode({'ok': false, 'code': 'invalid_invite'}), 403);
      return broken();
    });
    final c = CloudLicenses(project: 'demo', app: 'demo', publicKey: pub, installationKey: inst, client: flaky);
    try {
      await c.redeem(code);
      check(false, 'must fail');
    } on CloudError catch (e) {
      check(e.code == 'invalid_invite' && e.status == 403, 'invalid_invite kept when check() fails, got ${e.code}');
    } catch (e) {
      check(false, 'invalid_invite replaced by $e');
    }
  }
  print('PASS redeem retry: idempotency key from code and installation, check before invalid_invite, a failing check never hides invalid_invite');
}
