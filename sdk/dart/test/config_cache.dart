import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

class Disk implements CloudConfigStorage {
  final data = <String, String>{};
  @override
  Future<String?> read(String key) async => data[key];
  @override
  Future<void> write(String key, String? value) async {
    if (value == null) {
      data.remove(key);
    } else {
      data[key] = value;
    }
  }
}

void check(bool ok) {
  if (!ok) throw StateError('unexpected cache result');
}

Future<void> fails(Future<Object> call) async {
  try {
    await call;
  } on Exception {
    return;
  }
  throw StateError('unexpected fallback');
}

Future<void> main() async {
  final disk = Disk();
  var status = 200;
  String? etag;
  CloudApp app({String version = '1'}) => CloudApp(
      project: 'demo', app: 'books', publicKey: 'public', platform: 'android', version: version,
      configStorage: disk, maxStale: const Duration(minutes: 5),
      client: MockClient((r) async {
        etag = r.headers['If-None-Match'];
        if (status == 0) throw http.ClientException('offline');
        return http.Response(status == 200
            ? '{"ok":true,"revision":2,"values":{"a":1},"status":{"maintenance":true,"update_required":false}}'
            : '{}', status, headers: {'etag': '"rev"'});
      }));
  await app().config();
  final key = disk.data.keys.single;
  final good = disk.data[key]!;
  status = 304;
  check((await app().config()).revision == 2 && etag == '"rev"');
  status = 503;
  check((await app().config()).status.maintenance);
  status = 0;
  final client = app();
  check((await client.config()).values['a'] == 1);
  await fails(client.config(installation: 'other'));
  check(etag == null);
  await fails(app(version: '2').config());
  disk.data[key] = 'broken';
  await fails(app().config());
  disk.data[key] = jsonEncode({...jsonDecode(good) as Map, 'saved': 1});
  await fails(app().config());
  disk.data[key] = good;
  status = 403;
  await fails(app().config());
  status = 503;
  await fails(app().config());
  print('PASS config restart, ETag, outage, targeting, corruption, expiry and denial');
}
