import 'dart:typed_data';

import 'package:cryptography/cryptography.dart';

import '../encoding/bytes.dart';
import '../errors.dart';

/// Thin wrappers over package:cryptography (contract section 6.1). Only
/// these primitives are used: Ed25519, X25519, HKDF-SHA256,
/// XChaCha20-Poly1305 (24-byte random nonces) and, for LAN frames only,
/// ChaCha20-Poly1305 IETF (96-bit counter nonces under one-time keys).
abstract final class Prims {
  static final Ed25519 _ed = Ed25519();
  static final X25519 _x = X25519();
  static final Cipher _xchacha = Xchacha20.poly1305Aead();
  static final Cipher _chacha = Chacha20.poly1305Aead();

  static const int macLength = 16;
  static const int xNonceLength = 24;
  static const int nonceLength = 12;

  static Future<Uint8List> hkdf(
    List<int> ikm, {
    required List<int> salt,
    required List<int> info,
    int length = 32,
  }) async {
    final k = await Hkdf(hmac: Hmac.sha256(), outputLength: length).deriveKey(
      secretKey: SecretKey(List<int>.of(ikm)),
      nonce: List<int>.of(salt),
      info: List<int>.of(info),
    );
    return Uint8List.fromList(await k.extractBytes());
  }

  static Future<SimpleKeyPair> edFromSeed(List<int> seed) => _ed.newKeyPairFromSeed(List<int>.of(seed));

  static Future<SimpleKeyPair> xFromSeed(List<int> seed) => _x.newKeyPairFromSeed(List<int>.of(seed));

  static Future<Uint8List> publicKeyOf(SimpleKeyPair kp) async =>
      Uint8List.fromList((await kp.extractPublicKey()).bytes);

  static Future<Uint8List> sign(List<int> message, SimpleKeyPair kp) async =>
      Uint8List.fromList((await _ed.sign(message, keyPair: kp)).bytes);

  static Future<bool> verify(
    List<int> message,
    List<int> signature,
    List<int> publicKey,
  ) async {
    if (signature.length != 64 || publicKey.length != 32) return false;
    try {
      return await _ed.verify(
        message,
        signature: Signature(
          List<int>.of(signature),
          publicKey: SimplePublicKey(List<int>.of(publicKey), type: KeyPairType.ed25519),
        ),
      );
    } catch (_) {
      return false;
    }
  }

  static Future<Uint8List> x25519(SimpleKeyPair mine, List<int> theirPublic) async {
    if (theirPublic.length != 32) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'x25519 key length');
    }
    final shared = await _x.sharedSecretKey(
      keyPair: mine,
      remotePublicKey: SimplePublicKey(List<int>.of(theirPublic), type: KeyPairType.x25519),
    );
    final out = Uint8List.fromList(await shared.extractBytes());
    // Refuse the all-zero output of a small-order point.
    if (out.every((b) => b == 0)) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'x25519 low-order point');
    }
    return out;
  }

  /// XChaCha20-Poly1305: returns ciphertext || 16-byte tag.
  static Future<Uint8List> xSeal(
    List<int> key,
    List<int> nonce,
    List<int> plain,
    List<int> aad,
  ) async {
    _checkKey(key, nonce, xNonceLength);
    final box = await _xchacha.encrypt(
      List<int>.of(plain),
      secretKey: SecretKey(List<int>.of(key)),
      nonce: List<int>.of(nonce),
      aad: List<int>.of(aad),
    );
    return concatBytes([box.cipherText, box.mac.bytes]);
  }

  static Future<Uint8List> xOpen(
    List<int> key,
    List<int> nonce,
    List<int> sealed,
    List<int> aad,
  ) =>
      _open(_xchacha, key, nonce, sealed, aad, xNonceLength);

  static Future<Uint8List> cSeal(
    List<int> key,
    List<int> nonce,
    List<int> plain,
    List<int> aad,
  ) async {
    _checkKey(key, nonce, nonceLength);
    final box = await _chacha.encrypt(
      List<int>.of(plain),
      secretKey: SecretKey(List<int>.of(key)),
      nonce: List<int>.of(nonce),
      aad: List<int>.of(aad),
    );
    return concatBytes([box.cipherText, box.mac.bytes]);
  }

  static Future<Uint8List> cOpen(
    List<int> key,
    List<int> nonce,
    List<int> sealed,
    List<int> aad,
  ) =>
      _open(_chacha, key, nonce, sealed, aad, nonceLength);

  static Future<Uint8List> _open(
    Cipher algo,
    List<int> key,
    List<int> nonce,
    List<int> sealed,
    List<int> aad,
    int nonceLen,
  ) async {
    _checkKey(key, nonce, nonceLen);
    if (sealed.length < macLength) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'ciphertext too short');
    }
    try {
      final clear = await algo.decrypt(
        SecretBox(
          List<int>.of(sealed.sublist(0, sealed.length - macLength)),
          nonce: List<int>.of(nonce),
          mac: Mac(List<int>.of(sealed.sublist(sealed.length - macLength))),
        ),
        secretKey: SecretKey(List<int>.of(key)),
        aad: List<int>.of(aad),
      );
      return Uint8List.fromList(clear);
    } on SecretBoxAuthenticationError {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'authentication failed');
    }
  }

  static void _checkKey(List<int> key, List<int> nonce, int nonceLen) {
    if (key.length != 32 || nonce.length != nonceLen) {
      throw const SyncException(SyncErrorCodes.badEnvelope, 'key or nonce length');
    }
  }
}
