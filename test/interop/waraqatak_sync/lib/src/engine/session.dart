import 'dart:typed_data';

import '../encoding/canonical.dart';
import '../errors.dart';
import '../store/store.dart';
import '../transport/channel.dart';
import '../version.dart';
import 'engine.dart';

/// Session states (contract 9.1).
enum SessionState {
  handshake,
  snapshot,
  pushing,
  pulling,
  repairing,
  verifying,
  acknowledging,
  done,
}

class SessionResult {
  int pushed = 0;
  int applied = 0;
  int duplicates = 0;
  int pending = 0;
  int quarantined = 0;
  int rejected = 0;
  bool snapshotImported = false;
  bool snapshotUploaded = false;

  /// LAN only: true when vectors and digests matched, false on a
  /// mismatch, null when not comparable (vectors differ, or relay).
  bool? verified;
  @override
  String toString() => 'pushed=$pushed applied=$applied dup=$duplicates pending=$pending '
      'quarantined=$quarantined rejected=$rejected snapshot=$snapshotImported uploaded=$snapshotUploaded '
      'verified=$verified';
}

/// Runs one sync session over a channel: handshake, positions, push, pull
/// (each page applied in one transaction), repair, verify, acknowledge.
/// Idempotent and resumable: an interrupted session leaves only fully
/// applied pages behind, and the next session starts from the stored
/// vector and cursor.
class SyncSession {
  final SyncEngine engine;
  final SyncChannel channel;
  final void Function(SessionState s)? onState;
  final int pageSize;
  final int pushChunk;

  /// Relay: upload a fresh snapshot after the session (the PC does this
  /// daily and right after approving a new device; contract 8.4).
  final bool uploadSnapshot;

  SyncSession(this.engine, this.channel,
      {this.onState, this.pageSize = 100, this.pushChunk = 50, this.uploadSnapshot = false});

  Future<SessionResult> run() async {
    final res = SessionResult();
    if (!engine.isMember) throw const SyncException('not_member');
    if (await engine.isRevoked()) throw const SyncException(SyncErrorCodes.deviceRevoked);

    onState?.call(SessionState.handshake);
    final now = engine.wallMillis();
    final peer = await channel.hello(LocalHello(
      protocol: protocolVersion,
      minProtocol: minProtocolVersion,
      schema: syncSchemaVersion,
      group: engine.group!,
      device: engine.deviceId,
      replica: engine.replica!,
      timeMs: now,
    ));
    checkHandshake(peer, now, isRelay: channel.isRelay);

    if (await engine.needsSnapshot()) {
      onState?.call(SessionState.snapshot);
      await _importSnapshot(res);
    }

    await engine.seal();
    onState?.call(SessionState.pushing);
    res.pushed += await _push(Map.of(peer.vector));

    onState?.call(SessionState.pulling);
    await _pull(res, peer.vector);

    // Ops produced while applying (cutoff extensions, key wraps): send now.
    if (await engine.seal() > 0) {
      onState?.call(SessionState.pushing);
      final again = await channel.hello(LocalHello(
        protocol: protocolVersion,
        minProtocol: minProtocolVersion,
        schema: syncSchemaVersion,
        group: engine.group!,
        device: engine.deviceId,
        replica: engine.replica!,
        timeMs: engine.wallMillis(),
      ));
      res.pushed += await _push(Map.of(again.vector));
    }

    if (!channel.isRelay) {
      onState?.call(SessionState.verifying);
      final d = await channel.digest();
      if (d != null) {
        final mine = await engine.vector();
        final (theirDigest, theirVector) = d;
        if (_sameVector(mine, theirVector)) {
          final myDigest = await engine.digest();
          res.verified = _sameDigest(myDigest, theirDigest);
          if (res.verified == false) {
            await engine.store
                .transaction((txn) => txn.log('error', SyncErrorCodes.verifyFailed, Canonical.encodeString(myDigest)));
          }
        }
      }
    }

    onState?.call(SessionState.acknowledging);
    final cursor = await _cursor();
    await channel.ack(await engine.vector(), cursor: channel.isRelay ? cursor : null);
    // Upload when the app asks (the PC daily, after approving a device) or
    // when the relay reports it has no usable snapshot (none, author
    // unlinked, below its floor, older than a day), but only from a device
    // that holds no gap, so the snapshot covers everything up to [cursor].
    if (channel.isRelay &&
        cursor != null &&
        (uploadSnapshot || (channel.snapshotWanted && res.pending == 0 && !await _hasGaps()))) {
      await channel.putSnapshot(await engine.makeSnapshot(), cursor);
      res.snapshotUploaded = true;
    }
    onState?.call(SessionState.done);
    return res;
  }

