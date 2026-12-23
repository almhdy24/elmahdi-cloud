import 'dart:typed_data';

import '../clock/hlc.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import '../ids.dart';
import '../version.dart';

enum OpKind { insert, update, delete, delta }

final RegExp tableNamePattern = RegExp(r'^_?[a-z][a-z0-9_]{0,62}$');
final RegExp columnNamePattern = RegExp(r'^[a-z][a-z0-9_]{0,62}$');

/// One change to one row (contract section 4.1).
///
/// Patch layout:
/// * insert / update: `{"f": {column: value}, "c": {childTable: [row]}}`;
///   `c` only for ledger aggregates, each child row carries its own `id`.
/// * delta: `{"f": {column: number}}` (additive, commutative).
/// * delete: `{}` or, for roster revocations, `{"f": {...}}`.
///
/// `base` is set on ledger revisions: the op id of the revision this one
/// was edited from.
class SyncOp {
  final OpId id;
  final Hlc hlc;
  final String table;
  final String row;
  final OpKind kind;
  final Map<String, Object?> patch;
  final OpId? base;
  final int schema;
  final int epoch;

  SyncOp({
    required this.id,
    required this.hlc,
    required this.table,
    required this.row,
    required this.kind,
    required this.patch,
    this.base,
    this.schema = syncSchemaVersion,
    required this.epoch,
  });

  Map<String, Object?> get fields => (patch['f'] as Map<String, Object?>?) ?? const {};

  Map<String, List<Map<String, Object?>>> get children {
    final c = patch['c'] as Map<String, Object?>?;
    if (c == null) return const {};
    return {
      for (final e in c.entries) e.key: [for (final r in e.value as List<Object?>) r as Map<String, Object?>],
    };
  }

  Map<String, Object?> toMap() => {
        if (base != null) 'b': base.toString(),
        'c': id.counter,
        'e': epoch,
        'h': hlc.toString(),
        'k': kind.name,
        'p': patch,
        'r': id.replica,
        's': schema,
        't': table,
        'w': row,
      };

  Uint8List encode() => Canonical.encode(toMap());

  static SyncOp fromMap(Map<String, Object?> m) {
    const keys = {'b', 'c', 'e', 'h', 'k', 'p', 'r', 's', 't', 'w'};
    for (final k in m.keys) {
      if (!keys.contains(k)) throw FormatException('unknown op field $k');
    }
    final kindName = field<String>(m, 'k');
    final kind = OpKind.values.where((k) => k.name == kindName);
    if (kind.isEmpty) throw FormatException('unknown op kind $kindName');
    final op = SyncOp(
      id: OpId(field<String>(m, 'r'), field<int>(m, 'c')),
      hlc: Hlc.parse(field<String>(m, 'h')),
      table: field<String>(m, 't'),
      row: field<String>(m, 'w'),
      kind: kind.first,
      patch: asMap(m['p'], 'patch'),
      base: m['b'] == null ? null : OpId.parse(field<String>(m, 'b')),
      schema: field<int>(m, 's'),
      epoch: field<int>(m, 'e'),
    );
    op.validate();
    return op;
  }

  /// Structural validation; policy checks live in the engine.
  void validate() {
    void bad(String why) => throw SyncException(SyncErrorCodes.badEnvelope, 'op ${id.toString()}: $why');
    if (!SyncIds.isId(id.replica) || id.counter < 1) bad('id');
    if (hlc.node != id.replica) bad('hlc node is not the replica');
    if (!tableNamePattern.hasMatch(table)) bad('table name');
    if (!SyncIds.isId(row)) bad('row id');
    if (epoch < 0) bad('epoch');
    for (final k in patch.keys) {
      if (k != 'f' && k != 'c') bad('patch key $k');
    }
    final f = patch['f'];
    if (f != null) {
      if (f is! Map<String, Object?>) bad('patch.f');
      for (final e in (f as Map<String, Object?>).entries) {
        if (!columnNamePattern.hasMatch(e.key)) bad('column ${e.key}');
        if (kind == OpKind.delta && e.value is! num) bad('delta not numeric');
      }
    }
    final c = patch['c'];
    if (c != null) {
      if (kind != OpKind.insert && kind != OpKind.update) bad('children on $kind');
      if (c is! Map<String, Object?>) bad('patch.c');
      for (final e in (c as Map<String, Object?>).entries) {
        if (!tableNamePattern.hasMatch(e.key)) bad('child table');
        final rows = e.value;
        if (rows is! List) bad('child rows');
        for (final r in rows as List) {
          if (r is! Map<String, Object?>) bad('child row');
          final id = (r as Map<String, Object?>)['id'];
          if (id is! String || !SyncIds.isId(id)) bad('child row id');
          for (final k in r.keys) {
            if (k != 'id' && !columnNamePattern.hasMatch(k)) bad('child column $k');
          }
        }
      }
    }
    if (base != null && kind != OpKind.update) bad('base on $kind');
    if (encode().length > maxOpBytes) {
      throw SyncException(SyncErrorCodes.tooLarge, 'op larger than $maxOpBytes bytes');
    }
  }
}
