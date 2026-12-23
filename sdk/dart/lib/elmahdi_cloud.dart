import 'dart:convert';
import 'dart:math';

import 'package:crypto/crypto.dart';
import 'package:http/http.dart' as http;

final class CloudError implements Exception {
  final int status;
  final String code;
  /// Safe context from the server, for example the stored `revision` and `current` data of a stale edit.
  final Map<String, dynamic> details;
  /// From the Retry-After header or `details.retry_after` of a 429 or 503.
  final Duration? retryAfter;
  const CloudError(this.status, this.code, [this.details = const {}, this.retryAfter]);
  /// True for outages and limits where the same request may succeed later.
  bool get retryable => status == 429 || status == 503 || status >= 500;
  bool get isConflict => status == 409;
  @override
  String toString() => 'CloudError($status, $code)';
}

/// Why a config file was refused. [reason] is one of `invalid_json`, `unsupported_version`, `missing_field`, `invalid_field`,
/// `server_key`, `invalid_key`, `server_scope`.
final class CloudConfigError extends ArgumentError {
  final String reason;
  CloudConfigError(this.reason, String message) : super(message);
  @override
  String toString() => 'CloudConfigError($reason): $message';
}

/// The config file the console builds when an app is registered or a key is issued (`elmahdi-services.json`,
/// `ElmahdiCloud-Info.json`, `elmahdi-config.json`; format in docs/CLOUD-CONFIG.md). It carries the identity of one app and its
/// **public** key. Reading is strict: an unknown version, a missing field, a server key or a wrong key shape is refused.
///
/// ```dart
/// final config = CloudConfig.fromJson(await rootBundle.loadString('assets/elmahdi-services.json'));
/// final cloud = CloudApp.fromConfig(config, version: '1.0.0');
/// ```
final class CloudConfig {
  static const int supportedVersion = 1;
  static const String kind = 'elmahdi-cloud-app-config';
  static const platforms = {'android', 'ios', 'macos', 'web', 'windows', 'linux', 'other'};
  static const _serverOnly = {'mail.send', 'licenses.manage'};
  static final _slug = RegExp(r'^[a-z][a-z0-9-]{1,39}$');
  static final _publicKey = RegExp(r'^ecp_[a-f0-9]{64}$');
  static final _scope = RegExp(r'^[a-z]+(\.[a-z]+)+$');

  final int version;
  final String project, environment, app, platform, clientId, publicKey;
  /// The API root, for example `https://api.almhdy24.com/api/v1/`.
  final Uri apiBase;
  final Set<String> services, scopes;
  final DateTime generatedAt;

  CloudConfig._(this.version, this.project, this.environment, this.app, this.platform, this.clientId, this.apiBase,
      this.publicKey, this.services, this.scopes, this.generatedAt);

  factory CloudConfig.fromJson(String source) {
    Object? decoded;
    try {
      decoded = jsonDecode(source);
    } on FormatException {
      throw CloudConfigError('invalid_json', 'The config file is not valid JSON');
    }
    if (decoded is! Map) throw CloudConfigError('invalid_json', 'The config file must hold one JSON object');
    return CloudConfig.fromMap(decoded.cast<String, dynamic>());
  }

