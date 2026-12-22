import 'dart:typed_data';

import '../crypto/envelope.dart';
import '../crypto/keys.dart';
import '../encoding/bytes.dart';
import '../errors.dart';
import '../ids.dart';
import '../transport/channel.dart';
import '../version.dart';

/// Relay limits (contract 8.5). The PHP relay reads them from its config;
/// these are the defaults.
class RelayLimits {
  final int maxDevices;
  final Map<String, int> perPlatform;
  final int maxEnvelopeBytes;
  final int maxBatchesPerPush;
  final int maxGroupBytes;
  final int maxSnapshotBytes;
  final int snapshotPartBytes;
  final int maxSnapshotParts;
  final int retentionMs;
  final int pairTtlMs;
  final int maxPullLimit;
  final int licenceFreshMs;
  final int snapshotMaxAgeMs;
  final int uploadTtlMs;
  const RelayLimits({
    this.maxDevices = 4,
    this.perPlatform = const {'windows': 1, 'android': 3},
    this.maxEnvelopeBytes = 1024 * 1024,
    this.maxBatchesPerPush = 50,
    this.maxGroupBytes = 256 * 1024 * 1024,
    this.maxSnapshotBytes = 64 * 1024 * 1024,
    this.snapshotPartBytes = 4 * 1024 * 1024,
    this.maxSnapshotParts = 16,
    this.retentionMs = 30 * 24 * 3600 * 1000,
    this.pairTtlMs = 5 * 60 * 1000,
    this.maxPullLimit = 200,
    this.licenceFreshMs = 24 * 3600 * 1000,
    this.snapshotMaxAgeMs = 24 * 3600 * 1000,
    this.uploadTtlMs = 3600 * 1000,
  });
}

/// Error with the HTTP status the relay answers (contract 8.6).
class RelayError extends SyncException {
  final int status;
  final Map<String, Object?> details;
  const RelayError(this.status, String code, [String message = '', this.details = const {}])
      : super(code, message, status == 429 || status >= 500);
}

class RelayDevice {
  final String id;
  final Uint8List signPublic;
  final String platform;
  final bool admin;
  bool revoked = false;
  int ackCursor = 0;
  int lastSeenMs = 0;

  /// Last server-side licence confirmation (group create, device add, hello).
  int licenceMs = 0;
  RelayDevice(this.id, this.signPublic, this.platform, this.admin);
}

class RelayEntry {
  final int cursor;
  final String replica;
  final int seq;
  final String device;
  final String hash;
  final Uint8List bytes;
  final int atMs;
  RelayEntry(this.cursor, this.replica, this.seq, this.device, this.hash, this.bytes, this.atMs);
}

/// A kept snapshot, stored in the parts it was uploaded in (contract 8.4.1).
class RelaySnapshot {
  final List<Uint8List> parts;
  final int cursor;
  final String device;
  final int atMs;
  final String sha256;
  RelaySnapshot(this.parts, this.cursor, this.device, this.atMs, this.sha256);
  int get bytes => parts.fold(0, (n, p) => n + p.length);
  Map<String, Object?> meta() => {'bytes': bytes, 'cursor': cursor, 'parts': parts.length, 'sha256': sha256};
}

/// An unfinished snapshot upload of one device.
class RelayUpload {
  final String sha256;
  final int cursor;
  final int parts;
  final int startedMs;
  final Map<int, Uint8List> got = {};
  RelayUpload(this.sha256, this.cursor, this.parts, this.startedMs);
  List<int> get missing => [
        for (var i = 0; i < parts; i++)
          if (!got.containsKey(i)) i
      ];
}

/// Answer of `sync/snapshot/put`.
class SnapshotPutResult {
  final bool complete;
  final int received;
  final List<int> missing;

  /// When complete: false if a snapshot with a higher cursor was already
  /// kept (the upload is dropped; never an error).
  final bool kept;
  const SnapshotPutResult(this.complete, this.received, this.missing, this.kept);
  Map<String, Object?> toMap() => {'complete': complete, 'kept': kept, 'missing': missing, 'received': received};
}

