import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:http/http.dart' as http;

import 'elmahdi_cloud.dart';
import 'elmahdi_cloud_auth.dart';

/// Metadata of one stored version. [version] counts up for each name; only the newest few are kept.
final class BackupInfo {
  final String name, label, checksum;
  final int version, bytes;
  final DateTime created;
  BackupInfo._(Map<String, dynamic> j)
      : name = j['name'] as String,
        label = (j['label'] as String?) ?? '',
        checksum = j['checksum'] as String,
        version = (j['version'] as num).toInt(),
        bytes = (j['bytes'] as num).toInt(),
        created = DateTime.fromMillisecondsSinceEpoch((j['created'] as num).toInt() * 1000, isUtc: true);
}

/// A downloaded backup whose bytes matched the stored checksum.
final class BackupBlob {
  final BackupInfo info;
  final Uint8List bytes;
  const BackupBlob._(this.info, this.bytes);
}

/// The server's limits for this app, as returned by [CloudBackup.list].
final class BackupLimits {
  final bool enabled;
  final int maxBytes, versions, userQuota, used;
  BackupLimits._(Map<String, dynamic> j)
      : enabled = j['enabled'] == true,
        maxBytes = (j['max_bytes'] as num).toInt(),
        versions = (j['versions'] as num).toInt(),
        userQuota = (j['user_quota'] as num).toInt(),
        used = (j['used'] as num).toInt();
}

/// The bytes that came back do not match the checksum stored with them (or the one the server reported). Never restore them.
final class BackupIntegrityError implements Exception {
  final String message;
  const BackupIntegrityError(this.message);
  @override
  String toString() => 'BackupIntegrityError: $message';
}

/// Readable names for the backup error codes. `e.code` stays the source of truth.
extension BackupErrors on CloudError {
  /// Another device saved a newer version since [CloudBackup.put]'s `expectedVersion`. [currentVersion] is the newest one.
  bool get isVersionConflict => code == 'version_conflict';
  int? get currentVersion => (details['current_version'] as num?)?.toInt();
  bool get isBackupTooLarge => code == 'backup_too_large';
  /// The user's or the app's backup quota is full.
  bool get isBackupQuota => code == 'backup_user_quota' || code == 'backup_app_quota';
  bool get isBackupNotFound => code == 'backup_not_found';
  /// The owner turned backups off for this app (reading and deleting still work).
  bool get isBackupDisabled => code == 'backup_disabled';
  bool get isBackupChecksum => code == 'backup_checksum';
  bool get isBackupNotAllowed => code == 'denied' || code == 'disabled';
}

/// Per-user cloud backup of the app's own data. Needs the `backup.use` scope, the Authentication service and a signed-in [CloudAuth].
///
/// **Encrypt before you upload.** The server stores the bytes exactly as given and cannot read them; if you do not encrypt,
/// anyone who can read the owner's storage can read the backup. This class verifies a SHA-256 checksum; it does not encrypt.
///
/// ```dart
/// final backup = CloudBackup(auth, project: 'my-project', app: 'my-app');
/// final saved = await backup.put(encrypted, name: 'settings', label: '1.4.0', expectedVersion: last);
/// final restored = await backup.get(name: 'settings');   // checksum verified
/// ```
final class CloudBackup {
  /// Server hard cap per backup; the owner may set it lower (see [BackupLimits.maxBytes]).
  static const hardCap = 5 * 1048576;
  final CloudAuth auth;
  final String project, environment, app;
  final Uri _origin;
  final http.Client _client;
  static final _name = RegExp(r'^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$');

  CloudBackup(this.auth, {required this.project, required this.app, this.environment = 'prod', http.Client? client, bool localTest = false, Uri? origin})
      : _client = client ?? http.Client(),
        _origin = origin ?? Uri.parse(localTest ? 'http://127.0.0.1:8789' : 'https://api.almhdy24.com') {
    final slug = RegExp(r'^[a-z][a-z0-9-]{1,39}$');
    if (!slug.hasMatch(project) || !slug.hasMatch(environment) || !slug.hasMatch(app)) throw ArgumentError('Invalid project, environment or app');
  }

  CloudBackup.fromConfig(CloudConfig config, CloudAuth auth, {http.Client? client})
      : this(auth, project: config.project, environment: config.environment, app: config.app, origin: config.origin, client: client);

