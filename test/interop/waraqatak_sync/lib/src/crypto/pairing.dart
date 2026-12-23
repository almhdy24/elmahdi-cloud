import 'dart:typed_data';

import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import '../version.dart';
import 'keys.dart';
import 'primitives.dart';

/// A LAN address offered in the QR (IPv4 only, contract 6.5).
class LanCandidate {
  final List<int> ipv4;
  final int port;
  const LanCandidate(this.ipv4, this.port);

  String get host => ipv4.join('.');

  @override
  String toString() => '$host:$port';

  @override
  bool operator ==(Object other) => other is LanCandidate && other.toString() == toString();

  @override
  int get hashCode => toString().hashCode;
}

/// QR payload v1 (contract 6.5): `WQS1` + base32 of
/// version(1) flags(1) group(16) inviter(16) token(16) expiry(u32 seconds)
/// count(1) then count x (ipv4(4) port(u16)).
/// At most 3 LAN candidates: 73 bytes, 121 characters, QR alphanumeric.
class QrPayload {
  static const String prefix = 'WQS1';
  static const int version = 1;
  static const int flagRelay = 1;
  static const int flagLan = 2;
  static const Duration lifetime = Duration(minutes: 2);

  final int flags;
  final String group;
  final String inviterDevice;
  final Uint8List token;
  final int expiresAtSec;
  final List<LanCandidate> lan;

  QrPayload({
    required this.flags,
    required this.group,
    required this.inviterDevice,
    required this.token,
    required this.expiresAtSec,
    required this.lan,
  }) {
    if (token.length != 16 || lan.length > 3) throw ArgumentError('qr fields');
  }

  bool get viaRelay => flags & flagRelay != 0;
  bool get viaLan => flags & flagLan != 0;

  Uint8List toBytes() {
    final b = BytesBuilder()
      ..addByte(version)
      ..addByte(flags)
      ..add(hexDecode(group))
      ..add(hexDecode(inviterDevice))
      ..add(token)
      ..add(Uint8List(4)..buffer.asByteData().setUint32(0, expiresAtSec))
      ..addByte(lan.length);
    for (final c in lan) {
      if (c.ipv4.length != 4 || c.ipv4.any((x) => x < 0 || x > 255)) {
        throw ArgumentError('ipv4');
      }
      b
        ..add(c.ipv4)
        ..add(Uint8List(2)..buffer.asByteData().setUint16(0, c.port));
    }
    return b.toBytes();
  }

  String encode() => prefix + b32Encode(toBytes());

  static QrPayload decode(String text) {
    try {
      if (!text.startsWith(prefix)) throw const FormatException('prefix');
      final b = b32Decode(text.substring(prefix.length));
      if (b.length < 55 || b[0] != version) throw const FormatException('version');
      final n = b[54];
      if (n > 3 || b.length != 55 + 6 * n) throw const FormatException('length');
      final bd = ByteData.sublistView(b);
      final lan = [
        for (var i = 0; i < n; i++) LanCandidate(b.sublist(55 + 6 * i, 59 + 6 * i), bd.getUint16(59 + 6 * i)),
      ];
      return QrPayload(
        flags: b[1],
        group: hexEncode(b.sublist(2, 18)),
        inviterDevice: hexEncode(b.sublist(18, 34)),
        token: Uint8List.fromList(b.sublist(34, 50)),
        expiresAtSec: bd.getUint32(50),
        lan: lan,
      );
    } on FormatException {
      throw const SyncException(SyncErrorCodes.qrInvalid);
    } on ArgumentError {
      throw const SyncException(SyncErrorCodes.qrInvalid);
    }
  }

  Future<Uint8List> _derive(String label, [int length = 32]) =>
      Prims.hkdf(token, salt: utf8Bytes(label), info: hexDecode(group), length: length);

  /// Relay mailbox name for this pairing; the relay never sees the token.
  Future<String> rendezvous() async => hexEncode(await _derive(Labels.pairRendezvous, 16));
}