  factory CloudConfig.fromMap(Map<String, dynamic> map) {
    final version = map['version'];
    if (version is! int || version != supportedVersion) {
      throw CloudConfigError('unsupported_version', 'Unsupported config version: $version (this SDK reads $supportedVersion)');
    }
    String text(String key) {
      final v = map[key];
      if (v is! String || v.isEmpty) throw CloudConfigError('missing_field', 'Missing or empty field: $key');
      return v;
    }

    List<String> list(String key) {
      final v = map[key];
      if (v is! List || v.any((e) => e is! String)) throw CloudConfigError('missing_field', 'Missing or invalid field: $key');
      return v.cast<String>();
    }

    final fileKind = text('kind');
    final project = text('project'), environment = text('environment'), app = text('app');
    final platform = text('platform'), client = text('client_id'), base = text('api_base'), key = text('public_key');
    final generated = text('generated_at');
    final services = list('services'), scopes = list('scopes');
    if (fileKind != kind) throw CloudConfigError('invalid_field', 'This is not an Elmahdi Cloud app config');
    if (key.startsWith('ecs_')) {
      throw CloudConfigError('server_key', 'A server key must never be shipped in a config file');
    }
    if (!_publicKey.hasMatch(key)) throw CloudConfigError('invalid_key', 'public_key must be ecp_ followed by 64 hex characters');
    for (final id in [project, environment, app]) {
      if (!_slug.hasMatch(id)) throw CloudConfigError('invalid_field', 'Not a valid project, environment or app ID: $id');
    }
    if (!platforms.contains(platform)) throw CloudConfigError('invalid_field', 'Unknown platform: $platform');
    if (client.length > 180) throw CloudConfigError('invalid_field', 'client_id is too long');
    final uri = Uri.tryParse(base);
    final loopback = uri != null && uri.scheme == 'http' && (uri.host == '127.0.0.1' || uri.host == 'localhost');
    if (uri == null || !(uri.scheme == 'https' || loopback) || uri.host.isEmpty || uri.path != '/api/v1/' ||
        uri.hasQuery || uri.hasFragment || uri.userInfo.isNotEmpty) {
      throw CloudConfigError('invalid_field', 'api_base must be an https URL ending in /api/v1/');
    }
    for (final s in scopes) {
      if (!_scope.hasMatch(s)) throw CloudConfigError('invalid_field', 'Not a valid scope: $s');
      if (_serverOnly.contains(s)) throw CloudConfigError('server_scope', 'A public config file cannot carry the server-only scope $s');
    }
    final when = DateTime.tryParse(generated);
    if (when == null) throw CloudConfigError('invalid_field', 'generated_at is not a date');
    return CloudConfig._(version, project, environment, app, platform, client, uri, key, Set.unmodifiable(services),
        Set.unmodifiable(scopes), when.toUtc());
  }

  /// Scheme, host and port of [apiBase]: what the clients resolve their `/api/v1/...` paths against.
  Uri get origin => Uri(scheme: apiBase.scheme, host: apiBase.host, port: apiBase.hasPort ? apiBase.port : null);

  bool hasService(String name) => services.contains(name);
  bool hasScope(String name) => scopes.contains(name);

  /// Never prints the key.
  @override
  String toString() => 'CloudConfig($project/$environment/$app, $platform)';
}

final class LicenseAccess {
  final Set<String> features;
  final DateTime checkedAt;
  final List<Map<String, dynamic>> grants;
  LicenseAccess._(Map<String, dynamic> response)
      : features =
            Set.unmodifiable((response['features'] as List).cast<String>()),
        checkedAt = DateTime.fromMillisecondsSinceEpoch(
            (response['server_time'] as int) * 1000,
            isUtc: true),
        grants = List.unmodifiable(
            (response['grants'] as List).cast<Map<String, dynamic>>());
  bool allows(String feature) => features.contains(feature);
}

/// Free trial state. [state] is eligible, active, expired, converted or disabled.
final class CloudTrial {
  final String state;
  final DateTime? started, expires;
  final Set<String> features;
  final int remainingSeconds, days;
  final DateTime serverTime;
  /// True only for a trial this call just created. Absent on status calls.
  final bool created;
  CloudTrial._(Map<String, dynamic> r)
      : state = r['state'] as String,
        started = _time(r['started']),
        expires = _time(r['expires']),
        features = Set.unmodifiable((r['features'] as List).cast<String>()),
        remainingSeconds = r['remaining_seconds'] as int,
        days = r['days'] as int,
        serverTime = _time(r['server_time'])!,
        created = r['created'] == true;
  static DateTime? _time(Object? v) =>
      v == null ? null : DateTime.fromMillisecondsSinceEpoch((v as int) * 1000, isUtc: true);
  bool get isActive => state == 'active';
  bool get isExpired => state == 'expired';
  bool get isEligible => state == 'eligible';
  /// A license replaced the trial: use [LicenseAccess] from check().
  bool get isConverted => state == 'converted';
  bool allows(String feature) => (isActive || isConverted) && features.contains(feature);
}

