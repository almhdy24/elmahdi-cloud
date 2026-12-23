import 'dart:typed_data';

import 'package:cryptography/cryptography.dart';

import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import 'primitives.dart';

/// Domain separation labels (contract 6.2). Never reuse a label for two
/// purposes.
abstract final class Labels {
  static const deviceId = 'waraqatak-sync/v1/device-id';
  static const keyId = 'waraqatak-sync/v1/key-id';
  static const batchKeySalt = 'waraqatak-sync/v1/batch';
  static const envelopeSig = 'waraqatak-sync/v1/envelope\n';
  static const sealedBox = 'waraqatak-sync/v1/sealed-box';
  static const requestSig = 'WQS1-REQ\n';
  static const lanHello = 'waraqatak-sync/v1/lan-hello\n';
  static const lanKeys = 'waraqatak-sync/v1/lan-keys';
  static const pairProof = 'waraqatak-sync/v1/pair-proof';
  static const pairRequestKey = 'waraqatak-sync/v1/pair-request';
  static const pairRendezvous = 'waraqatak-sync/v1/pair-rendezvous';
  static const pairSas = 'waraqatak-sync/v1/pair-sas';
  static const pairAccept = 'waraqatak-sync/v1/pair-accept\n';
  static const keyDelivery = 'waraqatak-sync/v1/key-delivery\n';
}

/// A device's long-term keys. Stored by the app in secure storage
/// (Android Keystore-backed flutter_secure_storage, Windows DPAPI), never
/// in the database or in a backup.
class DeviceIdentity {
  final Uint8List signSeed;
  final Uint8List kxSeed;
  final SimpleKeyPair signKeys;
  final SimpleKeyPair kxKeys;
  final Uint8List signPublic;
  final Uint8List kxPublic;

  /// First 16 bytes of SHA-256(label || signPublic), hex. Binds the id to
  /// the signing key, so a roster entry cannot pair an id with another key.
  final String deviceId;

  DeviceIdentity._(
      this.signSeed, this.kxSeed, this.signKeys, this.kxKeys, this.signPublic, this.kxPublic, this.deviceId);

  static Future<DeviceIdentity> fromSeeds(List<int> signSeed, List<int> kxSeed) async {
    if (signSeed.length != 32 || kxSeed.length != 32) {
      throw ArgumentError('seeds must be 32 bytes');
    }
    final s = await Prims.edFromSeed(signSeed);
    final x = await Prims.xFromSeed(kxSeed);
    final sp = await Prims.publicKeyOf(s);
    final xp = await Prims.publicKeyOf(x);
    return DeviceIdentity._(Uint8List.fromList(signSeed), Uint8List.fromList(kxSeed), s, x, sp, xp, deviceIdFor(sp));
  }

  static Future<DeviceIdentity> generate() => fromSeeds(randomBytes(32), randomBytes(32));

  static String deviceIdFor(List<int> signPublic) =>
      hexEncode(sha256(concatBytes([utf8Bytes(Labels.deviceId), signPublic])).sublist(0, 16));

  /// 64 bytes for secure storage: sign seed || kx seed.
  Uint8List exportSecret() => concatBytes([signSeed, kxSeed]);

  static Future<DeviceIdentity> importSecret(List<int> b) {
    if (b.length != 64) throw ArgumentError('device secret must be 64 bytes');
    return fromSeeds(b.sublist(0, 32), b.sublist(32));
  }

  Future<Uint8List> sign(List<int> m) => Prims.sign(m, signKeys);
}

/// One symmetric group key generation (contract 6.3).
class GroupKey {
  final int epoch;
  final Uint8List key;
  final String keyId;

  GroupKey._(this.epoch, this.key, this.keyId);

  factory GroupKey(int epoch, List<int> key) {
    if (key.length != 32) throw ArgumentError('group key must be 32 bytes');
    return GroupKey._(epoch, Uint8List.fromList(key), keyIdFor(key));
  }

  static GroupKey generate(int epoch) => GroupKey(epoch, randomBytes(32));

  static String keyIdFor(List<int> key) => hexEncode(sha256(concatBytes([utf8Bytes(Labels.keyId), key])).sublist(0, 8));

  /// Per-epoch AEAD key for batches and snapshots.
  Future<Uint8List> batchKey(String groupId) => Prims.hkdf(
        key,
        salt: utf8Bytes(Labels.batchKeySalt),
        info: concatBytes([hexDecode(groupId), _u32(epoch)]),
      );

  Map<String, Object?> toMap() => {'e': epoch, 'k': Uint8List.fromList(key)};

  static GroupKey fromMap(Map<String, Object?> m) => GroupKey(field<int>(m, 'e'), field<Uint8List>(m, 'k'));
}

Uint8List _u32(int v) => Uint8List(4)..buffer.asByteData().setUint32(0, v);

/// All group keys a device holds. The sending key is the highest epoch;
/// among keys of that epoch (concurrent rotations) the lowest key id.
class Keyring {
  final Map<String, GroupKey> _byId = {};

  Keyring([Iterable<GroupKey> keys = const []]) {
    keys.forEach(add);
  }

  void add(GroupKey k) => _byId['${k.epoch}/${k.keyId}'] = k;

  GroupKey? find(int epoch, String keyId) => _byId['$epoch/$keyId'];

  Iterable<GroupKey> get all => _byId.values;

  bool get isEmpty => _byId.isEmpty;

  GroupKey get current {
    if (_byId.isEmpty) throw const SyncException('no_group_key');
    final keys = _byId.values.toList()
      ..sort((a, b) => a.epoch != b.epoch ? b.epoch.compareTo(a.epoch) : a.keyId.compareTo(b.keyId));
    return keys.first;
  }

  List<Map<String, Object?>> toList() => [for (final k in _byId.values) k.toMap()];

  static Keyring fromList(List<Object?> l) => Keyring([for (final e in l) GroupKey.fromMap(asMap(e))]);
}

/// Anonymous public-key encryption to one device's X25519 key (key wraps
/// on rotation, pairing acceptance). Output: canonical `{c, e, n}`.
abstract final class SealedBox {
  static Future<Map<String, Object?>> seal(
    List<int> recipientKx,
    List<int> plain, {
    required String context,
    List<int>? ephemeralSeed,
    List<int>? nonce,
  }) async {
    final eph = await Prims.xFromSeed(ephemeralSeed ?? randomBytes(32));
    final ephPub = await Prims.publicKeyOf(eph);
    final shared = await Prims.x25519(eph, recipientKx);
    final key = await Prims.hkdf(shared, salt: utf8Bytes(Labels.sealedBox), info: concatBytes([ephPub, recipientKx]));
    final n = nonce ?? randomBytes(Prims.xNonceLength);
    final c = await Prims.xSeal(key, n, plain, utf8Bytes(context));
    return {'c': c, 'e': ephPub, 'n': Uint8List.fromList(n)};
  }

  static Future<Uint8List> open(
    DeviceIdentity me,
    Map<String, Object?> box, {
    required String context,
  }) async {
    final ephPub = field<Uint8List>(box, 'e');
    final shared = await Prims.x25519(me.kxKeys, ephPub);
    final key = await Prims.hkdf(shared, salt: utf8Bytes(Labels.sealedBox), info: concatBytes([ephPub, me.kxPublic]));
    return Prims.xOpen(key, field<Uint8List>(box, 'n'), field<Uint8List>(box, 'c'), utf8Bytes(context));
  }
}
