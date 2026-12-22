import 'dart:typed_data';

import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import '../ids.dart';
import '../version.dart';
import 'keys.dart';
import 'primitives.dart';

/// What a sealed envelope carries.
enum EnvelopeType { batch, snapshot }

/// A sealed and signed unit of transfer (contract 6.4). The relay stores
/// and forwards it as opaque bytes; it can read only the clear header
/// (group, epoch, key id, replica, sequence, device) and sizes.
///
/// * Encryption: XChaCha20-Poly1305 under HKDF(groupKey, epoch), random
///   24-byte nonce, AAD = canonical header {d,e,g,k,r,s,t,v}.
/// * Signature: Ed25519 by the authoring device over
///   label || canonical {c,d,e,g,k,n,r,s,t,v}.
///
/// The AAD binds group, epoch, key, replica, sequence and device, so a
/// ciphertext cannot be replayed under another position or group; the
/// signature makes the relay unable to forge, and lets every receiver
/// check the author against the roster before decrypting.
class SealedEnvelope {
  final int version;
  final EnvelopeType type;
  final String group;
  final int epoch;
  final String keyId;
  final String replica;
  final int seq;
  final String device;
  final Uint8List nonce;
  final Uint8List cipher;
  final Uint8List signature;

  SealedEnvelope({
    required this.version,
    required this.type,
    required this.group,
    required this.epoch,
    required this.keyId,
    required this.replica,
    required this.seq,
    required this.device,
    required this.nonce,
    required this.cipher,
    required this.signature,
  });

  String get _t => type == EnvelopeType.batch ? 'b' : 's';

  Map<String, Object?> header() => {
        'd': device,
        'e': epoch,
        'g': group,
        'k': keyId,
        'r': replica,
        's': seq,
        't': _t,
        'v': version,
      };

  Map<String, Object?> _signed() => {...header(), 'c': cipher, 'n': nonce};

  Map<String, Object?> toMap() => {..._signed(), 'x': signature};

  Uint8List encode() => Canonical.encode(toMap());

  String get hash => sha256Hex(encode());

  Uint8List signedBytes() => concatBytes([utf8Bytes(Labels.envelopeSig), Canonical.encode(_signed())]);

  static SealedEnvelope decode(List<int> bytes) {
    if (bytes.length > maxEnvelopeBytes) {
      throw const SyncException(SyncErrorCodes.tooLarge, 'envelope');
    }
    try {
      return fromMap(asMap(Canonical.decode(bytes)));
    } on SyncException {
      rethrow;
    } on Object catch (e) {
      throw SyncException(SyncErrorCodes.badEnvelope, '$e');
    }
  }

  static SealedEnvelope fromMap(Map<String, Object?> m) {
    const keys = {'c', 'd', 'e', 'g', 'k', 'n', 'r', 's', 't', 'v', 'x'};
    if (m.length != keys.length || !m.keys.every(keys.contains)) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'envelope fields');
    }
    final t = field<String>(m, 't');
    if (t != 'b' && t != 's') {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'envelope type');
    }
    final env = SealedEnvelope(
      version: field<int>(m, 'v'),
      type: t == 'b' ? EnvelopeType.batch : EnvelopeType.snapshot,
      group: field<String>(m, 'g'),
      epoch: field<int>(m, 'e'),
      keyId: field<String>(m, 'k'),
      replica: field<String>(m, 'r'),
      seq: field<int>(m, 's'),
      device: field<String>(m, 'd'),
      nonce: field<Uint8List>(m, 'n'),
      cipher: field<Uint8List>(m, 'c'),
      signature: field<Uint8List>(m, 'x'),
    );
    if (env.version != protocolVersion ||
        !SyncIds.isId(env.group) ||
        !SyncIds.isId(env.replica) ||
        !SyncIds.isId(env.device) ||
        !RegExp(r'^[0-9a-f]{16}$').hasMatch(env.keyId) ||
        env.epoch < 0 ||
        env.seq < 1 ||
        env.nonce.length != Prims.xNonceLength ||
        env.signature.length != 64) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'envelope header');
    }
    return env;
  }

  static Future<SealedEnvelope> seal({
    required EnvelopeType type,
    required String group,
    required GroupKey key,
    required String replica,
    required int seq,
    required DeviceIdentity author,
    required Object? plain,
    List<int>? nonce,
  }) async {
    final header = {
      'd': author.deviceId,
      'e': key.epoch,
      'g': group,
      'k': key.keyId,
      'r': replica,
      's': seq,
      't': type == EnvelopeType.batch ? 'b' : 's',
      'v': protocolVersion,
    };
    final n = Uint8List.fromList(nonce ?? randomBytes(Prims.xNonceLength));
    final c = await Prims.xSeal(await key.batchKey(group), n, Canonical.encode(plain), Canonical.encode(header));
    final unsigned = SealedEnvelope(
      version: protocolVersion,
      type: type,
      group: group,
      epoch: key.epoch,
      keyId: key.keyId,
      replica: replica,
      seq: seq,
      device: author.deviceId,
      nonce: n,
      cipher: c,
      signature: Uint8List(64),
    );
    final sig = await author.sign(unsigned.signedBytes());
    final env = SealedEnvelope(
      version: protocolVersion,
      type: type,
      group: group,
      epoch: key.epoch,
      keyId: key.keyId,
      replica: replica,
      seq: seq,
      device: author.deviceId,
      nonce: n,
      cipher: c,
      signature: sig,
    );
    if (type == EnvelopeType.batch && env.encode().length > maxEnvelopeBytes) {
      throw const SyncException(SyncErrorCodes.tooLarge, 'batch envelope');
    }
    return env;
  }

  Future<bool> verifySignature(List<int> signPublic) async {
    if (DeviceIdentity.deviceIdFor(signPublic) != device) return false;
    return Prims.verify(signedBytes(), signature, signPublic);
  }

  /// Decrypts; the caller has already verified the signature.
  Future<Object?> open(GroupKey key) async {
    if (key.epoch != epoch || key.keyId != keyId) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'wrong key');
    }
    final clear = await Prims.xOpen(await key.batchKey(group), nonce, cipher, Canonical.encode(header()));
    try {
      return Canonical.decode(clear);
    } on FormatException catch (e) {
      throw SyncException(SyncErrorCodes.badEnvelope, 'plaintext: ${e.message}');
    }
  }
}
