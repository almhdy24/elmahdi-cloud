import 'dart:typed_data';

import '../model/meta.dart';
import '../model/op.dart';
import '../ids.dart';
import '../schema/spec.dart';

enum BatchStatus {
  /// Written by this replica.
  own,

  /// Received, verified and applied.
  applied,

  /// Waiting for an earlier sequence of the same replica.
  pendingGap,

  /// Author not (yet) in the roster; signature not checked yet.
  pendingDevice,

  /// Group key for its epoch not held yet.
  pendingKey,

  /// Author revoked and sequence beyond the accepted cutoff.
  quarantined,
}

class StoredBatch {
  final String replica;
  final int seq;
  final String device;
  final String hash;
  final Uint8List envelope;
  final BatchStatus status;
  const StoredBatch({
    required this.replica,
    required this.seq,
    required this.device,
    required this.hash,
    required this.envelope,
    required this.status,
  });

  StoredBatch withStatus(BatchStatus s) =>
      StoredBatch(replica: replica, seq: seq, device: device, hash: hash, envelope: envelope, status: s);
}

/// What an app implements over its own SQLite database (contract 2.5).
/// One [SyncStore.transaction] maps to one SQLite transaction; everything
/// the engine does for one received page, one sealing step or one
/// snapshot import happens inside a single call.
abstract class SyncStore {
  Future<T> transaction<T>(Future<T> Function(SyncTxn txn) body);
}

abstract class SyncTxn {
  // ---------------------------------------------------------- key/value
  Future<String?> getState(String key);
  Future<void> setState(String key, String? value);

  // ------------------------------------------------------------ row meta
  Future<RowMeta?> getMeta(String table, String row);
  Future<void> putMeta(String table, String row, RowMeta meta);
  Future<List<(String table, String row, RowMeta meta)>> allMeta();

  // ----------------------------------------------------------------- ops
  /// Stores an op body (own ops awaiting a batch, ledger revisions and
  /// append facts, which snapshots and head changes need).
  Future<void> putOp(SyncOp op, {int? batchSeq});
  Future<SyncOp?> getOp(OpId id);
  Future<List<SyncOp>> unbatchedOps({int limit = 500});
  Future<void> markBatched(List<OpId> ids, int seq);
  Future<List<SyncOp>> allOps();

  // ------------------------------------------------------------- batches
  Future<StoredBatch?> getBatch(String replica, int seq);
  Future<void> putBatch(StoredBatch b);
  Future<void> deleteBatch(String replica, int seq);
  Future<List<StoredBatch>> batchesByStatus(Set<BatchStatus> statuses);

  /// Own and applied batches with seq above [have] (0 when absent), in
  /// (replica, seq) order, at most [limit].
  Future<List<StoredBatch>> batchesAfter(Map<String, int> have, {int limit = 200});

  // ------------------------------------------------------ materialization
  /// Master and settings rows: full winning column values, or null to
  /// delete. Wire values: foreign keys are sync ids (contract 2.4).
  Future<void> materializeRow(TableSpec spec, String row, Map<String, Object?>? fields);

  /// Ledger aggregates: the app moves from [before] to [after] (null =
  /// absent or deleted), including the derived effects (stock movements of
  /// the document, journal postings) through its own document paths.
  Future<void> materializeAggregate(TableSpec spec, String row, Aggregate? before, Aggregate? after);

  /// Append facts, inserted once.
  Future<void> materializeAppend(TableSpec spec, String row, Aggregate fact);

  /// Additive effect of an append fact on a derived column (stock, paid).
  /// Implementations recompute the derived value from all facts, so the
  /// order of arrival does not matter.
  Future<void> applyEffect(AppendEffect effect, String targetRow, num delta);

  /// Additive counters (kind `delta`).
  Future<void> applyDelta(TableSpec spec, String row, Map<String, num> deltas);

  /// Overrides a unique column after collision resolution.
  Future<void> setUniqueValue(TableSpec spec, String row, String column, Object? value);
  Future<List<String>> uniqueRows(String table, String column, String scope, String base);
  Future<void> setUniqueBase(String table, String column, String row, String? scope, String? base);

  // ----------------------------------------------------------- reporting
  /// Inserts or replaces the conflict with the same id.
  Future<void> recordConflict(SyncConflict c);
  Future<void> deleteConflict(String id);
  Future<List<SyncConflict>> conflicts();
  Future<void> log(String level, String code, [String? detail]);

  /// Per-table digest of the materialized synced data, `count:sha256`,
  /// computed over wire-form rows sorted by row id.
  Future<Map<String, String>> digest();

  /// Removes every synced row, meta, op and conflict (snapshot import and
  /// forced resync). Batches and state are kept.
  Future<void> wipeSyncedData();
}
