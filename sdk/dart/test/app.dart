import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  String? seenEtag;
  final mock = MockClient((request) async {
    if (request.headers['X-Project-Key'] != 'ecp_key') return http.Response('{"ok":false,"code":"unauthorized"}', 401);
    final part = request.url.path.split('/apps/demo/').last;
    if (part == 'config') {
      seenEtag = request.headers['If-None-Match'];
      if (seenEtag == '"abc"') return http.Response('', 304);
      return http.Response(
          jsonEncode({
            'ok': true,
            'revision': 3,
            'values': {'theme': 'dark'},
            'status': {'maintenance': false, 'maintenance_message': '', 'update_required': request.url.queryParameters['version'] == '1.0.0', 'min_version': '1.2.0'}
          }),
          200,
          headers: {'etag': '"abc"'});
    }
    if (part.startsWith('notices')) {
      return http.Response(jsonEncode({'ok': true, 'notifications': [{'id': 7, 'title': 't', 'body': 'b', 'expires': 2000000000}]}), 200);
    }
    if (part == 'crash') {
      final b = jsonDecode(request.body) as Map;
      check(b['version'] == request.url.queryParameters['v'] || b['version'] == '1.0.0', 'crash carries the app version');
      return http.Response(jsonEncode({'ok': true, 'accepted': true, 'new': true}), 200);
    }
    if (part == 'events') return http.Response(jsonEncode({'ok': true, 'accepted': (jsonDecode(request.body)['events'] as List).length}), 200);
    return http.Response('{"ok":false,"code":"unknown_action"}', 404);
  });
  final old = CloudApp(project: 'demo', app: 'demo', publicKey: 'ecp_key', platform: 'android', version: '1.0.0', client: mock);
  final first = await old.config();
  check(first.status.updateRequired && first.status.minVersion == '1.2.0' && first.values['theme'] == 'dark', 'config with status');
  final second = await old.config();
  check(seenEtag == '"abc"' && identical(first, second), 'unchanged config comes from the cache');
  check((await old.notices()).single.id == 7, 'notices');
  check(await old.track(['opened', 'saved']) == 2, 'events');
  await old.reportCrash(StateError('boom'), StackTrace.current);
  final current = CloudApp(project: 'demo', app: 'demo', publicKey: 'ecp_key', platform: 'android', version: '1.2.0', client: mock);
  check(!(await current.config()).status.updateRequired, 'current version is not forced');
  print('PASS sdk app client: config with ETag cache and update gate, notices, events');
}
