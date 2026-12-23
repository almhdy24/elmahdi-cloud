import 'dart:async';
import 'dart:collection';
import 'dart:io';
import 'dart:typed_data';

import '../crypto/keys.dart';
import '../crypto/primitives.dart';
import '../encoding/bytes.dart';
import '../encoding/canonical.dart';
import '../errors.dart';
import '../version.dart';
import 'channel.dart';
import 'peer_service.dart';

/// LAN transport (contract section 7): length-prefixed frames over a plain
/// TCP socket, encrypted at the application layer.
///
/// 1. Client -> server `h1` {d, e, g, t, ts, v, x}: device id, ephemeral
///    X25519 key, group, time; x = Ed25519(label || canonical(h1 sans x)).
/// 2. Server checks the device in its roster (not revoked), the signature
///    and the time, then answers `h2` {d, e, t, x} where x signs
///    th = SHA-256(canonical(h1) || canonical(h2 sans x)).
/// 3. Both derive 64 bytes HKDF(X25519(eph, eph'), salt th): client->server
///    key, then server->client key. Frames are ChaCha20-Poly1305 with a
///    96-bit nonce = 4 zero bytes || 64-bit big-endian frame counter per
///    direction (fresh keys per connection, so nonces never repeat).
/// Raw sockets are not subject to Android's cleartext HTTP policy, and no
/// byte after the handshake is readable or forgeable on the network.
const int lanDefaultPort = 47913;
const int maxFrameBytes = 4 * 1024 * 1024;

class _Frames {
  final Socket socket;
  final _buf = BytesBuilder(copy: false);
  final Queue<Uint8List> _ready = Queue();
  Completer<void>? _wait;
  bool _closed = false;
  Object? _error;

  _Frames(this.socket) {
    socket.listen(_onData, onError: (Object e) {
      _error = e;
      _wake();
    }, onDone: () {
      _closed = true;
      _wake();
    }, cancelOnError: true);
  }

  Uint8List _pending = Uint8List(0);

  void _onData(Uint8List d) {
    _buf.add(d);
    var all = Uint8List.fromList([..._pending, ..._buf.takeBytes()]);
    while (all.length >= 4) {
      final n = ByteData.sublistView(all).getUint32(0);
      if (n > maxFrameBytes) {
        _error = const SyncException(SyncErrorCodes.tooLarge, 'frame');
        socket.destroy();
        break;
      }
      if (all.length < 4 + n) break;
      _ready.add(Uint8List.fromList(all.sublist(4, 4 + n)));
      all = Uint8List.fromList(all.sublist(4 + n));
    }
    _pending = all;
    _wake();
  }

  void _wake() {
    final w = _wait;
    _wait = null;
    w?.complete();
  }

  void send(List<int> body) {
    if (body.length > maxFrameBytes) throw const SyncException(SyncErrorCodes.tooLarge, 'frame');
    socket.add(Uint8List(4)..buffer.asByteData().setUint32(0, body.length));
    socket.add(body);
  }

  Future<Uint8List> next(Duration timeout) async {
    final deadline = DateTime.now().add(timeout);
    while (_ready.isEmpty) {
      if (_error != null) throw SyncException(SyncErrorCodes.transport, '$_error', true);
      if (_closed) throw const SyncException(SyncErrorCodes.transport, 'closed', true);
      final left = deadline.difference(DateTime.now());
      if (left.isNegative) throw const SyncException(SyncErrorCodes.transport, 'timeout', true);
      _wait = Completer<void>();
      await _wait!.future.timeout(left, onTimeout: () {});
    }
    return _ready.removeFirst();
  }

  Future<void> close() async {
    try {
      await socket.flush();
    } on Object {
      // ignore
    }
    socket.destroy();
  }
}

class _Cipher {
  final Uint8List sendKey;
  final Uint8List recvKey;
  int _sendCtr = 0;
  int _recvCtr = 0;
  _Cipher(this.sendKey, this.recvKey);

  static Uint8List _nonce(int ctr) {
    final n = Uint8List(12);
    n.buffer.asByteData().setUint64(4, ctr);
    return n;
  }

  Future<Uint8List> seal(List<int> plain) => Prims.cSeal(sendKey, _nonce(_sendCtr++), plain, const []);
  Future<Uint8List> open(List<int> sealed) => Prims.cOpen(recvKey, _nonce(_recvCtr++), sealed, const []);
}

