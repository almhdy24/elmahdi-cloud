import 'dart:async';
import 'dart:typed_data';

import '../clock/hlc.dart';
import '../crypto/envelope.dart';
import '../crypto/keys.dart';
import '../crypto/primitives.dart';
import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import '../ids.dart';
import '../model/meta.dart';
import '../model/op.dart';
import '../model/roster.dart';
import '../schema/spec.dart';
import '../store/store.dart';
import '../version.dart';

/// Secrets live outside the database (contract 6.2): device keys and the
/// group keyring. Apps back this with flutter_secure_storage (Android
/// Keystore) or DPAPI (Windows).
abstract class SyncSecrets {
  Future<Uint8List?> readDevice();
  Future<void> writeDevice(Uint8List secret);
  Future<String?> readKeyring();
  Future<void> writeKeyring(String canonicalJson);
}

class MemorySecrets implements SyncSecrets {
  Uint8List? device;
  String? keyring;
  @override
  Future<Uint8List?> readDevice() async => device;
  @override
  Future<void> writeDevice(Uint8List s) async => device = s;
  @override
  Future<String?> readKeyring() async => keyring;
  @override
  Future<void> writeKeyring(String s) async => keyring = s;
}

class SyncConfig {
  final DeviceCaps caps;
  final int pageSize;
  const SyncConfig({this.caps = const DeviceCaps(), this.pageSize = 100});
}

class ReceiveReport {
  int applied = 0;
  int duplicates = 0;
  int pending = 0;
  int rejected = 0;
  int quarantined = 0;
  final List<String> problems = [];
  @override
  String toString() => 'applied=$applied dup=$duplicates pending=$pending quarantined=$quarantined rejected=$rejected';
}

/// Serializes engine work: one apply/seal/import at a time per device, so
/// the same batch arriving over LAN and relay at once is applied once.
class _Mutex {
  Future<void> _tail = Future.value();
  Future<T> run<T>(Future<T> Function() f) {
    final c = Completer<void>();
    final prev = _tail;
    _tail = c.future;
    return prev.then((_) => f()).whenComplete(c.complete);
  }
}

abstract final class StateKeys {
  static const group = 'group';
  static const replica = 'replica';
  static const counter = 'counter';
  static const seq = 'seq';
  static const hlc = 'hlc';
  static const vector = 'vector';
  static const lastCounters = 'last_counters';
  static const roster = 'roster';
  static const revoked = 'revoked';
  static const needsSnapshot = 'needs_snapshot';
  static const bootstrap = 'bootstrap';
  static const snapSeq = 'snap_seq';
  static const platform = 'platform';
  static String peer(String id) => 'peer:$id';
}

/// The sync engine (contract sections 4, 5, 9 and 10).
class SyncEngine {
  final SyncStore store;
  final SyncSecrets secrets;
  final SchemaSpec schema;
  final SyncConfig config;
  final int Function() wallMillis;

  late DeviceIdentity identity;
  late Keyring keyring;
  late HlcClock clock;
  String? group;
  String? replica;
  final _Mutex _mutex = _Mutex();

  SyncEngine._(this.store, this.secrets, this.schema, this.config, this.wallMillis);

  static Future<SyncEngine> open({
    required SyncStore store,
    required SyncSecrets secrets,
    required SchemaSpec schema,
    SyncConfig config = const SyncConfig(),
    int Function()? wallMillis,
  }) async {
    final e = SyncEngine._(store, secrets, schema, config, wallMillis ?? () => DateTime.now().millisecondsSinceEpoch);
    var dev = await secrets.readDevice();
    if (dev == null) {
      final id = await DeviceIdentity.generate();
      await secrets.writeDevice(id.exportSecret());
      dev = id.exportSecret();
    }
    e.identity = await DeviceIdentity.importSecret(dev);
    final kr = await secrets.readKeyring();
    e.keyring = kr == null ? Keyring() : Keyring.fromList(Canonical.decodeString(kr) as List<Object?>);
    await store.transaction((txn) async {
      e.group = await txn.getState(StateKeys.group);
      e.replica = await txn.getState(StateKeys.replica);
      final h = await txn.getState(StateKeys.hlc);
      e.clock = HlcClock(
        node: e.replica ?? '0' * 32,
        wallMillis: e.wallMillis,
        last: h == null || e.replica == null ? null : _clockFrom(Hlc.parse(h), e.replica!),
      );
    });
    return e;
  }

  static Hlc _clockFrom(Hlc h, String node) => Hlc(h.millis, h.counter, node);

  String get deviceId => identity.deviceId;
  bool get isMember => group != null && replica != null;

  Future<void> _saveKeyring() => secrets.writeKeyring(Canonical.encodeString(keyring.toList()));

  // ===================================================== group lifecycle

  /// Group id commits to the founder: a forged genesis cannot be accepted.
  static String groupIdFor(String founderDevice, List<int> nonce) => hexEncode(
      sha256(concatBytes([utf8Bytes('waraqatak-sync/v1/group\u0000$founderDevice\u0000'), nonce])).sublist(0, 16));

  /// Founds a new group on this device (contract 10.1).
  Future<void> createGroup({required String name, required String platform}) => _mutex.run(() async {
        if (isMember) throw const SyncException('already_member');
        final nonce = randomBytes(16);
        final g = groupIdFor(deviceId, nonce);
        final key = GroupKey.generate(0);
        keyring.add(key);
        await _saveKeyring();
        await store.transaction((txn) async {
          await _initReplica(txn, g, platform);
          await _localOp(txn, '_roster', deviceId, OpKind.insert, {
            'f': {
              'kx_pub': identity.kxPublic,
              'name': name,
              'nonce': nonce,
              'platform': platform,
              'role': 'admin',
              'sign_pub': identity.signPublic,
            },
          });
          await _bindReplica(txn);
          final r = await _roster(txn);
          r[deviceId]!.wraps.add('${key.epoch}/${key.keyId}');
          await txn.setState(StateKeys.roster, r.encode());
        });
      });

  Future<void> _initReplica(SyncTxn txn, String g, String platform) async {
    final r = SyncIds.random();
    group = g;
    replica = r;
    clock = HlcClock(node: r, wallMillis: wallMillis, last: _clockFrom(clock.last, r));
    await txn.setState(StateKeys.group, g);
    await txn.setState(StateKeys.replica, r);
    await txn.setState(StateKeys.platform, platform);
    await txn.setState(StateKeys.counter, '0');
    await txn.setState(StateKeys.seq, '0');
    final v = await _vector(txn);
    await _setVector(txn, v..[r] = 0);
  }

  Future<void> _bindReplica(SyncTxn txn) async {
    final roster = await _roster(txn);
    final used = roster.usedSeries;
    final series = seriesCandidates(replica!).firstWhere((s) => !used.contains(s));
    await _localOp(txn, '_roster', deviceId, OpKind.update, {
      'f': {'replica': replica, 'series': series},
    });
  }

  /// Joins after pairing (contract 10.2): keys come sealed from the
  /// inviter; the first snapshot must come from the pinned inviter.
  Future<void> joinGroup({
    required String groupId,
    required List<GroupKey> keys,
    required String inviterDevice,
    required Uint8List inviterSignPublic,
    required String platform,
  }) =>
      _mutex.run(() async {
        if (isMember) throw const SyncException('already_member');
        keys.forEach(keyring.add);
        await _saveKeyring();
        await store.transaction((txn) async {
          await _initReplica(txn, groupId, platform);
          await txn.setState(StateKeys.bootstrap, Canonical.encodeString({inviterDevice: inviterSignPublic}));
          await txn.setState(StateKeys.needsSnapshot, '1');
        });
      });

