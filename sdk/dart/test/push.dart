import 'dart:convert';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_push.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void check(bool ok, String what) {
  if (!ok) throw StateError('failed: $what');
}

Future<void> main() async {
  final pub = 'ecp_${'a' * 64}', inst = 'c' * 64, account = 'd' * 64;
  final token = 'fcm-token_${'x' * 40}:APA91b-_';
  final calls = <String>[];
  var state = 'ok';
  final mock = MockClient((r) async {
    final part = r.url.path.split('/apps/demo/push/').last;
    calls.add(part);
    check(r.method == 'POST' && r.headers['X-Project-Key'] == pub && r.headers['X-Installation-Key'] == inst, 'headers on every call');
    check(r.headers['Content-Type'] == 'application/json', 'content type');
    final body = jsonDecode(r.body) as Map;
    if (state == 'denied') return http.Response('{"ok":false,"code":"denied"}', 403);
    if (state == 'limit') return http.Response('{"ok":false,"code":"too_many","details":{"retry_after":30}}', 429, headers: {'retry-after': '30'});
    if (state == 'html') return http.Response('<html>bad gateway</html>', 502);
    if (state == 'list') return http.Response('[]', 200);
    switch (part) {
      case 'register':
        check(body['token'] == token && body['platform'] == 'android' && body['app_version'] == '1.4.0+7' && body['locale'] == 'ar-SD', 'register body');
        check((r.headers['Authorization'] != null) == (body['topics'] != null && body['topics'] is List && (body['topics'] as List).contains('news')), 'account token only when given');
        return http.Response(jsonEncode({'ok': true, 'registered': true, 'enabled': true, 'tokens': 2, 'topics': body['topics'] ?? []}), 200);
      case 'unregister':
        return http.Response(jsonEncode({'ok': true, 'removed': body.containsKey('token') ? 1 : 3}), 200);
      case 'topics':
        if ((body['subscribe'] as List?)?.contains('over') == true) return http.Response('{"ok":false,"code":"topic_limit"}', 422);
        if ((body['subscribe'] as List?)?.contains('ghost') == true) return http.Response('{"ok":false,"code":"not_registered"}', 404);
        return http.Response(jsonEncode({'ok': true, 'topics': ['beta', 'news']}), 200);
      case 'preferences':
        return http.Response(jsonEncode({'ok': true, 'enabled': body['enabled']}), 200);
    }
    return http.Response('{"ok":false,"code":"unknown_action"}', 404);
  });
  final push = CloudPush(project: 'demo', app: 'demo', publicKey: pub, installationKey: inst, client: mock);

  final reg = await push.register(token, platform: 'android', appVersion: '1.4.0+7', locale: 'ar-SD');
  check(reg.enabled && reg.tokens == 2 && reg.topics.isEmpty, 'register result');
  final withTopics = await push.register(token, platform: 'android', appVersion: '1.4.0+7', locale: 'ar-SD', topics: ['news'], accessToken: account);
  check(withTopics.topics.length == 1 && withTopics.topics.first == 'news', 'register with topics and an account');
  check(await push.unregister(token: token) == 1 && await push.unregister() == 3, 'unregister one or all');
  check((await push.subscribe(['news', 'beta'])).join(',') == 'beta,news' && (await push.unsubscribe(['old'])).isNotEmpty, 'topics');
  check(await push.setEnabled(false) == false && await push.setEnabled(true), 'opt out and in');
  check(calls.join(',') == 'register,register,unregister,unregister,topics,topics,preferences,preferences', 'routes called: ${calls.join(',')}');

  // typed errors
  Future<CloudError> failure(Future<Object?> Function() f) async {
    try {
      await f();
    } on CloudError catch (e) {
      return e;
    }
    throw StateError('failed: expected a CloudError');
  }

  var e = await failure(() => push.subscribe(['over']));
  check(e.status == 422 && e.isTopicLimit && !e.retryable, 'topic limit');
  e = await failure(() => push.subscribe(['ghost']));
  check(e.status == 404 && e.isNotRegistered, 'not registered');
  state = 'denied';
  e = await failure(() => push.register(token, platform: 'android', appVersion: '1.4.0+7', locale: 'ar-SD'));
  check(e.status == 403 && e.isPushNotAllowed, 'push not allowed');
  state = 'limit';
  e = await failure(() => push.setEnabled(true));
  check(e.status == 429 && e.retryable && e.retryAfter == const Duration(seconds: 30), 'rate limit with retry-after');
  state = 'html';
  e = await failure(() => push.unregister());
  check(e.status == 502 && e.code == 'invalid_response' && e.retryable, 'a proxy page is a typed error');
  state = 'list';
  e = await failure(() => push.unregister());
  check(e.code == 'invalid_response', 'a JSON list is a typed error');
  state = 'ok';

  // validation happens before any request
  final before = calls.length;
  for (final bad in <Future<Object?> Function()>[
    () => push.register('short', platform: 'android'),
    () => push.register(token, platform: 'amiga'),
    () => push.register(token, platform: 'ios', appVersion: 'v1'),
    () => push.register(token, platform: 'ios', topics: ['Bad Topic']),
    () => push.subscribe([]),
    () => push.subscribe(['a@b.com']),
    () => push.subscribe(['call0912345678']),
    () => push.subscribe(List.generate(21, (i) => 'topic-${String.fromCharCode(97 + i)}')),
    () => push.updateTopics(subscribe: ['news'], unsubscribe: ['news']),
    () => push.unregister(token: 'nope'),
    () => push.register(token, platform: 'ios', accessToken: 'not-hex'),
  ]) {
    try {
      await bad();
      check(false, 'expected an ArgumentError');
    } on ArgumentError {}
  }
  check(calls.length == before, 'invalid input never reaches the network');
  for (final make in <CloudPush Function()>[
    () => CloudPush(project: 'Demo', app: 'demo', publicKey: pub, installationKey: inst),
    () => CloudPush(project: 'demo', app: 'demo', publicKey: 'ecs_${'b' * 64}', installationKey: inst),
    () => CloudPush(project: 'demo', app: 'demo', publicKey: pub, installationKey: 'short'),
  ]) {
    try {
      make();
      check(false, 'expected an ArgumentError');
    } on ArgumentError {}
  }
  print('PASS sdk push: register, unregister, topics, opt-out, typed errors, validation before the network');
}
