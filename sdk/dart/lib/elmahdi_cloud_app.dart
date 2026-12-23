import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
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

/// One analytics event: a name (lowercase letters, digits and underscores) and at most 5 flat properties
/// (keys like `plan`; values a string of up to 64 characters, a number or a bool). Never put personal data in properties.
final class CloudEvent {
  final String name;
  final Map<String, Object> props;
  const CloudEvent(this.name, [this.props = const {}]);
}

/// Store opaque config strings in app-private storage. A null write removes the key.
abstract interface class CloudConfigStorage {
  Future<String?> read(String key);
  Future<void> write(String key, String? value);
}

typedef _Entry = ({String key, int saved, String? etag, Map<String, dynamic> data, CloudConfigResult result});

/// Remote config, notices and event counters with the app's public key. No sign-in needed.
/// Config answers are cached with their ETag, so an unchanged config costs one empty reply.
final class CloudApp {
  final String project, environment, app, publicKey;
  final String platform, version;
  final http.Client _client;
  final Uri _origin;
  final CloudConfigStorage? configStorage;
  final Duration maxStale;
  _Entry? _cached;
  CloudApp(
      {required this.project,
      required this.app,
      required this.publicKey,
      required this.platform,
      required this.version,
      this.environment = 'prod',
      bool localTest = false,
      Uri? origin,
      this.configStorage,
      this.maxStale = Duration.zero,
      http.Client? client})
      : _client = client ?? http.Client(),
        _origin = origin ?? Uri.parse(localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com');

  /// Same client, taking project, environment, app, public key, platform and API address from the app's config file.
  CloudApp.fromConfig(CloudConfig config, {required String version, http.Client? client,
      CloudConfigStorage? configStorage, Duration maxStale = Duration.zero})
      : this(
            project: config.project,
            app: config.app,
            publicKey: config.publicKey,
            platform: config.platform,
            version: version,
            environment: config.environment,
            origin: config.origin,
            configStorage: configStorage,
            maxStale: maxStale,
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

  CloudConfigResult _result(Map<String, dynamic> j) => CloudConfigResult(
      j['revision'] as int, Map<String, dynamic>.from(j['values'] as Map),
      AppStatus._from(Map<String, dynamic>.from(j['status'] as Map)));

  Future<_Entry?> _load(String key) async {
    if (_cached?.key == key) return _cached;
    try {
      final raw = await configStorage?.read(key);
      if (raw == null) return null;
      final record = jsonDecode(raw) as Map;
      final saved = record['saved'] as int;
      final data = record['data'] as Map<String, dynamic>;
      final etag = record['etag'] as String?;
      if (record['key'] != key || saved > DateTime.now().millisecondsSinceEpoch ||
          data['ok'] != true || data['status']?['maintenance'] is! bool ||
          data['status']?['update_required'] is! bool ||
          (etag != null && !RegExp(r'^"[a-zA-Z0-9._-]+"$').hasMatch(etag))) return null;
      return (key: key, saved: saved, etag: etag, data: data, result: _result(data));
    } catch (_) {
      return null; // Unreadable storage is a cache miss.
    }
  }

  Future<void> _save(String key, _Entry? entry) async {
    _cached = entry;
    try {
      await configStorage?.write(key, entry == null ? null : jsonEncode({
        'key': key, 'saved': entry.saved, 'etag': entry.etag, 'data': entry.data,
      }));
    } catch (_) {
      // A storage failure must not hide the server response.
    }
  }

  /// Always revalidate. Only transport failures and 5xx can use a previously validated result.
  Future<CloudConfigResult> config({String? installation}) async {
    final uri = _uri('config', {
      'platform': platform,
      'version': version,
      if (installation != null) 'installation': installation,
    });
    final key = sha256.convert(utf8.encode(jsonEncode(['config-v1', uri.toString(), publicKey]))).toString();
    final entry = await _load(key);
    try {
      final r = await _send('GET', uri, extra: {if (entry?.etag != null) 'If-None-Match': entry!.etag!});
      final now = DateTime.now().millisecondsSinceEpoch;
      if (r.statusCode == 304 && entry != null && entry.etag != null) {
        await _save(key, (key: key, saved: now, etag: entry.etag, data: entry.data, result: entry.result));
        return entry.result;
      }
      if (r.statusCode >= 400 && r.statusCode < 500 && r.statusCode != 429) await _save(key, null);
      final data = _json(r);
      final result = _result(data);
      await _save(key, (key: key, saved: now, etag: r.headers['etag'], data: data, result: result));
      return result;
    } catch (error) {
      final transient = error is TimeoutException || error is http.ClientException ||
          (error is CloudError && error.status >= 500 && error.status < 600);
      if (transient && entry != null && maxStale > Duration.zero) {
        final age = DateTime.now().millisecondsSinceEpoch - entry.saved;
        if (age >= 0 && age <= maxStale.inMilliseconds) return entry.result;
      }
      rethrow;
    }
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

  static final _eventName = RegExp(r'^[a-z][a-z0-9_]{1,39}$');
  static final _propKey = RegExp(r'^[a-z][a-z0-9_]{0,23}$');
  static final _serverVersion = RegExp(r'^\d{1,6}(\.\d{1,6}){0,3}(\+[A-Za-z0-9.-]{1,32})?$');

  /// Counts events with properties (up to 25 per call) and sends this app's [version]. With [installationKey] (the same
  /// secret per installation used for licenses) the console also shows daily actives, unique installations, retention
  /// and funnels; the server keeps only an HMAC of the key. Bad names or properties throw [ArgumentError] before sending.
  Future<int> trackEvents(List<CloudEvent> events, {String? installationKey}) async {
    if (events.isEmpty || events.length > 25) throw ArgumentError('Send 1 to 25 events');
    if (installationKey != null && !RegExp(r'^[a-f0-9]{64}$').hasMatch(installationKey)) {
      throw ArgumentError('Invalid installation key');
    }
    for (final e in events) {
      if (!_eventName.hasMatch(e.name) || e.props.length > 5) throw ArgumentError('Invalid event ${e.name}');
      for (final p in e.props.entries) {
        final v = p.value;
        if (!_propKey.hasMatch(p.key) || !(v is num || v is bool || (v is String && v.length <= 64))) {
          throw ArgumentError('Invalid property ${p.key} of ${e.name}');
        }
      }
    }
    final body = {
      if (_serverVersion.hasMatch(version)) 'version': version,
      'events': [for (final e in events) e.props.isEmpty ? e.name : {'name': e.name, 'props': e.props}],
    };
    final extra = {if (installationKey != null) 'X-Installation-Key': installationKey};
    return _json(await _send('POST', _uri('events'), body: body, extra: extra))['accepted'] as int;
  }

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