/// What the joining device sends (sealed with a key from the token).
class JoinRequest {
  final Uint8List signPublic;
  final Uint8List kxPublic;
  final String name;
  final String platform;
  final int timeMs;
  const JoinRequest(this.signPublic, this.kxPublic, this.name, this.platform, this.timeMs);

  String get deviceId => DeviceIdentity.deviceIdFor(signPublic);

  Map<String, Object?> toMap() => {'k': kxPublic, 'n': name, 'p': platform, 's': signPublic, 't': timeMs};

  static JoinRequest fromMap(Map<String, Object?> m) => JoinRequest(
        field<Uint8List>(m, 's'),
        field<Uint8List>(m, 'k'),
        field<String>(m, 'n'),
        field<String>(m, 'p'),
        field<int>(m, 't'),
      );
}

/// Six digits both screens show before the owner approves (contract 6.5).
Future<String> pairingCode(QrPayload qr, List<int> joinerSign, List<int> inviterSign) async {
  final b = await Prims.hkdf(qr.token,
      salt: utf8Bytes(Labels.pairSas), info: concatBytes([joinerSign, inviterSign]), length: 4);
  final v = ByteData.sublistView(b).getUint32(0) % 1000000;
  return v.toString().padLeft(6, '0');
}

abstract final class PairingJoiner {
  /// Builds the sealed request the joiner posts (LAN or relay slot `req`).
  static Future<Uint8List> buildRequest(QrPayload qr, DeviceIdentity me,
      {required String name, required String platform, required int nowMs, List<int>? nonce}) async {
    // A photographed old QR is refused here too. The inviter's own clock
    // decides (2 minutes, single use); the joiner allows the handshake skew.
    if (nowMs ~/ 1000 > qr.expiresAtSec + maxHandshakeSkew.inSeconds) {
      throw const SyncException(SyncErrorCodes.qrExpired);
    }
    final req = JoinRequest(me.signPublic, me.kxPublic, name, platform, nowMs);
    final body = Canonical.encode(req.toMap());
    final proof = hmacSha256(await qr._derive(Labels.pairProof), body);
    final sig = await me.sign(concatBytes([utf8Bytes(Labels.pairProof), body, proof]));
    final n = nonce ?? randomBytes(Prims.xNonceLength);
    final sealed = await Prims.xSeal(await qr._derive(Labels.pairRequestKey), n,
        Canonical.encode({'m': proof, 'q': req.toMap(), 'x': sig}), utf8Bytes('pair-req:${qr.group}'));
    return Canonical.encode({'c': sealed, 'n': Uint8List.fromList(n)});
  }

  /// Opens the inviter's answer. The inviter key must hash to the device id
  /// pinned in the QR, so nobody else can answer.
  static Future<List<GroupKey>> openAccept(QrPayload qr, DeviceIdentity me, Uint8List accept) async {
    final Map<String, Object?> m;
    try {
      m = asMap(Canonical.decode(accept));
    } on FormatException {
      throw const SyncException(SyncErrorCodes.pairingRejected, 'accept format');
    }
    final inviterSign = field<Uint8List>(m, 'i');
    final box = asMap(m['b']);
    final sig = field<Uint8List>(m, 'x');
    if (DeviceIdentity.deviceIdFor(inviterSign) != qr.inviterDevice) {
      throw const SyncException(SyncErrorCodes.pairingRejected, 'inviter not pinned');
    }
    final signed = concatBytes([
      utf8Bytes(Labels.pairAccept),
      Canonical.encode({'b': box, 'i': inviterSign, 'j': me.deviceId})
    ]);
    if (!await Prims.verify(signed, sig, inviterSign)) {
      throw const SyncException(SyncErrorCodes.badSignature, 'accept');
    }
    final plain =
        asMap(Canonical.decode(await SealedBox.open(me, box, context: 'pair-accept:${qr.group}:${me.deviceId}')));
    if (plain['g'] != qr.group) throw const SyncException(SyncErrorCodes.groupMismatch);
    return [for (final k in field<List<Object?>>(plain, 'keys')) GroupKey.fromMap(asMap(k))];
  }
}