Future<(Uint8List, Uint8List)> _keys(List<int> shared, List<int> th) async {
  final okm = await Prims.hkdf(shared, salt: th, info: utf8Bytes(Labels.lanKeys), length: 64);
  return (okm.sublist(0, 32), okm.sublist(32));
}

Map<String, Object?> _without(Map<String, Object?> m, String k) => Map.of(m)..remove(k);

/// Encrypted RPC connection, client side. Implements [SyncChannel].
class LanChannel implements SyncChannel {
  final _Frames _f;
  final _Cipher _c;
  final Duration timeout;
  int _id = 0;
  final String serverDevice;

  LanChannel._(this._f, this._c, this.timeout, this.serverDevice);

  /// Connects and authenticates both sides. [serverKeyOf] returns the
  /// signing key of a device id from the roster (or the QR pin).
  static Future<LanChannel> connect({
    required String host,
    required int port,
    required DeviceIdentity me,
    required String group,
    required Uint8List? Function(String device) serverKeyOf,
    required int Function() nowMs,
    Duration timeout = const Duration(seconds: 10),
  }) async {
    final Socket s;
    try {
      s = await Socket.connect(host, port, timeout: timeout);
    } on Object catch (e) {
      throw SyncException(SyncErrorCodes.transport, '$e', true);
    }
    final f = _Frames(s);
    try {
      final eph = await Prims.xFromSeed(randomBytes(32));
      final h1 = <String, Object?>{
        'd': me.deviceId,
        'e': await Prims.publicKeyOf(eph),
        'g': group,
        't': 'h1',
        'ts': nowMs(),
        'v': protocolVersion,
      };
      h1['x'] = await me.sign(concatBytes([utf8Bytes(Labels.lanHello), Canonical.encode(h1)]));
      final h1Bytes = Canonical.encode(h1);
      f.send(h1Bytes);
      final h2 = asMap(Canonical.decode(await f.next(timeout)));
      if (h2['t'] == 'err') {
        throw SyncException(h2['code'] as String? ?? SyncErrorCodes.transport);
      }
      if (h2['t'] != 'h2') throw const SyncException(SyncErrorCodes.badEnvelope, 'h2');
      final serverDevice = field<String>(h2, 'd');
      final key = serverKeyOf(serverDevice);
      if (key == null) throw const SyncException(SyncErrorCodes.unknownDevice, 'server');
      final th = sha256(concatBytes([h1Bytes, Canonical.encode(_without(h2, 'x'))]));
      if (!await Prims.verify(concatBytes([utf8Bytes(Labels.lanHello), th]), field<Uint8List>(h2, 'x'), key)) {
        throw const SyncException(SyncErrorCodes.badSignature, 'server');
      }
      final shared = await Prims.x25519(eph, field<Uint8List>(h2, 'e'));
      final (c2s, s2c) = await _keys(shared, th);
      return LanChannel._(f, _Cipher(c2s, s2c), timeout, serverDevice);
    } on Object {
      await f.close();
      rethrow;
    }
  }

  Future<Object?> _call(String method, Map<String, Object?> args) async {
    final id = ++_id;
    _f.send(await _c.seal(Canonical.encode({'a': args, 'i': id, 'm': method})));
    final resp = asMap(Canonical.decode(await _c.open(await _f.next(timeout))));
    if (resp['i'] != id) throw const SyncException(SyncErrorCodes.transport, 'rpc id');
    if (resp['ok'] != true) {
      throw SyncException(resp['code'] as String? ?? SyncErrorCodes.transport);
    }
    return resp['r'];
  }

  Future<void> close() => _f.close();

  @override
  bool get isRelay => false;

  @override
  bool get snapshotWanted => false;

  @override
  Future<Uint8List?> keyDelivery() async => null;

  @override
  Future<PeerHello> hello(LocalHello h) async => PeerHello.fromMap(asMap(await _call('hello', h.toMap())));

  @override
  Future<PushResult> push(List<Uint8List> envelopes) async {
    final r = asMap(await _call('push', {'e': envelopes}));
    return PushResult(
      accepted: r['a'] as int,
      duplicates: r['d'] as int,
      rejected: [for (final x in r['r'] as List<Object?>) x as String],
    );
  }

  @override
  Future<PullResult> pull(PullRequest req) async {
    final r = asMap(await _call('pull', {'h': req.have ?? const <String, int>{}, 'l': req.limit}));
    return PullResult([for (final e in r['e'] as List<Object?>) e as Uint8List], more: r['m'] as bool);
  }

