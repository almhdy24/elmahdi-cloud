import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', srv = 'ecs_${'b' * 64}', inst = 'c' * 64;
  final seen = <String>[];
  final mock = MockClient((r) async {
    final part = r.url.path.split('/apps/demo/licenses/').last;
    seen.add(part);
    final body = jsonDecode(r.body) as Map;
    if (part.startsWith('trial/')) {
      check(r.headers['X-Project-Key'] == pub && r.headers['X-Installation-Key'] == inst, 'trial headers');
      check(!body.containsKey('now') && body.isEmpty, 'the client sends no time');
      return http.Response(jsonEncode({'ok': true, 'state': 'active', 'started': 1000, 'expires': 2000, 'features': ['pro'], 'remaining_seconds': 900, 'days': 7, 'server_time': 1100, if (part == 'trial/start') 'created': true}), 200);
    }
    check(r.headers['X-Project-Key'] == srv, 'server key header');
    if (part == 'admin/issue') {
      check((r.headers['Idempotency-Key'] ?? '').length >= 8, 'idempotency key on writes');
      return http.Response(jsonEncode({'ok': true, 'license': {'id': 'l1'}, 'code': 'lic_x', 'code_until': 5000}), 201);
    }
    if (part == 'admin/list') {
      check(r.headers['Idempotency-Key'] == null && body['limit'] == 2 && body['status'] == 'active', 'list body');
      return http.Response(jsonEncode({'ok': true, 'licenses': [{'id': 'l1'}], 'more': true, 'next_offset': 2}), 200);
    }
    if (part == 'admin/revoke') return http.Response(jsonEncode({'ok': false, 'code': 'inactive_license'}), 409);
    if (part == 'admin/trial-reset') return http.Response(jsonEncode({'ok': true, 'reset': 1}), 200);
    return http.Response('{"ok":false,"code":"unknown_action"}', 404);
  });
  final app = CloudLicenses(project: 'demo', app: 'demo', publicKey: pub, installationKey: inst, client: mock);
  final t = await app.startTrial();
  check(t.isActive && t.created && t.allows('pro') && !t.allows('x') && t.remainingSeconds == 900 && t.expires!.isAfter(t.started!), 'startTrial');
  check(!(await app.trialStatus()).created, 'status is read only');
  try {
    await CloudLicenses(project: 'demo', app: 'demo', publicKey: pub, client: mock).startTrial();
    check(false, 'needs an installation key');
  } on ArgumentError {}
  final admin = CloudLicenseAdmin(project: 'demo', app: 'demo', serverKey: srv, client: mock);
  final issued = await admin.issue(label: 'A', mode: 'device', features: ['pro']);
  check(issued.id == 'l1' && issued.code == 'lic_x' && issued.codeUntil != null, 'issue');
  final page = await admin.list(status: 'active', limit: 2);
  check(page.more && page.nextOffset == 2, 'list page');
  try {
    await admin.revoke('l1');
    check(false, 'revoke conflict');
  } on CloudError catch (e) {
    check(e.status == 409 && e.code == 'inactive_license' && e.isConflict, 'typed error');
  }
  check(await admin.resetTrial(subject: 'u1') == 1, 'resetTrial');
  try {
    await admin.resetTrial();
    check(false, 'needs a target');
  } on ArgumentError {}
  try {
    CloudLicenseAdmin(project: 'demo', app: 'demo', serverKey: pub);
    check(false, 'a public key is not a server key');
  } on ArgumentError {}
  print('PASS sdk licenses: trial start and status, admin issue, list, errors, validation');
}