  /// Called by the app right after a .waraq restore (contract 2.6): new
  /// replica id, sync metadata dropped, snapshot resync forced. The old
  /// replica id is never used again.
  Future<void> onBackupRestored() => _mutex.run(() async {
        if (!isMember) return;
        await store.transaction((txn) async {
          final platform = await txn.getState(StateKeys.platform) ?? 'unknown';
          // Changes recorded before the restore are sealed under the old
          // replica and still reach the group: no silent loss.
          if ((await txn.getState(StateKeys.needsSnapshot)) != '1') await _sealTxn(txn);
          final own = await txn.batchesByStatus({BatchStatus.own});
          for (final b in own) {
            // Sealed batches of the old replica stay available for
            // forwarding; that replica never writes again.
            await txn.putBatch(b.withStatus(BatchStatus.applied));
          }
          await _initReplica(txn, group!, platform);
          await txn.setState(StateKeys.needsSnapshot, '1');
        });
      });

  Future<bool> needsSnapshot() =>
      store.transaction((txn) async => (await txn.getState(StateKeys.needsSnapshot)) == '1');

  Future<bool> isRevoked() => store.transaction((txn) async => (await txn.getState(StateKeys.revoked)) == '1');

  // ============================================================ state

  Future<Map<String, int>> _vector(SyncTxn txn) async {
    final s = await txn.getState(StateKeys.vector);
    if (s == null) return {};
    return {for (final e in asMap(Canonical.decodeString(s)).entries) e.key: e.value as int};
  }

  Future<void> _setVector(SyncTxn txn, Map<String, int> v) => txn.setState(StateKeys.vector, Canonical.encodeString(v));

  Future<Map<String, int>> vector() => store.transaction(_vector);

  Future<Roster> _roster(SyncTxn txn) async => Roster.decode(await txn.getState(StateKeys.roster));

  Future<Roster> roster() => store.transaction(_roster);

  /// Document series of this replica (contract 5.3).
  Future<String?> series() => store.transaction((txn) async => (await _roster(txn)).seriesOf(replica ?? ''));

  // ========================================================== local ops

  /// Records a change the app already wrote (materialize false) or asks
  /// the store to write it (materialize true, simulator and tests).
  Future<SyncOp> recordLocal(
    SyncTxn txn, {
    required String table,
    required String row,
    required OpKind kind,
    Map<String, Object?> patch = const {},
    OpId? base,
    bool materialize = false,
  }) async {
    if (!isMember) throw const SyncException('not_member');
    if ((await txn.getState(StateKeys.revoked)) == '1') {
      throw const SyncException(SyncErrorCodes.deviceRevoked);
    }
    if ((await txn.getState(StateKeys.needsSnapshot)) == '1') {
      throw const SyncException(SyncErrorCodes.needsSnapshot);
    }
    if (table.startsWith('_')) throw ArgumentError('reserved table');
    return _localOp(txn, table, row, kind, patch, base: base, materialize: materialize);
  }

  /// Convenience for a ledger edit: a revision based on the current head.
  Future<SyncOp> reviseLedger(SyncTxn txn, String table, String row, Aggregate after,
      {bool materialize = false}) async {
    final meta = await txn.getMeta(table, row);
    if (meta == null || meta.head == null) throw StateError('no head for $table/$row');
    return recordLocal(txn,
        table: table,
        row: row,
        kind: OpKind.update,
        patch: after.toPatch(),
        base: OpId.parse(meta.head!),
        materialize: materialize);
  }

  Future<SyncOp> _localOp(SyncTxn txn, String table, String row, OpKind kind, Map<String, Object?> patch,
      {OpId? base, bool materialize = true}) async {
    final counter = int.parse(await txn.getState(StateKeys.counter) ?? '0') + 1;
    final op = SyncOp(
      id: OpId(replica!, counter),
      hlc: clock.now(),
      table: table,
      row: row,
      kind: kind,
      patch: patch,
      base: base,
      epoch: keyring.isEmpty ? 0 : keyring.current.epoch,
    )..validate();
    await txn.setState(StateKeys.counter, '$counter');
    await txn.setState(StateKeys.hlc, clock.last.toString());
    await txn.putOp(op);
    final ctx = _ApplyCtx(this, txn, await _roster(txn), author: deviceId, materialize: materialize);
    await ctx.apply(op);
    await ctx.save();
    return op;
  }

  // ============================================================ sealing

  /// Packs unbatched own ops into sealed batches (contract 4.4).
  Future<int> seal() => _mutex.run(() => store.transaction(_sealTxn));

  Future<int> _sealTxn(SyncTxn txn) async {
    if (!isMember) return 0;
    var made = 0;
    while (true) {
      final ops = await txn.unbatchedOps(limit: maxOpsPerBatch);
      if (ops.isEmpty) return made;
      final chosen = <SyncOp>[];
      var bytes = 0;
      for (final op in ops) {
        final n = op.encode().length;
        if (chosen.isNotEmpty && bytes + n > maxBatchPlainBytes) break;
        chosen.add(op);
        bytes += n;
      }
      final seq = int.parse(await txn.getState(StateKeys.seq) ?? '0') + 1;
      final plain = {
        'd': deviceId,
        'o': [for (final o in chosen) o.toMap()],
        'r': replica,
        's': seq,
      };
      final env = await SealedEnvelope.seal(
        type: EnvelopeType.batch,
        group: group!,
        key: keyring.current,
        replica: replica!,
        seq: seq,
        author: identity,
        plain: plain,
      );
      await txn.putBatch(StoredBatch(
        replica: replica!,
        seq: seq,
        device: deviceId,
        hash: env.hash,
        envelope: env.encode(),
        status: BatchStatus.own,
      ));
      await txn.markBatched([for (final o in chosen) o.id], seq);
      await txn.setState(StateKeys.seq, '$seq');
      final v = await _vector(txn);
      await _setVector(txn, v..[replica!] = seq);
      made++;
    }
  }

  // ========================================================== receiving

  /// Verifies and applies received envelopes in ONE store transaction
  /// (contract 9.5). [after] runs inside the same transaction (cursor
  /// bookkeeping), so a crash never advances a cursor past unapplied data.
  Future<ReceiveReport> receive(List<Uint8List> envelopes, {Future<void> Function(SyncTxn txn)? after}) =>
      _mutex.run(() => store.transaction((txn) async {
            final report = ReceiveReport();
            if (!isMember) throw const SyncException('not_member');
            if ((await txn.getState(StateKeys.needsSnapshot)) == '1') {
              throw const SyncException(SyncErrorCodes.needsSnapshot);
            }
            for (final raw in envelopes) {
              await _ingest(txn, raw, report, fromPending: false);
            }
            await _drainPending(txn, report);
            await _postActions(txn);
            if (after != null) await after(txn);
            return report;
          }));

  Future<void> _drainPending(SyncTxn txn, ReceiveReport report) async {
    while (true) {
      final pending = await txn.batchesByStatus({
        BatchStatus.pendingGap,
        BatchStatus.pendingDevice,
        BatchStatus.pendingKey,
        BatchStatus.quarantined,
      });
      pending.sort((a, b) => a.replica != b.replica ? a.replica.compareTo(b.replica) : a.seq.compareTo(b.seq));
      var progress = false;
      for (final b in pending) {
        final before = report.applied;
        await _ingest(txn, b.envelope, report, fromPending: true);
        if (report.applied > before) progress = true;
      }
      if (!progress) {
        report.pending = pending.length;
        return;
      }
    }
  }