/// Call once per installation and project. Persist in the OS secure store
/// before redeeming any code. Never use a public identifier as this secret.
String newInstallationKey() {
  final random = Random.secure();
  return List.generate(
      32, (_) => random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
}

/// A single public client key is distributed with the app. The optional
/// bearer and installation key are private, supplied by the caller.
final class CloudLicenses {
  final String project, environment, app, publicKey;
  final String? installationKey, hardwareFingerprint;
  final Uri _origin;
  final http.Client _client;
  static final _hex = RegExp(r'^[a-f0-9]{64}$');
  CloudLicenses({
    required this.project,
    required this.app,
    this.environment = 'prod',
    required this.publicKey,
    this.installationKey,
    this.hardwareFingerprint,
    http.Client? client,
    bool localTest = false,
    Uri? origin,
  })  : _client = client ?? http.Client(),
        _origin = origin ?? Uri.parse(
            localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com') {
    final slug = RegExp(r'^[a-z][a-z0-9-]{1,39}$');
    if (!slug.hasMatch(project) ||
        !slug.hasMatch(environment) ||
        !slug.hasMatch(app) ||
        !RegExp(r'^ecp_[a-f0-9]{64}$').hasMatch(publicKey) ||
        (installationKey != null && !_hex.hasMatch(installationKey!)) ||
        (hardwareFingerprint != null &&
            (!_hex.hasMatch(hardwareFingerprint!) ||
                installationKey == null))) {
      throw ArgumentError(
          'Invalid project, public key or installation credentials');
    }
  }

  /// Same client, taking project, environment, app, public key and API address from the app's config file.
  CloudLicenses.fromConfig(CloudConfig config,
      {String? installationKey, String? hardwareFingerprint, http.Client? client})
      : this(
            project: config.project,
            environment: config.environment,
            app: config.app,
            publicKey: config.publicKey,
            installationKey: installationKey,
            hardwareFingerprint: hardwareFingerprint,
            client: client,
            origin: config.origin);

  /// The source of [identifier] depends on the target platform and permissions.
  /// Do not call for installation-only licensing.
  static String fingerprint(
      String project, String environment, String identifier) {
    if (identifier.trim().isEmpty)
      throw ArgumentError('Missing device identifier');
    return sha256
        .convert(utf8.encode(
            jsonEncode(['ec-hardware-v1', project, environment, identifier])))
        .toString();
  }

  Future<LicenseAccess> check({String? accessToken}) =>
      _request('check', {}, accessToken);

  /// Redeems a license code. Safe to retry after a network error: the request carries an Idempotency-Key derived from the
  /// code and this installation (or account), so the server answers a retry with the stored result, and if the server still
  /// says `invalid_invite` the license is checked first: a code this installation already redeemed is not reported as wrong.
  Future<LicenseAccess> redeem(String code,
      {String? accessToken, String deviceName = 'Device'}) async {
    if (!RegExp(r'^lic_[a-f0-9]{48}$').hasMatch(code))
      throw ArgumentError('Invalid invitation format');
    final owner = installationKey ?? accessToken;
    final key = owner == null
        ? null
        : sha256.convert(utf8.encode('ec-redeem-v1\u0000$code\u0000$owner')).toString();
    try {
      return LicenseAccess._(await _post('redeem', {'code': code, 'name': deviceName}, accessToken,
          key == null ? const {} : {'Idempotency-Key': key}));
    } on CloudError catch (e, stack) {
      if (e.code != 'invalid_invite') rethrow;
      // Only a working check() may turn invalid_invite into success; if it fails for any reason (network, 5xx, a reply
      // that cannot be read), the person still sees the original invalid_invite, not an unrelated error.
      try {
        final access = await check(accessToken: accessToken);
        if (access.grants.isNotEmpty) return access;
      } catch (_) {}
      Error.throwWithStackTrace(e, stack);
    }
  }

  /// Starts the free trial of this app, or returns the one this installation, hardware or account already has.
  /// Needs [installationKey]. The server owns the clock: nothing time-related is sent.
  Future<CloudTrial> startTrial({String? accessToken}) async {
    if (installationKey == null) throw ArgumentError('startTrial needs an installationKey');
    return CloudTrial._(await _post('trial/start', {}, accessToken));
  }

  Future<CloudTrial> trialStatus({String? accessToken}) async =>
      CloudTrial._(await _post('trial/status', {}, accessToken));

  Future<LicenseAccess> _request(
          String method, Map<String, String> data, String? token) async =>
      LicenseAccess._(await _post(method, data, token));

  Future<Map<String, dynamic>> _post(
      String method, Map<String, String> data, String? token,
      [Map<String, String> extra = const {}]) async {
    if (token != null && !_hex.hasMatch(token))
      throw ArgumentError('Invalid access token format');
    final uri = _origin.resolve(
        '/api/v1/projects/$project/envs/$environment/apps/$app/licenses/$method');
    final request = http.Request('POST', uri)
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': publicKey,
        if (token != null) 'Authorization': 'Bearer $token',
        if (installationKey != null) 'X-Installation-Key': installationKey!,
        if (hardwareFingerprint != null)
          'X-Hardware-Fingerprint': hardwareFingerprint!,
        ...extra,
      })
      ..body = jsonEncode(data);
    final response = await _client
        .send(request)
        .then(http.Response.fromStream)
        .timeout(const Duration(seconds: 10));
    final body =
        jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
    if (response.statusCode != 200 || body['ok'] != true) {
      throw CloudError(
          response.statusCode, body['code'] as String? ?? 'invalid_response');
    }
    return body;
  }

  void close() => _client.close();
}

