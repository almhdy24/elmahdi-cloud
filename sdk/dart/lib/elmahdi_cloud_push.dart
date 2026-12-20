import 'dart:convert';

import 'package:http/http.dart' as http;

import 'elmahdi_cloud.dart';

/// What the server knows about this installation after [CloudPush.register].
final class PushRegistration {
  /// False when the installation opted out ([CloudPush.setEnabled]); no push is sent to it.
  final bool enabled;
  /// How many tokens this installation has (at most three; the least recently seen is dropped).
  final int tokens;
  final List<String> topics;
  const PushRegistration(this.enabled, this.tokens, this.topics);
  factory PushRegistration._from(Map<String, dynamic> j) => PushRegistration(
      j['enabled'] == true, (j['tokens'] as num?)?.toInt() ?? 0, List.unmodifiable(((j['topics'] as List?) ?? const []).cast<String>()));
}

/// Readable names for the push error codes. `e.code` stays the source of truth.
extension PushErrors on CloudError {
  /// The token was refused as malformed. Ask Firebase for a new one.
  bool get isInvalidToken => code == 'invalid_token';
  /// The installation has no registered token yet: call [CloudPush.register] first.
  bool get isNotRegistered => code == 'not_registered';
  /// The installation follows too many topics (20).
  bool get isTopicLimit => code == 'topic_limit';
  bool get isInvalidTopic => code == 'invalid_topic';
  /// Push is off for this app or key: the owner must turn on the `push.register` scope.
  bool get isPushNotAllowed => code == 'denied' || code == 'disabled';
  /// The app reached its device limit.
  bool get isDeviceLimit => code == 'device_limit';
}

/// Push notifications through Firebase Cloud Messaging. This package has **no Firebase dependency**: the app gets the
/// FCM token with `firebase_messaging` and hands it in.
///
/// ```dart
/// final push = CloudPush(project: 'my-project', app: 'my-app', publicKey: key, installationKey: installation);
/// await push.register(await FirebaseMessaging.instance.getToken(), platform: 'android', appVersion: '1.4.0');
/// FirebaseMessaging.instance.onTokenRefresh.listen((t) => push.register(t, platform: 'android', appVersion: '1.4.0'));
/// await push.subscribe(['news']);          // topics are public labels: never put personal data in them
/// await push.setEnabled(false);            // the user turned notifications off
/// ```
///
/// Needs the `push.register` scope on the app and the same public key and installation key as the other clients.
/// Pass [accessToken] (the signed-in account) to link the token to the account, so the owner can message one person.
final class CloudPush {
  final String project, environment, app, publicKey, installationKey;
  final Uri _origin;
  final http.Client _client;
  static final _hex = RegExp(r'^[a-f0-9]{64}$');
  static final _token = RegExp(r'^[A-Za-z0-9_:.\-]{20,4096}$');
  static final _topic = RegExp(r'^[a-z][a-z0-9_-]{1,39}$');
  static final _version = RegExp(r'^\d{1,6}(\.\d{1,6}){0,3}(\+\d{1,9})?$');
  static const platforms = {'android', 'ios', 'web', 'macos'};
  /// Server limit per installation.
  static const maxTopics = 20;

  CloudPush({
    required this.project,
    required this.app,
    required this.publicKey,
    required this.installationKey,
    this.environment = 'prod',
    http.Client? client,
    bool localTest = false,
    Uri? origin,
  })  : _client = client ?? http.Client(),
        _origin = origin ?? Uri.parse(localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com') {
    final slug = RegExp(r'^[a-z][a-z0-9-]{1,39}$');
    if (!slug.hasMatch(project) || !slug.hasMatch(environment) || !slug.hasMatch(app) ||
        !RegExp(r'^ecp_[a-f0-9]{64}$').hasMatch(publicKey) || !_hex.hasMatch(installationKey)) {
      throw ArgumentError('Invalid project, public key or installation key');
    }
  }

  /// Same client, taking project, environment, app, public key and API address from the app's config file.
  CloudPush.fromConfig(CloudConfig config, {required String installationKey, http.Client? client})
      : this(
            project: config.project,
            environment: config.environment,
            app: config.app,
            publicKey: config.publicKey,
            installationKey: installationKey,
            origin: config.origin,
            client: client);

