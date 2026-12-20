import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_auth.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_backup.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_feedback.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_push.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

void refused(String reason, void Function() f, String what) {
  try {
    f();
  } on CloudConfigError catch (e) {
    check(e.reason == reason, '$what: expected $reason, got ${e.reason}');
    return;
  }
  throw StateError('failed: $what was accepted');
}

Future<void> main() async {
  final pub = 'ecp_${'a1' * 32}';
  final good = <String, dynamic>{
    'version': 1,
    'kind': 'elmahdi-cloud-app-config',
    'project': 'my-project',
    'environment': 'prod',
    'app': 'my-app',
    'platform': 'android',
    'client_id': 'com.example.myapp',
    'api_base': 'https://api.almhdy24.com/api/v1/',
    'public_key': pub,
    'services': ['config', 'auth'],
    'scopes': ['config.read', 'documents.read'],
    'generated_at': '2026-12-20T10:00:00.000Z',
  };
  {
    final both = CloudConfig.fromJson(jsonEncode({...good, 'scopes': ['auth.start', 'backup.use', 'feedback.write']}));
    check(both.hasScope('feedback.write') && both.hasScope('backup.use'), 'feedback.write and backup.use are public scopes a config file may carry');
    final fb = CloudFeedback.fromConfig(both, installationKey: 'c' * 64);
    check(fb.app == 'my-app' && fb.project == 'my-project', 'CloudFeedback.fromConfig');
    final bk = CloudBackup.fromConfig(both, CloudAuth.fromConfig(both));
    check(bk.app == 'my-app' && bk.environment == 'prod', 'CloudBackup.fromConfig');
  }
  String json([Map<String, dynamic>? m]) => jsonEncode(m ?? good);
  Map<String, dynamic> with_(String k, Object? v) => {...good, k: v};
  Map<String, dynamic> without(String k) => {...good}..remove(k);

  final c = CloudConfig.fromJson(json());
  check(c.project == 'my-project' && c.environment == 'prod' && c.app == 'my-app' && c.platform == 'android', 'identity');
  check(c.clientId == 'com.example.myapp' && c.publicKey == pub && c.version == 1, 'client id, key, version');
  check(c.hasService('auth') && !c.hasService('storage') && c.hasScope('config.read') && !c.hasScope('files.read'), 'services and scopes');
  check(c.generatedAt == DateTime.utc(2026, 12, 20, 10) && c.generatedAt.isUtc, 'generated_at');
  check(c.origin.toString() == 'https://api.almhdy24.com', 'origin from api_base: ${c.origin}');
  check(!c.toString().contains(pub), 'toString never prints the key');
  check(CloudConfig.fromMap(good).app == 'my-app', 'fromMap');
  // extra fields of a later minor change are ignored
  check(CloudConfig.fromJson(json({...good, 'future': 1})).app == 'my-app', 'unknown extra fields are ignored');
  // services and scopes are read-only
  try {
    c.scopes.add('x');
    check(false, 'scopes are unmodifiable');
  } on UnsupportedError {}

  // strict refusals
  refused('invalid_json', () => CloudConfig.fromJson('{'), 'broken JSON');
  refused('invalid_json', () => CloudConfig.fromJson('[]'), 'array');
  refused('invalid_json', () => CloudConfig.fromJson('null'), 'null');
  refused('unsupported_version', () => CloudConfig.fromMap(with_('version', 2)), 'version 2');
  refused('unsupported_version', () => CloudConfig.fromMap(with_('version', '1')), 'string version');
  refused('unsupported_version', () => CloudConfig.fromMap(without('version')), 'no version');
  for (final k in ['kind', 'project', 'environment', 'app', 'platform', 'client_id', 'api_base', 'public_key', 'generated_at', 'services', 'scopes']) {
    refused('missing_field', () => CloudConfig.fromMap(without(k)), 'missing $k');
  }
  refused('missing_field', () => CloudConfig.fromMap(with_('project', '')), 'empty project');
  refused('missing_field', () => CloudConfig.fromMap(with_('scopes', 'x')), 'scopes not a list');
  refused('missing_field', () => CloudConfig.fromMap(with_('services', [1])), 'services not strings');
  refused('server_key', () => CloudConfig.fromMap(with_('public_key', 'ecs_${'a1' * 32}')), 'server key');
  refused('server_key', () => CloudConfig.fromMap(with_('public_key', 'ecs_x')), 'short server key');
  for (final bad in ['ecp_zz', 'ecp_${'A1' * 32}', 'ecp_${'a1' * 33}', 'abc', 'ecp_']) {
    refused('invalid_key', () => CloudConfig.fromMap(with_('public_key', bad)), 'key $bad');
  }
  refused('invalid_field', () => CloudConfig.fromMap(with_('kind', 'google-services')), 'wrong kind');
  refused('invalid_field', () => CloudConfig.fromMap(with_('project', 'My Project')), 'bad project');
  refused('invalid_field', () => CloudConfig.fromMap(with_('platform', 'toaster')), 'bad platform');
  refused('invalid_field', () => CloudConfig.fromMap(with_('platform', 'server')), 'server platform');
  refused('invalid_field', () => CloudConfig.fromMap(with_('api_base', 'http://api.example.com/api/v1/')), 'plain http');
  refused('invalid_field', () => CloudConfig.fromMap(with_('api_base', 'https://api.example.com/')), 'no /api/v1/');
  refused('invalid_field', () => CloudConfig.fromMap(with_('api_base', 'https://u:p@api.example.com/api/v1/')), 'user info');
  refused('invalid_field', () => CloudConfig.fromMap(with_('api_base', 'https://api.example.com/api/v1/?x=1')), 'query');
  refused('invalid_field', () => CloudConfig.fromMap(with_('generated_at', 'yesterday')), 'bad date');
  refused('invalid_field', () => CloudConfig.fromMap(with_('scopes', ['Config.Read'])), 'bad scope');
  refused('server_scope', () => CloudConfig.fromMap(with_('scopes', ['config.read', 'mail.send'])), 'mail.send in a public file');
  refused('server_scope', () => CloudConfig.fromMap(with_('scopes', ['licenses.manage'])), 'licenses.manage in a public file');
  check(CloudConfig.fromMap(with_('api_base', 'http://127.0.0.1:8788/api/v1/')).origin.toString() == 'http://127.0.0.1:8788', 'loopback http is allowed for local testing');
  check(CloudConfig.fromMap(with_('api_base', 'https://api.example.com:8443/api/v1/')).origin.toString() == 'https://api.example.com:8443', 'port is kept');
  try {
    CloudConfig.fromJson('{');
  } on ArgumentError {
    // CloudConfigError is an ArgumentError, like every other input check in this package
  }

  // The clients built from a file call the address in the file, with the key in the file.
  final seen = <String>[];
  final mock = MockClient((r) async {
    seen.add('${r.url.origin}${r.url.path}|${r.headers['X-Project-Key']}');
    final part = r.url.path.split('/apps/my-app/').last;
    if (part == 'config') {
      return http.Response(jsonEncode({'ok': true, 'revision': 1, 'values': {}, 'status': {'maintenance': false, 'update_required': false}}), 200);
    }
    if (part == 'licenses/check') return http.Response(jsonEncode({'ok': true, 'features': [], 'server_time': 1, 'grants': []}), 200);
    if (part.startsWith('push/')) return http.Response(jsonEncode({'ok': true, 'enabled': true, 'tokens': 1, 'topics': []}), 200);
    return http.Response(jsonEncode({'ok': false, 'code': 'unknown_action'}), 404);
  });
  final app = CloudApp.fromConfig(c, version: '1.0.0', client: mock);
  check(app.project == 'my-project' && app.environment == 'prod' && app.app == 'my-app' && app.platform == 'android' && app.publicKey == pub, 'CloudApp fields');
  await app.config();
  check(seen.last == 'https://api.almhdy24.com/api/v1/projects/my-project/envs/prod/apps/my-app/config|$pub', 'CloudApp calls ${seen.last}');

  final local = CloudConfig.fromMap(with_('api_base', 'http://127.0.0.1:8788/api/v1/'));
  await CloudApp.fromConfig(local, version: '1.0.0', client: mock).config();
  check(seen.last.startsWith('http://127.0.0.1:8788/api/v1/projects/my-project/envs/prod/apps/my-app/config|'), 'CloudApp uses the local origin from the file: ${seen.last}');

  final lic = CloudLicenses.fromConfig(c, installationKey: 'b' * 64, client: mock);
  await lic.check();
  check(seen.last.startsWith('https://api.almhdy24.com/api/v1/projects/my-project/envs/prod/apps/my-app/'), 'CloudLicenses calls the file address: ${seen.last}');
  check(lic.installationKey == 'b' * 64 && lic.publicKey == pub, 'CloudLicenses fields');

  final auth = CloudAuth.fromConfig(c, device: 'phone', client: mock);
  check(auth.project == 'my-project' && auth.app == 'my-app' && auth.device == 'phone' && auth.publicKey == pub, 'CloudAuth fields');

  final push = CloudPush.fromConfig(c, installationKey: 'c' * 64, client: mock);
  await push.setEnabled(true);
  check(seen.last.contains('/apps/my-app/push/') && seen.last.startsWith('https://api.almhdy24.com/'), 'CloudPush calls the file address: ${seen.last}');

  // The existing constructors still work as before.
  final classic = CloudApp(project: 'demo', app: 'demo', publicKey: 'ecp_key', platform: 'android', version: '1.0.0', client: mock);
  try {
    await classic.config();
  } on CloudError {}
  check(seen.last.startsWith('https://api.almhdy24.com/api/v1/projects/demo/envs/prod/apps/demo/'), 'classic constructor keeps the default origin: ${seen.last}');
  try {
    CloudPush.fromConfig(c, installationKey: 'nope', client: mock);
    check(false, 'a bad installation key is still refused');
  } on ArgumentError {}
  print('PASS sdk config: strict reader, server keys refused, clients built from a file');
}
