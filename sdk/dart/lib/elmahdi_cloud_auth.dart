import 'dart:async';
import 'dart:math';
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
  /// Retries for outages and limits: at most [maxAttempts] tries, waiting about [retryBase] times 2^attempt with
  /// random jitter, or the server's Retry-After when it is longer. Only keyed mutations and reads are retried.
  final int maxAttempts;
  final Duration retryBase;
  final Random _random;

  CloudAuth(
      {required this.project,
      required this.environment,
      required this.app,
      required this.publicKey,
      this.device = '',
      this.session,
      this.maxAttempts = 4,
      this.retryBase = const Duration(milliseconds: 500),
      Random? random,
      bool localTest = false,
      Uri? origin,
      http.Client? client})
      : _client = client ?? http.Client(),
        _random = random ?? Random.secure(),
        _origin = origin ?? Uri.parse(
            localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com');

  /// Same client, taking project, environment, app, public key and API address from the app's config file.
  CloudAuth.fromConfig(CloudConfig config,
      {String device = '', CloudSession? session, int maxAttempts = 4, Duration retryBase = const Duration(milliseconds: 500), Random? random, http.Client? client})
      : this(
            project: config.project,
            environment: config.environment,
            app: config.app,
            publicKey: config.publicKey,
            device: device,
            session: session,
            maxAttempts: maxAttempts,
            retryBase: retryBase,
            random: random,
            origin: config.origin,
            client: client);

  Uri _uri(String part) => _origin.resolve(
      '/api/v1/projects/$project/envs/$environment/apps/$app/$part');

  /// A fresh random key. One key is made per mutation and reused by every retry of it.
  String newIdempotencyKey() => List.generate(
      16, (_) => _random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();

  Duration _delay(int attempt, CloudError? error) {
    final backoff = retryBase * (1 << attempt);
    final jitter = Duration(milliseconds: (backoff.inMilliseconds * _random.nextDouble()).round());
    final wait = backoff + jitter;
    final asked = error?.retryAfter;
    return asked != null && asked > wait ? asked : wait;
  }

  Future<Map<String, dynamic>> post(String part, Map<String, Object?> body,
      {String? token, String? idempotencyKey, bool retry = false}) async {
    for (var attempt = 0;; attempt++) {
      try {
        return await _post(part, body, token, idempotencyKey);
      } on CloudError catch (e) {
        if (!retry || !e.retryable || attempt + 1 >= maxAttempts) rethrow;
        await Future<void>.delayed(_delay(attempt, e));
      } on TimeoutException {
        if (!retry || attempt + 1 >= maxAttempts) throw CloudError(0, 'timeout');
        await Future<void>.delayed(_delay(attempt, null));
      } on http.ClientException {
        if (!retry || attempt + 1 >= maxAttempts) throw CloudError(0, 'network');
        await Future<void>.delayed(_delay(attempt, null));
      }
    }
  }

  Future<Map<String, dynamic>> _post(String part, Map<String, Object?> body,
      String? token, String? idempotencyKey) async {
    final request = http.Request('POST', _uri(part))
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': publicKey,
        if (token != null) 'Authorization': 'Bearer $token',
        if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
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
      final details = (result['details'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
      final seconds = int.tryParse(response.headers['retry-after'] ?? '') ??
          (details['retry_after'] is int ? details['retry_after'] as int : null);
      throw CloudError(response.statusCode, result['code'] as String? ?? 'invalid_response', details,
          seconds == null ? null : Duration(seconds: seconds));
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
  /// With [retry] the call is repeated after outages and limits; pass an [idempotencyKey] for any mutation.
  Future<Map<String, dynamic>> authed(String part, Map<String, Object?> body,
      {String? idempotencyKey, bool retry = false}) async {
    try {
      return await post(part, body,
          token: await accessToken(), idempotencyKey: idempotencyKey, retry: retry);
    } on CloudError catch (e) {
      if (e.status != 401 || session == null) rethrow;
      return post(part, body,
          token: (await refresh()).accessToken, idempotencyKey: idempotencyKey, retry: retry);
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

  /// Mutations carry one generated key for all their retries; reads retry freely.
  Future<Map<String, dynamic>> _op(Map<String, Object?> body) => auth.authed('database/$collection', body,
      retry: true,
      idempotencyKey: const {'create', 'edit', 'delete'}.contains(body['op']) ? auth.newIdempotencyKey() : null);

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

  /// Offline sync. Pass the [cursor] of the previous call (0 the first time). Each entry is the latest state of one
  /// document, or a tombstone. Repeat while [more]; when [reset] is true the cursor is too old: drop local copies
  /// and start again from 0.
  Future<CloudChanges> changes({int cursor = 0, int limit = 50}) async {
    final r = await _op({'op': 'changes', 'after': cursor, 'limit': limit});
    return CloudChanges(
        (r['changes'] as List).cast<Map<String, dynamic>>().map((c) => CloudChange(
            c['id'] as String, c['deleted'] == true,
            c['deleted'] == true ? null : CloudDocument(c['id'] as String, c['revision'] as int, Map<String, dynamic>.from(c['data'] as Map)))).toList(),
        r['cursor'] as int,
        r['more'] == true,
        r['reset'] == true);
  }
}

final class CloudChange {
  final String id;
  final bool deleted;
  final CloudDocument? document;
  const CloudChange(this.id, this.deleted, this.document);
}

final class CloudChanges {
  final List<CloudChange> changes;
  final int cursor;
  final bool more, reset;
  const CloudChanges(this.changes, this.cursor, this.more, this.reset);
}