class RelayGroup {
  final String id;
  final Map<String, RelayDevice> devices = {};
  final List<RelayEntry> log = [];
  final Map<String, RelayEntry> byPosition = {};
  int nextCursor = 1;
  int floor = 0;
  int usedBytes = 0;
  RelaySnapshot? snapshot;
  final Map<String, RelayUpload> uploads = {};

  /// Key deliveries by target device (contract 6.7.1), newest only.
  final Map<String, Uint8List> keys = {};
  RelayGroup(this.id);
}

/// Reference relay: the behaviour the PHP service must match (conformance
/// tests run against both). It stores sealed envelopes and can read only
/// their clear headers; it verifies every envelope signature against the
/// registered author key, so it cannot be used to inject batches, and it
/// cannot forge or read anything.
///
/// Order of checks on every signed route (contract 8.2): kill switches,
/// signature, membership (unknown / revoked), licence freshness on data
/// routes (`hello_required` 428), then the route.
class RelayMailbox {
  final RelayLimits limits;
  final int Function() nowMs;
  SyncFlags flags;

  /// Server-side licence check of the calling device's installation
  /// (contract 11). The reference accepts everyone unless told otherwise.
  bool Function(String group, String device) licence;
  final Map<String, RelayGroup> groups = {};
  final Map<String, (Uint8List, int)> _pair = {};

  RelayMailbox(
      {this.limits = const RelayLimits(),
      int Function()? nowMs,
      this.flags = const SyncFlags(),
      bool Function(String group, String device)? licence})
      : nowMs = nowMs ?? (() => DateTime.now().millisecondsSinceEpoch),
        licence = licence ?? ((_, __) => true);

  RelayGroup _group(String id) => groups[id] ?? (throw const RelayError(404, 'group_not_found'));

  RelayDevice _active(RelayGroup g, String device) {
    final d = g.devices[device];
    if (d == null) throw const RelayError(403, SyncErrorCodes.unknownDevice);
    if (d.revoked) throw const RelayError(403, SyncErrorCodes.deviceRevoked);
    d.lastSeenMs = nowMs();
    return d;
  }

  /// Data routes need a licence confirmation younger than 24 hours.
  RelayDevice _fresh(RelayGroup g, String device) {
    final d = _active(g, device);
    if (nowMs() - d.licenceMs >= limits.licenceFreshMs) {
      throw const RelayError(428, SyncErrorCodes.helloRequired);
    }
    return d;
  }

  void _licence(String group, String device) {
    if (!licence(group, device)) throw const RelayError(402, SyncErrorCodes.licenceRequired);
  }

  void _killSwitch() {
    if (!flags.syncEnabled) throw const RelayError(503, SyncErrorCodes.syncDisabled);
    if (!flags.relayEnabled) throw const RelayError(503, SyncErrorCodes.relayDisabled);
    if (flags.minProtocol > protocolVersion || flags.minProtocol < 1) {
      throw const RelayError(422, SyncErrorCodes.protocolMismatch);
    }
  }

  /// Public key of a registered device (request signature checks).
  Uint8List? signKeyOf(String group, String device) => groups[group]?.devices[device]?.signPublic;

  void createGroup(String group, Uint8List signPublic, String platform) {
    _killSwitch();
    if (!SyncIds.isId(group)) throw const RelayError(422, 'invalid_group');
    final id = DeviceIdentity.deviceIdFor(signPublic);
    _licence(group, id);
    if (groups.containsKey(group)) throw const RelayError(409, 'group_exists');
    final g = RelayGroup(group);
    g.devices[id] = RelayDevice(id, signPublic, platform, true)..licenceMs = nowMs();
    groups[group] = g;
  }

