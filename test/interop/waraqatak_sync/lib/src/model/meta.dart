import '../encoding/canonical.dart';
import '../ids.dart';

/// Per-row sync metadata (stored in `sync_rows.meta`, canonical JSON).
class RowMeta {
  /// HLC of the earliest insert (null until an insert was seen).
  String? ins;

  /// HLC of the earliest delete; terminal.
  String? del;

  /// Master/settings: winning value and its HLC per column.
  final Map<String, Object?> fv;
  final Map<String, String> fc;

  /// Ledger: revision tree skeleton, opId -> [hlc, baseOpId or null].
  final Map<String, List<Object?>> revs;

  /// Ledger: current winning revision.
  String? head;

  /// Conflict ids already recorded for this row.
  final Set<String> conf;

  /// Unique columns: column -> [scope, base value].
  final Map<String, List<Object?>> ub;

  RowMeta({
    this.ins,
    this.del,
    Map<String, Object?>? fv,
    Map<String, String>? fc,
    Map<String, List<Object?>>? revs,
    this.head,
    Set<String>? conf,
    Map<String, List<Object?>>? ub,
  })  : fv = fv ?? {},
        fc = fc ?? {},
        revs = revs ?? {},
        conf = conf ?? {},
        ub = ub ?? {};

  bool get live => ins != null && del == null;

  Map<String, Object?> toMap() => {
        if (conf.isNotEmpty) 'conf': (conf.toList()..sort()),
        if (del != null) 'del': del,
        if (fc.isNotEmpty) 'fc': fc,
        if (fv.isNotEmpty) 'fv': fv,
        if (head != null) 'head': head,
        if (ins != null) 'ins': ins,
        if (revs.isNotEmpty) 'revs': revs,
        if (ub.isNotEmpty) 'ub': ub,
      };

  String encode() => Canonical.encodeString(toMap());

  static RowMeta fromMap(Map<String, Object?> m) => RowMeta(
        ins: m['ins'] as String?,
        del: m['del'] as String?,
        fv: m['fv'] == null ? null : Map<String, Object?>.of(asMap(m['fv'])),
        fc: m['fc'] == null ? null : {for (final e in asMap(m['fc']).entries) e.key: e.value as String},
        revs: m['revs'] == null
            ? null
            : {
                for (final e in asMap(m['revs']).entries) e.key: List<Object?>.of(e.value as List<Object?>),
              },
        head: m['head'] as String?,
        conf: m['conf'] == null ? null : {for (final c in m['conf'] as List<Object?>) c as String},
        ub: m['ub'] == null
            ? null
            : {
                for (final e in asMap(m['ub']).entries) e.key: List<Object?>.of(e.value as List<Object?>),
              },
      );

  static RowMeta decode(String s) => fromMap(asMap(Canonical.decodeString(s)));

  RowMeta copy() => RowMeta.fromMap(asMap(Canonical.decodeString(encode())));
}

/// Materialized content of a ledger revision or an append fact.
class Aggregate {
  final Map<String, Object?> fields;
  final Map<String, List<Map<String, Object?>>> children;
  const Aggregate(this.fields, [this.children = const {}]);

  Map<String, Object?> toPatch() => {
        'f': fields,
        if (children.isNotEmpty) 'c': children,
      };
}

/// A recorded conflict (contract 5.4). Identical on every replica that saw
/// the same ops, because ids and content derive from the ops only.
class SyncConflict {
  final String id;
  final String table;
  final String row;
  final String kind;
  final Map<String, Object?> detail;
  const SyncConflict(this.id, this.table, this.row, this.kind, this.detail);

  Map<String, Object?> toMap() => {'d': detail, 'id': id, 'k': kind, 't': table, 'w': row};

  static SyncConflict fromMap(Map<String, Object?> m) => SyncConflict(
        field<String>(m, 'id'),
        field<String>(m, 't'),
        field<String>(m, 'w'),
        field<String>(m, 'k'),
        asMap(m['d']),
      );
}

abstract final class ConflictKinds {
  /// Two edits of the same document from the same base: the loser is kept
  /// here as a conflict copy, never merged.
  static const concurrentEdit = 'concurrent_edit';
  static const editAfterDelete = 'edit_after_delete';
  static const updateAfterDelete = 'update_after_delete';
  static const uniqueCollision = 'unique_collision';
  static const illegalOp = 'illegal_op';
  static const illegalField = 'illegal_field';
  static const notWhitelisted = 'setting_not_whitelisted';
  static const unknownTable = 'unknown_table';
  static const primaryOnly = 'primary_only';
  static const duplicateFact = 'duplicate_fact';
  static const rosterRejected = 'roster_rejected';
  static const overCap = 'device_over_cap';
  static const seriesCollision = 'series_collision';
}

String conflictId(String kind, OpId op, [String extra = '']) => '$kind/$op${extra.isEmpty ? '' : '/$extra'}';