  /// Registers or refreshes this installation's FCM [token]. Safe to call on every start and on every token refresh.
  /// A token that moves to another installation (reinstall) is moved server side. [topics] subscribes in the same call.
  Future<PushRegistration> register(String token,
      {required String platform, String? appVersion, String? locale, List<String>? topics, String? accessToken}) async {
    if (!_token.hasMatch(token)) throw ArgumentError('That does not look like an FCM token');
    if (!platforms.contains(platform)) throw ArgumentError('platform must be one of ${platforms.join(', ')}');
    if (appVersion != null && !_version.hasMatch(appVersion)) throw ArgumentError('appVersion must look like 1.2.3 or 1.2.3+4');
    if (topics != null) _checkTopics(topics);
    return PushRegistration._from(await _post('register', {
      'token': token,
      'platform': platform,
      if (appVersion != null) 'app_version': appVersion,
      if (locale != null) 'locale': locale,
      if (topics != null && topics.isNotEmpty) 'topics': topics,
    }, accessToken));
  }

  /// Removes [token], or every token of this installation (and its topics) when it is null. Call it when the user signs
  /// out of push or deletes the account. Returns how many tokens were removed.
  Future<int> unregister({String? token}) async {
    if (token != null && !_token.hasMatch(token)) throw ArgumentError('That does not look like an FCM token');
    return ((await _post('unregister', {if (token != null) 'token': token}, null))['removed'] as num).toInt();
  }

  /// Follows [topics]. Returns every topic this installation follows now. Fails with [CloudError.isNotRegistered]
  /// before the first [register], and with [CloudError.isTopicLimit] past 20.
  Future<List<String>> subscribe(List<String> topics) => updateTopics(subscribe: topics);

  Future<List<String>> unsubscribe(List<String> topics) => updateTopics(unsubscribe: topics);

  /// Subscribes and unsubscribes in one call. A topic is a lowercase label like `news` or `beta-testers`: 2 to 40
  /// characters of a-z, 0-9, `_` and `-`, starting with a letter. Never put an email, a phone number or an id in it.
  Future<List<String>> updateTopics({List<String> subscribe = const [], List<String> unsubscribe = const []}) async {
    if (subscribe.isEmpty && unsubscribe.isEmpty) throw ArgumentError('Nothing to change');
    _checkTopics(subscribe);
    _checkTopics(unsubscribe);
    if (subscribe.toSet().intersection(unsubscribe.toSet()).isNotEmpty) throw ArgumentError('A topic cannot be on both sides');
    final out = await _post('topics', {if (subscribe.isNotEmpty) 'subscribe': subscribe, if (unsubscribe.isNotEmpty) 'unsubscribe': unsubscribe}, null);
    return List.unmodifiable((out['topics'] as List).cast<String>());
  }

  /// The user's choice. `false` is the opt-out: the server sends nothing to any token of this installation, and a new
  /// token registered later inherits it. Keep your own copy too, so the setting survives a reinstall of your settings screen.
  Future<bool> setEnabled(bool enabled) async => (await _post('preferences', {'enabled': enabled}, null))['enabled'] == true;

  void _checkTopics(List<String> topics) {
    if (topics.length > maxTopics) throw ArgumentError('At most $maxTopics topics');
    for (final t in topics) {
      if (!_topic.hasMatch(t) || RegExp(r'\d{6,}').hasMatch(t)) {
        throw ArgumentError('Invalid topic "$t": lowercase letters, digits, - and _, starting with a letter, no long numbers');
      }
    }
  }

  Future<Map<String, dynamic>> _post(String part, Map<String, Object?> body, String? accessToken) async {
    if (accessToken != null && !_hex.hasMatch(accessToken)) throw ArgumentError('Invalid access token format');
    final uri = _origin.resolve('/api/v1/projects/$project/envs/$environment/apps/$app/push/$part');
    final request = http.Request('POST', uri)
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': publicKey,
        'X-Installation-Key': installationKey,
        if (accessToken != null) 'Authorization': 'Bearer $accessToken',
      })
      ..body = jsonEncode(body);
    final response = await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 10));
    try {
      final j = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
      if (response.statusCode == 200 && j['ok'] == true) return j;
      final wait = int.tryParse(response.headers['retry-after'] ?? '') ?? (j['details'] as Map?)?['retry_after'] as int?;
      throw CloudError(response.statusCode, j['code'] as String? ?? 'invalid_response',
          (j['details'] as Map?)?.cast<String, dynamic>() ?? const {}, wait == null ? null : Duration(seconds: wait));
    } on FormatException {
      throw CloudError(response.statusCode, 'invalid_response');
    } on TypeError {
      throw CloudError(response.statusCode, 'invalid_response');
    }
  }

  void close() => _client.close();
}
