// D5 to D8: trackEvents sends {name, props} items, the app version when the server accepts its form, and the installation key.
import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', inst = 'c' * 64;
  Map<String, dynamic>? body;
  String? sentInst;
  final mock = MockClient((r) async {
    body = jsonDecode(r.body) as Map<String, dynamic>;
    sentInst = r.headers['X-Installation-Key'];
    return http.Response(jsonEncode({'ok': true, 'accepted': (body!['events'] as List).length}), 200);
  });
  CloudApp app(String version) => CloudApp(project: 'demo', app: 'demo', publicKey: pub, platform: 'android', version: version, client: mock);
  final n = await app('1.6.2+38').trackEvents([
    const CloudEvent('app_open'),
    const CloudEvent('purchase', {'plan': 'pro', 'trial': true, 'amount': 3}),
  ], installationKey: inst);
  check(n == 2, 'accepted');
  check(body!['version'] == '1.6.2+38', 'version sent');
  check(jsonEncode(body!['events']) == jsonEncode(['app_open', {'name': 'purchase', 'props': {'plan': 'pro', 'trial': true, 'amount': 3}}]), 'items: ${jsonEncode(body!['events'])}');
  check(sentInst == inst, 'installation key header');
  await app('dev-build').trackEvents([const CloudEvent('app_open')]);
  check(!body!.containsKey('version') && sentInst == null, 'a version the server would refuse is not sent; no key without one');
  for (final bad in [
    () => app('1.0.0').trackEvents([const CloudEvent('x1', {'Bad Key': 1})]),
    () => app('1.0.0').trackEvents([const CloudEvent('x1', {'a': 1, 'b': 2, 'c': 3, 'd': 4, 'e': 5, 'f': 6})]),
    () => app('1.0.0').trackEvents([const CloudEvent('x1')], installationKey: 'short'),
  ]) {
    try { await bad(); check(false, 'refused locally'); } on ArgumentError { /* expected */ }
  }
  check(await app('1.0.0').track(['opened']) == 1, 'track() is unchanged');
  print('PASS sdk events: properties, version, installation key, local validation, track() unchanged');
}