  /// Admin only. The licence checked is the caller's; it stamps the caller
  /// and the new device (which re-confirms its own at its first `hello`).
  void addDevice(String group, String by, Uint8List signPublic, String platform, {bool admin = false}) {
    _killSwitch();
    final g = _group(group);
    final actor = _active(g, by);
    if (!actor.admin) throw const RelayError(403, 'not_admin');
    _licence(group, by);
    final id = DeviceIdentity.deviceIdFor(signPublic);
    final now = nowMs();
    actor.licenceMs = now;
    if (g.devices[id] != null && !g.devices[id]!.revoked) return;
    if (g.devices[id]?.revoked == true) throw const RelayError(409, SyncErrorCodes.deviceRevoked);
    final active = g.devices.values.where((d) => !d.revoked).toList();
    final same = active.where((d) => d.platform == platform).length;
    if (active.length >= limits.maxDevices || same >= (limits.perPlatform[platform] ?? limits.maxDevices)) {
      throw const RelayError(409, SyncErrorCodes.deviceCap);
    }
    g.devices[id] = RelayDevice(id, signPublic, platform, admin)..licenceMs = now;
  }

  /// Unlink (contract 6.7, 8.4). Never needs a fresh licence. A tombstone
  /// stays (id, key, revoked flag) so the device and its envelopes keep being
  /// refused; its unfinished uploads and a snapshot it authored are dropped.
  /// [batches] (admin only, at most 4) are stored right after the
  /// revocation: the roster op with the new-key wraps, so key rotation is
  /// delivered even when the admin's licence confirmation is stale.
  Future<PushResult> revokeDevice(String group, String by, String target, {List<Uint8List> batches = const []}) async {
    _killSwitch();
    final g = _group(group);
    final actor = _active(g, by);
    if (!actor.admin && by != target) throw const RelayError(403, 'not_admin');
    if (batches.isNotEmpty && (!actor.admin || by == target)) throw const RelayError(403, 'not_admin');
    if (batches.length > 4) throw const RelayError(413, SyncErrorCodes.tooLarge);
    final t = g.devices[target];
    if (t == null) throw const RelayError(404, SyncErrorCodes.unknownDevice);
    t.revoked = true;
    t.ackCursor = 0;
    g.uploads.remove(target);
    g.keys.remove(target);
    if (g.snapshot?.device == target) g.snapshot = null;
    if (batches.isEmpty) return const PushResult();
    return _store(g, batches);
  }

  /// `sync/keys/put`: an admin leaves a key delivery (at most 8 KiB) for an
  /// active device of the group, replacing the previous one. Like unlink, it
  /// never needs a fresh licence confirmation.
  void keysPut(String group, String by, String target, Uint8List box) {
    _killSwitch();
    final g = _group(group);
    final actor = _active(g, by);
    if (!actor.admin) throw const RelayError(403, 'not_admin');
    if (box.length > 8192) throw const RelayError(413, SyncErrorCodes.tooLarge);
    final t = g.devices[target];
    if (t == null || t.revoked) throw const RelayError(404, SyncErrorCodes.unknownDevice);
    g.keys[target] = Uint8List.fromList(box);
  }

  /// `sync/keys/get`: the caller's own key delivery, or null. Kept until
  /// replaced, the device is unlinked or the group deleted.
  Uint8List? keysGet(String group, String device) {
    _killSwitch();
    final g = _group(group);
    _active(g, device);
    return g.keys[device];
  }

  List<Map<String, Object?>> listDevices(String group, String by) {
    _killSwitch();
    final g = _group(group);
    _fresh(g, by);
    return [
      for (final d in g.devices.values)
        {
          'id': d.id,
          'platform': d.platform,
          'admin': d.admin,
          'revoked': d.revoked,
          'last_seen_ms': d.lastSeenMs,
        },
    ];
  }

  /// Every session starts here; the licence is confirmed again and stamped.
  PeerHello hello(String group, String device) {
    _killSwitch();
    final g = _group(group);
    final d = _active(g, device);
    _licence(group, device);
    d.licenceMs = nowMs();
    final v = <String, int>{};
    for (final e in g.log) {
      if ((v[e.replica] ?? 0) < e.seq) v[e.replica] = e.seq;
    }
    return PeerHello(
      protocol: protocolVersion,
      minProtocol: minProtocolVersion,
      schema: syncSchemaVersion,
      group: group,
      timeMs: nowMs(),
      flags: flags,
      vector: v,
      peerId: 'relay',
    );
  }

