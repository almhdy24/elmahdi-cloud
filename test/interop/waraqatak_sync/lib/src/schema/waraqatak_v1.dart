import 'spec.dart';

/// The Waraqatak data inventory, sync schema 1, read from waraqatak-main at
/// 9e0e076 (dbVersion 66, lib/database/database_helper.dart:55). The
/// Windows branch feat/windows-installer at f207d98 has byte-identical
/// database_helper.dart, database_helper_schema.dart and access_dao.dart.
///
/// Paths in `cite` are relative to the app repository root.
const String _dh = 'lib/database/database_helper.dart';
const String _sch = 'lib/database/database_helper_schema.dart';
const String _acc = 'lib/database/access_dao.dart';

// Attribution columns (created_by, updated_by, origin_device_id) hold
// user ids (users never sync) and device ids; they travel as opaque text.

const SchemaSpec waraqatakSchemaV1 = SchemaSpec(
  version: 1,
  tables: [
    // ---------------------------------------------------------------- ledger
    TableSpec(
      table: 'documents',
      cls: SyncClass.ledger,
      cite: '$_dh:501',
      derived: ['paid', 'remaining'],
      refs: {
        'contact_id': 'contacts',
        'related_document_id': 'documents',
        'original_document_id': 'documents',
        'shift_id': 'cash_shifts',
        'category_id': 'expense_categories',
        'warehouse_id': 'warehouses',
      },
      children: [
        ChildSpec(
          table: 'document_items',
          parentColumn: 'document_id',
          refs: {'product_id': 'products', 'original_item_id': 'document_items'},
          cite: '$_dh:552',
        ),
      ],
      uniques: [
        UniqueSpec('document_number', UniqueStrategy.suffix, scope: ['type']),
      ],
      note: 'status is synced but re-derived from payments when it is '
          'issued/partially_paid/paid (contract 1.3). Stock movements that '
          'reference a document are derived per device from the winning '
          'revision and never synced.',
    ),
    TableSpec(
      table: 'order_documents',
      cls: SyncClass.ledger,
      cite: '$_sch:471',
      refs: {
        'contact_id': 'contacts',
        'converted_document_id': 'documents',
        'source_order_id': 'order_documents',
      },
      children: [
        ChildSpec(
          table: 'order_document_items',
          parentColumn: 'order_id',
          refs: {'product_id': 'products'},
          cite: '$_sch:487',
        ),
      ],
    ),
    TableSpec(
      table: 'manual_journal_entries',
      cls: SyncClass.ledger,
      cite: '$_sch:8',
      local: ['id', 'journal_entry_id'],
      refs: {'reverses_manual_id': 'manual_journal_entries'},
      children: [
        ChildSpec(
          table: 'manual_journal_lines',
          parentColumn: 'manual_entry_id',
          refs: {'contact_id': 'contacts'},
          cite: '$_sch:30',
        ),
      ],
      note: 'Source of manual journal postings; journal_entry_id points at '
          'the device-local journal and is re-linked on apply.',
    ),
    TableSpec(
      table: 'cheques',
      cls: SyncClass.ledger,
      cite: '$_sch:171',
      refs: {'contact_id': 'contacts', 'document_id': 'documents'},
      embeddedRefs: {'payment_document_ids': 'documents'},
    ),
    TableSpec(
      table: 'installment_plans',
      cls: SyncClass.ledger,
      cite: '$_sch:204',
      refs: {'document_id': 'documents', 'contact_id': 'contacts'},
      children: [
        ChildSpec(table: 'installments', parentColumn: 'plan_id', cite: '$_sch:225'),
      ],
    ),
    TableSpec(
      table: 'cash_shifts',
      cls: SyncClass.ledger,
      cite: '$_sch:245',
      note: 'idx_cash_shifts_one_open ($_sch:261) is per opened_by; it must '
          'become per (opened_by, origin_device_id) before sync (contract 2.4).',
    ),
    TableSpec(
      table: 'stocktake_sessions',
      cls: SyncClass.ledger,
      cite: '$_dh:676',
      children: [
        ChildSpec(
          table: 'stocktake_items',
          parentColumn: 'session_id',
          refs: {'product_id': 'products'},
          cite: '$_dh:697',
        ),
      ],
      uniques: [UniqueSpec('session_number', UniqueStrategy.suffix)],
    ),
    TableSpec(
      table: 'fixed_assets',
      cls: SyncClass.ledger,
      cite: '$_sch:47',
      primaryOnly: true,
      refs: {
        'purchase_manual_id': 'manual_journal_entries',
        'disposal_manual_id': 'manual_journal_entries',
        'void_manual_id': 'manual_journal_entries',
      },
      children: [
        ChildSpec(
          table: 'fixed_asset_depreciation',
          parentColumn: 'asset_id',
          refs: {'manual_entry_id': 'manual_journal_entries'},
          cite: '$_sch:72',
        ),
      ],
    ),
    TableSpec(
      table: 'reconciliation_sessions',
      cls: SyncClass.ledger,
      cite: '$_sch:117',
      primaryOnly: true,
      children: [
        ChildSpec(
          table: 'reconciliation_statement_lines',
          parentColumn: 'session_id',
          cite: '$_sch:138',
        ),
        ChildSpec(
          table: 'reconciliation_items',
          parentColumn: 'session_id',
          cite: '$_sch:152',
        ),
      ],
      embeddedRefs: {'reconciliation_items.item_key': 'documents|document_payments|manual_journal_entries'},
    ),
    // ---------------------------------------------------------------- append
    TableSpec(
      table: 'stock_movements',
      cls: SyncClass.append,
      cite: '$_dh:469',
      filter: 'reference_document_id IS NULL',
      local: ['id', 'reference_document_id'],
      refs: {
        'product_id': 'products',
        'target_movement_id': 'stock_movements',
        'warehouse_id': 'warehouses',
      },
      effects: [
        AppendEffect(
          sourceColumn: 'quantity',
          refColumn: 'product_id',
          targetTable: 'products',
          targetColumn: 'stock_quantity',
        ),
      ],
      note: 'Only movements without a document (adjustments, opening stock, '
          'stocktake, transfers). Written through StockLedger.record '
          '(lib/services/accounting/stock_ledger.dart:118).',
    ),
    TableSpec(
      table: 'document_payments',
      cls: SyncClass.append,
      cite: '$_dh:589',
      refs: {
        'document_id': 'documents',
        'receipt_document_id': 'documents',
        'reverses_payment_id': 'document_payments',
      },
      effects: [
        AppendEffect(
          sourceColumn: 'amount',
          refColumn: 'document_id',
          targetTable: 'documents',
          targetColumn: 'paid',
        ),
      ],
      note: 'Reversals are new rows with a negative amount ($_dh:9679).',
    ),
    TableSpec(
      table: 'price_history',
      cls: SyncClass.append,
      cite: '$_sch:276',
      refs: {'product_id': 'products'},
      note: 'Apply with price_history_context.source = restore so the '
          'receiver triggers ($_sch:327) do not log the change twice.',
    ),
    TableSpec(
      table: 'payment_method_account_history',
      cls: SyncClass.append,
      cite: '$_dh:2006',
    ),
    TableSpec(
      table: 'stock_transfers',
      cls: SyncClass.append,
      cite: '$_sch:378',
      refs: {
        'product_id': 'products',
        'from_warehouse_id': 'warehouses',
        'to_warehouse_id': 'warehouses',
        'out_movement_id': 'stock_movements',
        'in_movement_id': 'stock_movements',
      },
    ),
    TableSpec(
      table: 'employee_payments',
      cls: SyncClass.append,
      cite: '$_sch:521',
      refs: {'employee_id': 'employees', 'document_id': 'documents'},
    ),
    TableSpec(
      table: 'document_seal_snapshots',
      cls: SyncClass.append,
      cite: '$_dh:2537',
      refs: {'document_id': 'documents', 'business_id': 'businesses'},
      children: [
        ChildSpec(
          table: 'document_seal_snapshot_assets',
          parentColumn: 'snapshot_id',
          refs: {'asset_id': 'digital_assets'},
          local: [],
          cite: '$_dh:2552',
        ),
      ],
    ),
    // ---------------------------------------------------------------- master
    TableSpec(
      table: 'businesses',
      cls: SyncClass.master,
      cite: '$_dh:345',
      naturalKey: [],
      refs: {'default_tax_profile_id': 'tax_profiles'},
      attachments: ['logo_path'],
      note: 'Single row; its row id is SyncIds.natural("businesses", "singleton").',
    ),
    TableSpec(table: 'contacts', cls: SyncClass.master, cite: '$_dh:371'),
    TableSpec(
      table: 'products',
      cls: SyncClass.master,
      cite: '$_dh:390',
      derived: ['stock_quantity', 'average_cost', 'cost_status'],
      refs: {'tax_profile_id': 'tax_profiles', 'parent_product_id': 'products'},
      attachments: ['image_path'],
      uniques: [UniqueSpec('barcode', UniqueStrategy.clear)],
    ),
    TableSpec(
      table: 'product_units',
      cls: SyncClass.master,
      cite: '$_dh:437',
      refs: {'product_id': 'products'},
    ),
    TableSpec(table: 'tax_profiles', cls: SyncClass.master, cite: '$_dh:332'),
    TableSpec(
      table: 'payment_methods',
      cls: SyncClass.master,
      cite: '$_dh:318',
      naturalKey: ['key'],
      derived: ['account_code'],
    ),
    TableSpec(
      table: 'expense_categories',
      cls: SyncClass.master,
      cite: '$_dh:2294',
      naturalKey: ['code'],
      note: 'Natural key when code is set (seeded rows); user rows with a '
          'NULL code get a random id.',
    ),
    TableSpec(
      table: 'warehouses',
      cls: SyncClass.master,
      cite: '$_sch:364',
      note: 'Seeded row id 1 ($_sch:372) uses SyncIds.natural("warehouses", "main").',
    ),
    TableSpec(
      table: 'product_bundle_items',
      cls: SyncClass.master,
      cite: '$_sch:431',
      naturalKey: ['bundle_product_id', 'component_product_id'],
      refs: {'bundle_product_id': 'products', 'component_product_id': 'products'},
    ),
    TableSpec(table: 'employees', cls: SyncClass.master, cite: '$_sch:510'),
    TableSpec(
      table: 'stock_batches',
      cls: SyncClass.master,
      cite: '$_sch:405',
      refs: {'product_id': 'products', 'document_id': 'documents'},
    ),
    TableSpec(
      table: 'document_attachments',
      cls: SyncClass.master,
      cite: '$_sch:448',
      refs: {'document_id': 'documents'},
      attachments: ['stored_path'],
    ),
    TableSpec(
      table: 'budget_lines',
      cls: SyncClass.master,
      cite: '$_sch:99',
      naturalKey: ['year', 'account_code', 'month'],
    ),
    TableSpec(
      table: 'accounts',
      cls: SyncClass.master,
      cite: '$_dh:727',
      textPrimaryKey: true,
      local: [],
      naturalKey: ['code'],
    ),
    TableSpec(
      table: 'exchange_rates',
      cls: SyncClass.master,
      cite: '$_dh:456',
      textPrimaryKey: true,
      local: [],
      naturalKey: ['code'],
    ),
    TableSpec(
      table: 'digital_assets',
      cls: SyncClass.master,
      cite: '$_dh:2495',
      textPrimaryKey: true,
      local: [],
      naturalKey: ['id'],
      refs: {'business_id': 'businesses'},
      attachments: ['filename'],
    ),
    TableSpec(
      table: 'business_seal_configs',
      cls: SyncClass.master,
      cite: '$_dh:2514',
      naturalKey: ['business_id', 'seal_type'],
      refs: {'business_id': 'businesses', 'asset_id': 'digital_assets'},
    ),
    // -------------------------------------------------------------- settings
    TableSpec(
      table: 'app_settings',
      cls: SyncClass.settings,
      cite: '$_dh:789',
      textPrimaryKey: true,
      local: [],
      naturalKey: ['key'],
    ),
  ],
  neverSync: [
    NeverSyncSpec('document_counters', 'per-device number series', '$_dh:582'),
    NeverSyncSpec('audit_log', 'device-local hash chain, triggers forbid change', '$_dh:619'),
    NeverSyncSpec('cached_notifications', 'server inbox cache', '$_dh:630'),
    NeverSyncSpec('diagnostic_reports', 'device crash queue', '$_dh:653'),
    NeverSyncSpec('journal_entries', 'derived: rebuilt per device from sources', '$_dh:740'),
    NeverSyncSpec('journal_lines', 'derived: rebuilt per device from sources', '$_dh:765'),
    NeverSyncSpec('price_history_context', 'transaction-scoped helper row', '$_sch:293'),
    NeverSyncSpec('workspaces', 'access control stays per device (v1)', '$_acc:35'),
    NeverSyncSpec('roles', 'access control stays per device (v1)', '$_acc:44'),
    NeverSyncSpec('users', 'password and PIN hashes never leave the device', '$_acc:55'),
    NeverSyncSpec('role_permissions', 'access control stays per device (v1)', '$_acc:79'),
    NeverSyncSpec('user_permission_overrides', 'access control stays per device (v1)', '$_acc:87'),
  ],
  settingsWhitelist: [
    SettingSpec('books_closed_through', '$_dh:2952', 'period lock; applied before ledger ops of the same batch'),
    SettingSpec('warehouses_enabled', '$_dh:4407'),
    SettingSpec('returns_in_reports_enabled', '$_dh:4471'),
    SettingSpec('require_open_shift', '$_dh:4500'),
    SettingSpec('credit_limit_block', '$_dh:4813'),
    SettingSpec('stocktake_approval_required', '$_dh:12224'),
    SettingSpec('stocktake_self_approval', '$_dh:12228'),
    SettingSpec('fifo_costing_enabled', 'lib/services/fifo_valuation_service.dart:46'),
    SettingSpec('alert_overdue_days', 'lib/services/business_alerts_service.dart:49'),
    SettingSpec('reference_price_rounding', 'lib/database/reference_pricing_dao.dart:213'),
  ],
  settingsWhitelistPatterns: [r'^alert_[A-Za-z]+_enabled$'],
);

/// Fixed natural keys for single seeded rows.
abstract final class WellKnownRows {
  static const businessKey = 'singleton';
  static const mainWarehouseKey = 'main';
}
