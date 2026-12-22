import 'dart:typed_data';

import '../crypto/keys.dart';
import '../crypto/primitives.dart';
import '../encoding/bytes.dart';
import '../errors.dart';

/// Per-device signed relay requests (contract 8.2).
///
/// String to sign (UTF-8, `\n` separated, no trailing newline):
/// ```
/// WQS1-REQ
/// <METHOD upper case>
/// <path and query exactly as sent, starting with />
/// <group id>
/// <device id>
/// <timestamp, unix milliseconds, decimal>
/// <nonce, base64url of 16 random bytes>
/// <sha256 hex of the body bytes; of the empty string for GET>
/// ```
/// Headers: X-Sync-Group, X-Sync-Device, X-Sync-Timestamp, X-Sync-Nonce,
/// X-Sync-Signature (base64url Ed25519 signature).
abstract final class RequestSigning {
  static const headerGroup = 'X-Sync-Group';
  static const headerDevice = 'X-Sync-Device';
  static const headerTimestamp = 'X-Sync-Timestamp';
  static const headerNonce = 'X-Sync-Nonce';
  static const headerSignature = 'X-Sync-Signature';
  static const maxSkewMs = 5 * 60 * 1000;

  static String stringToSign({
    required String method,
    required String path,
    required String group,
    required String device,
    required int timestampMs,
    required String nonce,
    required List<int> body,
  }) =>
      [
        Labels.requestSig.trimRight(),
        method.toUpperCase(),
        path,
        group,
        device,
        '$timestampMs',
        nonce,
        sha256Hex(body),
      ].join('\n');

  static Future<Map<String, String>> sign({
    required DeviceIdentity identity,
    required String method,
    required String path,
    required String group,
    required List<int> body,
    required int timestampMs,
    String? nonce,
  }) async {
    final n = nonce ?? b64uEncode(randomBytes(16));
    final s = stringToSign(
        method: method,
        path: path,
        group: group,
        device: identity.deviceId,
        timestampMs: timestampMs,
        nonce: n,
        body: body);
    final sig = await identity.sign(utf8Bytes(s));
    return {
      headerGroup: group,
      headerDevice: identity.deviceId,
      headerTimestamp: '$timestampMs',
      headerNonce: n,
      headerSignature: b64uEncode(sig),
    };
  }
}

/// Server-side verification with a replay cache of nonces seen inside the
/// skew window. The relay keys rate limits by device and group (verified
/// headers), never by client IP alone (contract 8.5).
class RequestVerifier {
  final int Function() nowMs;
  final Map<String, int> _seen = {};
  RequestVerifier({int Function()? nowMs}) : nowMs = nowMs ?? (() => DateTime.now().millisecondsSinceEpoch);

  Future<void> verify({
    required String method,
    required String path,
    required Map<String, String> headers,
    required List<int> body,
    required Uint8List? Function(String group, String device) keyOf,
  }) async {
    String h(String k) {
      for (final e in headers.entries) {
        if (e.key.toLowerCase() == k.toLowerCase()) return e.value;
      }
      throw const SyncException(SyncErrorCodes.badSignature, 'missing header');
    }

    final group = h(RequestSigning.headerGroup);
    final device = h(RequestSigning.headerDevice);
    final ts = int.tryParse(h(RequestSigning.headerTimestamp));
    final nonce = h(RequestSigning.headerNonce);
    final Uint8List sig;
    try {
      sig = b64uDecode(h(RequestSigning.headerSignature));
      if (b64uDecode(nonce).length != 16) throw const FormatException('nonce');
    } on FormatException {
      throw const SyncException(SyncErrorCodes.badSignature, 'encoding');
    }
    final now = nowMs();
    if (ts == null || (ts - now).abs() > RequestSigning.maxSkewMs) {
      throw const SyncException(SyncErrorCodes.clockSkew);
    }
    final key = keyOf(group, device);
    if (key == null) throw const SyncException(SyncErrorCodes.unknownDevice);
    final s = RequestSigning.stringToSign(
        method: method, path: path, group: group, device: device, timestampMs: ts, nonce: nonce, body: body);
    if (!await Prims.verify(utf8Bytes(s), sig, key)) {
      throw const SyncException(SyncErrorCodes.badSignature);
    }
    _seen.removeWhere((_, t) => t < now - 2 * RequestSigning.maxSkewMs);
    final k = '$device/$nonce';
    if (_seen.containsKey(k)) throw const SyncException('replayed_request');
    _seen[k] = now;
  }
}