  /// True when the group has no snapshot a lagging device could use: none,
  /// its author is no longer active, it is below the retention floor, or it
  /// is older than [RelayLimits.snapshotMaxAgeMs] (contract 8.4).
  bool snapshotWanted(String group) {
    final g = _group(group);
    final s = g.snapshot;
    if (s == null) return true;
    final author = g.devices[s.device];
    return author == null || author.revoked || s.cursor < g.floor || nowMs() - s.atMs > limits.snapshotMaxAgeMs;
  }

  Future<PushResult> push(String group, String device, List<Uint8List> envelopes) async {
    _killSwitch();
    final g = _group(group);
    _fresh(g, device);
    return _store(g, envelopes);
  }

  Future<PushResult> _store(RelayGroup g, List<Uint8List> envelopes) async {
    if (envelopes.length > limits.maxBatchesPerPush) throw const RelayError(413, SyncErrorCodes.tooLarge);
    if (envelopes.fold<int>(0, (n, e) => n + e.length) > maxPushBytes) {
      throw const RelayError(413, SyncErrorCodes.tooLarge);
    }
    var accepted = 0, dups = 0;
    final rejected = <String>[];
    for (final raw in envelopes) {
      if (raw.length > limits.maxEnvelopeBytes) {
        rejected.add(SyncErrorCodes.tooLarge);
        continue;
      }
      final SealedEnvelope env;
      try {
        env = SealedEnvelope.decode(raw);
      } on SyncException catch (e) {
        rejected.add(e.code);
        continue;
      }
      if (env.type != EnvelopeType.batch || env.group != g.id) {
        rejected.add(SyncErrorCodes.groupMismatch);
        continue;
      }
      final author = g.devices[env.device];
      if (author == null) {
        rejected.add(SyncErrorCodes.unknownDevice);
        continue;
      }
      if (author.revoked) {
        rejected.add(SyncErrorCodes.deviceRevoked);
        continue;
      }
      if (!await env.verifySignature(author.signPublic)) {
        rejected.add(SyncErrorCodes.badSignature);
        continue;
      }
      final pos = '${env.replica}:${env.seq}';
      final hash = env.hash;
      final prior = g.byPosition[pos];
      if (prior != null) {
        if (prior.hash == hash) {
          dups++;
        } else {
          rejected.add(SyncErrorCodes.equivocation);
        }
        continue;
      }
      if (g.usedBytes + raw.length > limits.maxGroupBytes) {
        rejected.add('group_quota');
        continue;
      }
      final e = RelayEntry(g.nextCursor++, env.replica, env.seq, env.device, hash, Uint8List.fromList(raw), nowMs());
      g.log.add(e);
      g.byPosition[pos] = e;
      g.usedBytes += raw.length;
      accepted++;
    }
    return PushResult(accepted: accepted, duplicates: dups, rejected: rejected);
  }

  PullResult pull(String group, String device, PullRequest req) {
    _killSwitch();
    final g = _group(group);
    _fresh(g, device);
    final limit = req.limit.clamp(1, limits.maxPullLimit);
    if (req.have != null) {
      final out = <RelayEntry>[
        for (final e in g.log)
          if (e.seq > (req.have![e.replica] ?? 0)) e,
      ]..sort((a, b) => a.replica != b.replica ? a.replica.compareTo(b.replica) : a.seq.compareTo(b.seq));
      final page = out.take(limit).toList();
      final more = out.length > limit;
      // When complete, also tell the caller where the log ends, so a device
      // that fell below the floor can continue by cursor from here.
      return PullResult([for (final e in page) e.bytes], more: more, nextCursor: more ? null : g.nextCursor - 1);
    }
    final cursor = req.cursor ?? 0;
    if (cursor < g.floor) throw const RelayError(410, SyncErrorCodes.cursorExpired);
    final out = [
      for (final e in g.log)
        if (e.cursor > cursor) e
    ];
    final page = out.take(limit).toList();
    return PullResult(
      [for (final e in page) e.bytes],
      nextCursor: page.isEmpty ? cursor : page.last.cursor,
      more: out.length > limit,
    );
  }