  /// Stores [data] as the next version of [name]. Give [expectedVersion] (the version you last read, 0 for "none yet") to
  /// refuse the write when another device saved in between ([CloudError.isVersionConflict]). The previous version stays
  /// intact on any failure. A repeat with the same [idempotencyKey] returns the first answer; reuse it when retrying a timeout.
  Future<BackupInfo> put(List<int> data, {String name = 'default', String label = '', int? expectedVersion, String? idempotencyKey}) async {
    if (!_name.hasMatch(name)) throw ArgumentError('Invalid backup name');
    if (data.isEmpty || data.length > hardCap) throw ArgumentError('A backup is 1 byte to $hardCap bytes');
    if (label.length > 64 || RegExp(r'[\x00-\x1F\x7F]').hasMatch(label)) throw ArgumentError('Invalid label');
    if (expectedVersion != null && expectedVersion < 0) throw ArgumentError('expectedVersion is 0 or more');
    final j = await _post('put', {
      'name': name,
      'label': label,
      'checksum': sha256.convert(data).toString(),
      'payload': base64.encode(data),
      if (expectedVersion != null) 'expected_version': expectedVersion,
    }, idempotencyKey ?? _key());
    return BackupInfo._((j['backup'] as Map).cast<String, dynamic>());
  }

  /// The stored versions of this account (all names, or only [name]), newest first, and the app's limits.
  Future<({List<BackupInfo> backups, BackupLimits limits})> list({String? name}) async {
    if (name != null && !_name.hasMatch(name)) throw ArgumentError('Invalid backup name');
    final j = await _post('list', {if (name != null) 'name': name}, null);
    return (backups: List<BackupInfo>.unmodifiable((j['backups'] as List).map((x) => BackupInfo._((x as Map).cast<String, dynamic>()))),
        limits: BackupLimits._((j['limits'] as Map).cast<String, dynamic>()));
  }

  /// Downloads [version] of [name] (the newest by default) and verifies its SHA-256. Throws [BackupIntegrityError] when the
  /// bytes do not match; [CloudError.isBackupNotFound] when there is no such backup.
  Future<BackupBlob> get({String name = 'default', int? version}) async {
    if (!_name.hasMatch(name)) throw ArgumentError('Invalid backup name');
    if (version != null && version < 1) throw ArgumentError('version is 1 or more');
    final j = await _post('get', {'name': name, if (version != null) 'version': version}, null);
    final map = (j['backup'] as Map).cast<String, dynamic>();
    final Uint8List bytes;
    try {
      bytes = base64.decode(map['payload'] as String);
    } on FormatException {
      throw const BackupIntegrityError('The payload is not valid base64');
    }
    final info = BackupInfo._(map);
    if (bytes.length != info.bytes || sha256.convert(bytes).toString() != info.checksum) {
      throw const BackupIntegrityError('The downloaded bytes do not match their checksum');
    }
    return BackupBlob._(info, bytes);
  }

  /// Deletes one [version] or, without it, every version of [name]. Returns how many were removed.
  Future<int> delete({String name = 'default', int? version, String? idempotencyKey}) async {
    if (!_name.hasMatch(name)) throw ArgumentError('Invalid backup name');
    if (version != null && version < 1) throw ArgumentError('version is 1 or more');
    return ((await _post('delete', {'name': name, if (version != null) 'version': version}, idempotencyKey ?? _key()))['removed'] as num).toInt();
  }

  static String _key() {
    final r = Random.secure();
    return 'bk-${List.generate(12, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join()}';
  }

  Future<Map<String, dynamic>> _post(String part, Map<String, Object?> body, String? key) async {
    final token = await auth.accessToken();
    final request = http.Request('POST', _origin.resolve('/api/v1/projects/$project/envs/$environment/apps/$app/backup/$part'))
      ..followRedirects = false
      ..headers.addAll({
        'Content-Type': 'application/json',
        'X-Project-Key': auth.publicKey,
        'Authorization': 'Bearer $token',
        if (key != null) 'Idempotency-Key': key,
      })
      ..body = jsonEncode(body);
    final response = await _client.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 60));
    try {
      final j = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
      if (response.statusCode == 200 && j['ok'] == true) return j;
      final wait = int.tryParse(response.headers['retry-after'] ?? '') ?? (j['details'] as Map?)?['retry_after'] as int?;
      throw CloudError(response.statusCode, j['code'] as String? ?? 'invalid_response',
          (j['details'] as Map?)?.cast<String, dynamic>() ?? const {}, wait == null ? null : Duration(seconds: wait));
    } on FormatException {
      throw CloudError(response.statusCode, 'invalid_response');
    } on TypeError {
      throw CloudError(response.statusCode, 'invalid_response');
    }
  }

  void close() => _client.close();
}
