// Copied from waraqatak-sync packages/waraqatak_sync/test/support/sim_domain.dart (test support, not part of the package lib).
import 'package:waraqatak_sync/testing.dart';
import 'package:waraqatak_sync/waraqatak_sync.dart';

/// Stand-in for the apps' document, stock and payment code: keeps stock
/// and paid incrementally, like the apps do, so tests can compare them with
/// values recomputed from scratch.
class SimDomain extends MemoryDomain {
  static num docEffect(Aggregate? a, String product) {
    if (a == null) return 0;
    final status = a.fields['status'];
    if (status == 'cancelled' || status == 'draft') return 0;
    final sign = switch (a.fields['type']) {
      'invoice' => -1,
      'purchase' => 1,
      _ => 0,
    };
    num q = 0;
    for (final l in a.children['document_items'] ?? const <Map<String, Object?>>[]) {
      if (l['product_id'] == product) q += (l['quantity'] as num);
    }
    return sign * q;
  }

  static Set<String> products(Aggregate? a) => {
        for (final l in a?.children['document_items'] ?? const <Map<String, Object?>>[])
          if (l['product_id'] is String) l['product_id'] as String,
      };

  @override
  void onAggregate(MemoryDb db, TableSpec spec, String row, Aggregate? before, Aggregate? after) {
    if (spec.table != 'documents') return;
    final stock = db.derived.putIfAbsent('stock', () => {});
    for (final p in {...products(before), ...products(after)}) {
      stock[p] = (stock[p] ?? 0) + docEffect(after, p) - docEffect(before, p);
    }
  }

  @override
  void onEffect(MemoryDb db, AppendEffect effect, String target, num delta) {
    final key = effect.targetTable == 'products' ? 'stock' : 'paid';
    final m = db.derived.putIfAbsent(key, () => {});
    m[target] = (m[target] ?? 0) + delta;
  }
}

Aggregate aggregateOfRow(Map<String, Object?> row) {
  final f = Map<String, Object?>.of(row)..remove('_c');
  final c = row['_c'] as Map<String, Object?>?;
  return Aggregate(f, {
    if (c != null)
      for (final e in c.entries) e.key: [for (final r in e.value as List<Object?>) r as Map<String, Object?>],
  });
}

/// Recomputes stock and paid from scratch on one replica.
(Map<String, num>, Map<String, num>) recompute(MemoryDb db) {
  final stock = <String, num>{};
  final paid = <String, num>{};
  for (final m in (db.rows['stock_movements'] ?? {}).values) {
    final p = m['product_id'] as String;
    stock[p] = (stock[p] ?? 0) + (m['quantity'] as num);
  }
  for (final d in (db.rows['documents'] ?? {}).values) {
    final a = aggregateOfRow(d);
    for (final p in SimDomain.products(a)) {
      stock[p] = (stock[p] ?? 0) + SimDomain.docEffect(a, p);
    }
  }
  for (final m in (db.rows['document_payments'] ?? {}).values) {
    final d = m['document_id'] as String;
    paid[d] = (paid[d] ?? 0) + (m['amount'] as num);
  }
  return (stock, paid);
}
