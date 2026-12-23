import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import '../encoding/bytes.dart';
import '../errors.dart';
import '../transport/channel.dart';
import 'mailbox.dart';
import 'request_signing.dart';

/// Reference HTTP relay over [RelayMailbox] (tests and conformance). The
/// production relay is the PHP gateway; it must give the same answers for
/// the same requests (contract 8 and conformance/relay_cases.json).
class ReferenceRelayServer {
  final RelayMailbox mailbox;
  final String projectKey;
  final String pathPrefix;
  final RequestVerifier verifier;
  HttpServer? _server;

  /// Per-device request counts per minute window (rate limit by verified
  /// device and group, not by IP; contract 8.5).
  final Map<String, (int, int)> _rate = {};
  final int perDevicePerMinute;

  ReferenceRelayServer(this.mailbox,
      {required this.projectKey, this.pathPrefix = '/api/v1/projects/p/envs/e/apps/a/', this.perDevicePerMinute = 600})
      : verifier = RequestVerifier(nowMs: mailbox.nowMs);

  Uri get appBase => Uri.parse('http://127.0.0.1:${_server!.port}$pathPrefix');

  Future<void> start() async {
    _server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    _server!.listen(_handle);
  }

  Future<void> close() async => _server?.close(force: true);

  Future<void> _handle(HttpRequest req) async {
    int status = 200;
    Map<String, Object?> out;
    try {
      out = await _route(req);
    } on RelayError catch (e) {
      status = e.status;
      out = {'ok': false, 'code': e.code, if (e.details.isNotEmpty) 'details': e.details};
    } on SyncException catch (e) {
      status = switch (e.code) {
        SyncErrorCodes.badSignature || SyncErrorCodes.clockSkew || 'replayed_request' => 401,
        SyncErrorCodes.unknownDevice || SyncErrorCodes.deviceRevoked => 403,
        _ => 422,
      };
      out = {'ok': false, 'code': e.code};
    } on FormatException {
      status = 400;
      out = {'ok': false, 'code': 'invalid_json'};
    }
    req.response
      ..statusCode = status
      ..headers.contentType = ContentType.json
      ..write(jsonEncode(out));
    await req.response.close();
  }

