import 'dart:convert';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import '../crypto/keys.dart';
import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../engine/engine.dart';
import '../errors.dart';
import '../transport/channel.dart';
import '../version.dart';
import 'mailbox.dart';
import 'request_signing.dart';

/// Relay routes, relative to the app base
/// `/api/v1/projects/{project}/envs/{env}/apps/{app}/` (contract 8.3).
abstract final class RelayRoutes {
  static const status = 'sync/status';
  static const groupCreate = 'sync/group/create';
  static const devicesAdd = 'sync/devices/add';
  static const devicesRevoke = 'sync/devices/revoke';
  static const devicesList = 'sync/devices/list';
  static const hello = 'sync/hello';
  static const push = 'sync/push';
  static const pull = 'sync/pull';
  static const ack = 'sync/ack';
  static const snapshotGet = 'sync/snapshot/get';
  static const snapshotPut = 'sync/snapshot/put';
  static const pairPost = 'sync/pair/post';
  static const pairGet = 'sync/pair/get';
  static const keysPut = 'sync/keys/put';
  static const keysGet = 'sync/keys/get';
}

/// HTTP client for the Elmahdi Cloud sync relay.
class RelayHttpClient {
  final Uri appBase;
  final String projectKey;
  final String? installationKey;
  final DeviceIdentity identity;
  final String group;
  final http.Client client;
  final int Function() nowMs;
  final Duration timeout;

  RelayHttpClient({
    required this.appBase,
    required this.projectKey,
    required this.identity,
    required this.group,
    this.installationKey,
    http.Client? client,
    int Function()? nowMs,
    this.timeout = const Duration(seconds: 30),
  })  : client = client ?? http.Client(),
        nowMs = nowMs ?? (() => DateTime.now().millisecondsSinceEpoch) {
    if (!appBase.path.endsWith('/')) throw ArgumentError('appBase must end with /');
  }

  Future<Map<String, Object?>> call(String route, Map<String, Object?> body,
      {bool signed = true, String? idempotencyKey}) async {
    final uri = appBase.resolve(route);
    final bytes = utf8Bytes(jsonEncode(body));
    final headers = <String, String>{
      'Content-Type': 'application/json',
      'X-Project-Key': projectKey,
      if (installationKey != null) 'X-Installation-Key': installationKey!,
      if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
    };
    if (signed) {
      headers.addAll(await RequestSigning.sign(
        identity: identity,
        method: 'POST',
        path: uri.path,
        group: group,
        body: bytes,
        timestampMs: nowMs(),
      ));
    }
    final http.Response resp;
    try {
      resp = await client.post(uri, headers: headers, body: bytes).timeout(timeout);
    } on Object catch (e) {
      throw SyncException(SyncErrorCodes.transport, '$e', true);
    }
    Map<String, Object?> json;
    try {
      json = (jsonDecode(utf8.decode(resp.bodyBytes)) as Map).cast<String, Object?>();
    } on Object {
      throw SyncException(SyncErrorCodes.transport, 'HTTP ${resp.statusCode}', resp.statusCode >= 500);
    }
    if (resp.statusCode != 200 || json['ok'] != true) {
      final code = json['code'] as String? ?? 'http_${resp.statusCode}';
      final details = json['details'] is Map ? (json['details'] as Map).cast<String, Object?>() : <String, Object?>{};
      throw RelayError(resp.statusCode, code, 'HTTP ${resp.statusCode}', details);
    }
    return json;
  }

  Future<Map<String, Object?>> status() => call(RelayRoutes.status, {});

  Future<void> createGroup(String platform) => call(RelayRoutes.groupCreate, {
        'group': group,
        'platform': platform,
        'sign_pub': b64uEncode(identity.signPublic),
      });

  Future<void> addDevice(Uint8List signPublic, String platform, {bool admin = false}) => call(RelayRoutes.devicesAdd, {
        'admin': admin,
        'platform': platform,
        'sign_pub': b64uEncode(signPublic),
      });

  /// Unlink [device] (admin, or the device itself). An admin may attach up
  /// to 4 envelopes (the roster op carrying the new-key wraps); the relay
  /// stores them after the revocation even when the caller's licence
  /// confirmation is stale (contract 6.7, 8.2.1).
  Future<PushResult> revokeDevice(String device, {List<Uint8List> batches = const []}) async {
    final r = await call(RelayRoutes.devicesRevoke, {
      if (batches.isNotEmpty) 'batches': [for (final e in batches) b64uEncode(e)],
      'device': device,
    });
    return PushResult(
      accepted: r['accepted'] as int? ?? 0,
      duplicates: r['duplicates'] as int? ?? 0,
      rejected: [for (final x in (r['rejected'] as List?) ?? const []) x as String],
    );
  }