  void ack(String group, String device, int cursor) {
    _killSwitch();
    final g = _group(group);
    final d = _fresh(g, device);
    if (cursor > d.ackCursor && cursor < g.nextCursor) d.ackCursor = cursor;
  }

  /// Whole snapshot in one request without part fields (the rc.1 form):
  /// stored as one part. Allowed up to the request body limit; clients send
  /// parts for anything above [snapshotPartBytes].
  Future<void> putSnapshot(String group, String device, Uint8List bytes, int cursor) async {
    await _put(group, device,
        bytes: bytes, cursor: cursor, part: 0, parts: 1, sha256: sha256Hex(bytes), partLimit: limits.maxSnapshotBytes);
  }

  /// One part of a snapshot upload (contract 8.4.1). Parts may arrive in any
  /// order and again; an upload with another (sha256, cursor, parts) by the
  /// same device replaces its unfinished one. When the last missing part
  /// arrives the whole is checked (hash, envelope, type `s`, group, author =
  /// caller, signature, cursor) and kept unless the kept one has a higher
  /// cursor and an active author.
  Future<SnapshotPutResult> putSnapshotPart(String group, String device,
          {required Uint8List bytes,
          required int cursor,
          required int part,
          required int parts,
          required String sha256}) =>
      _put(group, device,
          bytes: bytes, cursor: cursor, part: part, parts: parts, sha256: sha256, partLimit: limits.snapshotPartBytes);

  Future<SnapshotPutResult> _put(String group, String device,
      {required Uint8List bytes,
      required int cursor,
      required int part,
      required int parts,
      required String sha256,
      required int partLimit}) async {
    _killSwitch();
    final g = _group(group);
    final d = _fresh(g, device);
    if (parts < 1 || parts > limits.maxSnapshotParts || part < 0 || part >= parts || !_hex64.hasMatch(sha256)) {
      throw const RelayError(422, 'invalid_input');
    }
    if (bytes.length > partLimit || bytes.length > limits.maxSnapshotBytes) {
      throw const RelayError(413, SyncErrorCodes.tooLarge);
    }
    final now = nowMs();
    g.uploads.removeWhere((_, u) => now - u.startedMs > limits.uploadTtlMs);
    var u = g.uploads[device];
    if (u == null || u.sha256 != sha256 || u.cursor != cursor || u.parts != parts) {
      u = g.uploads[device] = RelayUpload(sha256, cursor, parts, now);
    }
    u.got[part] = Uint8List.fromList(bytes);
    final total = u.got.values.fold<int>(0, (n, p) => n + p.length);
    if (total > limits.maxSnapshotBytes) {
      g.uploads.remove(device);
      throw const RelayError(413, SyncErrorCodes.tooLarge);
    }
    final missing = u.missing;
    if (missing.isNotEmpty) return SnapshotPutResult(false, u.got.length, missing, false);
    g.uploads.remove(device);
    final ordered = [for (var i = 0; i < parts; i++) u.got[i]!];
    final whole = Uint8List.fromList([for (final p in ordered) ...p]);
    if (sha256Hex(whole) != sha256) throw const RelayError(422, SyncErrorCodes.badEnvelope);
    final SealedEnvelope env;
    try {
      env = SealedEnvelope.decode(whole);
    } on SyncException {
      throw const RelayError(422, SyncErrorCodes.badEnvelope);
    }
    if (env.type != EnvelopeType.snapshot ||
        env.group != group ||
        env.device != device ||
        !await env.verifySignature(d.signPublic)) {
      throw const RelayError(422, SyncErrorCodes.badEnvelope);
    }
    if (cursor < 0 || cursor >= g.nextCursor) throw const RelayError(422, 'invalid_cursor');
    final keep = _usable(g) == null || cursor >= g.snapshot!.cursor;
    if (keep) g.snapshot = RelaySnapshot(ordered, cursor, device, now, sha256);
    return SnapshotPutResult(true, parts, const [], keep);
  }

