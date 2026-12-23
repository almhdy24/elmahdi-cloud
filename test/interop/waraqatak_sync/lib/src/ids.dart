import 'encoding/bytes.dart';

/// Identifiers (contract section 2.1).
abstract final class SyncIds {
  static final RegExp id128 = RegExp(r'^[0-9a-f]{32}$');

  /// A fresh 128-bit random id, 32 lower-case hex characters. Used for
  /// replica ids, group ids and row sync ids.
  static String random() => hexEncode(randomBytes(16));

  /// Deterministic row id for rows identified by a natural key (seeded
  /// payment methods, accounts, settings, the single business row, ...), so
  /// two devices that seeded the same row independently converge on one.
  static String natural(String table, String key) => hexEncode(
        sha256(utf8Bytes('waraqatak-sync/v1/natural\u0000$table\u0000$key')).sublist(0, 16),
      );

  static bool isId(String s) => id128.hasMatch(s);
}

/// `<replica>:<counter>`; unique across the group forever.
class OpId implements Comparable<OpId> {
  final String replica;
  final int counter;
  const OpId(this.replica, this.counter);

  factory OpId.parse(String s) {
    final i = s.indexOf(':');
    if (i != 32) throw FormatException('bad op id: $s');
    final r = s.substring(0, 32);
    final c = int.tryParse(s.substring(33));
    if (!SyncIds.isId(r) || c == null || c < 1 || '$c' != s.substring(33)) {
      throw FormatException('bad op id: $s');
    }
    return OpId(r, c);
  }

  @override
  String toString() => '$replica:$counter';

  @override
  bool operator ==(Object other) => other is OpId && other.replica == replica && other.counter == counter;

  @override
  int get hashCode => Object.hash(replica, counter);

  @override
  int compareTo(OpId o) {
    final r = replica.compareTo(o.replica);
    return r != 0 ? r : counter.compareTo(o.counter);
  }
}
