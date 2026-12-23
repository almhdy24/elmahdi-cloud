import 'dart:typed_data';

import '../clock/hlc.dart';
import '../encoding/bytes.dart';
import '../encoding/canonical.dart';

/// Device caps (contract 6.6). Enforced by the inviter at pairing and by
/// the relay; the roster flags any device beyond the cap deterministically
/// (first admitted wins) but never un-admits it.
class DeviceCaps {
  final int maxDevices;
  final Map<String, int> perPlatform;
  const DeviceCaps({this.maxDevices = 4, this.perPlatform = const {'windows': 1, 'android': 3}});
}

const String seriesAlphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

/// Two-letter document series candidates for a replica, in order. The
/// first one not used by another replica in the roster is taken.
Iterable<String> seriesCandidates(String replica) sync* {
  var h = sha256(utf8Bytes('waraqatak-sync/v1/series\u0000$replica'));
  while (true) {
    for (var i = 0; i + 1 < h.length; i += 2) {
      final v = (h[i] << 8 | h[i + 1]) % (seriesAlphabet.length * seriesAlphabet.length);
      yield seriesAlphabet[v ~/ seriesAlphabet.length] + seriesAlphabet[v % seriesAlphabet.length];
    }
    h = sha256(h);
  }
}

class ReplicaBinding {
  final String replica;
  final String series;
  final String hlc;
  const ReplicaBinding(this.replica, this.series, this.hlc);
  Map<String, Object?> toMap() => {'h': hlc, 'r': replica, 's': series};
  static ReplicaBinding fromMap(Map<String, Object?> m) =>
      ReplicaBinding(field<String>(m, 'r'), field<String>(m, 's'), field<String>(m, 'h'));
}

class RosterDevice {
  final String id;
  final Uint8List signPublic;
  final Uint8List kxPublic;
  String name;
  String nameHlc;
  final String platform;
  final String role;
  final String addedHlc;
  final String addedBy;
  final Map<String, ReplicaBinding> replicas;
  String? revokedHlc;
  String? revokedBy;
  final Map<String, int> cutoff;
  final Map<String, int> ext;

  /// `epoch/keyId` wraps known to exist for this device.
  final Set<String> wraps;

  RosterDevice({
    required this.id,
    required this.signPublic,
    required this.kxPublic,
    required this.name,
    required this.nameHlc,
    required this.platform,
    required this.role,
    required this.addedHlc,
    required this.addedBy,
    Map<String, ReplicaBinding>? replicas,
    this.revokedHlc,
    this.revokedBy,
    Map<String, int>? cutoff,
    Map<String, int>? ext,
    Set<String>? wraps,
  })  : replicas = replicas ?? {},
        cutoff = cutoff ?? {},
        ext = ext ?? {},
        wraps = wraps ?? {};

  bool get isAdmin => role == 'admin';
  bool get isRevoked => revokedHlc != null;

  /// Highest sequence of [replica] that is still accepted from this device.
  /// Null means unlimited (not revoked).
  int? effectiveCutoff(String replica) {
    if (!isRevoked) return null;
    final a = cutoff[replica] ?? 0;
    final b = ext[replica] ?? 0;
    return a > b ? a : b;
  }

  Map<String, Object?> toMap() => {
        'ab': addedBy,
        'ah': addedHlc,
        'cut': cutoff,
        'ext': ext,
        'id': id,
        'kp': kxPublic,
        'n': name,
        'nh': nameHlc,
        'pl': platform,
        'rb': revokedBy,
        'reps': [for (final r in replicas.values) r.toMap()],
        'rh': revokedHlc,
        'ro': role,
        'sp': signPublic,
        'wr': (wraps.toList()..sort()),
      };