  RelaySnapshot? _usable(RelayGroup g) {
    final s = g.snapshot;
    if (s == null) return null;
    final author = g.devices[s.device];
    if (author == null || author.revoked) return null;
    return s;
  }

  /// Whole snapshot (in-process callers). Null when there is none or its
  /// author is no longer active.
  (Uint8List, int)? latestSnapshot(String group, String device) {
    _killSwitch();
    final g = _group(group);
    _fresh(g, device);
    final s = _usable(g);
    if (s == null) return null;
    return (Uint8List.fromList([for (final p in s.parts) ...p]), s.cursor);
  }

  /// `sync/snapshot/get`: with [part], that part and the metadata; without,
  /// a one-part snapshot whole, and a multi-part one answers 413 `too_large`
  /// with the metadata in its details (an rc.1 client cannot hold it).
  (Uint8List, Map<String, Object?>)? snapshotPart(String group, String device, int? part) {
    _killSwitch();
    final g = _group(group);
    _fresh(g, device);
    final s = _usable(g);
    if (s == null) return null;
    if (part == null) {
      if (s.parts.length > 1) throw RelayError(413, SyncErrorCodes.tooLarge, '', s.meta());
      part = 0;
    }
    if (part < 0 || part >= s.parts.length) throw const RelayError(422, 'invalid_input');
    return (s.parts[part], {...s.meta(), 'part': part});
  }

  /// Drops entries older than the retention window and stale uploads
  /// (contract 8.4).
  void gc() {
    final now = nowMs();
    final cut = now - limits.retentionMs;
    for (final g in groups.values) {
      while (g.log.isNotEmpty && g.log.first.atMs < cut) {
        final e = g.log.removeAt(0);
        g.byPosition.remove('${e.replica}:${e.seq}');
        g.usedBytes -= e.bytes.length;
        if (e.cursor > g.floor) g.floor = e.cursor;
      }
      g.uploads.removeWhere((_, u) => now - u.startedMs > limits.uploadTtlMs);
    }
  }

  // ------------------------------------------------------------- pairing
  static final RegExp _rv = RegExp(r'^[0-9a-f]{32}$');
  static final RegExp _hex64 = RegExp(r'^[0-9a-f]{64}$');

  void pairPost(String rendezvous, String slot, Uint8List box) {
    _killSwitch();
    if (!_rv.hasMatch(rendezvous) || (slot != 'req' && slot != 'acc') || box.length > 8192) {
      throw const RelayError(422, 'invalid_pairing');
    }
    _expirePairs();
    final k = '$rendezvous/$slot';
    if (_pair.containsKey(k)) throw const RelayError(409, 'pairing_slot_used');
    _pair[k] = (Uint8List.fromList(box), nowMs());
  }

  Uint8List? pairGet(String rendezvous, String slot) {
    _killSwitch();
    if (!_rv.hasMatch(rendezvous) || (slot != 'req' && slot != 'acc')) {
      throw const RelayError(422, 'invalid_pairing');
    }
    _expirePairs();
    final v = _pair['$rendezvous/$slot'];
    if (v == null) return null;
    if (slot == 'acc') _pair.remove('$rendezvous/$slot');
    return v.$1;
  }

  void _expirePairs() {
    final cut = nowMs() - limits.pairTtlMs;
    _pair.removeWhere((_, v) => v.$2 < cut);
  }

  /// Test hook: ages every licence stamp (as if a day passed without hello).
  void expireLicenceStamps() {
    for (final g in groups.values) {
      for (final d in g.devices.values) {
        d.licenceMs = 0;
      }
    }
  }
}