  Future<void> _ingest(SyncTxn txn, Uint8List raw, ReceiveReport report, {required bool fromPending}) async {
    final SealedEnvelope env;
    try {
      env = SealedEnvelope.decode(raw);
    } on SyncException catch (e) {
      report.rejected++;
      report.problems.add(e.code);
      await txn.log('warn', e.code, 'undecodable envelope');
      return;
    }
    if (env.type != EnvelopeType.batch || env.group != group) {
      report.rejected++;
      report.problems.add(SyncErrorCodes.groupMismatch);
      await txn.log('warn', SyncErrorCodes.groupMismatch, env.group);
      return;
    }
    final hash = env.hash;
    var existing = await txn.getBatch(env.replica, env.seq);
    if (existing != null && existing.hash != hash && existing.status == BatchStatus.pendingDevice) {
      // The held copy was never verified (author unknown when it came): a
      // forged copy must not block the genuine one.
      await txn.deleteBatch(env.replica, env.seq);
      existing = null;
    }
    if (existing != null && existing.hash != hash) {
      // Only a second copy that carries a valid signature is equivocation
      // (a device signed two batches for one position); anything else is
      // a tampered copy.
      final author0 = (await _roster(txn))[env.device];
      if (author0 == null || !await env.verifySignature(author0.signPublic)) {
        report.rejected++;
        report.problems.add(SyncErrorCodes.badSignature);
        await txn.log('warn', SyncErrorCodes.badSignature, '${env.replica}:${env.seq} copy');
        return;
      }
      report.rejected++;
      report.problems.add(SyncErrorCodes.equivocation);
      await txn.log('error', SyncErrorCodes.equivocation,
          '${env.replica}:${env.seq} existing=${existing.status.name} dev=${env.device.substring(0, 4)} ep=${env.epoch}');
      return;
    }
    if (existing != null &&
        !fromPending &&
        (existing.status == BatchStatus.applied || existing.status == BatchStatus.own)) {
      report.duplicates++;
      return;
    }
    if (existing != null && (existing.status == BatchStatus.applied || existing.status == BatchStatus.own)) {
      return;
    }
    Future<void> hold(BatchStatus s) async {
      await txn.putBatch(
          StoredBatch(replica: env.replica, seq: env.seq, device: env.device, hash: hash, envelope: raw, status: s));
      if (s == BatchStatus.quarantined) report.quarantined++;
    }

    final vector = await _vector(txn);
    final applied = vector[env.replica] ?? 0;
    if (env.seq <= applied) {
      // Already applied (this copy may be a replay or a forgery): a stale
      // hold for the same position is dropped.
      if (existing != null && existing.status != BatchStatus.applied && existing.status != BatchStatus.own) {
        await txn.deleteBatch(env.replica, env.seq);
      }
      report.duplicates++;
      return;
    }
    final roster = await _roster(txn);
    final author = roster[env.device];
    if (author == null) {
      // A replica already bound to a known device cannot come from an
      // unknown one: forged header.
      if (roster.deviceOfReplica(env.replica) != null) {
        report.rejected++;
        report.problems.add(SyncErrorCodes.badSignature);
        return;
      }
      // Unverifiable until the author is admitted: bounded, so a hostile
      // relay cannot make us store junk without limit.
      if ((await txn.batchesByStatus({BatchStatus.pendingDevice})).length >= maxPendingUnverified) {
        report.rejected++;
        report.problems.add('pending_full');
        return;
      }
      return hold(BatchStatus.pendingDevice);
    }
    if (!await env.verifySignature(author.signPublic)) {
      if (existing != null) await txn.deleteBatch(env.replica, env.seq);
      report.rejected++;
      report.problems.add(SyncErrorCodes.badSignature);
      await txn.log('error', SyncErrorCodes.badSignature, '${env.replica}:${env.seq}');
      return;
    }
    final boundTo = roster.deviceOfReplica(env.replica);
    if (boundTo != null && boundTo != env.device) {
      report.rejected++;
      report.problems.add('replica_not_owned');
      await txn.log('error', 'replica_not_owned', env.replica);
      return;
    }
    if (env.seq > applied + 1) return hold(BatchStatus.pendingGap);
    final cut = author.effectiveCutoff(env.replica);
    if (cut != null && env.seq > cut) return hold(BatchStatus.quarantined);
    final key = keyring.find(env.epoch, env.keyId);
    if (key == null) return hold(BatchStatus.pendingKey);

    final Map<String, Object?> plain;
    final List<SyncOp> ops;
    try {
      plain = asMap(await env.open(key));
      if (plain['r'] != env.replica || plain['s'] != env.seq || plain['d'] != env.device || plain.length != 4) {
        throw const SyncException(SyncErrorCodes.badEnvelope, 'plaintext header');
      }
      ops = [for (final o in field<List<Object?>>(plain, 'o')) SyncOp.fromMap(asMap(o))];
      if (ops.isEmpty || ops.length > maxOpsPerBatch) {
        throw const SyncException(SyncErrorCodes.badEnvelope, 'op count');
      }
      final counters = await _lastCounters(txn);
      var last = counters[env.replica] ?? 0;
      for (final op in ops) {
        if (op.id.replica != env.replica || op.id.counter <= last) {
          throw const SyncException(SyncErrorCodes.badEnvelope, 'op id order');
        }
        if (op.schema != syncSchemaVersion) {
          throw const SyncException(SyncErrorCodes.schemaMismatch);
        }
        last = op.id.counter;
      }
      if (boundTo == null &&
          !ops.any((o) =>
              o.table == '_roster' &&
              o.row == env.device &&
              o.kind == OpKind.update &&
              o.fields['replica'] == env.replica)) {
        throw const SyncException(SyncErrorCodes.badEnvelope, 'unbound replica');
      }
      counters[env.replica] = last;
      await txn.setState(StateKeys.lastCounters, Canonical.encodeString(counters));
    } on SyncException catch (e) {
      if (existing != null) await txn.deleteBatch(env.replica, env.seq);
      report.rejected++;
      report.problems.add(e.code);
      await txn.log('error', e.code, '${env.replica}:${env.seq} ${e.message}');
      return;
    }

    final ctx = _ApplyCtx(this, txn, roster, author: env.device, materialize: true, batchSeq: env.seq);
    for (final op in ops) {
      if (clock.observe(op.hlc) == HlcObservation.ignoredTooFarAhead) {
        await txn.log('warn', 'hlc_far_ahead', op.id.toString());
      }
      await ctx.apply(op);
    }
    await ctx.save();
    await txn.setState(StateKeys.hlc, clock.last.toString());
    await txn.putBatch(StoredBatch(
        replica: env.replica,
        seq: env.seq,
        device: env.device,
        hash: hash,
        envelope: raw,
        status: BatchStatus.applied));
    await _setVector(txn, vector..[env.replica] = env.seq);
    report.applied++;
  }

  Future<Map<String, int>> _lastCounters(SyncTxn txn) async {
    final s = await txn.getState(StateKeys.lastCounters);
    if (s == null) return {};
    return {for (final e in asMap(Canonical.decodeString(s)).entries) e.key: e.value as int};
  }

