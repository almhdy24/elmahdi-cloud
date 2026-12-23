import 'dart:typed_data';

import '../encoding/canonical.dart';

/// Kill switches delivered by the relay (from remote config) or by the
/// LAN peer (its own cached copy). Contract 11.
class SyncFlags {
  final bool syncEnabled;
  final bool relayEnabled;
  final int minProtocol;
  const SyncFlags({this.syncEnabled = true, this.relayEnabled = true, this.minProtocol = 1});

  Map<String, Object?> toMap() =>
      {'min_protocol': minProtocol, 'relay_enabled': relayEnabled, 'sync_enabled': syncEnabled};

  static SyncFlags fromMap(Map<String, Object?> m) => SyncFlags(
        syncEnabled: m['sync_enabled'] as bool? ?? false,
        relayEnabled: m['relay_enabled'] as bool? ?? false,
        minProtocol: m['min_protocol'] as int? ?? 1,
      );
}

class LocalHello {
  final int protocol;
  final int minProtocol;
  final int schema;
  final String group;
  final String device;
  final String replica;
  final int timeMs;
  const LocalHello({
    required this.protocol,
    required this.minProtocol,
    required this.schema,
    required this.group,
    required this.device,
    required this.replica,
    required this.timeMs,
  });

  Map<String, Object?> toMap() => {
        'device': device,
        'group': group,
        'min_protocol': minProtocol,
        'protocol': protocol,
        'replica': replica,
        'schema': schema,
        'time_ms': timeMs,
      };

  static LocalHello fromMap(Map<String, Object?> m) => LocalHello(
        protocol: field<int>(m, 'protocol'),
        minProtocol: field<int>(m, 'min_protocol'),
        schema: field<int>(m, 'schema'),
        group: field<String>(m, 'group'),
        device: field<String>(m, 'device'),
        replica: field<String>(m, 'replica'),
        timeMs: field<int>(m, 'time_ms'),
      );
}

class PeerHello {
  final int protocol;
  final int minProtocol;
  final int schema;
  final String group;
  final int timeMs;
  final SyncFlags flags;

  /// Highest sequence per replica the peer holds (used to push).
  final Map<String, int> vector;

  /// Stable id of the peer for cursor bookkeeping (`relay` or a device id).
  final String peerId;
  const PeerHello({
    required this.protocol,
    required this.minProtocol,
    required this.schema,
    required this.group,
    required this.timeMs,
    required this.flags,
    required this.vector,
    required this.peerId,
  });

  Map<String, Object?> toMap() => {
        'flags': flags.toMap(),
        'group': group,
        'min_protocol': minProtocol,
        'peer_id': peerId,
        'protocol': protocol,
        'schema': schema,
        'time_ms': timeMs,
        'vector': vector,
      };

  static PeerHello fromMap(Map<String, Object?> m) => PeerHello(
        protocol: field<int>(m, 'protocol'),
        minProtocol: field<int>(m, 'min_protocol'),
        schema: field<int>(m, 'schema'),
        group: field<String>(m, 'group'),
        timeMs: field<int>(m, 'time_ms'),
        flags: SyncFlags.fromMap(asMap(m['flags'])),
        vector: {for (final e in asMap(m['vector']).entries) e.key: e.value as int},
        peerId: field<String>(m, 'peer_id'),
      );
}

class PullRequest {
  /// LAN: the puller's applied vector.
  final Map<String, int>? have;

  /// Relay: last cursor the puller applied (0 = from the start).
  final int? cursor;
  final int limit;
  const PullRequest({this.have, this.cursor, this.limit = 100});
}

class PullResult {
  final List<Uint8List> envelopes;
  final int? nextCursor;
  final bool more;
  const PullResult(this.envelopes, {this.nextCursor, this.more = false});
}

class PushResult {
  final int accepted;
  final int duplicates;
  final List<String> rejected;
  const PushResult({this.accepted = 0, this.duplicates = 0, this.rejected = const []});
}

/// One transport-neutral connection to a peer (LAN device or relay).
abstract class SyncChannel {
  bool get isRelay;

  /// Relay only: true when the last `hello` said the group has no usable
  /// snapshot (none, its author was unlinked, below the retention floor, or
  /// older than 24 hours). The session then uploads one (contract 8.4).
  bool get snapshotWanted;
  Future<PeerHello> hello(LocalHello h);
  Future<PushResult> push(List<Uint8List> envelopes);
  Future<PullResult> pull(PullRequest req);
  Future<void> ack(Map<String, int> applied, {int? cursor});

  /// Latest snapshot the peer can give (LAN: made on demand; relay: the
  /// newest uploaded one, with the cursor it covers).
  Future<(Uint8List, int?)?> snapshot();

  /// Relay only: stores a snapshot covering [cursor].
  Future<void> putSnapshot(Uint8List snapshot, int cursor);

  /// Relay only: the key delivery an admin left for this device after a
  /// rotation (contract 6.7.1), or null.
  Future<Uint8List?> keyDelivery();

  /// LAN only: the peer's current digest and vector, for verification.
  Future<(Map<String, String>, Map<String, int>)?> digest();
}