enum StorageBackend { local, r2 }

/// Retain this pair when persisting references. The app default can change.
final class StoredFile {
  final String id;
  final StorageBackend backend;
  const StoredFile(this.id, this.backend);
}

final class CloudStorage {
  final http.Client _client;
  final Uri _uri;
  final Map<String, String> _headers;
  CloudStorage(
      {required String project,
      required String environment,
      required String app,
      required String publicKey,
      required String accessToken,
      String? installationKey,
      String? hardwareFingerprint,
      bool localTest = false,
      http.Client? client})
      : _client = client ?? http.Client(),
        _uri = Uri.parse(localTest
                ? 'http://127.0.0.1:8789'
                : 'https://api.almhdy24.com')
            .resolve(
                '/api/v1/projects/$project/envs/$environment/apps/$app/app-storage'),
        _headers = {
          'X-Project-Key': publicKey,
          'Authorization': 'Bearer $accessToken',
          if (installationKey != null) 'X-Installation-Key': installationKey,
          if (hardwareFingerprint != null)
            'X-Hardware-Fingerprint': hardwareFingerprint
        } {
    final hex = RegExp(r'^[a-f0-9]{64}$');
    if (![project, environment, app]
            .every(RegExp(r'^[a-z][a-z0-9-]{1,39}$').hasMatch) ||
        !RegExp(r'^ecp_[a-f0-9]{64}$').hasMatch(publicKey) ||
        !hex.hasMatch(accessToken) ||
        installationKey != null && !hex.hasMatch(installationKey) ||
        hardwareFingerprint != null &&
            (installationKey == null || !hex.hasMatch(hardwareFingerprint))) {
      throw ArgumentError('Invalid app or credentials');
    }
  }

  Future<http.Response> _send(http.BaseRequest request) async {
    request.followRedirects = false;
    request.headers.addAll(_headers);
    final response = await _client
        .send(request)
        .then(http.Response.fromStream)
        .timeout(const Duration(seconds: 20));
    if (response.statusCode != 200) {
      String code = 'invalid_response';
      try {
        code = jsonDecode(utf8.decode(response.bodyBytes))['code'] as String;
      } catch (_) {}
      throw CloudError(response.statusCode, code);
    }
    return response;
  }