  /// Follow-up ops after applying: cutoff extensions, key wraps and series
  /// rebinding (contract 6.7 and 5.3).
  Future<void> _postActions(SyncTxn txn) async {
    if ((await txn.getState(StateKeys.revoked)) == '1') return;
    var roster = await _roster(txn);
    final me = roster[deviceId];
    if (me == null) return;
    final vector = await _vector(txn);
    for (final d in roster.devices.values.where((d) => d.isRevoked).toList()) {
      final ext = <String, int>{};
      for (final r in d.replicas.keys) {
        final have = vector[r] ?? 0;
        final cut = d.effectiveCutoff(r) ?? 0;
        if (have > cut) ext[r] = have;
      }
      if (ext.isNotEmpty) {
        await _localOp(txn, '_roster', d.id, OpKind.update, {
          'f': {'cutoff_ext': ext},
        });
      }
    }
    roster = await _roster(txn);
    if (me.isAdmin && !keyring.isEmpty) {
      final tag0 = '${keyring.current.epoch}/${keyring.current.keyId}';
      if (roster.devices.values.any((d) => d.isRevoked && d.wraps.contains(tag0))) {
        // A removed device knows the sending key (it left by itself, or a
        // concurrent rotation reused a key it holds): rotate.
        await _rotateTxn(txn, roster);
        roster = await _roster(txn);
      }
      final cur = keyring.current;
      final tag = '${cur.epoch}/${cur.keyId}';
      for (final d in roster.active.toList()) {
        if (d.id == deviceId || d.wraps.contains(tag)) continue;
        final box = await SealedBox.seal(d.kxPublic, Canonical.encode(cur.toMap()), context: 'wrap:${group!}:${d.id}');
        await _localOp(txn, '_roster', d.id, OpKind.update, {
          'f': {
            'wrap': {tag: box},
          },
        });
      }
    }
    roster = await _roster(txn);
    if (roster.seriesCollisions().contains(replica)) {
      final used = roster.usedSeries;
      final next = seriesCandidates(replica!).firstWhere((s) => !used.contains(s));
      await _localOp(txn, '_roster', deviceId, OpKind.update, {
        'f': {'replica': replica, 'series': next},
      });
    }
  }

  // ============================================================ serving

  /// Batches a peer lacks, by its vector (LAN and relay push).
  Future<List<Uint8List>> batchesFor(Map<String, int> have, {int limit = 200}) =>
      store.transaction((txn) async => [for (final b in await txn.batchesAfter(have, limit: limit)) b.envelope]);

  Future<Map<String, String>> digest() => store.transaction((txn) => txn.digest());

  Future<List<SyncConflict>> conflicts() => store.transaction((txn) => txn.conflicts());

  Future<String?> peerState(String peerId) => store.transaction((txn) => txn.getState(StateKeys.peer(peerId)));

  // =========================================================== roster ops

  /// Admits a paired device (inviter side, after the owner approved).
  Future<void> admitDevice({
    required Uint8List signPublic,
    required Uint8List kxPublic,
    required String name,
    required String platform,
    String role = 'member',
  }) =>
      _mutex.run(() => store.transaction((txn) async {
            final id = DeviceIdentity.deviceIdFor(signPublic);
            final roster = await _roster(txn);
            if (roster[id] != null) return;
            final active = roster.active.toList();
            final samePlatform = active.where((d) => d.platform == platform).length;
            if (active.length >= config.caps.maxDevices ||
                samePlatform >= (config.caps.perPlatform[platform] ?? config.caps.maxDevices)) {
              throw const SyncException(SyncErrorCodes.deviceCap);
            }
            final wraps = <String, Object?>{};
            for (final k in keyring.all) {
              wraps['${k.epoch}/${k.keyId}'] =
                  await SealedBox.seal(kxPublic, Canonical.encode(k.toMap()), context: 'wrap:${group!}:$id');
            }
            await _localOp(txn, '_roster', id, OpKind.insert, {
              'f': {
                'kx_pub': kxPublic,
                'name': name,
                'platform': platform,
                'role': role,
                'sign_pub': signPublic,
                'wraps': wraps,
              },
            });
          }));

  /// Unlinks a device: revocation plus key rotation (contract 6.7).
  Future<void> revokeDevice(String target) => _mutex.run(() => store.transaction((txn) async {
        final roster = await _roster(txn);
        final me = roster[deviceId];
        final t = roster[target];
        if (me == null || t == null) throw const SyncException(SyncErrorCodes.unknownDevice);
        if (!me.isAdmin && target != deviceId) throw const SyncException('not_admin');
        if (t.isRevoked) return;
        final vector = await _vector(txn);
        final cutoff = {for (final r in t.replicas.keys) r: vector[r] ?? 0};
        final maxEpoch = keyring.all.map((k) => k.epoch).fold<int>(0, (a, b) => a > b ? a : b);
        final fresh = GroupKey.generate(maxEpoch + 1);
        final wraps = <String, Object?>{};
        for (final d in roster.active) {
          if (d.id == target || d.id == deviceId) continue;
          wraps[d.id] = {
            'b': await SealedBox.seal(d.kxPublic, Canonical.encode(fresh.toMap()), context: 'wrap:${group!}:${d.id}'),
            'k': '${fresh.epoch}/${fresh.keyId}',
          };
        }
        await _localOp(txn, '_roster', target, OpKind.delete, {
          'f': {'cutoff': cutoff, 'wraps': wraps},
        });
        // The batch carrying the wraps goes out under the old key: the
        // remaining devices cannot open the new one yet.
        await _sealTxn(txn);
        if (target != deviceId) {
          keyring.add(fresh);
          await _saveKeyring();
          final r2 = await _roster(txn);
          r2[deviceId]!.wraps.add('${fresh.epoch}/${fresh.keyId}');
          await txn.setState(StateKeys.roster, r2.encode());
        }
      }));

  Future<void> _rotateTxn(SyncTxn txn, Roster roster) async {
    final maxEpoch = keyring.all.map((k) => k.epoch).fold<int>(0, (a, b) => a > b ? a : b);
    final fresh = GroupKey.generate(maxEpoch + 1);
    final wraps = <String, Object?>{};
    for (final d in roster.active) {
      if (d.id == deviceId) continue;
      wraps[d.id] = {
        'b': await SealedBox.seal(d.kxPublic, Canonical.encode(fresh.toMap()), context: 'wrap:${group!}:${d.id}'),
        'k': '${fresh.epoch}/${fresh.keyId}',
      };
    }
    await _localOp(txn, '_roster', deviceId, OpKind.update, {
      'f': {'rekey': wraps},
    });
    await _sealTxn(txn);
    keyring.add(fresh);
    await _saveKeyring();
    final r2 = await _roster(txn);
    r2[deviceId]!.wraps.add('${fresh.epoch}/${fresh.keyId}');
    await txn.setState(StateKeys.roster, r2.encode());
  }

  /// Admin: every group key this device holds, sealed to [target]'s X25519
  /// key and signed (contract 6.7.1). Posted to the relay's key slot of
  /// [target] after a rotation, so a device that was away longer than the
  /// relay keeps batches can still open the newest snapshot.
  Future<Uint8List> keyDeliveryFor(String target) => store.transaction((txn) async {
        final roster = await _roster(txn);
        final me = roster[deviceId];
        final t = roster[target];
        if (me == null || !me.isAdmin || me.isRevoked) throw const SyncException('not_admin');
        if (t == null || t.isRevoked) throw const SyncException(SyncErrorCodes.unknownDevice);
        final box = await SealedBox.seal(
            t.kxPublic, Canonical.encode({'g': group, 'j': target, 'keys': keyring.toList()}),
            context: 'key-delivery:$group:$target');
        final sig = await identity.sign(concatBytes([
          utf8Bytes(Labels.keyDelivery),
          Canonical.encode({'b': box, 'i': deviceId, 'j': target}),
        ]));
        return Canonical.encode({'b': box, 'i': deviceId, 'x': sig});
      });