  /// Handshake rules (contract 9.2).
  static void checkHandshake(PeerHello peer, int nowMs, {required bool isRelay}) {
    final agreed = peer.protocol < protocolVersion ? peer.protocol : protocolVersion;
    final floor = peer.minProtocol > minProtocolVersion ? peer.minProtocol : minProtocolVersion;
    if (agreed < floor || peer.flags.minProtocol > protocolVersion) {
      throw const SyncException(SyncErrorCodes.protocolMismatch);
    }
    if (peer.schema != syncSchemaVersion) {
      throw SyncException(SyncErrorCodes.schemaMismatch, 'peer ${peer.schema}');
    }
    if (!peer.flags.syncEnabled) throw const SyncException(SyncErrorCodes.syncDisabled);
    if (isRelay && !peer.flags.relayEnabled) {
      throw const SyncException(SyncErrorCodes.relayDisabled);
    }
    if ((peer.timeMs - nowMs).abs() > maxHandshakeSkew.inMilliseconds) {
      throw SyncException(SyncErrorCodes.clockSkew, '${peer.timeMs - nowMs} ms');
    }
  }

  Future<void> _importSnapshot(SessionResult res) async {
    final snap = await channel.snapshot();
    if (snap == null) throw const SyncException(SyncErrorCodes.needsSnapshot, 'peer has none');
    await _applySnapshot(res, snap);
  }

  Future<void> _applySnapshot(SessionResult res, (Uint8List, int?) snap) async {
    try {
      await engine.importSnapshot(snap.$1);
    } on SyncException catch (e) {
      if (e.code != SyncErrorCodes.noGroupKey || !channel.isRelay) rethrow;
      // Sealed with a key from a rotation this device missed: take the key
      // delivery an admin left for it (contract 6.7.1), then try once more.
      final d = await channel.keyDelivery();
      if (d == null || await engine.acceptKeyDelivery(d) == 0) {
        await engine.store.transaction((txn) => txn.log('warn', SyncErrorCodes.snapshotKeyMissing));
        throw const SyncException(SyncErrorCodes.snapshotKeyMissing, 'waiting for the new group key', true);
      }
      await engine.importSnapshot(snap.$1);
    }
    res.snapshotImported = true;
    if (channel.isRelay && snap.$2 != null) {
      await engine.store.transaction((txn) => engine.setPeerState(txn, 'relay', {'cursor': snap.$2}));
    }
  }

  Future<int> _push(Map<String, int> have) async {
    var pushed = 0;
    while (true) {
      final all = await engine.batchesFor(have, limit: pushChunk);
      if (all.isEmpty) return pushed;
      // At most [pushChunk] envelopes and [maxPushBytes] per request.
      final envs = <Uint8List>[];
      var bytes = 0;
      for (final e in all) {
        if (envs.isNotEmpty && bytes + e.length > maxPushBytes) break;
        envs.add(e);
        bytes += e.length;
      }
      final r = await channel.push(envs);
      pushed += r.accepted;
      // Advance our view of the peer even for refused envelopes, so one
      // bad batch cannot block the rest; the peer re-offers its vector
      // next session.
      var progressed = false;
      for (final raw in envs) {
        final h = _header(raw);
        if (h == null) continue;
        if ((have[h.$1] ?? 0) < h.$2) {
          have[h.$1] = h.$2;
          progressed = true;
        }
      }
      if (!progressed) return pushed;
    }
  }

  (String, int)? _header(Uint8List raw) {
    try {
      final m = asMap(Canonical.decode(raw));
      return (m['r'] as String, m['s'] as int);
    } on Object {
      return null;
    }
  }

  Future<int?> _cursor() async {
    final s = await engine.peerState('relay');
    if (s == null) return null;
    return asMap(Canonical.decodeString(s))['cursor'] as int?;
  }

