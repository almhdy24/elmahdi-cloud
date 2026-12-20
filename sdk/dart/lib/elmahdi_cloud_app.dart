import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import 'elmahdi_cloud.dart';

/// What the server says about running this version of the app right now.
final class AppStatus {
  final bool maintenance, updateRequired;
  final String maintenanceMessage, minVersion;
  const AppStatus(this.maintenance, this.maintenanceMessage, this.updateRequired, this.minVersion);
  factory AppStatus._from(Map<String, dynamic> j) => AppStatus(
      j['maintenance'] == true,
      j['maintenance_message'] as String? ?? '',
      j['update_required'] == true,
      j['min_version'] as String? ?? '');
}

final class CloudConfigResult {
  final int revision;
  final Map<String, dynamic> values;
  final AppStatus status;
  const CloudConfigResult(this.revision, this.values, this.status);
}

final class CloudNotice {
  final int id;
  final String title, body;
  final DateTime expires;
  const CloudNotice(this.id, this.title, this.body, this.expires);
}

/// Remote config, notices and event counters with the app's public key. No sign-in needed.
/// Config answers are cached with their ETag, so an unchanged config costs one empty reply.
final class CloudApp {
  final String project, environment, app, publicKey;
  final String platform, version;
  final http.Client _client;
  final Uri _origin;
  String? _etag;
  CloudConfigResult? _cached;
  CloudApp(
      {required this.project,
      required this.app,
      required this.publicKey,
      required this.platform,
      required this.version,
      this.environment = 'prod',
      bool localTest = false,
      Uri? origin,
      http.Client? client})
      : _client = client ?? http.Client(),
        _origin = origin ?? Uri.parse(localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com');

  /// Same client, taking project, environment, app, public key, platform and API address from the app's config file.
  CloudApp.fromConfig(CloudConfig config, {required String version, http.Client? client})
      : this(
            project: config.project,
            app: config.app,
            publicKey: config.publicKey,
            platform: config.platform,
            version: version,
            environment: config.environment,
            origin: config.origin,
            client: client);

  Uri _uri(String part, [Map<String, String>? query]) => _origin
      .resolve('/api/v1/projects/$project/envs/$environment/apps/$app/$part')
      .replace(queryParameters: query);

  Future<http.Response> _send(String method, Uri uri, {Object? body, Map<String, String> extra = const {}}) async {
    final request = http.Request(method, uri)
      ..followRedirects = false
      ..headers.addAll({
        'X-Project-Key': publicKey,
        if (body != null) 'Content-Type': 'application/json',
        ...extra,
      });
    if (body != null) request.body = jsonEncode(body);
    return _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 15));
  }

  Map<String, dynamic> _json(http.Response r) {
    try {
      final j = jsonDecode(utf8.decode(r.bodyBytes)) as Map<String, dynamic>;
      if (r.statusCode == 200 && j['ok'] == true) return j;
      throw CloudError(r.statusCode, j['code'] as String? ?? 'invalid_response',
          (j['details'] as Map?)?.cast<String, dynamic>() ?? const {});
    } on FormatException {
      throw CloudError(r.statusCode, 'invalid_response');
    }
  }

  /// Fetches the resolved config for this platform and version.
  Future<CloudConfigResult> config({String? installation}) async {
    final r = await _send('GET', _uri('config', {
      'platform': platform,
      'version': version,
      if (installation != null) 'installation': installation,
    }), extra: {if (_etag != null) 'If-None-Match': _etag!});
    if (r.statusCode == 304 && _cached != null) return _cached!;
    final j = _json(r);
    _etag = r.headers['etag'];
    return _cached = CloudConfigResult(j['revision'] as int, Map<String, dynamic>.from(j['values'] as Map),
        AppStatus._from(Map<String, dynamic>.from(j['status'] as Map)));
  }

  /// Notices newer than [after], oldest first.
  Future<List<CloudNotice>> notices({int after = 0}) async {
    final j = _json(await _send('GET', _uri('notices', {'after': '$after'})));
    return (j['notifications'] as List)
        .cast<Map<String, dynamic>>()
        .map((n) => CloudNotice(n['id'] as int, n['title'] as String, n['body'] as String,
            DateTime.fromMillisecondsSinceEpoch((n['expires'] as int) * 1000, isUtc: true)))
        .toList();
  }

  /// Counts named events (lowercase letters, digits and underscores, up to 25 per call).
  Future<int> track(List<String> events) async =>
      _json(await _send('POST', _uri('events'), body: {'events': events}))['accepted'] as int;

  /// Reports a crash. Identical crashes are folded on the server. Never put personal data in [message] or [stack].
  Future<void> reportCrash(Object error, StackTrace stack) async {
    final text = error.toString();
    await _send('POST', _uri('crash'), body: {
      'message': text.length > 300 ? text.substring(0, 300) : (text.isEmpty ? 'error' : text),
      'stack': stack.toString().length > 4000 ? stack.toString().substring(0, 4000) : stack.toString(),
      'version': version,
    }).then(_json);
  }

  void close() => _client.close();
}