  /// Admin: leaves [box] (from [SyncEngine.keyDeliveryFor]) in [device]'s
  /// key slot (contract 6.7.1).
  Future<void> keysPut(String device, Uint8List box) =>
      call(RelayRoutes.keysPut, {'box': b64uEncode(box), 'device': device});

  Future<Uint8List?> keysGet() async {
    final r = await call(RelayRoutes.keysGet, {});
    final b = r['box'] as String?;
    return b == null ? null : b64uDecode(b);
  }

  Future<List<Map<String, Object?>>> listDevices() async {
    final r = await call(RelayRoutes.devicesList, {});
    return [for (final d in r['devices'] as List) (d as Map).cast<String, Object?>()];
  }

  Future<void> pairPost(String rendezvous, String slot, Uint8List box) =>
      call(RelayRoutes.pairPost, {'box': b64uEncode(box), 'rendezvous': rendezvous, 'slot': slot}, signed: false);

  Future<Uint8List?> pairGet(String rendezvous, String slot) async {
    final r = await call(RelayRoutes.pairGet, {'rendezvous': rendezvous, 'slot': slot}, signed: false);
    final b = r['box'] as String?;
    return b == null ? null : b64uDecode(b);
  }
}

/// [SyncChannel] over the relay.
///
/// `hello_required` (the device's licence confirmation is older than 24 h)
/// is answered by saying `hello` again and retrying the request once
/// (contract 8.2.1). Snapshots above [partBytes] go up and come down in
/// parts (contract 8.4.1).
class RelayChannel implements SyncChannel {
  final RelayHttpClient c;
  final int partBytes;
  LocalHello? _hello;
  bool _wanted = false;
  RelayChannel(this.c, {this.partBytes = snapshotPartBytes}) {
    if (partBytes < 1 || partBytes > snapshotPartBytes) throw ArgumentError('partBytes');
  }

  @override
  bool get isRelay => true;

  @override
  bool get snapshotWanted => _wanted;

  @override
  Future<PeerHello> hello(LocalHello h) async {
    _hello = h;
    final r = await c.call(RelayRoutes.hello, h.toMap());
    _wanted = r['snapshot_wanted'] == true;
    final m = (r['hello'] as Map).cast<String, Object?>();
    return PeerHello.fromMap({
      ...m,
      'flags': (m['flags'] as Map).cast<String, Object?>(),
      'vector': (m['vector'] as Map).cast<String, Object?>(),
    });
  }

  Future<Map<String, Object?>> _call(String route, Map<String, Object?> body, {String? idempotencyKey}) async {
    try {
      return await c.call(route, body, idempotencyKey: idempotencyKey);
    } on SyncException catch (e) {
      final h = _hello;
      if (e.code != SyncErrorCodes.helloRequired || h == null) rethrow;
      await hello(LocalHello(
        protocol: h.protocol,
        minProtocol: h.minProtocol,
        schema: h.schema,
        group: h.group,
        device: h.device,
        replica: h.replica,
        timeMs: c.nowMs(),
      ));
      return c.call(route, body, idempotencyKey: idempotencyKey);
    }
  }

  @override
  Future<PushResult> push(List<Uint8List> envelopes) async {
    final body = {
      'batches': [for (final e in envelopes) b64uEncode(e)]
    };
    // Same batches give the same key, so a retried push is a replay.
    final key = sha256Hex(Canonical.encode(body)).substring(0, 32);
    final r = await _call(RelayRoutes.push, body, idempotencyKey: key);
    return PushResult(
      accepted: r['accepted'] as int,
      duplicates: r['duplicates'] as int,
      rejected: [for (final x in r['rejected'] as List) x as String],
    );
  }

  @override
  Future<PullResult> pull(PullRequest req) async {
    final r = await _call(RelayRoutes.pull, {
      if (req.cursor != null) 'cursor': req.cursor,
      if (req.have != null) 'have': req.have,
      'limit': req.limit,
    });
    return PullResult(
      [for (final b in r['batches'] as List) b64uDecode(b as String)],
      nextCursor: r['next_cursor'] as int?,
      more: r['more'] as bool,
    );
  }

  @override
  Future<void> ack(Map<String, int> applied, {int? cursor}) async {
    if (cursor != null) await _call(RelayRoutes.ack, {'cursor': cursor});
  }

