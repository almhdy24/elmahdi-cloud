import 'spec.dart';

/// Generates the one additive migration both apps run (contract 2.3). The
/// generated text is committed as conformance/migration_v1.sql and CI
/// fails when it drifts from this generator.
///
/// Rules for the apps:
/// * Run every `ALTER TABLE ... ADD COLUMN` only when the column is missing
///   (PRAGMA table_info), like `_addColumnIfMissing`
///   (lib/database/database_helper_schema.dart:348). Every other statement
///   is idempotent as written.
/// * Run the Dart natural-key backfill (SyncIds.natural) before the random
///   backfill statements.
/// * Run `postOpenStatements` on every open (resets the apply flag).
class SyncMigration {
  final SchemaSpec spec;
  const SyncMigration(this.spec);

  static const String nowSql = "strftime('%Y-%m-%dT%H:%M:%f', 'now')";
  static const String notApplyingSql = 'COALESCE((SELECT applying FROM sync_context WHERE id = 1), 0) = 0';

  /// Sync bookkeeping tables. None of them is part of a .waraq backup.
  List<String> get bookkeepingTables => const [
        '''CREATE TABLE IF NOT EXISTS sync_state (
  key TEXT PRIMARY KEY,
  value TEXT
)''',
        '''CREATE TABLE IF NOT EXISTS sync_context (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  applying INTEGER NOT NULL DEFAULT 0
)''',
        '''CREATE TABLE IF NOT EXISTS sync_dirty (
  tbl TEXT NOT NULL,
  pk TEXT NOT NULL,
  op TEXT NOT NULL CHECK (op IN ('u', 'd')),
  sync_id TEXT,
  marked_at TEXT NOT NULL,
  PRIMARY KEY (tbl, pk)
)''',
        '''CREATE TABLE IF NOT EXISTS sync_rows (
  tbl TEXT NOT NULL,
  row_id TEXT NOT NULL,
  meta TEXT NOT NULL,
  PRIMARY KEY (tbl, row_id)
)''',
        '''CREATE TABLE IF NOT EXISTS sync_unique (
  tbl TEXT NOT NULL,
  col TEXT NOT NULL,
  scope TEXT NOT NULL,
  base TEXT NOT NULL,
  row_id TEXT NOT NULL,
  PRIMARY KEY (tbl, col, row_id)
)''',
        'CREATE INDEX IF NOT EXISTS idx_sync_unique_value ON sync_unique(tbl, col, scope, base)',
        '''CREATE TABLE IF NOT EXISTS sync_ops (
  op_id TEXT PRIMARY KEY,
  tbl TEXT NOT NULL,
  row_id TEXT NOT NULL,
  hlc TEXT NOT NULL,
  kind TEXT NOT NULL,
  body BLOB NOT NULL,
  batch_seq INTEGER
)''',
        'CREATE INDEX IF NOT EXISTS idx_sync_ops_row ON sync_ops(tbl, row_id)',
        'CREATE INDEX IF NOT EXISTS idx_sync_ops_unbatched ON sync_ops(batch_seq) WHERE batch_seq IS NULL',
        '''CREATE TABLE IF NOT EXISTS sync_batches (
  replica TEXT NOT NULL,
  seq INTEGER NOT NULL,
  device TEXT NOT NULL,
  hash TEXT NOT NULL,
  envelope BLOB NOT NULL,
  status TEXT NOT NULL,
  received_at TEXT NOT NULL,
  PRIMARY KEY (replica, seq)
)''',
        'CREATE INDEX IF NOT EXISTS idx_sync_batches_status ON sync_batches(status)',
        '''CREATE TABLE IF NOT EXISTS sync_peers (
  peer_id TEXT PRIMARY KEY,
  kind TEXT NOT NULL,
  state TEXT NOT NULL
)''',
        '''CREATE TABLE IF NOT EXISTS sync_conflicts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  conflict_id TEXT NOT NULL UNIQUE,
  tbl TEXT NOT NULL,
  row_id TEXT NOT NULL,
  kind TEXT NOT NULL,
  detail TEXT NOT NULL,
  created_at TEXT NOT NULL,
  resolved_at TEXT
)''',
        '''CREATE TABLE IF NOT EXISTS sync_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  at TEXT NOT NULL,
  level TEXT NOT NULL,
  code TEXT NOT NULL,
  detail TEXT
)''',
        'INSERT OR IGNORE INTO sync_context (id, applying) VALUES (1, 0)',
      ];

  List<String> get postOpenStatements => const [
        'UPDATE sync_context SET applying = 0 WHERE id = 1',
      ];

  /// `ADD COLUMN` statements (run only when the column is missing).
  List<String> get addColumns => [
        for (final t in spec.tables) ...[
          if (t.hasSyncIdColumn) 'ALTER TABLE ${t.table} ADD COLUMN sync_id TEXT',
          for (final c in t.children) 'ALTER TABLE ${c.table} ADD COLUMN sync_id TEXT',
        ],
      ];

  List<String> get syncIdIndexes => [
        for (final t in spec.tables) ...[
          if (t.hasSyncIdColumn) _uniqueIndex(t.table),
          for (final c in t.children) _uniqueIndex(c.table),
        ],
      ];

  String _uniqueIndex(String table) => 'CREATE UNIQUE INDEX IF NOT EXISTS idx_${table}_sync_id '
      'ON $table(sync_id) WHERE sync_id IS NOT NULL';

  /// Random ids for rows that have no natural key. Runs after the Dart
  /// natural-key backfill. Idempotent (only NULL ids).
  List<String> get randomBackfill => [
        for (final t in spec.tables) ...[
          if (t.hasSyncIdColumn && !_fullyNatural(t))
            'UPDATE ${t.table} SET sync_id = lower(hex(randomblob(16))) '
                'WHERE sync_id IS NULL${_backfillFilter(t)}',
          for (final c in t.children)
            'UPDATE ${c.table} SET sync_id = lower(hex(randomblob(16))) WHERE sync_id IS NULL',
        ],
      ];