  /// Adds the keys of a delivery made by an admin this device knows (active
  /// in its own roster, signature checked). Returns how many keys were new.
  Future<int> acceptKeyDelivery(Uint8List delivery) => _mutex.run(() => store.transaction((txn) async {
        final Map<String, Object?> m;
        try {
          m = asMap(Canonical.decode(delivery));
        } on FormatException {
          throw const SyncException(SyncErrorCodes.badEnvelope, 'key delivery');
        }
        final from = field<String>(m, 'i');
        final admin = (await _roster(txn))[from];
        if (admin == null || !admin.isAdmin || admin.isRevoked) throw const SyncException('not_admin', 'key delivery');
        final box = asMap(m['b']);
        final signed = concatBytes([
          utf8Bytes(Labels.keyDelivery),
          Canonical.encode({'b': box, 'i': from, 'j': deviceId}),
        ]);
        if (!await Prims.verify(signed, field<Uint8List>(m, 'x'), admin.signPublic)) {
          throw const SyncException(SyncErrorCodes.badSignature, 'key delivery');
        }
        final plain =
            asMap(Canonical.decode(await SealedBox.open(identity, box, context: 'key-delivery:$group:$deviceId')));
        if (plain['g'] != group || plain['j'] != deviceId) throw const SyncException(SyncErrorCodes.groupMismatch);
        var added = 0;
        for (final k in field<List<Object?>>(plain, 'keys')) {
          final key = GroupKey.fromMap(asMap(k));
          if (keyring.find(key.epoch, key.keyId) != null) continue;
          keyring.add(key);
          added++;
        }
        if (added > 0) await _saveKeyring();
        await txn.log('info', 'key_delivery', '$added');
        return added;
      }));

  Future<void> renameDevice(String name) =>
      _mutex.run(() => store.transaction((txn) => _localOp(txn, '_roster', deviceId, OpKind.update, {
            'f': {'name': name},
          })));

  // =========================================================== snapshots

  /// Sealed full state for joins and resyncs (contract 8.4 and 10).
  Future<Uint8List> makeSnapshot() => _mutex.run(() => store.transaction((txn) async {
        await _sealTxn(txn);
        final seq = int.parse(await txn.getState(StateKeys.snapSeq) ?? '0') + 1;
        await txn.setState(StateKeys.snapSeq, '$seq');
        final ops = await txn.allOps();
        final keepOps = [
          for (final o in ops)
            if (o.table != '_roster') o.toMap(),
        ];
        final plain = {
          'conflicts': [for (final c in await txn.conflicts()) c.toMap()],
          'meta': [
            for (final (t, w, m) in await txn.allMeta()) {'m': m.toMap(), 't': t, 'w': w},
          ],
          'ops': keepOps,
          'roster': (await _roster(txn)).toMap(),
          'vector': await _vector(txn),
          'counters': await _lastCounters(txn),
        };
        final env = await SealedEnvelope.seal(
          type: EnvelopeType.snapshot,
          group: group!,
          key: keyring.current,
          replica: replica!,
          seq: seq,
          author: identity,
          plain: plain,
        );
        return env.encode();
      }));

  /// Replaces local synced state with [snapshot] (contract 10.3). The app
  /// makes its safety backup before calling this. Own batches not covered
  /// by the snapshot are re-applied on top.
  Future<void> importSnapshot(Uint8List snapshot) => _mutex.run(() async {
        final env = SealedEnvelope.decode(snapshot);
        if (env.type != EnvelopeType.snapshot || env.group != group) {
          throw const SyncException(SyncErrorCodes.groupMismatch);
        }
        await store.transaction((txn) async {
          if ((await txn.getState(StateKeys.needsSnapshot)) != '1') {
            // Unsent own ops must survive the wipe below.
            await _sealTxn(txn);
          }
          final roster = await _roster(txn);
          Uint8List? signPub = roster[env.device]?.signPublic;
          if (signPub == null || roster[env.device]!.isRevoked) {
            final boot = await txn.getState(StateKeys.bootstrap);
            if (boot != null) {
              final b = asMap(Canonical.decodeString(boot));
              signPub = b[env.device] as Uint8List?;
            }
          }
          if (signPub == null || !await env.verifySignature(signPub)) {
            throw const SyncException(SyncErrorCodes.badSignature, 'snapshot author');
          }
          final key = keyring.find(env.epoch, env.keyId);
          if (key == null) throw const SyncException(SyncErrorCodes.noGroupKey);
          final plain = asMap(await env.open(key));
          final snapVector = {
            for (final e in asMap(plain['vector']).entries) e.key: e.value as int,
          };
          final snapRoster = Roster.fromMap(asMap(plain['roster']));
          final localVector = await _vector(txn);
          final fresh = (await txn.getState(StateKeys.needsSnapshot)) == '1';
          if (!fresh && snapVector.entries.every((e) => e.value <= (localVector[e.key] ?? 0))) {
            // Nothing newer than what we hold: never roll back to it.
            await txn.log('info', 'snapshot_not_newer');
            return;
          }
          // Every batch we hold beyond the snapshot (ours and forwarded
          // ones) is re-applied on top, so an import never loses state this
          // device already had.
          final keep = (await txn.batchesByStatus({BatchStatus.own, BatchStatus.applied}))
              .where((b) => b.seq > (snapVector[b.replica] ?? 0))
              .toList()
            ..sort((a, b) => a.replica != b.replica ? a.replica.compareTo(b.replica) : a.seq.compareTo(b.seq));

          await txn.wipeSyncedData();
          for (final c in field<List<Object?>>(plain, 'conflicts')) {
            await txn.recordConflict(SyncConflict.fromMap(asMap(c)));
          }
          final metas = <(String, String, RowMeta)>[
            for (final m in field<List<Object?>>(plain, 'meta'))
              (
                field<String>(asMap(m), 't'),
                field<String>(asMap(m), 'w'),
                RowMeta.fromMap(asMap(asMap(m)['m'])),
              ),
          ];
          final opsById = <String, SyncOp>{};
          for (final o in field<List<Object?>>(plain, 'ops')) {
            final op = SyncOp.fromMap(asMap(o));
            opsById[op.id.toString()] = op;
            await txn.putOp(op, batchSeq: 0);
          }
          for (final (t, w, m) in metas) {
            final spec = schema[t];
            if (spec == null) continue;
            await txn.putMeta(t, w, m);
            for (final e in m.ub.entries) {
              await txn.setUniqueBase(t, e.key, w, e.value[0] as String?, e.value[1] as String?);
            }
          }
          // Materialize parents before dependants: master, ledger, append.
          int rank(SyncClass c) => switch (c) {
                SyncClass.settings || SyncClass.master => 0,
                SyncClass.ledger => 1,
                SyncClass.append => 2,
              };
          metas.sort((a, b) {
            final sa = schema[a.$1], sb = schema[b.$1];
            if (sa == null || sb == null) return 0;
            final r = rank(sa.cls).compareTo(rank(sb.cls));
            if (r != 0) return r;
            return schema.tables.indexOf(sa).compareTo(schema.tables.indexOf(sb));
          });
          for (final (t, w, m) in metas) {
            final spec = schema[t];
            if (spec == null || !m.live) continue;
            switch (spec.cls) {
              case SyncClass.master:
              case SyncClass.settings:
                await txn.materializeRow(spec, w, Map.of(m.fv));
              case SyncClass.ledger:
                final head = m.head == null ? null : opsById[m.head!];
                if (head != null) {
                  await txn.materializeAggregate(spec, w, null, _aggregateOf(head));
                }
              case SyncClass.append:
                final ins = opsById.values.where((o) => o.table == t && o.row == w && o.kind == OpKind.insert);
                if (ins.isEmpty) continue;
                final fact = _aggregateOf(ins.first);
                await txn.materializeAppend(spec, w, fact);
                for (final eff in spec.effects) {
                  final target = fact.fields[eff.refColumn];
                  final amount = fact.fields[eff.sourceColumn];
                  if (target is String && amount is num) {
                    await txn.applyEffect(eff, target, amount);
                  }
                }
            }
            for (final u in spec.uniques) {
              final b = m.ub[u.column];
              if (b == null || b[1] == null) continue;
              final ctx = _ApplyCtx(this, txn, snapRoster, author: env.device, materialize: true);
              await ctx.resolveUnique(spec, u, b[0] as String, b[1] as String);
            }
          }
          final merged = _mergeRosters(roster, snapRoster);
          await txn.setState(StateKeys.roster, merged.encode());
          final v = Map<String, int>.of(snapVector);
          v[replica!] = snapVector[replica!] ?? 0;
          await _setVector(txn, v);
          await txn.setState(StateKeys.lastCounters, Canonical.encodeString(asMap(plain['counters'])));
          await txn.setState(StateKeys.needsSnapshot, null);
          await txn.setState(StateKeys.bootstrap, null);
          final rep = ReceiveReport();
          for (final b in keep) {
            await txn.deleteBatch(b.replica, b.seq);
          }
          for (final b in keep) {
            if (b.status == BatchStatus.own) {
              await _reapplyOwn(txn, b, rep);
            } else {
              await _ingest(txn, b.envelope, rep, fromPending: false);
            }
          }
          if ((await _roster(txn)).deviceOfReplica(replica!) == null) {
            await _bindReplica(txn);
          }
          await _drainPending(txn, rep);
          await _postActions(txn);
        });
      });

