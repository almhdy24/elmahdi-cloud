import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_auth.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
  var refreshes = 0;
  var serverGeneration = 1; // access tokens older than this are rejected
  final log = <String>[];
  http.Response json(Object body, [int status = 200]) =>
      http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json'});
  final mock = MockClient((request) async {
    final part = request.url.path.split('/apps/demo/').last;
    log.add(part);
    if (request.headers['X-Project-Key'] != 'ecp_key') return json({'ok': false, 'code': 'unauthorized'}, 401);
    final body = request.body.isEmpty ? {} : jsonDecode(request.body) as Map;
    switch (part) {
      case 'auth/login':
        return json({'ok': true, 'id': 'u1', 'access': 'a1', 'refresh': 'r1', 'expires': now + 900});
      case 'auth/refresh':
        refreshes++;
        await Future<void>.delayed(const Duration(milliseconds: 20));
        if (body['refresh'] != 'r$serverGeneration') return json({'ok': false, 'code': 'unauthorized'}, 401);
        serverGeneration++;
        return json({'ok': true, 'id': 'u1', 'access': 'a$serverGeneration', 'refresh': 'r$serverGeneration', 'expires': now + 900});
      case 'database/notes':
        if (request.headers['Authorization'] != 'Bearer a$serverGeneration') return json({'ok': false, 'code': 'unauthorized'}, 401);
        if (body['op'] == 'create') return json({'ok': true, 'id': 'd1', 'revision': 1});
        if (body['op'] == 'edit') return json({'ok': false, 'code': 'stale', 'message_key': 'stale', 'details': {'revision': 4, 'current': {'t': 'z'}}}, 409);
        if (body['op'] == 'changes') return json({'ok': true, 'changes': [{'seq': 5, 'id': 'd1', 'deleted': false, 'revision': 2, 'data': {'t': 'x'}}, {'seq': 6, 'id': 'd2', 'deleted': true}], 'cursor': 6, 'more': false, 'reset': false});
        return json({'ok': true, 'documents': [{'id': 'd1', 'revision': 1, 'data': {'t': 'x'}}], 'next': null});
      case 'auth/delete-account':
        return json({'ok': true});
    }
    return json({'ok': false, 'code': 'unknown_action'}, 404);
  });
  final auth = CloudAuth(project: 'demo', environment: 'dev', app: 'demo', publicKey: 'ecp_key', client: mock);
  // Path uses the app slug in the URL; the mock accepts any app name 'demo'.
  await auth.login('a@b.co', 'a-long-enough-pass');
  check(auth.session?.accessToken == 'a1', 'login keeps the session');
  final notes = CloudDocuments(auth, 'notes');

  // Server rotated the token behind our back: one refresh, then the call succeeds.
  serverGeneration = 1;
  final id = await notes.create({'t': 'x'});
  check(id == 'd1', 'create');
  serverGeneration = 1;
  // A burst of calls with a stale token shares one refresh request.
  auth.session = CloudSession('u1', 'old', 'r1', now + 900);
  refreshes = 0;
  serverGeneration = 1;
  await Future.wait([notes.get('d1'), notes.get('d1'), notes.get('d1')]).then((_) => null).catchError((_) => null);
  check(refreshes == 1, 'concurrent refresh is shared, saw $refreshes');

  // An expiring token is refreshed before the call, even when the device clock is right.
  auth.session = CloudSession('u1', 'a${serverGeneration}', 'r$serverGeneration', now + 10);
  refreshes = 0;
  await notes.get('d1');
  check(refreshes == 1, 'proactive refresh');

  // Typed errors.
  try {
    await notes.edit('d1', 1, {'t': 'y'});
    check(false, 'edit should conflict');
  } on CloudError catch (e) {
    check(e.isConflict && e.code == 'stale' && !e.retryable && e.details['revision'] == 4, 'conflict error carries the stored revision');
  }

  // A refresh token that the server no longer accepts ends the session.
  auth.session = CloudSession('u1', 'old', 'spent', now + 5);
  try {
    await notes.get('d1');
    check(false, 'should fail');
  } on CloudError catch (e) {
    check(e.status == 401 && auth.session == null, 'signed out after a rejected refresh');
  }

  auth.session = CloudSession('u1', 'a$serverGeneration', 'r$serverGeneration', now + 900);
  auth.session = CloudSession('u1', 'a$serverGeneration', 'r$serverGeneration', now + 900);
  final feed = await notes.changes(cursor: 4);
  check(feed.cursor == 6 && !feed.more && feed.changes[0].document!.revision == 2 && feed.changes[1].deleted && feed.changes[1].document == null, 'changes feed');
  await auth.deleteAccount('a-long-enough-pass');
  check(auth.session == null && log.contains('auth/delete-account'), 'deleteAccount clears the session');
  // Retries: a mutation keeps one idempotency key across attempts; reads retry without one; conflicts never retry.
  final keys = <String?>[];
  var failures = 2, attempts = 0;
  final flaky = MockClient((request) async {
    attempts++;
    keys.add(request.headers['Idempotency-Key']);
    final body = jsonDecode(request.body) as Map;
    if (body['op'] == 'edit') return json({'ok': false, 'code': 'stale', 'details': {'revision': 2}}, 409);
    if (failures > 0) {
      failures--;
      return failures == 1
          ? json({'ok': false, 'code': 'too_many', 'details': {'retry_after': 0}}, 429)
          : http.Response('', 503);
    }
    return json({'ok': true, 'id': 'd9', 'documents': [], 'next': null});
  });
  final retrying = CloudAuth(
      project: 'demo', environment: 'dev', app: 'demo', publicKey: 'ecp_key', client: flaky,
      retryBase: const Duration(milliseconds: 1),
      session: CloudSession('u1', 'a1', 'r1', now + 900));
  check(await CloudDocuments(retrying, 'notes').create({'t': 'x'}) == 'd9' && attempts == 3, 'create retried to success, $attempts');
  check(keys.toSet().length == 1 && keys.first != null && RegExp(r'^[a-f0-9]{32}$').hasMatch(keys.first!), 'one idempotency key for all attempts');
  attempts = 0;
  keys.clear();
  failures = 1;
  await CloudDocuments(retrying, 'notes').list();
  check(attempts == 2 && keys.every((k) => k == null), 'reads retry without a key');
  attempts = 0;
  try {
    await CloudDocuments(retrying, 'notes').edit('d1', 1, {'t': 'y'});
  } on CloudError catch (e) {
    check(e.status == 409 && attempts == 1, 'a conflict is not retried');
  }
  attempts = 0;
  failures = 99;
  try {
    await CloudDocuments(retrying, 'notes').create({'t': 'x'});
    check(false, 'should give up');
  } on CloudError catch (e) {
    check(e.retryable && attempts == 4, 'gives up after maxAttempts, saw $attempts');
  }
  // Without a connection the call ends with a typed error after retrying.
  final offline = CloudAuth(
      project: 'demo', environment: 'dev', app: 'demo', publicKey: 'ecp_key',
      client: MockClient((_) async => throw http.ClientException('down')),
      retryBase: const Duration(milliseconds: 1), session: CloudSession('u1', 'a1', 'r1', now + 900));
  try {
    await CloudDocuments(offline, 'notes').create({'t': 'x'});
    check(false, 'offline');
  } on CloudError catch (e) {
    check(e.code == 'network' && e.status == 0 && e.retryable == false, 'network error is typed');
  }
  print('PASS sdk accounts: login, refresh sharing, proactive refresh, typed errors, sign-out, deletion, idempotent retries');
}
