import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import 'elmahdi_cloud.dart';

enum FeedbackKind { bug, idea, question, other }

/// One file to attach (at most 3 per ticket, 1 MiB each; png, jpeg, webp, plain text or pdf: the server checks the bytes).
final class FeedbackFile {
  final String name;
  final Uint8List bytes;
  FeedbackFile.fromBytes(this.name, List<int> bytes) : bytes = Uint8List.fromList(bytes) {
    if (name.trim().isEmpty || name.length > 140 || RegExp(r'[\x00-\x1F\x7F/\\]').hasMatch(name)) throw ArgumentError('Invalid file name');
    if (this.bytes.isEmpty) throw ArgumentError('The file is empty');
    if (this.bytes.length > CloudFeedback.maxFileBytes) throw ArgumentError('A file can be at most ${CloudFeedback.maxFileBytes} bytes');
  }
}

/// A reply the owner wrote. It is public: only the sender (installation or account) can read it.
final class FeedbackReply {
  final int n;
  final DateTime created;
  final String body;
  FeedbackReply._(Map<String, dynamic> j)
      : n = (j['n'] as num).toInt(),
        created = DateTime.fromMillisecondsSinceEpoch((j['created'] as num).toInt() * 1000, isUtc: true),
        body = j['body'] as String;
}

final class FeedbackTicket {
  final String id, kind, status, message;
  final DateTime created, updated;
  final List<FeedbackReply> replies;
  final List<String> attachments;
  FeedbackTicket._(Map<String, dynamic> j)
      : id = j['id'] as String,
        kind = j['kind'] as String,
        status = j['status'] as String,
        message = j['message'] as String,
        created = DateTime.fromMillisecondsSinceEpoch((j['created'] as num).toInt() * 1000, isUtc: true),
        updated = DateTime.fromMillisecondsSinceEpoch((j['updated'] as num).toInt() * 1000, isUtc: true),
        replies = List.unmodifiable(((j['replies'] as List?) ?? const []).map((x) => FeedbackReply._((x as Map).cast<String, dynamic>()))),
        attachments = List.unmodifiable(((j['attachments'] as List?) ?? const []).map((x) => (x as Map)['name'] as String));
  /// `new`, `open` or `resolved`.
  bool get isResolved => status == 'resolved';
}

/// What [CloudFeedback.send] returns.
final class FeedbackReceipt {
  final String id, kind, status;
  final int attachments;
  /// True when the same text was already sent from this installation in the last 10 minutes: no new ticket was made.
  final bool duplicate;
  FeedbackReceipt._(Map<String, dynamic> j)
      : id = j['id'] as String,
        kind = j['kind'] as String,
        status = j['status'] as String,
        attachments = (j['attachments'] as num?)?.toInt() ?? 0,
        duplicate = j['duplicate'] == true;
}

/// Readable names for the feedback error codes. `e.code` stays the source of truth.
extension FeedbackErrors on CloudError {
  /// The owner has not turned on the `feedback.write` scope, or the key lacks it.
  bool get isFeedbackNotAllowed => code == 'denied' || code == 'disabled';
  /// This installation or the app sent too much today (10 a day per installation).
  bool get isFeedbackLimit => code == 'feedback_limit';
  bool get isMessageTooLong => code == 'message_too_long';
  bool get isUnsupportedType => code == 'unsupported_type';
  bool get isAttachmentLimit => code == 'attachment_limit';
}

/// Feedback and bug reports. Needs the `feedback.write` scope and a public key.
///
/// ```dart
/// final feedback = CloudFeedback(project: 'my-project', app: 'my-app', publicKey: key, installationKey: installation);
/// final ticket = await feedback.send(kind: FeedbackKind.bug, message: 'It crashes', appVersion: '1.0.0', platform: 'android');
/// final mine = await feedback.mine();   // status and the owner's replies
/// ```
///
/// The message is sent exactly as written (4000 UTF-8 bytes at most; control characters are refused, nothing is stripped).
final class CloudFeedback {
  static const maxMessageBytes = 4000, maxFiles = 3, maxFileBytes = 1048576, maxExtraKeys = 10, maxExtraBytes = 500;
  final String project, environment, app, publicKey, installationKey;
  final Uri _origin;
  final http.Client _client;
  static final _hex = RegExp(r'^[a-f0-9]{64}$');
  static final _control = RegExp(r'[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\u0080-\u009F]');