  @override
  Future<void> ack(Map<String, int> applied, {int? cursor}) => _call('ack', {'v': applied});

  @override
  Future<(Uint8List, int?)?> snapshot() async {
    final r = asMap(await _call('snapshot', {}));
    final s = r['s'];
    return s is Uint8List ? (s, null) : null;
  }

  @override
  Future<void> putSnapshot(Uint8List s, int c) async {}

  @override
  Future<(Map<String, String>, Map<String, int>)?> digest() async {
    final r = asMap(await _call('digest', {}));
    return (
      {for (final e in asMap(r['d']).entries) e.key: e.value as String},
      {for (final e in asMap(r['v']).entries) e.key: e.value as int},
    );
  }

  /// Unauthenticated reachability probe (discovery).
  static Future<bool> ping(String host, int port, {Duration timeout = const Duration(milliseconds: 400)}) async {
    try {
      final s = await Socket.connect(host, port, timeout: timeout);
      final f = _Frames(s);
      f.send(Canonical.encode({'t': 'ping'}));
      final r = asMap(Canonical.decode(await f.next(timeout)));
      await f.close();
      return r['t'] == 'pong' && r['v'] == protocolVersion;
    } on Object {
      return false;
    }
  }

  /// Pairing over LAN (before the joiner is in any roster): post the
  /// sealed request, then poll for the sealed answer.
  static Future<Uint8List?> pairExchange(String host, int port, String rendezvous,
      {Uint8List? request, Duration timeout = const Duration(seconds: 5)}) async {
    final s = await Socket.connect(host, port, timeout: timeout);
    final f = _Frames(s);
    try {
      f.send(Canonical.encode(
          request != null ? {'b': request, 'rv': rendezvous, 't': 'pair'} : {'rv': rendezvous, 't': 'pair-poll'}));
      final r = asMap(Canonical.decode(await f.next(timeout)));
      if (r['t'] == 'err') throw SyncException(r['code'] as String? ?? SyncErrorCodes.pairingRejected);
      return r['b'] as Uint8List?;
    } finally {
      await f.close();
    }
  }
}

/// Server side, normally on the PC (always-on endpoint when present).
class LanServer {
  final EnginePeerService service;
  final int port;
  final InternetAddress address;
  final Future<void> Function(String rendezvous, Uint8List request)? onPairRequest;
  final Future<Uint8List?> Function(String rendezvous)? onPairPoll;
  final Duration idle;
  ServerSocket? _server;

  LanServer(this.service,
      {this.port = lanDefaultPort,
      InternetAddress? address,
      this.onPairRequest,
      this.onPairPoll,
      this.idle = const Duration(seconds: 60)})
      : address = address ?? InternetAddress.anyIPv4;

  int get boundPort => _server!.port;

  Future<void> start() async {
    _server = await ServerSocket.bind(address, port);
    _server!.listen((s) => unawaited(_serve(s).catchError((Object _) {})));
  }

  Future<void> close() async => _server?.close();

  Future<void> _serve(Socket s) async {
    final f = _Frames(s);
    try {
      final first = asMap(Canonical.decode(await f.next(idle)));
      switch (first['t']) {
        case 'ping':
          f.send(Canonical.encode({'t': 'pong', 'v': protocolVersion}));
          return;
        case 'pair':
          if (onPairRequest == null) throw const SyncException(SyncErrorCodes.pairingRejected);
          await onPairRequest!(field<String>(first, 'rv'), field<Uint8List>(first, 'b'));
          f.send(Canonical.encode({'t': 'ok'}));
          return;
        case 'pair-poll':
          final b = onPairPoll == null ? null : await onPairPoll!(field<String>(first, 'rv'));
          f.send(Canonical.encode({'b': b, 't': 'acc'}));
          return;
        case 'h1':
          await _session(f, first);
          return;
        default:
          throw const SyncException(SyncErrorCodes.badEnvelope, 'first frame');
      }
    } on SyncException catch (e) {
      try {
        f.send(Canonical.encode({'code': e.code, 't': 'err'}));
      } on Object {
        // ignore
      }
    } on Object {
      // Malformed input: drop the connection.
    } finally {
      await f.close();
    }
  }

