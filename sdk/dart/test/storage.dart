import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

Future<void> main() async {
  int count = 0;
  final mock = MockClient((request) async {
    if (request.url.path !=
        '/api/v1/projects/demo/envs/dev/apps/mobile/app-storage') {
      throw StateError('Incorrect endpoint');
    }
    ++count;
    if (count == 1) {
      if (request.body.contains('name="backend"'))
        throw StateError('Forced default');
      return http.Response('{"ok":true,"backend":"r2","id":"saved"}', 200);
    }
    final data = jsonDecode(request.body);
    if (count == 2 && data['backend'] == 'r2' && data['id'] == 'saved')
      return http.Response('body', 200);
    if (count == 3 && data['backend'] == 'local')
      return http.Response('{"ok":false,"code":"backend_denied"}', 403);
    throw StateError('Unexpected fallback or request');
  });
  final sdk = CloudStorage(
      project: 'demo',
      environment: 'dev',
      app: 'mobile',
      publicKey: 'ecp_' + 'a' * 64,
      accessToken: 'b' * 64,
      client: mock);
  try {
    final file = await sdk.upload('test.txt', [65]);
    if (utf8.decode(await sdk.download(file)) != 'body')
      throw StateError('Reference lost');
    try {
      await sdk.list(backend: StorageBackend.local);
      throw StateError('Missing access error');
    } on CloudError catch (e) {
      if (e.code != 'backend_denied' || count != 3) rethrow;
    }
    print('PASS storage SDK defaults, durable references and no fallback');
  } finally {
    sdk.close();
  }
}