  CloudFeedback({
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

  CloudFeedback.fromConfig(CloudConfig config, {required String installationKey, http.Client? client})
      : this(project: config.project, environment: config.environment, app: config.app, publicKey: config.publicKey,
            installationKey: installationKey, origin: config.origin, client: client);

  /// Sends one report. With [attachments] the call is multipart (at most 3 files). Pass [accessToken] (the signed-in
  /// account) so the person can read the ticket from another device. Retrying after a timeout is safe: the same text from
  /// the same installation inside 10 minutes returns the same ticket ([FeedbackReceipt.duplicate]).
  Future<FeedbackReceipt> send({
    FeedbackKind kind = FeedbackKind.other,
    required String message,
    String? contact,
    String? appVersion,
    String? platform,
    String? locale,
    Map<String, String>? extra,
    List<FeedbackFile> attachments = const [],
    String? accessToken,
    String? idempotencyKey,
  }) async {
    if (message.trim().isEmpty || utf8.encode(message).length > maxMessageBytes) throw ArgumentError('The message must be 1 to $maxMessageBytes bytes');
    if (_control.hasMatch(message)) throw ArgumentError('The message contains control characters');
    if (contact != null && (contact.length > 254 || !RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(contact))) throw ArgumentError('contact must be an email address');
    if (attachments.length > maxFiles) throw ArgumentError('At most $maxFiles attachments');
    if (extra != null) {
      if (extra.length > maxExtraKeys) throw ArgumentError('At most $maxExtraKeys extra keys');
      var size = 0;
      for (final e in extra.entries) {
        if (!RegExp(r'^[A-Za-z][A-Za-z0-9_.-]{0,39}$').hasMatch(e.key) || RegExp(r'[\x00-\x1F\x7F]').hasMatch(e.value)) throw ArgumentError('Invalid extra entry "${e.key}"');
        size += utf8.encode(e.key).length + utf8.encode(e.value).length;
      }
      if (size > maxExtraBytes) throw ArgumentError('extra can hold at most $maxExtraBytes bytes');
    }
    final fields = <String, Object?>{
      'kind': kind.name,
      'message': message,
      if (contact != null) 'contact': contact,
      if (appVersion != null) 'app_version': appVersion,
      if (platform != null) 'platform': platform,
      if (locale != null) 'locale': locale,
      if (extra != null && extra.isNotEmpty) 'extra': extra,
    };
    final key = idempotencyKey ?? _key();
    if (attachments.isEmpty) return FeedbackReceipt._(await _json('send', fields, accessToken, key));
    final request = http.MultipartRequest('POST', _uri('send'))..followRedirects = false;
    request.headers.addAll(_headers(accessToken, key));
    fields.forEach((k, v) => request.fields[k] = v is Map ? jsonEncode(v) : '$v');
    for (final f in attachments) {
      request.files.add(http.MultipartFile.fromBytes('files[]', f.bytes, filename: f.name));
    }
    return FeedbackReceipt._(await _decode(await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 60))));
  }

  /// Adds files to an existing ticket (3 per ticket in total). Only the sender's installation or account may attach.
  Future<int> attach(String ticket, List<FeedbackFile> files, {String? accessToken}) async {
    if (!RegExp(r'^[a-f0-9]{32}$').hasMatch(ticket) || files.isEmpty || files.length > maxFiles) throw ArgumentError('A ticket id and 1 to $maxFiles files');
    final request = http.MultipartRequest('POST', _uri('attach'))..followRedirects = false;
    request.headers.addAll(_headers(accessToken, _key()));
    request.fields['ticket'] = ticket;
    for (final f in files) {
      request.files.add(http.MultipartFile.fromBytes('files[]', f.bytes, filename: f.name));
    }
    final j = await _decode(await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 60)));
    return (j['attachments'] as num).toInt();
  }

  /// This installation's tickets (and the signed-in account's, when [accessToken] is given), newest first, with the owner's replies.
  Future<List<FeedbackTicket>> mine({String? accessToken, int limit = 20}) async {
    if (limit < 1 || limit > 20) throw ArgumentError('limit is 1 to 20');
    final request = http.Request('GET', _uri('mine').replace(queryParameters: {'limit': '$limit'}))..followRedirects = false;
    request.headers.addAll(_headers(accessToken, null));
    final j = await _decode(await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 15)));
    return List.unmodifiable((j['tickets'] as List).map((x) => FeedbackTicket._((x as Map).cast<String, dynamic>())));
  }

  Uri _uri(String part) => _origin.resolve('/api/v1/projects/$project/envs/$environment/apps/$app/feedback/$part');

  Map<String, String> _headers(String? accessToken, String? key) {
    if (accessToken != null && !_hex.hasMatch(accessToken)) throw ArgumentError('Invalid access token format');
    return {
      'X-Project-Key': publicKey,
      'X-Installation-Key': installationKey,
      if (accessToken != null) 'Authorization': 'Bearer $accessToken',
      if (key != null) 'Idempotency-Key': key,
    };
  }

  static String _key() {
    final r = Random.secure();
    return 'fb-${List.generate(12, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join()}';
  }

  Future<Map<String, dynamic>> _json(String part, Map<String, Object?> body, String? accessToken, String key) async {
    final request = http.Request('POST', _uri(part))
      ..followRedirects = false
      ..headers.addAll({'Content-Type': 'application/json', ..._headers(accessToken, key)})
      ..body = jsonEncode(body);
    return _decode(await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 15)));
  }

  Map<String, dynamic> _decode(http.Response response) {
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