  Map<String, dynamic> _result(http.Response response) {
    final result =
        jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
    if (result['ok'] != true) throw const CloudError(200, 'invalid_response');
    return result;
  }

  http.Request _operation(String op,
          {StorageBackend? backend, String? id, String? after}) =>
      http.Request('POST', _uri)
        ..headers['Content-Type'] = 'application/json'
        ..body = jsonEncode({
          'op': op,
          if (backend != null) 'backend': backend.name,
          if (id != null) 'id': id,
          if (after != null) 'after': after
        });

  Future<StoredFile> upload(String filename, List<int> bytes,
      {StorageBackend? backend}) async {
    if (bytes.isEmpty || bytes.length > 1048576)
      throw ArgumentError('File must be 1 byte to 1 MiB');
    final request = http.MultipartRequest('POST', _uri)
      ..files
          .add(http.MultipartFile.fromBytes('file', bytes, filename: filename));
    if (backend != null) request.fields['backend'] = backend.name;
    final result = _result(await _send(request));
    return StoredFile(result['id'] as String,
        StorageBackend.values.byName(result['backend'] as String));
  }

  Future<Map<String, dynamic>> list(
          {StorageBackend? backend, String? after}) async =>
      _result(await _send(_operation('list', backend: backend, after: after)));
  Future<List<int>> download(StoredFile file) async =>
      (await _send(_operation('download', backend: file.backend, id: file.id)))
          .bodyBytes;
  Future<void> delete(StoredFile file) async {
    _result(
        await _send(_operation('delete', backend: file.backend, id: file.id)));
  }

  void close() => _client.close();
}

/// Server-to-server license administration with a server key (`ecs_`) that has `licenses.manage`.
/// Never ship this in an app. Changes send an Idempotency-Key: pass the same [idempotencyKey] when you retry.
final class CloudLicenseAdmin {
  final String project, environment, app, serverKey;
  final Uri _base;
  final http.Client _client;
  CloudLicenseAdmin({
    required this.project,
    required this.app,
    this.environment = 'prod',
    required this.serverKey,
    http.Client? client,
    bool localTest = false,
  })  : _client = client ?? http.Client(),
        _base = Uri.parse(localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com') {
    final slug = RegExp(r'^[a-z][a-z0-9-]{1,39}$');
    if (!slug.hasMatch(project) || !slug.hasMatch(environment) || !slug.hasMatch(app) ||
        !RegExp(r'^ecs_[a-f0-9]{64}$').hasMatch(serverKey)) {
      throw ArgumentError('Invalid project, app or server key');
    }
  }

