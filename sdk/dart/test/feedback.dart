import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_feedback.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', inst = 'c' * 64, account = 'd' * 64;
  final calls = <String>[];
  var state = 'ok';
  final mock = MockClient.streaming((r, body) async {
    final bytes = await body.toBytes();
    final part = r.url.path.split('/apps/demo/feedback/').last;
    calls.add('${r.method} $part');
    check(r.headers['X-Project-Key'] == pub && r.headers['X-Installation-Key'] == inst, 'headers on every call');
    http.StreamedResponse reply(int status, String text, [Map<String, String> headers = const {}]) =>
        http.StreamedResponse(Stream.value(utf8.encode(text)), status, headers: headers);
    if (state == 'denied') return reply(403, '{"ok":false,"code":"denied"}');
    if (state == 'limit') return reply(429, '{"ok":false,"code":"feedback_limit"}', {'retry-after': '60'});
    if (state == 'html') return reply(502, '<html>bad gateway</html>');
    final text = utf8.decode(bytes);
    switch (part) {
      case 'send':
        if ((r.headers['Content-Type'] ?? '').startsWith('multipart/form-data')) {
          check(text.contains('name="files[]"') && text.contains('shot.png') && text.contains('name="extra"'), 'multipart body with files and extra as JSON');
          return reply(200, jsonEncode({'ok': true, 'id': 'e' * 32, 'kind': 'idea', 'status': 'new', 'attachments': 1, 'duplicate': false}));
        }
        final j = jsonDecode(text) as Map;
        check(r.headers['Idempotency-Key']!.length >= 8, 'idempotency key');
        if ((j['message'] as String).startsWith('Crash')) check(j['kind'] == 'bug' && j['message'] == 'Crash عربي' && !j.containsKey('contact'), 'json body, only given fields');
        if ((j['message'] as String).startsWith('Crash')) check((r.headers['Authorization'] != null) == (j['app_version'] == '2.0'), 'account token only when given');
        return reply(200, jsonEncode({'ok': true, 'id': 'f' * 32, 'kind': 'bug', 'status': 'new', 'attachments': 0, 'duplicate': j['app_version'] == '9'}));
      case 'attach':
        check(text.contains('name="ticket"'), 'ticket field');
        return reply(200, jsonEncode({'ok': true, 'id': 'f' * 32, 'attachments': 2}));
      case 'mine':
        return reply(200, jsonEncode({'ok': true, 'next': null, 'tickets': [
          {'id': 'f' * 32, 'kind': 'bug', 'status': 'open', 'created': 1766102400, 'updated': 1766102500, 'message': 'Crash', 'replies': [{'n': 1, 'created': 1766102500, 'body': 'Fixed'}], 'attachments': [{'name': 'a.png'}]}]}));
    }
    return reply(404, '{"ok":false,"code":"unknown_action"}');
  });
  final fb = CloudFeedback(project: 'demo', app: 'demo', publicKey: pub, installationKey: inst, client: mock);
  var r = await fb.send(kind: FeedbackKind.bug, message: 'Crash عربي');
  check(r.id == 'f' * 32 && r.status == 'new' && !r.duplicate, 'send');
  r = await fb.send(kind: FeedbackKind.bug, message: 'Crash عربي', appVersion: '9');
  check(r.duplicate, 'duplicate flag');
  await fb.send(kind: FeedbackKind.bug, message: 'Crash عربي', appVersion: '2.0', accessToken: account);
  r = await fb.send(kind: FeedbackKind.idea, message: 'Dark mode', extra: {'screen': 'home'}, attachments: [FeedbackFile.fromBytes('shot.png', [1, 2, 3])]);
  check(r.attachments == 1, 'multipart send');
  check(await fb.attach('f' * 32, [FeedbackFile.fromBytes('b.png', [1])]) == 2, 'attach');
  final mine = await fb.mine();
  check(mine.length == 1 && mine[0].status == 'open' && mine[0].replies[0].body == 'Fixed' && mine[0].attachments.single == 'a.png' && !mine[0].isResolved, 'mine');
  check(calls.join('|') == 'POST send|POST send|POST send|POST send|POST attach|GET mine', 'routes called: $calls');
  // exact boundaries
  final before = calls.length;
  await fb.send(message: 'a' * 4000);
  check(calls.length == before + 1, '4000 bytes goes out');
  for (final bad in <Future<Object?> Function()>[
    () => fb.send(message: 'a' * 4001),
    () => fb.send(message: 'ع' * 2001),
    () => fb.send(message: '   '),
    () => fb.send(message: 'bell\x07'),
    () => fb.send(message: 'c1\u0085'),
    () => fb.send(message: 'x', contact: 'nope'),
    () => fb.send(message: 'x', extra: {for (var i = 0; i < 11; i++) 'k$i': 'v'}),
    () => fb.send(message: 'x', extra: {'k': 'v' * 500}),
    () => fb.send(message: 'x', extra: {'bad key': 'v'}),
    () => fb.send(message: 'x', accessToken: 'not-hex'),
    () => fb.send(message: 'x', attachments: List.generate(4, (i) => FeedbackFile.fromBytes('f$i.png', [1]))),
    () => fb.attach('nope', [FeedbackFile.fromBytes('b.png', [1])]),
    () => fb.attach('f' * 32, []),
    () => fb.mine(limit: 21),
    () async => FeedbackFile.fromBytes('../x.png', [1]),
    () async => FeedbackFile.fromBytes('x.png', []),
    () async => FeedbackFile.fromBytes('x.png', List.filled(1048577, 0)),
  ]) {
    try {
      await bad();
      check(false, 'expected an ArgumentError');
    } on ArgumentError {}
  }
  check(calls.length == before + 1, 'invalid input never reaches the network');
  await fb.send(message: 'ع' * 2000);
  FeedbackFile.fromBytes('max.txt', List.filled(1048576, 65));
  // typed errors
  for (final entry in {'denied': (CloudError e) => e.isFeedbackNotAllowed, 'limit': (CloudError e) => e.isFeedbackLimit && e.retryAfter == const Duration(seconds: 60), 'html': (CloudError e) => e.code == 'invalid_response' && e.retryable}.entries) {
    state = entry.key;
    try {
      await fb.send(message: 'x');
      check(false, 'expected a CloudError');
    } on CloudError catch (e) {
      check(entry.value(e), 'typed error ${entry.key}: ${e.code}');
    }
  }
  for (final make in <CloudFeedback Function()>[
    () => CloudFeedback(project: 'Demo', app: 'demo', publicKey: pub, installationKey: inst),
    () => CloudFeedback(project: 'demo', app: 'demo', publicKey: 'ecs_${'b' * 64}', installationKey: inst),
    () => CloudFeedback(project: 'demo', app: 'demo', publicKey: pub, installationKey: 'short'),
  ]) {
    try {
      make();
      check(false, 'expected an ArgumentError');
    } on ArgumentError {}
  }
  print('PASS sdk feedback: send, multipart, attach, mine, limits at the boundary, typed errors, validation before the network');
}