  Future<void> _reapplyOwn(SyncTxn txn, StoredBatch b, ReceiveReport rep) async {
    final env = SealedEnvelope.decode(b.envelope);
    final key = keyring.find(env.epoch, env.keyId)!;
    final plain = asMap(await env.open(key));
    final roster = await _roster(txn);
    final ctx = _ApplyCtx(this, txn, roster, author: deviceId, materialize: true, batchSeq: b.seq);
    for (final o in field<List<Object?>>(plain, 'o')) {
      final op = SyncOp.fromMap(asMap(o));
      await txn.putOp(op, batchSeq: b.seq);
      await ctx.apply(op);
    }
    await ctx.save();
    await txn.putBatch(b);
    final v = await _vector(txn);
    await _setVector(txn, v..[b.replica] = b.seq);
    rep.applied++;
  }

  Roster _mergeRosters(Roster a, Roster b) {
    final out = Roster.fromMap(asMap(Canonical.decodeString(b.encode())));
    for (final d in a.devices.values) {
      final o = out.devices[d.id];
      if (o == null) {
        out.devices[d.id] = RosterDevice.fromMap(d.toMap());
        continue;
      }
      for (final r in d.replicas.values) {
        final x = o.replicas[r.replica];
        if (x == null || x.hlc.compareTo(r.hlc) < 0) o.replicas[r.replica] = r;
      }
      if (d.nameHlc.compareTo(o.nameHlc) > 0) {
        o
          ..name = d.name
          ..nameHlc = d.nameHlc;
      }
      if (d.revokedHlc != null && (o.revokedHlc == null || d.revokedHlc!.compareTo(o.revokedHlc!) < 0)) {
        o
          ..revokedHlc = d.revokedHlc
          ..revokedBy = d.revokedBy;
      }
      d.cutoff.forEach((k, v) => o.cutoff[k] = (o.cutoff[k] ?? 0) > v ? o.cutoff[k]! : v);
      d.ext.forEach((k, v) => o.ext[k] = (o.ext[k] ?? 0) > v ? o.ext[k]! : v);
      o.wraps.addAll(d.wraps);
    }
    return out;
  }

  /// Peer bookkeeping (relay cursor, last vector), written inside the
  /// receive transaction.
  Future<void> setPeerState(SyncTxn txn, String peerId, Map<String, Object?> state) =>
      txn.setState(StateKeys.peer(peerId), Canonical.encodeString(state));

  Future<T> locked<T>(Future<T> Function() f) => _mutex.run(f);
}

Aggregate _aggregateOf(SyncOp op) => Aggregate(Map.of(op.fields), op.children);

/// Applies one op under the class policies (contract section 5).
class _ApplyCtx {
  final SyncEngine e;
  final SyncTxn txn;
  final Roster roster;
  final String author;
  final bool materialize;
  final int? batchSeq;
  bool rosterDirty = false;

  _ApplyCtx(this.e, this.txn, this.roster, {required this.author, required this.materialize, this.batchSeq});

  Future<void> save() async {
    if (rosterDirty) await txn.setState(StateKeys.roster, roster.encode());
  }

  Future<void> conflict(String kind, SyncOp op, Map<String, Object?> detail, [String extra = '']) =>
      txn.recordConflict(SyncConflict(conflictId(kind, op.id, extra), op.table, op.row, kind, {
        'author': author,
        'hlc': op.hlc.toString(),
        ...detail,
      }));

  Future<void> apply(SyncOp op) async {
    if (op.table == '_roster') return _roster(op);
    final spec = e.schema[op.table];
    if (spec == null) {
      return conflict(ConflictKinds.unknownTable, op, {});
    }
    if (spec.primaryOnly && roster[author]?.isAdmin != true) {
      return conflict(ConflictKinds.primaryOnly, op, {});
    }
    if (batchSeq != null && (spec.cls == SyncClass.ledger || spec.cls == SyncClass.append)) {
      await txn.putOp(op, batchSeq: batchSeq);
    }
    switch (spec.cls) {
      case SyncClass.master:
      case SyncClass.settings:
        return _master(spec, op);
      case SyncClass.ledger:
        return _ledger(spec, op);
      case SyncClass.append:
        return _append(spec, op);
    }
  }

  // --------------------------------------------------------------- master
  Future<void> _master(TableSpec spec, SyncOp op) async {
    final meta = await txn.getMeta(spec.table, op.row) ?? RowMeta();
    final h = op.hlc.toString();
    final wasLive = meta.live;
    switch (op.kind) {
      case OpKind.delete:
        if (meta.del == null || h.compareTo(meta.del!) < 0) meta.del = h;
      case OpKind.delta:
        final deltas = <String, num>{};
        for (final f in op.fields.entries) {
          if (!spec.counters.contains(f.key)) {
            await conflict(ConflictKinds.illegalField, op, {'column': f.key});
            continue;
          }
          deltas[f.key] = f.value as num;
        }
        if (deltas.isNotEmpty && materialize && meta.live) await txn.applyDelta(spec, op.row, deltas);
        return;
      case OpKind.insert:
      case OpKind.update:
        if (op.children.isNotEmpty) {
          return conflict(ConflictKinds.illegalOp, op, {'why': 'children on master'});
        }
        if (spec.cls == SyncClass.settings) {
          final key = op.fields['key'] ?? meta.fv['key'];
          if (key is! String || !e.schema.isSettingAllowed(key) || SyncIds.natural(spec.table, key) != op.row) {
            return conflict(ConflictKinds.notWhitelisted, op, {'key': key});
          }
        }
        // Column clocks keep running after a delete (nothing is
        // materialized), so what an update after the delete looks like is
        // a function of the ops held, not of their arrival order.
        for (final f in op.fields.entries) {
          if (spec.derived.contains(f.key) || spec.local.contains(f.key) || spec.counters.contains(f.key)) {
            await conflict(ConflictKinds.illegalField, op, {'column': f.key}, f.key);
            continue;
          }
          final cur = meta.fc[f.key];
          if (cur == null || h.compareTo(cur) > 0) {
            meta.fc[f.key] = h;
            meta.fv[f.key] = f.value;
          }
        }
        if (op.kind == OpKind.insert && (meta.ins == null || h.compareTo(meta.ins!) < 0)) {
          meta.ins = h;
        }
    }
    await txn.putMeta(spec.table, op.row, meta);
    if (meta.del != null) {
      if (wasLive) {
        if (materialize) await txn.materializeRow(spec, op.row, null);
        await _uniques(spec, op.row, meta, null);
      }
      // Deletes are terminal: every column changed after the delete is
      // reported once per (row, column), with its latest value.
      for (final f in meta.fc.entries) {
        if (f.value.compareTo(meta.del!) <= 0) continue;
        await txn.recordConflict(SyncConflict(
            '${ConflictKinds.updateAfterDelete}/${spec.table}/${op.row}/${f.key}',
            spec.table,
            op.row,
            ConflictKinds.updateAfterDelete,
            {'column': f.key, 'hlc': f.value, 'value': meta.fv[f.key], 'deleted': meta.del}));
      }
      return;
    }
    if (meta.ins != null) {
      if (materialize) await txn.materializeRow(spec, op.row, Map.of(meta.fv));
      await _uniques(spec, op.row, meta, meta.fv);
    }
  }