  /// Part 0 first; its answer names the number of parts and the SHA-256 of
  /// the whole. Every further part must carry the same hash (otherwise the
  /// snapshot was replaced meanwhile: `busy`, retry later), and the joined
  /// bytes must hash to it.
  @override
  Future<(Uint8List, int?)?> snapshot() async {
    final first = await _call(RelayRoutes.snapshotGet, {'part': 0});
    final s0 = first['snapshot'] as String?;
    if (s0 == null) return null;
    final parts = first['parts'] as int? ?? 1;
    final sha = first['sha256'] as String?;
    if (parts < 1 || parts > maxSnapshotParts) throw const SyncException(SyncErrorCodes.badEnvelope, 'parts');
    final chunks = <Uint8List>[b64uDecode(s0)];
    for (var i = 1; i < parts; i++) {
      final r = await _call(RelayRoutes.snapshotGet, {'part': i});
      final s = r['snapshot'] as String?;
      if (s == null || r['sha256'] != sha || r['parts'] != parts) {
        throw const SyncException(SyncErrorCodes.busy, 'snapshot replaced while reading', true);
      }
      chunks.add(b64uDecode(s));
    }
    final whole = chunks.length == 1 ? chunks.first : Uint8List.fromList([for (final c in chunks) ...c]);
    if (whole.length > maxSnapshotBytes || (sha != null && sha256Hex(whole) != sha)) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'snapshot hash');
    }
    return (whole, first['cursor'] as int?);
  }

  /// Sends part 0, then whatever the relay still reports `missing` (so an
  /// upload cut off earlier resumes), until it answers `complete`.
  @override
  Future<void> putSnapshot(Uint8List snapshot, int cursor) async {
    final parts = splitSnapshot(snapshot, partBytes);
    final sha = sha256Hex(snapshot);
    var todo = [for (var i = 0; i < parts.length; i++) i];
    for (var guard = 0; todo.isNotEmpty && guard < 2 * parts.length + 2; guard++) {
      final i = todo.first;
      final r = await _call(RelayRoutes.snapshotPut, {
        'cursor': cursor,
        'part': i,
        'parts': parts.length,
        'sha256': sha,
        'snapshot': b64uEncode(parts[i]),
      });
      if (r['complete'] == true) return;
      final missing = [for (final x in (r['missing'] as List?) ?? const []) x as int];
      todo = missing.isNotEmpty ? missing : todo.sublist(1);
    }
    throw const SyncException(SyncErrorCodes.busy, 'snapshot upload did not complete', true);
  }

  @override
  Future<Uint8List?> keyDelivery() => c.keysGet();

  @override
  Future<(Map<String, String>, Map<String, int>)?> digest() async => null;
}

/// At most this many envelopes, and this many bytes of them, ride on an unlink request (its body limit is 64 KiB as base64
/// JSON). Anything else goes with the next normal push.
const int maxUnlinkBatches = 4;
const int maxUnlinkBatchBytes = 40 * 1024;

/// Unlinks [target] from an admin device over the relay (contract 6.7,
/// 6.7.1): the roster revocation with a new group key, the relay revocation
/// carrying the batches that hold the new-key wraps, then a key delivery for
/// every remaining active device. None of these need a fresh licence
/// confirmation, so unlinking a lost phone always works.
Future<void> unlinkViaRelay(SyncEngine admin, RelayHttpClient c, String target) async {
  final replica = admin.replica!;
  if (target == admin.deviceId) {
    await c.revokeDevice(target);
    return;
  }
  await admin.revokeDevice(target);
  await admin.seal();
  // The relay's vector is the highest sequence it holds per replica, so batches must reach it without a gap. Attach our own
  // batches beyond what it holds only when all of them fit; otherwise none (the next session pushes them in order). When the
  // relay refuses hello (a lapsed licence) nothing is attached: the key deliveries below still carry the new key.
  var attach = <Uint8List>[];
  try {
    final h = await c.call(RelayRoutes.hello, {
      'device': admin.deviceId,
      'group': admin.group,
      'min_protocol': minProtocolVersion,
      'protocol': protocolVersion,
      'replica': replica,
      'schema': syncSchemaVersion,
      'time_ms': c.nowMs(),
    });
    final held = (((h['hello'] as Map)['vector'] as Map)[replica] as int?) ?? 0;
    final have = Map.of(await admin.vector())..[replica] = held;
    final mine = await admin.batchesFor(have, limit: maxUnlinkBatches + 1);
    final size = mine.fold<int>(0, (n, e) => n + e.length);
    if (mine.length <= maxUnlinkBatches && size <= maxUnlinkBatchBytes) attach = mine;
  } on SyncException {
    attach = const [];
  }
  await c.revokeDevice(target, batches: attach);
  for (final d in (await admin.roster()).active) {
    if (d.id == admin.deviceId || d.id == target) continue;
    await c.keysPut(d.id, await admin.keyDeliveryFor(d.id));
  }
}