  bool _fullyNatural(TableSpec t) =>
      t.naturalKey.isNotEmpty && t.table != 'expense_categories' || t.table == 'businesses';

  String _backfillFilter(TableSpec t) {
    if (t.table == 'expense_categories') return ' AND code IS NULL';
    if (t.table == 'warehouses') return ' AND id != 1';
    if (t.filter != null) return ' AND ${t.filter}';
    return '';
  }

  String _pk(TableSpec t) => switch (t.table) {
        'accounts' || 'exchange_rates' => 'code',
        'app_settings' => 'key',
        _ => 'id',
      };

  String _syncIdExpr(TableSpec t, String rowAlias) => t.hasSyncIdColumn ? '$rowAlias.sync_id' : 'NULL';

  String _settingsFilter(String alias) {
    final keys = spec.settingsWhitelist.map((s) => "'${s.key}'").join(', ');
    return "($alias.key IN ($keys) OR $alias.key GLOB 'alert_*_enabled')";
  }

  String _when(TableSpec t, String alias) {
    final parts = [notApplyingSql];
    if (t.filter != null) {
      parts.add(t.filter!.replaceAllMapped(RegExp(r'\b([a-z_]+) IS'), (m) => '$alias.${m.group(1)} IS'));
    }
    if (t.cls == SyncClass.settings) parts.add(_settingsFilter(alias));
    return parts.join(' AND ');
  }

  /// Dirty-marking triggers. They never compute ids or ops: the app's sync
  /// sealer reads `sync_dirty` and builds ops in Dart (contract 2.2).
  List<String> get triggers {
    final out = <String>[];
    for (final t in spec.tables) {
      final pk = _pk(t);
      for (final ev in const ['INSERT', 'UPDATE']) {
        out.add('''CREATE TRIGGER IF NOT EXISTS trg_sync_${t.table}_${ev[0].toLowerCase()}
AFTER $ev ON ${t.table}
WHEN ${_when(t, 'NEW')}
BEGIN
  INSERT OR REPLACE INTO sync_dirty (tbl, pk, op, sync_id, marked_at)
  VALUES ('${t.table}', NEW.$pk, 'u', ${_syncIdExpr(t, 'NEW')}, $nowSql);
END''');
      }
      out.add('''CREATE TRIGGER IF NOT EXISTS trg_sync_${t.table}_d
AFTER DELETE ON ${t.table}
WHEN ${_when(t, 'OLD')}
BEGIN
  INSERT OR REPLACE INTO sync_dirty (tbl, pk, op, sync_id, marked_at)
  VALUES ('${t.table}', OLD.$pk, 'd', ${_syncIdExpr(t, 'OLD')}, $nowSql);
END''');
      for (final c in t.children) {
        for (final ev in const ['INSERT', 'UPDATE', 'DELETE']) {
          final alias = ev == 'DELETE' ? 'OLD' : 'NEW';
          // OR IGNORE: a child change never overwrites the parent's own
          // delete mark (cascade order is not relied upon).
          out.add('''CREATE TRIGGER IF NOT EXISTS trg_sync_${c.table}_${ev[0].toLowerCase()}
AFTER $ev ON ${c.table}
WHEN $notApplyingSql
BEGIN
  INSERT OR IGNORE INTO sync_dirty (tbl, pk, op, sync_id, marked_at)
  VALUES ('${t.table}', $alias.${c.parentColumn}, 'u', NULL, $nowSql);
END''');
        }
      }
    }
    return out;
  }

  /// Rollback (contract 2.3.4): drops only what this migration added. The
  /// `sync_id` columns stay (SQLite before 3.35 cannot drop columns; they
  /// are inert without the triggers).
  List<String> get rollback => [
        for (final t in spec.tables) ...[
          for (final ev in const ['i', 'u', 'd']) 'DROP TRIGGER IF EXISTS trg_sync_${t.table}_$ev',
          for (final c in t.children)
            for (final ev in const ['i', 'u', 'd']) 'DROP TRIGGER IF EXISTS trg_sync_${c.table}_$ev',
        ],
        for (final n in const [
          'sync_log',
          'sync_conflicts',
          'sync_peers',
          'sync_batches',
          'sync_ops',
          'sync_unique',
          'sync_rows',
          'sync_dirty',
          'sync_context',
          'sync_state',
        ])
          'DROP TABLE IF EXISTS $n',
      ];

  /// The full script in execution order, for the contract and conformance.
  String render() {
    final sb = StringBuffer()
      ..writeln('-- Waraqatak sync migration, sync schema ${spec.version}.')
      ..writeln('-- Generated by packages/waraqatak_sync/lib/src/schema/migration.dart.')
      ..writeln('-- Do not edit: run tools/gen_conformance.dart.')
      ..writeln()
      ..writeln('-- 1. Bookkeeping tables');
    for (final s in bookkeepingTables) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- 2. sync_id columns (each only when missing)');
    for (final s in addColumns) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- 3. Unique indexes on sync_id');
    for (final s in syncIdIndexes) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- 4. Backfill: Dart natural-key ids first (SyncIds.natural), then:');
    for (final s in randomBackfill) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- 5. Dirty-marking triggers');
    for (final s in triggers) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- 6. On every open');
    for (final s in postOpenStatements) {
      sb.writeln('$s;');
    }
    sb
      ..writeln()
      ..writeln('-- Rollback (not run by the apps; manual recovery only)');
    for (final s in rollback) {
      sb.writeln('-- $s;');
    }
    return sb.toString();
  }
}