  // --------------------------------------------------------------- ledger
  Future<void> _ledger(TableSpec spec, SyncOp op) async {
    final meta = await txn.getMeta(spec.table, op.row) ?? RowMeta();
    final h = op.hlc.toString();
    final beforeHead = meta.live ? meta.head : null;
    switch (op.kind) {
      case OpKind.delta:
        return conflict(ConflictKinds.illegalOp, op, {'why': 'delta on ledger'});
      case OpKind.delete:
        if (meta.del == null || h.compareTo(meta.del!) < 0) meta.del = h;
      case OpKind.insert:
        if (!_ledgerFieldsOk(spec, op)) {
          return conflict(ConflictKinds.illegalField, op, {});
        }
        meta.revs[op.id.toString()] = [h, null];
        if (meta.ins == null || h.compareTo(meta.ins!) < 0) meta.ins = h;
      case OpKind.update:
        if (!_ledgerFieldsOk(spec, op)) {
          return conflict(ConflictKinds.illegalField, op, {});
        }
        meta.revs[op.id.toString()] = [h, op.base!.toString()];
    }
    // Winner chain: from the root, always follow the child with the
    // greatest HLC. A function of the revision set only.
    String? node;
    while (true) {
      String? best;
      String? bestHlc;
      for (final r in meta.revs.entries) {
        if (r.value[1] != node) continue;
        final rh = r.value[0] as String;
        if (bestHlc == null || rh.compareTo(bestHlc) > 0) {
          best = r.key;
          bestHlc = rh;
        }
      }
      if (best == null) break;
      node = best;
    }
    meta.head = node;
    final chain = <String>{};
    for (var n = node; n != null; n = meta.revs[n]![1] as String?) {
      chain.add(n);
    }
    // Conflict copies: every revision not on the winning chain, and every
    // revision made after a delete. Only revisions whose whole ancestry is
    // known can lose (an orphan is merely waiting for its base). Records
    // are upserted by revision id, so the final set depends only on the
    // ops held, never on arrival order.
    bool rooted(String id) {
      var n = id;
      for (var guard = 0; guard <= meta.revs.length; guard++) {
        final b = meta.revs[n]?[1] as String?;
        if (b == null) return meta.revs.containsKey(n);
        if (!meta.revs.containsKey(b)) return false;
        n = b;
      }
      return false;
    }

    for (final r in meta.revs.entries) {
      final rh = r.value[0] as String;
      String? kind;
      if (meta.del != null && rh.compareTo(meta.del!) > 0) {
        kind = ConflictKinds.editAfterDelete;
      } else if (!chain.contains(r.key) && meta.ins != null && rooted(r.key)) {
        kind = ConflictKinds.concurrentEdit;
      }
      if (kind == null) continue;
      final tag = '$kind=${r.key}';
      if (meta.conf.contains(tag)) continue;
      final loser = await txn.getOp(OpId.parse(r.key));
      if (loser == null) continue;
      meta.conf
        ..removeWhere((t) => t.endsWith('=${r.key}'))
        ..add(tag);
      await txn.recordConflict(SyncConflict('revision/${r.key}', spec.table, op.row, kind, {
        'author_replica': loser.id.replica,
        'hlc': rh,
        'loser': loser.patch,
      }));
    }
    await txn.putMeta(spec.table, op.row, meta);
    final afterHead = meta.live ? meta.head : null;
    if (beforeHead != afterHead) {
      final before = beforeHead == null ? null : await txn.getOp(OpId.parse(beforeHead));
      final after = afterHead == null ? null : await txn.getOp(OpId.parse(afterHead));
      if (materialize) {
        await txn.materializeAggregate(
            spec, op.row, before == null ? null : _aggregateOf(before), after == null ? null : _aggregateOf(after));
      }
      await _uniques(spec, op.row, meta, after?.fields);
    }
  }

  bool _ledgerFieldsOk(TableSpec spec, SyncOp op) {
    for (final f in op.fields.keys) {
      if (spec.derived.contains(f) || spec.local.contains(f)) return false;
    }
    final allowed = {for (final c in spec.children) c.table};
    for (final c in op.children.keys) {
      if (!allowed.contains(c)) return false;
    }
    return true;
  }

  // --------------------------------------------------------------- append
  Future<void> _append(TableSpec spec, SyncOp op) async {
    if (op.kind != OpKind.insert) {
      return conflict(ConflictKinds.illegalOp, op, {'why': '${op.kind.name} on append'});
    }
    for (final f in op.fields.keys) {
      if (spec.derived.contains(f) || spec.local.contains(f)) {
        return conflict(ConflictKinds.illegalField, op, {'column': f});
      }
    }
    final meta = await txn.getMeta(spec.table, op.row) ?? RowMeta();
    if (meta.ins != null) {
      return conflict(ConflictKinds.duplicateFact, op, {});
    }
    meta.ins = op.hlc.toString();
    meta.head = op.id.toString();
    await txn.putMeta(spec.table, op.row, meta);
    if (!materialize) return;
    final fact = _aggregateOf(op);
    await txn.materializeAppend(spec, op.row, fact);
    for (final eff in spec.effects) {
      final target = fact.fields[eff.refColumn];
      final amount = fact.fields[eff.sourceColumn];
      if (target is String && amount is num) await txn.applyEffect(eff, target, amount);
    }
  }

  // --------------------------------------------------------------- unique
  Future<void> _uniques(TableSpec spec, String row, RowMeta meta, Map<String, Object?>? fields) async {
    for (final u in spec.uniques) {
      final old = meta.ub[u.column];
      String? scope;
      String? base;
      if (fields != null && meta.live) {
        final v = fields[u.column];
        if (v != null && '$v'.isNotEmpty) {
          base = '$v';
          scope = Canonical.encodeString([for (final s in u.scope) fields[s]]);
        }
      }
      final oldScope = old?[0] as String?;
      final oldBase = old?[1] as String?;
      if (oldScope == scope && oldBase == base) {
        if (base != null) await resolveUnique(spec, u, scope!, base);
        continue;
      }
      if (base == null) {
        meta.ub.remove(u.column);
      } else {
        meta.ub[u.column] = [scope, base];
      }
      await txn.putMeta(spec.table, row, meta);
      await txn.setUniqueBase(spec.table, u.column, row, scope, base);
      // The row left its old group: its old collision record no longer holds.
      await txn.deleteConflict('${ConflictKinds.uniqueCollision}/${spec.table}/$row/${u.column}');
      if (oldBase != null) await resolveUnique(spec, u, oldScope!, oldBase);
      if (base != null) await resolveUnique(spec, u, scope!, base);
    }
  }