  Future<void> _session(_Frames f, Map<String, Object?> h1) async {
    final engine = service.engine;
    final caller = field<String>(h1, 'd');
    if (h1['v'] != protocolVersion) throw const SyncException(SyncErrorCodes.protocolMismatch);
    if (h1['g'] != engine.group) throw const SyncException(SyncErrorCodes.groupMismatch);
    final roster = await engine.roster();
    final dev = roster[caller];
    if (dev == null) throw const SyncException(SyncErrorCodes.unknownDevice);
    if (dev.isRevoked) throw const SyncException(SyncErrorCodes.deviceRevoked);
    final ts = field<int>(h1, 'ts');
    if ((ts - engine.wallMillis()).abs() > maxHandshakeSkew.inMilliseconds) {
      throw const SyncException(SyncErrorCodes.clockSkew);
    }
    if (!await Prims.verify(concatBytes([utf8Bytes(Labels.lanHello), Canonical.encode(_without(h1, 'x'))]),
        field<Uint8List>(h1, 'x'), dev.signPublic)) {
      throw const SyncException(SyncErrorCodes.badSignature);
    }
    final eph = await Prims.xFromSeed(randomBytes(32));
    final h2 = <String, Object?>{'d': engine.deviceId, 'e': await Prims.publicKeyOf(eph), 't': 'h2'};
    final th = sha256(concatBytes([Canonical.encode(h1), Canonical.encode(h2)]));
    h2['x'] = await engine.identity.sign(concatBytes([utf8Bytes(Labels.lanHello), th]));
    f.send(Canonical.encode(h2));
    final shared = await Prims.x25519(eph, field<Uint8List>(h1, 'e'));
    final (c2s, s2c) = await _keys(shared, th);
    final c = _Cipher(s2c, c2s);
    while (true) {
      final Uint8List frame;
      try {
        frame = await f.next(idle);
      } on SyncException {
        return;
      }
      final req = asMap(Canonical.decode(await c.open(frame)));
      final id = req['i'];
      Map<String, Object?> resp;
      try {
        resp = {'i': id, 'ok': true, 'r': await _dispatch(caller, field<String>(req, 'm'), asMap(req['a']))};
      } on SyncException catch (e) {
        resp = {'code': e.code, 'i': id, 'ok': false};
      }
      f.send(await c.seal(Canonical.encode(resp)));
    }
  }

  Future<Object?> _dispatch(String caller, String method, Map<String, Object?> a) async {
    switch (method) {
      case 'hello':
        return (await service.hello(caller, LocalHello.fromMap(a))).toMap();
      case 'push':
        final r = await service.push(caller, [for (final e in field<List<Object?>>(a, 'e')) e as Uint8List]);
        return {'a': r.accepted, 'd': r.duplicates, 'r': r.rejected};
      case 'pull':
        final r = await service.pull(
            caller,
            PullRequest(
                have: {for (final e in asMap(a['h']).entries) e.key: e.value as int}, limit: field<int>(a, 'l')));
        return {'e': r.envelopes, 'm': r.more};
      case 'ack':
        await service.ack(caller, {for (final e in asMap(a['v']).entries) e.key: e.value as int});
        return null;
      case 'snapshot':
        final s = await service.snapshot(caller);
        return {'s': s?.$1};
      case 'digest':
        final d = await service.digest(caller);
        return {'d': d!.$1, 'v': d.$2};
    }
    throw const SyncException('unknown_method');
  }
}

/// Discovery order (contract 7.2): last known address, QR candidates,
/// addresses the app found by mDNS, then a bounded probe of the local /24.
abstract final class LanDiscovery {
  static List<String> subnetHosts(String myIpv4, {int limit = 254}) {
    final p = myIpv4.split('.');
    if (p.length != 4) return const [];
    final mine = int.tryParse(p[3]) ?? 0;
    return [
      for (var i = 1; i <= 254 && i <= limit; i++)
        if (i != mine) '${p[0]}.${p[1]}.${p[2]}.$i',
    ];
  }

  static Future<String?> firstReachable(List<String> hosts, int port,
      {int parallel = 16, Duration timeout = const Duration(milliseconds: 400)}) async {
    for (var i = 0; i < hosts.length; i += parallel) {
      final chunk = hosts.sublist(i, i + parallel > hosts.length ? hosts.length : i + parallel);
      final ok = await Future.wait(chunk.map((h) => LanChannel.ping(h, port, timeout: timeout)));
      for (var j = 0; j < chunk.length; j++) {
        if (ok[j]) return chunk[j];
      }
    }
    return null;
  }
}
