import 'dart:convert';
import 'dart:typed_data';

import 'bytes.dart';

/// Canonical JSON used for everything that is hashed, signed or encrypted
/// (contract section 4.2).
///
/// * Objects: keys sorted by UTF-16 code units, no duplicates, no
///   whitespace anywhere.
/// * Integers: plain decimal, only inside +/-(2^53 - 1).
/// * Doubles are never written as JSON numbers. A Dart `double` is written
///   as `{"$r":"<repr>"}` where repr is the ECMAScript Number::toString form
///   (integral values below 1e21 without a fraction, `-0` as `0`). NaN and
///   infinities are refused. This keeps SQLite REAL values exact and typed.
/// * Bytes (`Uint8List`) are written as `{"$b":"<base64url, no padding>"}`.
/// * Strings: minimal escaping (`"`, `\`, controls below U+0020 as
///   `\b \f \n \r \t` or `\u00xx`), everything else raw UTF-8; lone
///   surrogates are refused.
/// * The keys `$r` and `$b` are reserved: a plain map may not use them.
class Canonical {
  static const int maxSafeInt = 9007199254740991;
  static const int maxDepth = 32;

  static Uint8List encode(Object? value) => utf8Bytes(encodeString(value));

  static String encodeString(Object? value) {
    final sb = StringBuffer();
    _write(sb, value, 0);
    return sb.toString();
  }

  static void _write(StringBuffer sb, Object? v, int depth) {
    if (depth > maxDepth) throw const FormatException('nesting too deep');
    if (v == null) {
      sb.write('null');
    } else if (v is bool) {
      sb.write(v ? 'true' : 'false');
    } else if (v is int) {
      if (v > maxSafeInt || v < -maxSafeInt) {
        throw FormatException('integer outside the safe range: $v');
      }
      sb.write(v.toString());
    } else if (v is double) {
      sb.write('{"\$r":');
      _writeString(sb, realRepr(v));
      sb.write('}');
    } else if (v is String) {
      _writeString(sb, v);
    } else if (v is Uint8List) {
      sb.write('{"\$b":');
      _writeString(sb, b64uEncode(v));
      sb.write('}');
    } else if (v is List) {
      sb.write('[');
      for (var i = 0; i < v.length; i++) {
        if (i > 0) sb.write(',');
        _write(sb, v[i], depth + 1);
      }
      sb.write(']');
    } else if (v is Map) {
      final keys = <String>[];
      for (final k in v.keys) {
        if (k is! String) throw const FormatException('map key not a string');
        keys.add(k);
      }
      if (keys.contains(r'$r') || keys.contains(r'$b')) {
        throw const FormatException(r'reserved key $r or $b in a map');
      }
      keys.sort();
      sb.write('{');
      for (var i = 0; i < keys.length; i++) {
        if (i > 0) sb.write(',');
        _writeString(sb, keys[i]);
        sb.write(':');
        _write(sb, v[keys[i]], depth + 1);
      }
      sb.write('}');
    } else {
      throw FormatException('type not encodable: ${v.runtimeType}');
    }
  }

  /// ECMAScript Number::toString for finite doubles.
  static String realRepr(double d) {
    if (d.isNaN || d.isInfinite) {
      throw const FormatException('NaN or infinity');
    }
    if (d == 0) return '0';
    if (d == d.truncateToDouble() && d.abs() < 1e21) {
      if (d.abs() <= maxSafeInt) return d.toInt().toString();
      // ECMAScript: shortest round-trip digits, padded with zeros.
      return _expandExponent(d.toString());
    }
    // Dart and ECMAScript agree for non-integral values and |d| >= 1e21.
    return d.toString();
  }

  static String _expandExponent(String s) {
    final neg = s.startsWith('-');
    final body = neg ? s.substring(1) : s;
    final m = RegExp(r'^(\d)(?:\.(\d+))?e\+(\d+)$').firstMatch(body);
    if (m == null) {
      final plain = body.endsWith('.0') ? body.substring(0, body.length - 2) : body;
      return neg ? '-$plain' : plain;
    }
    final digits = m.group(1)! + (m.group(2) ?? '');
    final exp = int.parse(m.group(3)!);
    final out = digits.padRight(exp + 1, '0');
    return neg ? '-$out' : out;
  }

  static void _writeString(StringBuffer sb, String s) {
    sb.write('"');
    final units = s.codeUnits;
    for (var i = 0; i < units.length; i++) {
      final c = units[i];
      if (c >= 0xD800 && c <= 0xDBFF) {
        if (i + 1 >= units.length || units[i + 1] < 0xDC00 || units[i + 1] > 0xDFFF) {
          throw const FormatException('lone surrogate');
        }
        sb.writeCharCode(c);
        sb.writeCharCode(units[++i]);
        continue;
      }
      if (c >= 0xDC00 && c <= 0xDFFF) {
        throw const FormatException('lone surrogate');
      }
      switch (c) {
        case 0x22:
          sb.write(r'\"');
        case 0x5C:
          sb.write(r'\\');
        case 0x08:
          sb.write(r'\b');
        case 0x0C:
          sb.write(r'\f');
        case 0x0A:
          sb.write(r'\n');
        case 0x0D:
          sb.write(r'\r');
        case 0x09:
          sb.write(r'\t');
        default:
          if (c < 0x20) {
            sb.write(r'\u00');
            sb.write(c.toRadixString(16).padLeft(2, '0'));
          } else {
            sb.writeCharCode(c);
          }
      }
    }
    sb.write('"');
  }

  /// Decodes canonical bytes and refuses any input that does not re-encode
  /// to the same bytes (duplicate keys, whitespace, floats, other order).
  static Object? decode(List<int> bytes) {
    final String text;
    try {
      text = utf8.decode(bytes);
    } on FormatException {
      throw const FormatException('not UTF-8');
    }
    final raw = jsonDecode(text);
    final value = _lift(raw, 0);
    final again = encode(value);
    if (!constantTimeEquals(again, bytes)) {
      throw const FormatException('not canonical');
    }
    return value;
  }

  static Object? decodeString(String text) => decode(utf8Bytes(text));

  static Object? _lift(Object? v, int depth) {
    if (depth > maxDepth) throw const FormatException('nesting too deep');
    if (v is double) throw const FormatException('raw JSON float');
    if (v is List) return [for (final e in v) _lift(e, depth + 1)];
    if (v is Map) {
      if (v.length == 1 && v.containsKey(r'$r')) {
        final s = v[r'$r'];
        if (s is! String) throw const FormatException(r'bad $r');
        final d = double.parse(s);
        if (realRepr(d) != s) throw const FormatException(r'non-canonical $r');
        return d;
      }
      if (v.length == 1 && v.containsKey(r'$b')) {
        final s = v[r'$b'];
        if (s is! String) throw const FormatException(r'bad $b');
        return b64uDecode(s);
      }
      return <String, Object?>{
        for (final e in v.entries) e.key as String: _lift(e.value, depth + 1),
      };
    }
    return v;
  }
}

/// Reads a typed field from a decoded canonical map.
T field<T>(Map<String, Object?> m, String key) {
  final v = m[key];
  if (v is! T) {
    throw FormatException('field "$key" missing or not $T');
  }
  return v;
}

Map<String, Object?> asMap(Object? v, [String what = 'object']) {
  if (v is! Map<String, Object?>) throw FormatException('$what is not a map');
  return v;
}