  /// The row with the smallest (insert HLC, row id) keeps the value.
  Future<void> resolveUnique(TableSpec spec, UniqueSpec u, String scope, String base) async {
    final rows = await txn.uniqueRows(spec.table, u.column, scope, base);
    if (rows.isEmpty) return;
    final keyed = <(String, String)>[];
    for (final r in rows) {
      final m = await txn.getMeta(spec.table, r);
      if (m == null || !m.live) continue;
      keyed.add((m.ins!, r));
    }
    if (keyed.isEmpty) return;
    keyed.sort((a, b) => a.$1 != b.$1 ? a.$1.compareTo(b.$1) : a.$2.compareTo(b.$2));
    for (var i = 0; i < keyed.length; i++) {
      final r = keyed[i].$2;
      final Object? eff = i == 0
          ? base
          : switch (u.strategy) {
              UniqueStrategy.suffix => '$base~${r.substring(0, 6)}',
              UniqueStrategy.clear => null,
            };
      await txn.setUniqueValue(spec, r, u.column, eff);
      final cid = '${ConflictKinds.uniqueCollision}/${spec.table}/$r/${u.column}';
      if (i > 0) {
        await txn.recordConflict(SyncConflict(cid, spec.table, r, ConflictKinds.uniqueCollision, {
          'column': u.column,
          'value': base,
        }));
      } else {
        await txn.deleteConflict(cid);
      }
    }
  }

  // --------------------------------------------------------------- roster
  Future<void> _roster(SyncOp op) async {
    final f = op.fields;
    final authorDev = roster[author];
    Future<void> reject(String why) => conflict(ConflictKinds.rosterRejected, op, {'why': why});
    switch (op.kind) {
      case OpKind.insert:
        final sp = f['sign_pub'];
        final kp = f['kx_pub'];
        final name = f['name'];
        final platform = f['platform'];
        final role = f['role'];
        if (sp is! Uint8List ||
            kp is! Uint8List ||
            name is! String ||
            platform is! String ||
            (role != 'admin' && role != 'member') ||
            sp.length != 32 ||
            kp.length != 32 ||
            DeviceIdentity.deviceIdFor(sp) != op.row) {
          return reject('fields');
        }
        if (roster.isEmpty) {
          final nonce = f['nonce'];
          if (author != op.row ||
              role != 'admin' ||
              nonce is! Uint8List ||
              SyncEngine.groupIdFor(op.row, nonce) != e.group) {
            return reject('genesis');
          }
        } else if (roster[op.row] == null && (authorDev == null || !authorDev.isAdmin)) {
          return reject('not_admin');
        }
        final existing = roster[op.row];
        final dev = existing ??
            RosterDevice(
              id: op.row,
              signPublic: sp,
              kxPublic: kp,
              name: name,
              nameHlc: op.hlc.toString(),
              platform: platform,
              role: role as String,
              addedHlc: op.hlc.toString(),
              addedBy: author,
            );
        roster.devices[op.row] = dev;
        rosterDirty = true;
        final wraps = f['wraps'];
        if (wraps is Map<String, Object?>) {
          for (final w in wraps.entries) {
            await _takeWrap(dev, w.key, w.value);
          }
        }
        final over = roster.overCap(e.config.caps);
        if (over.contains(op.row)) await conflict(ConflictKinds.overCap, op, {'device': op.row});
      case OpKind.update:
        final dev = roster[op.row];
        if (dev == null) return reject('unknown_target');
        if (f.containsKey('replica')) {
          final r = f['replica'];
          final s = f['series'];
          if (author != op.row ||
              r != op.id.replica ||
              s is! String ||
              !RegExp('^[$seriesAlphabet]{2}\$').hasMatch(s)) {
            return reject('replica');
          }
          final cur = dev.replicas[r as String];
          if (cur == null || cur.hlc.compareTo(op.hlc.toString()) < 0) {
            dev.replicas[r] = ReplicaBinding(r, s, op.hlc.toString());
            rosterDirty = true;
          }
        }
        if (f.containsKey('name')) {
          final n = f['name'];
          if (n is! String || (author != op.row && authorDev?.isAdmin != true)) {
            return reject('name');
          }
          if (op.hlc.toString().compareTo(dev.nameHlc) > 0) {
            dev
              ..name = n
              ..nameHlc = op.hlc.toString();
            rosterDirty = true;
          }
        }
        if (f.containsKey('wrap')) {
          if (authorDev?.isAdmin != true) return reject('wrap');
          for (final w in asMap(f['wrap']).entries) {
            await _takeWrap(dev, w.key, w.value);
          }
        }
        if (f.containsKey('rekey')) {
          if (author != op.row || authorDev?.isAdmin != true) return reject('rekey');
          for (final w in asMap(f['rekey']).entries) {
            final target = roster[w.key];
            final m = w.value;
            if (target == null || m is! Map<String, Object?>) continue;
            await _takeWrap(target, m['k'] as String, m['b']);
          }
        }
        if (f.containsKey('cutoff_ext')) {
          for (final x in asMap(f['cutoff_ext']).entries) {
            final v = x.value;
            if (v is! int) return reject('cutoff_ext');
            if ((dev.ext[x.key] ?? 0) < v) {
              dev.ext[x.key] = v;
              rosterDirty = true;
            }
          }
        }
      case OpKind.delete:
        final dev = roster[op.row];
        if (dev == null) return reject('unknown_target');
        if (author != op.row && authorDev?.isAdmin != true) return reject('not_admin');
        final h = op.hlc.toString();
        if (dev.revokedHlc == null || h.compareTo(dev.revokedHlc!) < 0) {
          dev
            ..revokedHlc = h
            ..revokedBy = author;
        }
        final cut = f['cutoff'];
        if (cut is Map<String, Object?>) {
          for (final c in cut.entries) {
            final v = c.value;
            if (v is int && (dev.cutoff[c.key] ?? 0) < v) dev.cutoff[c.key] = v;
          }
        }
        // Batches of revoked replicas never seen by the revoker are cut at 0
        // unless a remaining device extends them.
        for (final r in dev.replicas.keys) {
          dev.cutoff.putIfAbsent(r, () => 0);
        }
        rosterDirty = true;
        final wraps = f['wraps'];
        if (wraps is Map<String, Object?>) {
          for (final w in wraps.entries) {
            final target = roster[w.key];
            final m = w.value;
            if (target == null || m is! Map<String, Object?>) continue;
            await _takeWrap(target, m['k'] as String, m['b']);
          }
        }
        if (op.row == e.deviceId) {
          await txn.setState(StateKeys.revoked, '1');
          await txn.log('error', SyncErrorCodes.deviceRevoked, 'by $author');
        }
      case OpKind.delta:
        return reject('delta');
    }
  }

  Future<void> _takeWrap(RosterDevice target, String tag, Object? box) async {
    target.wraps.add(tag);
    rosterDirty = true;
    if (target.id != e.deviceId || box is! Map<String, Object?>) return;
    try {
      final k = GroupKey.fromMap(
          asMap(Canonical.decode(await SealedBox.open(e.identity, box, context: 'wrap:${e.group}:${e.deviceId}'))));
      if ('${k.epoch}/${k.keyId}' != tag) return;
      if (e.keyring.find(k.epoch, k.keyId) == null) {
        e.keyring.add(k);
        await e._saveKeyring();
      }
    } on Object catch (err) {
      await txn.log('error', 'wrap_open_failed', '$err');
    }
  }
}