class PendingJoin {
  final JoinRequest request;
  final String code;
  const PendingJoin(this.request, this.code);
}

/// Inviter side: one invite, one use, two minutes (contract 6.5).
class PairingInvite {
  final QrPayload qr;
  final DeviceIdentity inviter;
  bool _used = false;

  PairingInvite._(this.qr, this.inviter);

  static PairingInvite create({
    required String group,
    required DeviceIdentity inviter,
    required int nowMs,
    List<LanCandidate> lan = const [],
    bool relay = true,
    Uint8List? token,
  }) =>
      PairingInvite._(
        QrPayload(
          flags: (relay ? QrPayload.flagRelay : 0) | (lan.isNotEmpty ? QrPayload.flagLan : 0),
          group: group,
          inviterDevice: inviter.deviceId,
          token: token ?? randomBytes(16),
          expiresAtSec: nowMs ~/ 1000 + QrPayload.lifetime.inSeconds,
          lan: lan,
        ),
        inviter,
      );

  bool get used => _used;

  /// Verifies a request and consumes the invite. The owner then compares
  /// [PendingJoin.code] with the joiner's screen and approves.
  Future<PendingJoin> handle(Uint8List posted, {required int nowMs}) async {
    if (_used) throw const SyncException(SyncErrorCodes.qrUsed);
    if (nowMs ~/ 1000 > qr.expiresAtSec) throw const SyncException(SyncErrorCodes.qrExpired);
    final JoinRequest req;
    try {
      final outer = asMap(Canonical.decode(posted));
      final clear = await Prims.xOpen(await qr._derive(Labels.pairRequestKey), field<Uint8List>(outer, 'n'),
          field<Uint8List>(outer, 'c'), utf8Bytes('pair-req:${qr.group}'));
      final m = asMap(Canonical.decode(clear));
      req = JoinRequest.fromMap(asMap(m['q']));
      final body = Canonical.encode(req.toMap());
      final proof = hmacSha256(await qr._derive(Labels.pairProof), body);
      if (!constantTimeEquals(proof, field<Uint8List>(m, 'm'))) throw const FormatException('proof');
      if (!await Prims.verify(
          concatBytes([utf8Bytes(Labels.pairProof), body, proof]), field<Uint8List>(m, 'x'), req.signPublic)) {
        throw const FormatException('signature');
      }
      if (req.kxPublic.length != 32 || req.name.isEmpty || req.name.length > 64) {
        throw const FormatException('fields');
      }
    } on Object {
      throw const SyncException(SyncErrorCodes.qrInvalid);
    }
    _used = true;
    return PendingJoin(req, await pairingCode(qr, req.signPublic, inviter.signPublic));
  }

  /// How long after the QR was shown the owner may still approve: the
  /// relay keeps the answer slot this long (contract 6.5).
  static const Duration approvalWindow = Duration(minutes: 5);

  /// Sealed answer with every group key, for the approved joiner only.
  /// With [nowMs], an approval later than [approvalWindow] after the QR was
  /// created is refused (`qr_expired`).
  Future<Uint8List> accept(PendingJoin join, Keyring keyring, {int? nowMs}) async {
    final created = qr.expiresAtSec - QrPayload.lifetime.inSeconds;
    if (nowMs != null && nowMs ~/ 1000 > created + approvalWindow.inSeconds) {
      throw const SyncException(SyncErrorCodes.qrExpired, 'approval too late');
    }
    final box = await SealedBox.seal(join.request.kxPublic, Canonical.encode({'g': qr.group, 'keys': keyring.toList()}),
        context: 'pair-accept:${qr.group}:${join.request.deviceId}');
    final sig = await inviter.sign(concatBytes([
      utf8Bytes(Labels.pairAccept),
      Canonical.encode({'b': box, 'i': inviter.signPublic, 'j': join.request.deviceId}),
    ]));
    return Canonical.encode({'b': box, 'i': inviter.signPublic, 'x': sig});
  }
}
