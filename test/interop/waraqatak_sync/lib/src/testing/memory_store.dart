import 'dart:typed_data';

import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../ids.dart';
import '../model/meta.dart';
import '../model/op.dart';
import '../schema/spec.dart';
import '../store/store.dart';

/// Domain behaviour plugged into [MemoryStore] (the simulator's stand-in
/// for the apps' document, stock and payment code).
abstract class MemoryDomain {
  void onAggregate(MemoryDb db, TableSpec spec, String row, Aggregate? before, Aggregate? after) {}
  void onEffect(MemoryDb db, AppendEffect effect, String target, num delta) {}
  void onDelta(MemoryDb db, TableSpec spec, String row, Map<String, num> deltas) {}
}

class NoDomain extends MemoryDomain {}

class MemoryDb {
  Map<String, String> state = {};
  Map<String, String> meta = {};
  Map<String, (Uint8List, int?)> ops = {};
  Map<String, StoredBatch> batches = {};
  Map<String, Map<String, Map<String, Object?>>> rows = {};
  Map<String, String> conflicts = {};
  Map<String, String> uniqueOf = {};
  List<String> log = [];

  /// Domain-maintained derived values, e.g. derived['stock'][productRow].
  Map<String, Map<String, num>> derived = {};

  MemoryDb clone() {
    final c = MemoryDb()
      ..state = Map.of(state)
      ..meta = Map.of(meta)
      ..ops = Map.of(ops)
      ..batches = Map.of(batches)
      ..conflicts = Map.of(conflicts)
      ..uniqueOf = Map.of(uniqueOf)
      ..log = List.of(log)
      ..derived = {for (final e in derived.entries) e.key: Map.of(e.value)};
    c.rows = {
      for (final t in rows.entries) t.key: {for (final r in t.value.entries) r.key: _deepCopy(r.value)},
    };
    return c;
  }
}

Map<String, Object?> _deepCopy(Map<String, Object?> m) => asMap(Canonical.decode(Canonical.encode(m)));

/// In-memory [SyncStore]: every transaction works on a copy that replaces
/// the database only on success, so a failure (or an injected crash)
/// leaves no partial state, like a SQLite rollback.
class MemoryStore implements SyncStore {
  MemoryDb db = MemoryDb();
  final SchemaSpec schema;
  final MemoryDomain domain;

  /// Throws inside the next transactions once this many store calls ran
  /// (crash injection). Null disables it.
  int? crashAfterCalls;
  int _calls = 0;

  MemoryStore(this.schema, {MemoryDomain? domain}) : domain = domain ?? NoDomain();

  bool _busy = false;

  @override
  Future<T> transaction<T>(Future<T> Function(SyncTxn txn) body) async {
    if (_busy) throw StateError('nested transaction');
    _busy = true;
    try {
      final work = db.clone();
      final result = await body(_MemoryTxn(this, work));
      db = work;
      return result;
    } finally {
      _busy = false;
    }
  }

  void _tick() {
    final c = crashAfterCalls;
    if (c == null) return;
    if (++_calls > c) {
      crashAfterCalls = null;
      _calls = 0;
      throw const SimulatedCrash();
    }
  }
}

class SimulatedCrash implements Exception {
  const SimulatedCrash();
  @override
  String toString() => 'SimulatedCrash';
}

String _k(String a, Object b) => '$a\u0000$b';

class _MemoryTxn implements SyncTxn {
  final MemoryStore s;
  final MemoryDb db;
  _MemoryTxn(this.s, this.db);

  @override
  Future<String?> getState(String key) async {
    s._tick();
    return db.state[key];
  }

  @override
  Future<void> setState(String key, String? value) async {
    s._tick();
    if (value == null) {
      db.state.remove(key);
    } else {
      db.state[key] = value;
    }
  }

  @override
  Future<RowMeta?> getMeta(String table, String row) async {
    s._tick();
    final m = db.meta[_k(table, row)];
    return m == null ? null : RowMeta.decode(m);
  }

  @override
  Future<void> putMeta(String table, String row, RowMeta meta) async {
    s._tick();
    db.meta[_k(table, row)] = meta.encode();
  }

  @override
  Future<List<(String, String, RowMeta)>> allMeta() async => [
        for (final e in db.meta.entries) (e.key.split('\u0000')[0], e.key.split('\u0000')[1], RowMeta.decode(e.value)),
      ];

  @override
  Future<void> putOp(SyncOp op, {int? batchSeq}) async {
    s._tick();
    final prev = db.ops[op.id.toString()];
    db.ops[op.id.toString()] = (op.encode(), batchSeq ?? prev?.$2);
  }

  @override
  Future<SyncOp?> getOp(OpId id) async {
    final o = db.ops[id.toString()];
    return o == null ? null : SyncOp.fromMap(asMap(Canonical.decode(o.$1)));
  }

  @override
  Future<List<SyncOp>> unbatchedOps({int limit = 500}) async {
    final out = <SyncOp>[];
    for (final e in db.ops.entries) {
      if (e.value.$2 != null) continue;
      out.add(SyncOp.fromMap(asMap(Canonical.decode(e.value.$1))));
    }
    out.sort((a, b) => a.id.counter.compareTo(b.id.counter));
    return out.take(limit).toList();
  }

  @override
  Future<void> markBatched(List<OpId> ids, int seq) async {
    s._tick();
    for (final id in ids) {
      final o = db.ops[id.toString()];
      if (o != null) db.ops[id.toString()] = (o.$1, seq);
    }
  }