/// Channel onto an in-process mailbox (simulator and tests). Uses the same
/// multi-part snapshot and hello-retry rules as [RelayChannel].
class MailboxChannel implements SyncChannel {
  final RelayMailbox mailbox;
  final String group;
  final String device;

  /// Part size for snapshot uploads (small in the simulator, to exercise
  /// multi-part uploads).
  final int partBytes;
  LocalHello? _hello;
  bool _wanted = false;
  MailboxChannel(this.mailbox, this.group, this.device, {this.partBytes = snapshotPartBytes});

  @override
  bool get isRelay => true;
  @override
  bool get snapshotWanted => _wanted;

  @override
  Future<PeerHello> hello(LocalHello h) async {
    _hello = h;
    final p = mailbox.hello(group, device);
    _wanted = mailbox.snapshotWanted(group);
    return p;
  }

  /// `hello_required`: say hello again and retry once (contract 8.2.1).
  Future<T> _retry<T>(Future<T> Function() f) async {
    try {
      return await f();
    } on SyncException catch (e) {
      if (e.code != SyncErrorCodes.helloRequired || _hello == null) rethrow;
      await hello(_hello!);
      return f();
    }
  }

  @override
  Future<PushResult> push(List<Uint8List> e) => _retry(() => mailbox.push(group, device, e));
  @override
  Future<PullResult> pull(PullRequest r) => _retry(() async => mailbox.pull(group, device, r));
  @override
  Future<void> ack(Map<String, int> applied, {int? cursor}) async {
    if (cursor != null) await _retry(() async => mailbox.ack(group, device, cursor));
  }

  @override
  Future<(Uint8List, int?)?> snapshot() => _retry(() async {
        final first = mailbox.snapshotPart(group, device, 0);
        if (first == null) return null;
        final meta = first.$2;
        final parts = <Uint8List>[first.$1];
        for (var i = 1; i < (meta['parts'] as int); i++) {
          final p = mailbox.snapshotPart(group, device, i);
          if (p == null || p.$2['sha256'] != meta['sha256']) {
            throw const SyncException(SyncErrorCodes.busy, 'snapshot replaced while reading', true);
          }
          parts.add(p.$1);
        }
        final whole = Uint8List.fromList([for (final p in parts) ...p]);
        if (sha256Hex(whole) != meta['sha256']) throw const SyncException(SyncErrorCodes.badEnvelope, 'snapshot hash');
        return (whole, meta['cursor'] as int?);
      });

  @override
  Future<void> putSnapshot(Uint8List s, int c) => _retry(() async {
        final parts = splitSnapshot(s, partBytes);
        final sha = sha256Hex(s);
        for (var i = 0; i < parts.length; i++) {
          await mailbox.putSnapshotPart(group, device,
              bytes: parts[i], cursor: c, part: i, parts: parts.length, sha256: sha);
        }
      });

  @override
  Future<Uint8List?> keyDelivery() async => mailbox.keysGet(group, device);

  @override
  Future<(Map<String, String>, Map<String, int>)?> digest() async => null;
}

/// Splits a sealed snapshot into consecutive parts (contract 8.4.1): parts
/// of [partBytes], grown if needed so there are at most [maxSnapshotParts];
/// never above [snapshotPartBytes]. The last part may be shorter.
List<Uint8List> splitSnapshot(Uint8List bytes, int partBytes) {
  if (partBytes < 1 || partBytes > snapshotPartBytes) throw ArgumentError('partBytes');
  if (bytes.length > maxSnapshotBytes) throw const SyncException(SyncErrorCodes.tooLarge, 'snapshot');
  var size = partBytes;
  final least = (bytes.length + maxSnapshotParts - 1) ~/ maxSnapshotParts;
  if (least > size) size = least;
  if (bytes.isEmpty) return [Uint8List(0)];
  return [
    for (var o = 0; o < bytes.length; o += size)
      Uint8List.sublistView(bytes, o, o + size > bytes.length ? bytes.length : o + size),
  ];
}
