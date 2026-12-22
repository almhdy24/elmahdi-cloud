import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:crypto/crypto.dart' as c;

/// Byte helpers shared by every module. All encodings are strict: a decoder
/// refuses anything a matching encoder would not have produced.

final Random _secure = Random.secure();
Random? _override;

/// Tests only: makes every random byte reproducible (simulator seeds).
/// Never call this in an app.
void setRandomSourceForTesting(Random? r) => _override = r;

Uint8List randomBytes(int n) {
  final src = _override ?? _secure;
  final out = Uint8List(n);
  for (var i = 0; i < n; i++) {
    out[i] = src.nextInt(256);
  }
  return out;
}

const _hexDigits = '0123456789abcdef';

String hexEncode(List<int> bytes) {
  final sb = StringBuffer();
  for (final b in bytes) {
    sb
      ..write(_hexDigits[(b >> 4) & 0xf])
      ..write(_hexDigits[b & 0xf]);
  }
  return sb.toString();
}

final RegExp _lowerHex = RegExp(r'^(?:[0-9a-f]{2})*$');

Uint8List hexDecode(String s) {
  if (!_lowerHex.hasMatch(s)) {
    throw const FormatException('not lower-case hex');
  }
  final out = Uint8List(s.length ~/ 2);
  for (var i = 0; i < out.length; i++) {
    out[i] = int.parse(s.substring(i * 2, i * 2 + 2), radix: 16);
  }
  return out;
}

/// base64url without padding (RFC 4648 section 5).
String b64uEncode(List<int> bytes) => base64Url.encode(bytes).replaceAll('=', '');

final RegExp _b64u = RegExp(r'^[A-Za-z0-9_-]*$');

Uint8List b64uDecode(String s) {
  if (!_b64u.hasMatch(s) || s.length % 4 == 1) {
    throw const FormatException('not base64url');
  }
  final padded = s + '=' * ((4 - s.length % 4) % 4);
  final out = base64Url.decode(padded);
  if (b64uEncode(out) != s) {
    throw const FormatException('non-canonical base64url');
  }
  return out;
}

const _b32Alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/// RFC 4648 base32, upper case, no padding. Fits the QR alphanumeric mode.
String b32Encode(List<int> bytes) {
  final sb = StringBuffer();
  var buffer = 0;
  var bits = 0;
  for (final b in bytes) {
    buffer = (buffer << 8) | b;
    bits += 8;
    while (bits >= 5) {
      sb.write(_b32Alphabet[(buffer >> (bits - 5)) & 31]);
      bits -= 5;
    }
    buffer &= (1 << bits) - 1;
  }
  if (bits > 0) sb.write(_b32Alphabet[(buffer << (5 - bits)) & 31]);
  return sb.toString();
}

Uint8List b32Decode(String s) {
  final out = <int>[];
  var buffer = 0;
  var bits = 0;
  for (final ch in s.codeUnits) {
    final v = _b32Alphabet.indexOf(String.fromCharCode(ch));
    if (v < 0) throw const FormatException('not base32');
    buffer = (buffer << 5) | v;
    bits += 5;
    if (bits >= 8) {
      out.add((buffer >> (bits - 8)) & 0xff);
      bits -= 8;
    }
    buffer &= (1 << bits) - 1;
  }
  final result = Uint8List.fromList(out);
  if (b32Encode(result) != s) {
    throw const FormatException('non-canonical base32');
  }
  return result;
}

Uint8List sha256(List<int> data) => Uint8List.fromList(c.sha256.convert(data).bytes);

String sha256Hex(List<int> data) => c.sha256.convert(data).toString();

Uint8List hmacSha256(List<int> key, List<int> data) => Uint8List.fromList(c.Hmac(c.sha256, key).convert(data).bytes);

Uint8List utf8Bytes(String s) => Uint8List.fromList(utf8.encode(s));

/// Constant-time comparison for MACs, tokens and digests.
bool constantTimeEquals(List<int> a, List<int> b) {
  if (a.length != b.length) return false;
  var diff = 0;
  for (var i = 0; i < a.length; i++) {
    diff |= a[i] ^ b[i];
  }
  return diff == 0;
}

Uint8List concatBytes(List<List<int>> parts) {
  final n = parts.fold<int>(0, (a, p) => a + p.length);
  final out = Uint8List(n);
  var o = 0;
  for (final p in parts) {
    out.setRange(o, o + p.length, p);
    o += p.length;
  }
  return out;
}