  static RosterDevice fromMap(Map<String, Object?> m) => RosterDevice(
        id: field<String>(m, 'id'),
        signPublic: field<Uint8List>(m, 'sp'),
        kxPublic: field<Uint8List>(m, 'kp'),
        name: field<String>(m, 'n'),
        nameHlc: field<String>(m, 'nh'),
        platform: field<String>(m, 'pl'),
        role: field<String>(m, 'ro'),
        addedHlc: field<String>(m, 'ah'),
        addedBy: field<String>(m, 'ab'),
        replicas: {
          for (final r in field<List<Object?>>(m, 'reps'))
            ReplicaBinding.fromMap(asMap(r)).replica: ReplicaBinding.fromMap(asMap(r)),
        },
        revokedHlc: m['rh'] as String?,
        revokedBy: m['rb'] as String?,
        cutoff: {for (final e in asMap(m['cut']).entries) e.key: e.value as int},
        ext: {for (final e in asMap(m['ext']).entries) e.key: e.value as int},
        wraps: {for (final w in field<List<Object?>>(m, 'wr')) w as String},
      );
}

/// The group's device list, rebuilt from `_roster` ops. Every mutation is
/// order-independent (min/max/union), so replicas that saw the same ops
/// hold the same roster.
class Roster {
  final Map<String, RosterDevice> devices;
  Roster([Map<String, RosterDevice>? d]) : devices = d ?? {};

  bool get isEmpty => devices.isEmpty;

  RosterDevice? operator [](String id) => devices[id];

  Iterable<RosterDevice> get active => devices.values.where((d) => !d.isRevoked);

  String? deviceOfReplica(String replica) {
    String? owner;
    String? ownerHlc;
    for (final d in devices.values) {
      final b = d.replicas[replica];
      if (b == null) continue;
      // A replica id claimed by two devices belongs to the first binding.
      if (ownerHlc == null || b.hlc.compareTo(ownerHlc) < 0) {
        owner = d.id;
        ownerHlc = b.hlc;
      }
    }
    return owner;
  }

  /// Series of [replica], resolving collisions: the earliest binding keeps
  /// a series; a later replica with the same series is reported by
  /// [seriesCollisions] and must rebind.
  String? seriesOf(String replica) {
    for (final d in devices.values) {
      final b = d.replicas[replica];
      if (b != null) return b.series;
    }
    return null;
  }

  Set<String> seriesCollisions() {
    final firstBySeries = <String, ReplicaBinding>{};
    final losers = <String>{};
    final all = [for (final d in devices.values) ...d.replicas.values]
      ..sort((a, b) => a.hlc != b.hlc ? a.hlc.compareTo(b.hlc) : a.replica.compareTo(b.replica));
    for (final b in all) {
      if (firstBySeries.containsKey(b.series)) {
        losers.add(b.replica);
      } else {
        firstBySeries[b.series] = b;
      }
    }
    return losers;
  }

  Set<String> get usedSeries => {
        for (final d in devices.values)
          for (final b in d.replicas.values) b.series,
      };

  /// Devices beyond the caps, by admission order (flag only).
  Set<String> overCap(DeviceCaps caps) {
    final ordered = active.toList()
      ..sort((a, b) => a.addedHlc != b.addedHlc ? a.addedHlc.compareTo(b.addedHlc) : a.id.compareTo(b.id));
    final out = <String>{};
    final perPlatform = <String, int>{};
    var total = 0;
    for (final d in ordered) {
      final n = (perPlatform[d.platform] ?? 0) + 1;
      final cap = caps.perPlatform[d.platform] ?? caps.maxDevices;
      if (total + 1 > caps.maxDevices || n > cap) {
        out.add(d.id);
        continue;
      }
      perPlatform[d.platform] = n;
      total++;
    }
    return out;
  }

  Map<String, Object?> toMap() => {
        'devices': [
          for (final id in (devices.keys.toList()..sort())) devices[id]!.toMap(),
        ],
      };

  static Roster fromMap(Map<String, Object?> m) => Roster({
        for (final d in field<List<Object?>>(m, 'devices'))
          RosterDevice.fromMap(asMap(d)).id: RosterDevice.fromMap(asMap(d)),
      });

  String encode() => Canonical.encodeString(toMap());

  static Roster decode(String? s) => s == null ? Roster() : fromMap(asMap(Canonical.decodeString(s)));

  static bool hlcLess(String a, String b) => Hlc.parse(a) < Hlc.parse(b);
}
