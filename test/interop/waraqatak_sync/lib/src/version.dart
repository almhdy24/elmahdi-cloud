/// Version constants (contract sections 4 and 9).
library;

/// Semantic version of this package.
const String packageVersion = '1.0.0-rc.2';

/// Wire protocol spoken by this build. Bumped on any incompatible change to
/// envelopes, session messages or relay routes.
const int protocolVersion = 1;

/// Oldest protocol this build still talks to.
const int minProtocolVersion = 1;

/// Version of the synced data model (table inventory and op format). Two
/// devices only exchange batches when this matches exactly.
const int syncSchemaVersion = 1;

/// Handshake refuses peers whose wall clock differs by more than this.
const Duration maxHandshakeSkew = Duration(minutes: 5);

/// Size limits (contract section 4.4).
const int maxOpBytes = 64 * 1024;
const int maxOpsPerBatch = 500;
const int maxBatchPlainBytes = 512 * 1024;
const int maxEnvelopeBytes = 1024 * 1024;
const int maxSnapshotBytes = 64 * 1024 * 1024;

/// Batches held before their author is admitted (unverifiable) at most.
const int maxPendingUnverified = 2000;

/// Largest push request body before base64 (relay and LAN).
const int maxPushBytes = 6 * 1024 * 1024;

/// Multi-part snapshots (contract 8.4.1): at most this many bytes per part
/// and this many parts. A snapshot up to [snapshotPartBytes] goes in one
/// request; a larger one is split in order into parts of that size.
const int snapshotPartBytes = 4 * 1024 * 1024;
const int maxSnapshotParts = 16;

/// Relay licence freshness (contract 8.2.1): a device whose last server-side
/// licence confirmation is older than this must say `hello` again.
const Duration licenceFreshness = Duration(hours: 24);