  Future<void> _pull(SessionResult res, Map<String, int> peerVector) async {
    if (channel.isRelay) {
      var triedSnapshot = false;
      var pages = 0;
      while (pages++ < 100000) {
        final cursor = await _cursor() ?? 0;
        final PullResult page;
        try {
          page = await channel.pull(PullRequest(cursor: cursor, limit: pageSize));
        } on SyncException catch (e) {
          if (e.code != SyncErrorCodes.cursorExpired) rethrow;
          if (!triedSnapshot) {
            // Offline longer than the relay keeps batches: resync from the
            // newest snapshot (contract 10.4).
            triedSnapshot = true;
            onState?.call(SessionState.snapshot);
            final snap = await channel.snapshot();
            if (snap == null) {
              // No usable snapshot (none yet, or its author was unlinked).
              // Nothing is applied and the cursor stays: the relay asks the
              // other devices for a snapshot and the next session uses it.
              await engine.store.transaction(
                  (txn) => txn.log('warn', SyncErrorCodes.snapshotUnavailable, 'below the relay floor, no snapshot'));
              throw const SyncException(SyncErrorCodes.snapshotUnavailable, 'waiting for a snapshot', true);
            }
            await _applySnapshot(res, snap);
            continue;
          }
          // Even the newest snapshot is older than the relay floor: take
          // what the relay still has by vector. Batches in between come from
          // LAN or another device. The cursor moves to the relay head only
          // when nothing is missing; otherwise it stays below the floor so
          // the next session imports the newer snapshot the relay asks for.
          await engine.store.transaction((txn) => txn.log('warn', 'relay_gap', 'snapshot below floor'));
          final last = await _pullByVector(res);
          if (last != null && !await _hasGaps()) {
            await engine.store.transaction((txn) => engine.setPeerState(txn, 'relay', {'cursor': last}));
          }
          return;
        }
        final rep = await engine.receive(page.envelopes, after: (txn) async {
          if (page.nextCursor != null) {
            await engine.setPeerState(txn, 'relay', {'cursor': page.nextCursor});
          }
        });
        _add(res, rep);
        if (!page.more) break;
      }
      // Repair: a dropped or withheld entry leaves a gap, and a snapshot
      // may not cover everything below its cursor; ask by vector.
      if (res.snapshotImported || await _hasGaps() || await _behind(peerVector)) {
        onState?.call(SessionState.repairing);
        await _pullByVector(res);
      }
    } else {
      await _pullByVector(res);
    }
  }

  /// The relay holds a sequence we have not applied: an entry may have been
  /// lost in transit after the cursor moved past it.
  Future<bool> _behind(Map<String, int> peerVector) async {
    final mine = await engine.vector();
    return peerVector.entries.any((e) => e.value > (mine[e.key] ?? 0));
  }

  Future<bool> _hasGaps() async =>
      (await engine.store.transaction((txn) => txn.batchesByStatus({BatchStatus.pendingGap}))).isNotEmpty;

  /// Returns the peer's head cursor when it reports one (relay).
  Future<int?> _pullByVector(SessionResult res) async {
    var rounds = 0;
    int? head;
    while (rounds++ < 10000) {
      final have = await engine.vector();
      final page = await channel.pull(PullRequest(have: have, limit: pageSize));
      final rep = await engine.receive(page.envelopes);
      _add(res, rep);
      head = page.nextCursor ?? head;
      // Stop when the peer has nothing more, or when a page made no
      // progress (everything pending or refused): never spin.
      if (!page.more || rep.applied == 0) break;
    }
    return head;
  }

  void _add(SessionResult res, ReceiveReport rep) {
    res.applied += rep.applied;
    res.duplicates += rep.duplicates;
    res.pending = rep.pending;
    res.quarantined += rep.quarantined;
    res.rejected += rep.rejected;
  }

  static bool _sameVector(Map<String, int> a, Map<String, int> b) {
    final keys = {...a.keys, ...b.keys};
    return keys.every((k) => (a[k] ?? 0) == (b[k] ?? 0));
  }

  static bool _sameDigest(Map<String, String> a, Map<String, String> b) {
    final keys = {...a.keys, ...b.keys};
    return keys.every((k) => a[k] == b[k]);
  }
}