  Future<Map<String, Object?>> _route(HttpRequest req) async {
    final path = req.uri.path;
    if (!path.startsWith(pathPrefix)) throw const RelayError(404, 'not_found');
    final route = path.substring(pathPrefix.length);
    if (req.headers.value('X-Project-Key') != projectKey) throw const RelayError(401, 'invalid_key');
    if (req.method != 'POST') throw const RelayError(405, 'method_not_allowed');
    final bytes = await req.fold<BytesBuilder>(BytesBuilder(), (b, d) => b..add(d)).then((b) => b.toBytes());
    if (bytes.length > 8 * 1024 * 1024) throw const RelayError(413, SyncErrorCodes.tooLarge);
    final body = (jsonDecode(utf8.decode(bytes)) as Map).cast<String, Object?>();
    final headers = <String, String>{};
    req.headers.forEach((k, v) => headers[k] = v.join(','));

    // Unsigned pairing slots: opaque boxes, short-lived.
    if (route == 'sync/pair/post') {
      mailbox.pairPost(body['rendezvous'] as String, body['slot'] as String, b64uDecode(body['box'] as String));
      return {'ok': true};
    }
    if (route == 'sync/pair/get') {
      final b = mailbox.pairGet(body['rendezvous'] as String, body['slot'] as String);
      return {'ok': true, 'box': b == null ? null : b64uEncode(b)};
    }

    final group = headers.entries
        .firstWhere((e) => e.key.toLowerCase() == RequestSigning.headerGroup.toLowerCase(),
            orElse: () => throw const RelayError(401, SyncErrorCodes.badSignature))
        .value;
    Uint8List? selfKey;
    if (route == 'sync/group/create') selfKey = b64uDecode(body['sign_pub'] as String);
    await verifier.verify(
      method: req.method,
      path: path,
      headers: headers,
      body: bytes,
      keyOf: (g, d) => selfKey ?? mailbox.signKeyOf(g, d),
    );
    final device =
        headers.entries.firstWhere((e) => e.key.toLowerCase() == RequestSigning.headerDevice.toLowerCase()).value;
    _limit('$group/$device');

    switch (route) {
      case 'sync/group/create':
        mailbox.createGroup(group, selfKey!, body['platform'] as String);
        return {'ok': true};
      case 'sync/devices/add':
        mailbox.addDevice(group, device, b64uDecode(body['sign_pub'] as String), body['platform'] as String,
            admin: body['admin'] as bool? ?? false);
        return {'ok': true};
      case 'sync/status':
        return {'ok': true, 'server_time_ms': mailbox.nowMs(), 'flags': mailbox.flags.toMap()};
      case 'sync/devices/revoke':
        final r = await mailbox.revokeDevice(group, device, body['device'] as String,
            batches: [for (final b in (body['batches'] as List?) ?? const []) b64uDecode(b as String)]);
        return {'ok': true, 'accepted': r.accepted, 'duplicates': r.duplicates, 'rejected': r.rejected};
      case 'sync/keys/put':
        mailbox.keysPut(group, device, body['device'] as String, b64uDecode(body['box'] as String));
        return {'ok': true};
      case 'sync/keys/get':
        final k = mailbox.keysGet(group, device);
        return {'ok': true, 'box': k == null ? null : b64uEncode(k)};
      case 'sync/devices/list':
        return {'ok': true, 'devices': mailbox.listDevices(group, device)};
      case 'sync/hello':
        return {
          'ok': true,
          'hello': mailbox.hello(group, device).toMap(),
          'server_time_ms': mailbox.nowMs(),
          'snapshot_wanted': mailbox.snapshotWanted(group),
        };
      case 'sync/push':
        final r = await mailbox.push(group, device, [for (final b in body['batches'] as List) b64uDecode(b as String)]);
        return {'ok': true, 'accepted': r.accepted, 'duplicates': r.duplicates, 'rejected': r.rejected};
      case 'sync/pull':
        final have = body['have'] == null
            ? null
            : {for (final e in (body['have'] as Map).entries) e.key as String: e.value as int};
        final r = mailbox.pull(group, device,
            PullRequest(cursor: body['cursor'] as int?, have: have, limit: body['limit'] as int? ?? 100));
        return {
          'ok': true,
          'batches': [for (final e in r.envelopes) b64uEncode(e)],
          'next_cursor': r.nextCursor,
          'more': r.more,
        };
      case 'sync/ack':
        mailbox.ack(group, device, body['cursor'] as int);
        return {'ok': true};
      case 'sync/snapshot/get':
        final s = mailbox.snapshotPart(group, device, body['part'] as int?);
        if (s == null) return {'ok': true, 'snapshot': null, 'cursor': null};
        return {'ok': true, 'snapshot': b64uEncode(s.$1), ...s.$2};
      case 'sync/snapshot/put':
        final bytes = b64uDecode(body['snapshot'] as String);
        if (!body.containsKey('part') && !body.containsKey('parts') && !body.containsKey('sha256')) {
          await mailbox.putSnapshot(group, device, bytes, body['cursor'] as int);
          return {'ok': true, 'complete': true, 'kept': true, 'missing': <int>[], 'received': 1};
        }
        final r = await mailbox.putSnapshotPart(group, device,
            bytes: bytes,
            cursor: body['cursor'] as int,
            part: body['part'] as int,
            parts: body['parts'] as int,
            sha256: body['sha256'] as String);
        return {'ok': true, ...r.toMap()};
    }
    throw const RelayError(404, 'not_found');
  }

  void _limit(String key) {
    final minute = mailbox.nowMs() ~/ 60000;
    final cur = _rate[key];
    final n = cur == null || cur.$1 != minute ? 1 : cur.$2 + 1;
    _rate[key] = (minute, n);
    if (n > perDevicePerMinute) throw const RelayError(429, 'rate_limited');
  }
}