  @override
  Future<List<SyncOp>> allOps() async => [
        for (final o in db.ops.values) SyncOp.fromMap(asMap(Canonical.decode(o.$1))),
      ];

  @override
  Future<StoredBatch?> getBatch(String replica, int seq) async => db.batches[_k(replica, seq)];

  @override
  Future<void> putBatch(StoredBatch b) async {
    s._tick();
    db.batches[_k(b.replica, b.seq)] = b;
  }

  @override
  Future<void> deleteBatch(String replica, int seq) async {
    db.batches.remove(_k(replica, seq));
  }

  @override
  Future<List<StoredBatch>> batchesByStatus(Set<BatchStatus> statuses) async => [
        for (final b in db.batches.values)
          if (statuses.contains(b.status)) b
      ];

  @override
  Future<List<StoredBatch>> batchesAfter(Map<String, int> have, {int limit = 200}) async {
    final out = [
      for (final b in db.batches.values)
        if ((b.status == BatchStatus.own || b.status == BatchStatus.applied) && b.seq > (have[b.replica] ?? 0)) b,
    ]..sort((a, b) => a.replica != b.replica ? a.replica.compareTo(b.replica) : a.seq.compareTo(b.seq));
    return out.take(limit).toList();
  }

  Map<String, Map<String, Object?>> _table(String t) => db.rows.putIfAbsent(t, () => {});

  @override
  Future<void> materializeRow(TableSpec spec, String row, Map<String, Object?>? fields) async {
    s._tick();
    if (fields == null) {
      _table(spec.table).remove(row);
    } else {
      _table(spec.table)[row] = _deepCopy(fields);
    }
  }

  Map<String, Object?> _aggRow(Aggregate a) => _deepCopy({
        ...a.fields,
        if (a.children.isNotEmpty) '_c': a.children,
      });

  @override
  Future<void> materializeAggregate(TableSpec spec, String row, Aggregate? before, Aggregate? after) async {
    s._tick();
    if (after == null) {
      _table(spec.table).remove(row);
    } else {
      _table(spec.table)[row] = _aggRow(after);
    }
    s.domain.onAggregate(db, spec, row, before, after);
  }

  @override
  Future<void> materializeAppend(TableSpec spec, String row, Aggregate fact) async {
    s._tick();
    _table(spec.table)[row] = _aggRow(fact);
  }

  @override
  Future<void> applyEffect(AppendEffect effect, String targetRow, num delta) async {
    s._tick();
    s.domain.onEffect(db, effect, targetRow, delta);
  }

  @override
  Future<void> applyDelta(TableSpec spec, String row, Map<String, num> deltas) async {
    s._tick();
    s.domain.onDelta(db, spec, row, deltas);
  }

  @override
  Future<void> setUniqueValue(TableSpec spec, String row, String column, Object? value) async {
    final r = _table(spec.table)[row];
    if (r != null) r[column] = value;
  }

  @override
  Future<List<String>> uniqueRows(String table, String column, String scope, String base) async {
    final want = Canonical.encodeString([scope, base]);
    return [
      for (final e in db.uniqueOf.entries)
        if (e.value == want && e.key.startsWith(_k(table, column))) e.key.split('\u0000')[2],
    ];
  }

  @override
  Future<void> setUniqueBase(String table, String column, String row, String? scope, String? base) async {
    final key = '${_k(table, column)}\u0000$row';
    if (base == null) {
      db.uniqueOf.remove(key);
    } else {
      db.uniqueOf[key] = Canonical.encodeString([scope, base]);
    }
  }

  @override
  Future<void> recordConflict(SyncConflict c) async {
    db.conflicts[c.id] = Canonical.encodeString(c.toMap());
  }

  @override
  Future<void> deleteConflict(String id) async {
    db.conflicts.remove(id);
  }

  @override
  Future<List<SyncConflict>> conflicts() async => [
        for (final c in db.conflicts.values) SyncConflict.fromMap(asMap(Canonical.decodeString(c))),
      ];

  @override
  Future<void> log(String level, String code, [String? detail]) async {
    db.log.add('$level $code ${detail ?? ''}');
  }

  @override
  Future<Map<String, String>> digest() async {
    final out = <String, String>{};
    for (final t in s.schema.tables) {
      final rows = db.rows[t.table] ?? {};
      final ids = rows.keys.toList()..sort();
      final enc = Canonical.encode([
        for (final id in ids) [id, rows[id]],
      ]);
      out[t.table] = '${ids.length}:${sha256Hex(enc)}';
    }
    final cids = db.conflicts.keys.where((k) => !k.startsWith('roster')).toList()..sort();
    out['_conflicts'] = '${cids.length}:${sha256Hex(utf8Bytes(cids.join('\n')))}';
    for (final d in (db.derived.keys.toList()..sort())) {
      final m = db.derived[d]!;
      final keys = m.keys.where((k) => m[k] != 0).toList()..sort();
      out['_derived_$d'] = sha256Hex(Canonical.encode([
        for (final k in keys) [k, _round(m[k]!)],
      ]));
    }
    return out;
  }

  @override
  Future<void> wipeSyncedData() async {
    s._tick();
    db.rows.clear();
    db.meta.clear();
    db.ops.clear();
    db.conflicts.clear();
    db.uniqueOf.clear();
    db.derived.clear();
  }
}

/// Derived values compared across replicas are rounded to 1e-6 (money and
/// quantities are REAL in the apps; contract 5.7).
double _round(num v) => (v * 1e6).roundToDouble() / 1e6;

/// Natural row ids helper for tests.
String naturalRow(String table, String key) => SyncIds.natural(table, key);
