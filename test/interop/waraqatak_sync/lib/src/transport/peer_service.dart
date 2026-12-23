import 'dart:typed_data';

import '../engine/engine.dart';
import '../errors.dart';
import '../version.dart';
import 'channel.dart';

/// The answering side of a LAN session, normally the PC (contract 7.1).
/// The transport authenticates [caller] (LAN handshake) before any call.
class EnginePeerService {
  final SyncEngine engine;
  final SyncFlags Function() flags;
  EnginePeerService(this.engine, {SyncFlags Function()? flags}) : flags = flags ?? (() => const SyncFlags());

  Future<void> _authorize(String caller) async {
    final roster = await engine.roster();
    final d = roster[caller];
    if (d == null) throw const SyncException(SyncErrorCodes.unknownDevice);
    if (d.isRevoked) throw const SyncException(SyncErrorCodes.deviceRevoked);
    if (await engine.isRevoked()) throw const SyncException(SyncErrorCodes.deviceRevoked);
  }

  Future<PeerHello> hello(String caller, LocalHello h) async {
    if (h.group != engine.group) throw const SyncException(SyncErrorCodes.groupMismatch);
    if (h.device != caller) throw const SyncException(SyncErrorCodes.badSignature);
    await _authorize(caller);
    // The PC's own changes must be in batches before it reports its vector.
    if (!await engine.needsSnapshot()) await engine.seal();
    return PeerHello(
      protocol: protocolVersion,
      minProtocol: minProtocolVersion,
      schema: syncSchemaVersion,
      group: engine.group!,
      timeMs: engine.wallMillis(),
      flags: flags(),
      vector: await engine.vector(),
      peerId: engine.deviceId,
    );
  }

  Future<PushResult> push(String caller, List<Uint8List> envelopes) async {
    await _authorize(caller);
    if (await engine.needsSnapshot()) throw const SyncException(SyncErrorCodes.busy);
    final r = await engine.receive(envelopes);
    // Seal ops created by the apply (cutoff extensions, key wraps), so the
    // caller can pull them in the same session.
    await engine.seal();
    return PushResult(accepted: r.applied, duplicates: r.duplicates, rejected: r.problems);
  }

  Future<PullResult> pull(String caller, PullRequest req) async {
    await _authorize(caller);
    final limit = req.limit.clamp(1, 500);
    final envs = await engine.batchesFor(req.have ?? const {}, limit: limit + 1);
    final more = envs.length > limit;
    return PullResult(more ? envs.sublist(0, limit) : envs, more: more);
  }

  Future<void> ack(String caller, Map<String, int> applied) async {
    await _authorize(caller);
    await engine.store.transaction((txn) => engine.setPeerState(txn, caller, {'vector': applied}));
  }

  Future<(Uint8List, int?)?> snapshot(String caller) async {
    await _authorize(caller);
    return (await engine.makeSnapshot(), null);
  }

  Future<(Map<String, String>, Map<String, int>)?> digest(String caller) async {
    await _authorize(caller);
    return engine.locked(() async {
      final v = await engine.vector();
      final d = await engine.store.transaction((txn) => txn.digest());
      return (d, v);
    });
  }
}

/// In-process LAN channel straight onto a peer service (tests, and the
/// simulator's "LAN" before fault injection).
class DirectLanChannel implements SyncChannel {
  final EnginePeerService peer;
  final String caller;
  DirectLanChannel(this.peer, this.caller);

  @override
  bool get isRelay => false;

  @override
  bool get snapshotWanted => false;

  @override
  Future<Uint8List?> keyDelivery() async => null;
  @override
  Future<PeerHello> hello(LocalHello h) => peer.hello(caller, h);
  @override
  Future<PushResult> push(List<Uint8List> e) => peer.push(caller, e);
  @override
  Future<PullResult> pull(PullRequest r) => peer.pull(caller, r);
  @override
  Future<void> ack(Map<String, int> applied, {int? cursor}) => peer.ack(caller, applied);
  @override
  Future<(Uint8List, int?)?> snapshot() => peer.snapshot(caller);
  @override
  Future<void> putSnapshot(Uint8List s, int c) async {}
  @override
  Future<(Map<String, String>, Map<String, int>)?> digest() => peer.digest(caller);
}
