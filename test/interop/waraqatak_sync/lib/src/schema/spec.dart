/// Sync classes (contract section 1).
enum SyncClass {
  /// Business documents kept as whole-aggregate revisions (header plus child
  /// lines). Concurrent edits never merge: one revision wins by a
  /// deterministic rule, the others become conflict copies.
  ledger,

  /// Immutable facts: inserted once, never updated or deleted by sync.
  /// Their effects on derived values (stock, paid) are additive.
  append,

  /// Reference data: last writer wins per field (by HLC). Deletes are
  /// terminal tombstones.
  master,

  /// `app_settings` rows on the whitelist only: last writer wins per key.
  settings,
}

/// How a unique column is kept unique when two devices produced the same
/// value: the row with the smaller (insert HLC, row id) keeps the value;
/// every other row gets the value transformed. Never triggered by
/// per-replica document numbering; it is the safety net.
enum UniqueStrategy {
  /// Value + `~` + first six characters of the row id (display only).
  suffix,

  /// Value set to NULL.
  clear,
}

class UniqueSpec {
  final String column;

  /// Other columns that scope the uniqueness, e.g. `type` for document
  /// numbers.
  final List<String> scope;
  final UniqueStrategy strategy;
  const UniqueSpec(this.column, this.strategy, {this.scope = const []});
}

/// Additive effect of an append row on a derived column of another table.
class AppendEffect {
  final String sourceColumn;
  final String refColumn;
  final String targetTable;
  final String targetColumn;
  const AppendEffect({
    required this.sourceColumn,
    required this.refColumn,
    required this.targetTable,
    required this.targetColumn,
  });
}

class ChildSpec {
  final String table;

  /// Column in the child that points at the parent's local integer id.
  final String parentColumn;
  final Map<String, String> refs;
  final List<String> local;
  final String cite;
  const ChildSpec({
    required this.table,
    required this.parentColumn,
    this.refs = const {},
    this.local = const ['id'],
    required this.cite,
  });
}

class TableSpec {
  final String table;
  final SyncClass cls;

  /// Columns never sent: computed on every device from synced facts.
  final List<String> derived;

  /// Columns that stay on the device (local integer ids, device pointers).
  final List<String> local;

  /// Integer foreign keys, translated to the target row's sync id on the
  /// wire and back to a local id on apply.
  final Map<String, String> refs;

  /// Text columns that embed local ids (need custom translation).
  final Map<String, String> embeddedRefs;

  /// Columns holding a file name whose content travels as an attachment.
  final List<String> attachments;
  final List<ChildSpec> children;
  final List<UniqueSpec> uniques;
  final List<AppendEffect> effects;

  /// Columns changed only through additive `delta` ops.
  final List<String> counters;

  /// Natural key columns: the row id is SyncIds.natural(table, key).
  final List<String> naturalKey;

  /// Only rows matching this SQL condition take part in sync.
  final String? filter;

  /// True when the table already has a TEXT primary key and gets no
  /// `sync_id` column (its row id is derived from that key).
  final bool textPrimaryKey;

  /// v1: only the primary device may write these tables; other devices get
  /// them read-only (contract 5.6).
  final bool primaryOnly;

  /// file:line of the CREATE TABLE in waraqatak-main (identical on the
  /// Windows branch).
  final String cite;
  final String note;

  const TableSpec({
    required this.table,
    required this.cls,
    this.derived = const [],
    this.local = const ['id'],
    this.refs = const {},
    this.embeddedRefs = const {},
    this.attachments = const [],
    this.children = const [],
    this.uniques = const [],
    this.effects = const [],
    this.counters = const [],
    this.naturalKey = const [],
    this.filter,
    this.textPrimaryKey = false,
    this.primaryOnly = false,
    required this.cite,
    this.note = '',
  });

  bool get hasSyncIdColumn => !textPrimaryKey;
}

class NeverSyncSpec {
  final String table;
  final String reason;
  final String cite;
  const NeverSyncSpec(this.table, this.reason, this.cite);
}

class SettingSpec {
  final String key;
  final String cite;
  final String note;
  const SettingSpec(this.key, this.cite, [this.note = '']);
}

class SchemaSpec {
  final int version;
  final List<TableSpec> tables;
  final List<NeverSyncSpec> neverSync;
  final List<SettingSpec> settingsWhitelist;

  /// Prefix patterns for whitelisted settings families (e.g. alert flags).
  final List<String> settingsWhitelistPatterns;

  const SchemaSpec({
    required this.version,
    required this.tables,
    required this.neverSync,
    required this.settingsWhitelist,
    this.settingsWhitelistPatterns = const [],
  });

  TableSpec? operator [](String table) {
    for (final t in tables) {
      if (t.table == table) return t;
    }
    return null;
  }

  /// The aggregate root whose revision contains [childTable], if any.
  TableSpec? parentOf(String childTable) {
    for (final t in tables) {
      for (final c in t.children) {
        if (c.table == childTable) return t;
      }
    }
    return null;
  }

  bool isSettingAllowed(String key) {
    if (settingsWhitelist.any((s) => s.key == key)) return true;
    return settingsWhitelistPatterns.any((p) => RegExp(p).hasMatch(key));
  }

  Iterable<String> get allSyncedTableNames sync* {
    for (final t in tables) {
      yield t.table;
      for (final c in t.children) {
        yield c.table;
      }
    }
  }
}
