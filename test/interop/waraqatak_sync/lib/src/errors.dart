/// Every failure the engine reports carries a stable machine code. The apps
/// map codes to Arabic text; the relay uses the same codes (contract 8.6).
class SyncException implements Exception {
  final String code;
  final String message;
  final bool retryable;
  const SyncException(this.code, [this.message = '', this.retryable = false]);

  @override
  String toString() => 'SyncException($code${message.isEmpty ? '' : ': $message'})';
}

abstract final class SyncErrorCodes {
  static const protocolMismatch = 'protocol_mismatch';
  static const schemaMismatch = 'schema_mismatch';
  static const groupMismatch = 'group_mismatch';
  static const clockSkew = 'clock_skew';
  static const syncDisabled = 'sync_disabled';
  static const relayDisabled = 'relay_disabled';
  static const licenceRequired = 'licence_required';
  static const deviceRevoked = 'device_revoked';
  static const unknownDevice = 'unknown_device';
  static const badSignature = 'bad_signature';
  static const badEnvelope = 'bad_envelope';
  static const equivocation = 'equivocation';
  static const tooLarge = 'too_large';
  static const cursorExpired = 'cursor_expired';
  static const needsSnapshot = 'needs_snapshot';
  static const verifyFailed = 'verify_failed';
  static const transport = 'transport';
  static const qrExpired = 'qr_expired';
  static const qrUsed = 'qr_used';
  static const qrInvalid = 'qr_invalid';
  static const deviceCap = 'device_cap';
  static const pairingRejected = 'pairing_rejected';
  static const busy = 'busy';

  /// Relay: the device's server-side licence confirmation is older than
  /// 24 hours. The client says `hello` (which re-checks the licence) and
  /// retries the request once (contract 8.2.1).
  static const helloRequired = 'hello_required';

  /// Relay: the device is below the retention floor and the relay has no
  /// snapshot it may use yet. Nothing was applied or lost; retry later
  /// (another device uploads one when the relay asks for it, 8.4).
  static const snapshotUnavailable = 'snapshot_unavailable';
  static const rateLimited = 'rate_limited';

  /// The snapshot is sealed with a group key this device has not received
  /// (a rotation happened while it was away) and no key delivery is waiting
  /// for it yet. Nothing was applied; retry later or sync with the PC.
  static const snapshotKeyMissing = 'snapshot_key_missing';
  static const noGroupKey = 'no_group_key';
}
