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
  })  : _client = client ?? http.Client(),
        _origin = Uri.parse(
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

  Future<LicenseAccess> redeem(String code,
      {String? accessToken, String deviceName = 'Device'}) {
    if (!RegExp(r'^lic_[a-f0-9]{48}$').hasMatch(code))
      throw ArgumentError('Invalid invitation format');
    return _request('redeem', {'code': code, 'name': deviceName}, accessToken);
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
      String method, Map<String, String> data, String? token) async {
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
