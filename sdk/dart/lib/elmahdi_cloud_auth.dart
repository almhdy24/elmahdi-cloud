import 'dart:convert';

import 'package:http/http.dart' as http;

import 'elmahdi_cloud.dart';

/// Tokens for one signed-in person. Times are server epoch seconds.
final class CloudSession {
  final String userId;
  final String accessToken;
  final String refreshToken;
  final int expires;
  const CloudSession(this.userId, this.accessToken, this.refreshToken, this.expires);
}

/// Accounts for one app. Refreshes the access token before it expires and once
/// after a 401, so callers never handle token rotation themselves.
final class CloudAuth {
  final String project, environment, app, publicKey;
  final String device;
  final http.Client _client;
  final Uri _origin;
  CloudSession? session;
  Future<CloudSession>? _refreshing;

  CloudAuth(
      {required this.project,
      required this.environment,
      required this.app,
      required this.publicKey,
      this.device = '',
      this.session,
      bool localTest = false,
      http.Client? client})
      : _client = client ?? http.Client(),
        _origin = Uri.parse(
            localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com');

  Uri _uri(String part) => _origin.resolve(
      '/api/v1/projects/$project/envs/$environment/apps/$app/$part');

  Future<Map<String, dynamic>> post(String part, Map<String, Object?> body,
      {String? token}) async {
    final request = http.Request('POST', _uri(part))
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': publicKey,
        if (token != null) 'Authorization': 'Bearer $token',
      })
      ..body = jsonEncode(body);
    final response = await _client
        .send(request)
        .then(http.Response.fromStream)
        .timeout(const Duration(seconds: 15));
    Map<String, dynamic> result;
    try {
      result = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
    } catch (_) {
      throw CloudError(response.statusCode, 'invalid_response');
    }
    if (response.statusCode != 200 || result['ok'] != true) {
      throw CloudError(response.statusCode, result['code'] as String? ?? 'invalid_response',
          (result['details'] as Map?)?.cast<String, dynamic>() ?? const {});
    }
    return result;
  }

  CloudSession _keep(Map<String, dynamic> r) => session = CloudSession(
      r['id'] as String, r['access'] as String, r['refresh'] as String, r['expires'] as int);

  Future<CloudSession> register(String email, String password, {String name = ''}) async =>
      _keep(await post('auth/register',
          {'email': email, 'password': password, 'name': name, 'device': device}));

  Future<CloudSession> login(String email, String password) async =>
      _keep(await post('auth/login', {'email': email, 'password': password, 'device': device}));

  /// Concurrent callers share one refresh request, because a refresh token works once.
  Future<CloudSession> refresh() => _refreshing ??= () async {
        try {
          final current = session;
          if (current == null) throw const CloudError(401, 'unauthorized');
          return _keep(await post('auth/refresh', {'refresh': current.refreshToken}));
        } on CloudError catch (e) {
          if (e.status == 401) session = null;
          rethrow;
        } finally {
          _refreshing = null;
        }
      }();

  /// A valid access token, refreshed when it expires within a minute.
  Future<String> accessToken() async {
    var current = session;
    if (current == null) throw const CloudError(401, 'unauthorized');
    if (current.expires - DateTime.now().millisecondsSinceEpoch ~/ 1000 < 60) {
      current = await refresh();
    }
    return current.accessToken;
  }

  /// Authenticated call. A 401 triggers one refresh and one retry.
  Future<Map<String, dynamic>> authed(String part, Map<String, Object?> body) async {
    try {
      return await post(part, body, token: await accessToken());
    } on CloudError catch (e) {
      if (e.status != 401 || session == null) rethrow;
      return post(part, body, token: (await refresh()).accessToken);
    }
  }

  Future<Map<String, dynamic>> me() async =>
      (await authed('auth/me', {}))['user'] as Map<String, dynamic>;

  Future<void> updateProfile(String name) => authed('auth/profile', {'name': name});

  Future<List<Map<String, dynamic>>> sessions() async =>
      ((await authed('auth/sessions', {}))['sessions'] as List).cast<Map<String, dynamic>>();

  Future<void> revokeSession(String id) => authed('auth/revoke', {'id': id});

  Future<void> requestVerification(String email) =>
      post('auth/request-verification', {'email': email});
  Future<void> verifyEmail(String code) => post('auth/verify', {'code': code});
  Future<void> requestReset(String email) => post('auth/request-reset', {'email': email});
  Future<void> resetPassword(String code, String password) =>
      post('auth/reset', {'code': code, 'password': password});

  Future<void> logout() async {
    try {
      await authed('auth/logout', {});
    } finally {
      session = null;
    }
  }

  Future<void> logoutAll() async {
    try {
      await authed('auth/logout-all', {});
    } finally {
      session = null;
    }
  }

  /// Permanently deletes the account with its documents and local files.
  Future<void> deleteAccount(String password) async {
    await authed('auth/delete-account', {'password': password});
    session = null;
  }

  void close() => _client.close();
}

/// A conflict from a stale revision. Re-read the document and merge before editing again.
final class CloudDocument {
  final String id;
  final int revision;
  final Map<String, dynamic> data;
  const CloudDocument(this.id, this.revision, this.data);
}

/// Documents in one collection, scoped to the signed-in person by the server.
final class CloudDocuments {
  final CloudAuth auth;
  final String collection;
  const CloudDocuments(this.auth, this.collection);

  Future<Map<String, dynamic>> _op(Map<String, Object?> body) =>
      auth.authed('database/$collection', body);

  CloudDocument _doc(Map<String, dynamic> r) =>
      CloudDocument(r['id'] as String, r['revision'] as int, Map<String, dynamic>.from(r['data'] as Map));

  Future<String> create(Map<String, Object?> data) async =>
      (await _op({'op': 'create', 'data': data}))['id'] as String;

  Future<CloudDocument> get(String id) async =>
      _doc(((await _op({'op': 'get', 'id': id}))['documents'] as List).first as Map<String, dynamic>);

  /// Returns one page and the cursor for the next, or null at the end. Page size is at most 20.
  Future<(List<CloudDocument>, String?)> list(
      {String? after, int limit = 20, String? field, Object? equals}) async {
    final r = await _op({
      'op': 'list',
      'limit': limit,
      if (after != null) 'after': after,
      if (field != null) 'field': field,
      if (field != null) 'equals': equals,
    });
    return (
      (r['documents'] as List).map((d) => _doc(d as Map<String, dynamic>)).toList(),
      r['next'] as String?
    );
  }

  /// Fails with CloudError(409, 'stale') when someone else changed the document first.
  Future<int> edit(String id, int revision, Map<String, Object?> data) async =>
      (await _op({'op': 'edit', 'id': id, 'revision': revision, 'data': data}))['revision'] as int;

  Future<void> delete(String id, int revision) =>
      _op({'op': 'delete', 'id': id, 'revision': revision});
}
