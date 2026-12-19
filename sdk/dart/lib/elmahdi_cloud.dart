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

  Future<LicenseAccess> _request(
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
    return LicenseAccess._(body);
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