  static String _newKey() {
    final r = Random.secure();
    return List.generate(16, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
  }

  Future<Map<String, dynamic>> _call(String op, Map<String, Object?> body, {String? idempotencyKey}) async {
    final request = http.Request('POST', _base.resolve('/api/v1/projects/$project/envs/$environment/apps/$app/licenses/admin/$op'))
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': serverKey,
        if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
      })
      ..body = jsonEncode(body);
    final response = await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 15));
    Map<String, dynamic> out;
    try {
      out = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
    } catch (_) {
      throw CloudError(response.statusCode, 'invalid_response');
    }
    if (response.statusCode >= 300 || out['ok'] != true) {
      final retry = int.tryParse(response.headers['retry-after'] ?? '');
      throw CloudError(response.statusCode, out['code'] as String? ?? 'invalid_response',
          (out['details'] as Map?)?.cast<String, dynamic>() ?? const {}, retry == null ? null : Duration(seconds: retry));
    }
    return out;
  }

  Future<Map<String, dynamic>> _write(String op, Map<String, Object?> body, String? key) =>
      _call(op, body, idempotencyKey: key ?? _newKey());

  /// Filters: status (active, pending, expired, revoked), mode (account, device, combined), search. limit 1 to 100.
  Future<LicensePage> list({String? status, String? mode, String? search, int limit = 25, int offset = 0}) async =>
      LicensePage._(await _call('list', {
        if (status != null) 'status': status,
        if (mode != null) 'mode': mode,
        if (search != null) 'search': search,
        'limit': limit,
        'offset': offset
      }));

  Future<Map<String, dynamic>> get(String id) => _call('get', {'id': id});

  Future<Map<String, dynamic>> events(String id, {int limit = 50, int? before}) =>
      _call('events', {'id': id, 'limit': limit, if (before != null) 'before': before});

  Future<List<Map<String, dynamic>>> searchUsers(String search, {int limit = 10}) async =>
      ((await _call('users-search', {'search': search, 'limit': limit}))['users'] as List).cast<Map<String, dynamic>>();

  Future<Map<String, dynamic>> trials({String? status, int limit = 25, int offset = 0}) =>
      _call('trials', {if (status != null) 'status': status, 'limit': limit, 'offset': offset});

  /// [mode] is account, device or combined. [days] 0 means permanent. Returns the one-time code unless bound to a user.
  Future<IssuedLicense> issue(
          {required String label,
          required String mode,
          required List<String> features,
          int seats = 1,
          int days = 30,
          String? subject,
          String hardware = 'off',
          String? fingerprint,
          String? idempotencyKey}) async =>
      IssuedLicense._(await _write('issue', {
        'label': label,
        'mode': mode,
        'features': features,
        'seats': seats,
        'days': days,
        'hardware': hardware,
        if (subject != null) 'subject': subject,
        if (fingerprint != null) 'fingerprint': fingerprint
      }, idempotencyKey));

  Future<IssuedLicense> invite(String id, {String? idempotencyKey}) async =>
      IssuedLicense._(await _write('invite', {'id': id}, idempotencyKey));
  Future<IssuedLicense> extend(String id, int days, {String? idempotencyKey}) async =>
      IssuedLicense._(await _write('extend', {'id': id, 'days': days}, idempotencyKey));
  Future<IssuedLicense> revoke(String id, {String? idempotencyKey}) async =>
      IssuedLicense._(await _write('revoke', {'id': id}, idempotencyKey));
  Future<IssuedLicense> release(String id, String seat, {String? idempotencyKey}) async =>
      IssuedLicense._(await _write('release', {'id': id, 'seat': seat}, idempotencyKey));
  Future<IssuedLicense> cancelCode(String id, {String? idempotencyKey}) async =>
      IssuedLicense._(await _write('cancel', {'id': id}, idempotencyKey));

  /// Give an installation or account a fresh trial. Pass exactly one of [trial] and [subject].
  Future<int> resetTrial({String? trial, String? subject, String? idempotencyKey}) async {
    if ((trial == null) == (subject == null)) throw ArgumentError('Pass exactly one of trial and subject');
    return (await _write('trial-reset', {if (trial != null) 'trial': trial, if (subject != null) 'subject': subject}, idempotencyKey))['reset'] as int;
  }

  void close() => _client.close();
}

final class LicensePage {
  final List<Map<String, dynamic>> licenses;
  final bool more;
  final int? nextOffset;
  LicensePage._(Map<String, dynamic> r)
      : licenses = List.unmodifiable((r['licenses'] as List).cast<Map<String, dynamic>>()),
        more = r['more'] == true,
        nextOffset = r['next_offset'] as int?;
}

final class IssuedLicense {
  final Map<String, dynamic> license;
  /// The one-time invitation code (`lic_...`). Shown only now; null when the license needs none.
  final String? code;
  final DateTime? codeUntil;
  IssuedLicense._(Map<String, dynamic> r)
      : license = Map.unmodifiable(r['license'] as Map<String, dynamic>),
        code = r['code'] as String?,
        codeUntil = r['code_until'] == null ? null : DateTime.fromMillisecondsSinceEpoch((r['code_until'] as int) * 1000, isUtc: true);
  String get id => license['id'] as String;
}
