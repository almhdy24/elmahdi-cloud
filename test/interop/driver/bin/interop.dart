// Interop test (test only, never deployed): the real waraqatak_sync package (vendored, contract rc.2) against the real PHP
// relay under `php -S` with a temporary database. A Windows PC uses the Cloud app `waraqatak-windows`, Android phones use
// `waraqatak`; the owner linked the two (sync link). A small proxy in front of the server can drop a connection after the
// relay answered a push.
//
//   dart run bin/interop.dart <repo root> <empty work dir> [sodium|gmp]
import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:http/http.dart' as http;
import 'package:interop_driver/sim_domain.dart';
import 'package:waraqatak_sync/testing.dart';
import 'package:waraqatak_sync/waraqatak_sync.dart';

late String repo;
late String work;
late Map<String, Object?> cfg;
late Proxy proxy;
final results = <String>[];
final bugs = <String>[];

int now() => DateTime.now().millisecondsSinceEpoch;

void check(bool ok, String what) {
  if (!ok) throw StateError('check failed: $what');
}

Future<void> step(String name, Future<void> Function() body) async {
  final t = Stopwatch()..start();
  try {
    await body();
    results.add('ok   $name (${t.elapsedMilliseconds} ms)');
    stdout.writeln(results.last);
  } catch (e, st) {
    results.add('FAIL $name: $e');
    stdout.writeln(results.last);
    stdout.writeln(st.toString().split('\n').take(8).join('\n'));
    rethrow;
  }
}

/// Owner and clock actions on the server (test/interop/ctl.php).
Future<Object?> ctl(List<String> args) async {
  final r = await Process.run('php', ['$repo/test/interop/ctl.php', work, ...args]);
  if (r.exitCode != 0) throw StateError('ctl ${args.join(' ')}: ${r.stderr}${r.stdout}');
  return jsonDecode((r.stdout as String).trim().split('\n').last);
}

Future<void> expectCode(Future<Object?> Function() f, String code, {int? status}) async {
  try {
    await f();
  } on SyncException catch (e) {
    check(e.code == code, 'expected $code, got ${e.code} ${e.message}');
    if (status != null) check(e is RelayError && e.status == status, 'expected HTTP $status for $code');
    return;
  }
  throw StateError('expected $code, but it succeeded');
}

/// Forwards to `php -S`. With [dropNextPush] it forwards the next push, lets the relay store it, and then closes the client's
/// connection without an answer (a connection lost mid-push).
class Proxy {
  final int upstream;
  late HttpServer server;
  final HttpClient client = HttpClient();
  bool dropNextPush = false;
  int dropped = 0;
  int requests = 0;
  Proxy(this.upstream);
  int get port => server.port;

  Future<void> start() async {
    server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    server.listen(_handle);
  }

  Future<void> _handle(HttpRequest req) async {
    requests++;
    final body = await req.fold<BytesBuilder>(BytesBuilder(), (b, d) => b..add(d)).then((b) => b.toBytes());
    final up = await client.open(req.method, '127.0.0.1', upstream, req.uri.toString());
    req.headers.forEach((k, v) {
      if (k == 'host' || k == 'content-length' || k == 'connection') return;
      for (final x in v) {
        up.headers.add(k, x);
      }
    });
    up.contentLength = body.length;
    up.add(body);
    final resp = await up.close();
    final out = await resp.fold<BytesBuilder>(BytesBuilder(), (b, d) => b..add(d)).then((b) => b.toBytes());
    if (dropNextPush && req.uri.path.endsWith('/sync/push')) {
      dropNextPush = false;
      dropped++;
      final socket = await req.response.detachSocket(writeHeaders: false);
      socket.destroy();
      return;
    }
    req.response.statusCode = resp.statusCode;
    resp.headers.forEach((k, v) {
      if (k == 'content-length' || k == 'transfer-encoding' || k == 'connection') return;
      for (final x in v) {
        req.response.headers.add(k, x);
      }
    });
    req.response.add(out);
    await req.response.close();
  }
}

class Dev {
  final String name;
  final String platform;
  final String app;
  final String installation;
  final MemoryStore store = MemoryStore(waraqatakSchemaV1, domain: SimDomain());
  final MemorySecrets secrets = MemorySecrets();
  late SyncEngine e;
  late RelayChannel ch;
  Dev(this.name, this.platform, this.app, this.installation);

  Future<void> open() async {
    e = await SyncEngine.open(store: store, secrets: secrets, schema: waraqatakSchemaV1, wallMillis: now);
  }

  Uri get appBase => Uri.parse('http://127.0.0.1:${proxy.port}${cfg['base']}$app/');
  String get key => (cfg['keys'] as Map)[app] as String;

  RelayHttpClient client({String? group, String? viaApp}) => RelayHttpClient(
      appBase: viaApp == null ? appBase : Uri.parse('http://127.0.0.1:${proxy.port}${cfg['base']}$viaApp/'),
      projectKey: viaApp == null ? key : (cfg['keys'] as Map)[viaApp] as String,
      installationKey: installation,
      identity: e.identity,
      group: group ?? e.group!);

  RelayChannel channel({int partBytes = snapshotPartBytes}) => ch = RelayChannel(client(), partBytes: partBytes);

  Future<SessionResult> sync({bool upload = false}) => SyncSession(e, ch, uploadSnapshot: upload).run();

  Future<void> startTrial() async {
    final r = await http.post(Uri.parse('http://127.0.0.1:${proxy.port}${cfg['base']}$app/licenses/trial/start'),
        headers: {'Content-Type': 'application/json', 'X-Project-Key': key, 'X-Installation-Key': installation}, body: '{}');
    check(r.statusCode == 200 && (jsonDecode(r.body) as Map)['ok'] == true, 'trial of $name: ${r.statusCode}');
  }

  Future<String> product({String name = 'Sugar'}) async {
    final row = SyncIds.random();
    await store.transaction((t) => e.recordLocal(t,
        table: 'products',
        row: row,
        kind: OpKind.insert,
        patch: {
          'f': {'name': name, 'sale_price': 10.0},
        },
        materialize: true));
    return row;
  }

  Future<void> movement(String product, double qty) async {
    await store.transaction((t) => e.recordLocal(t,
        table: 'stock_movements',
        row: SyncIds.random(),
        kind: OpKind.insert,
        patch: {
          'f': {'product_id': product, 'quantity': qty, 'type': 'adjustment'},
        },
        materialize: true));
  }

  num stock(String p) => store.db.derived['stock']?[p] ?? 0;
}

String hex32() => hexEncode(randomBytes(32));

/// Relay pairing exactly as the apps do it (contract 6.5): QR on the inviter, request and answer through the relay slots of
/// each device's own app, 6-digit code compared, inviter pinned in the QR.
Future<(PairingInvite, QrPayload)> pair(Dev inviter, Dev joiner) async {
  final invite = PairingInvite.create(group: inviter.e.group!, inviter: inviter.e.identity, nowMs: now());
  final qr = QrPayload.decode(invite.qr.encode());
  final rv = await qr.rendezvous();
  final jc = joiner.client(group: qr.group);
  await jc.pairPost(rv, 'req',
      await PairingJoiner.buildRequest(qr, joiner.e.identity, name: joiner.name, platform: joiner.platform, nowMs: now()));
  final ic = inviter.client();
  final posted = await ic.pairGet(rv, 'req');
  check(posted != null, 'request reached the inviter through the other app');
  final pending = await invite.handle(posted!, nowMs: now());
  check(pending.code == await pairingCode(qr, joiner.e.identity.signPublic, inviter.e.identity.signPublic),
      'both screens show the same 6-digit code');
  await inviter.e.admitDevice(
      signPublic: pending.request.signPublic,
      kxPublic: pending.request.kxPublic,
      name: joiner.name,
      platform: joiner.platform);
  await ic.addDevice(pending.request.signPublic, joiner.platform);
  await ic.pairPost(rv, 'acc', await invite.accept(pending, inviter.e.keyring, nowMs: now()));
  final acc = await jc.pairGet(rv, 'acc');
  check(acc != null, 'answer reached the joiner');
  check(await jc.pairGet(rv, 'acc') == null, 'the answer is read once');
  final keys = await PairingJoiner.openAccept(qr, joiner.e.identity, acc!);
  await joiner.e.joinGroup(
      groupId: qr.group,
      keys: keys,
      inviterDevice: inviter.e.deviceId,
      inviterSignPublic: inviter.e.identity.signPublic,
      platform: joiner.platform);
  return (invite, qr);
}

Future<void> sameState(List<Dev> devs) async {
  final d0 = await devs.first.e.digest();
  for (final d in devs.skip(1)) {
    check(jsonEncode(await d.e.digest()) == jsonEncode(d0), '${d.name} has the same data as ${devs.first.name}');
  }
}

Future<void> main(List<String> args) async {
  repo = Directory(args[0]).absolute.path;
  work = Directory(args[1]).absolute.path;
  final backend = args.length > 2 ? args[2] : 'sodium';
  final setup = await Process.run('php', ['$repo/test/interop/setup.php', work]);
  if (setup.exitCode != 0) throw StateError('setup: ${setup.stderr}');
  cfg = (jsonDecode(File('$work/config.json').readAsStringSync()) as Map).cast<String, Object?>();
  final port = cfg['port'] as int;
  final server = await Process.start(
      'php', ['-S', '127.0.0.1:$port', '-t', '${cfg['tree']}/public', '$repo/test/interop/router.php'],
      environment: {'INTEROP_TREE': cfg['tree'] as String, 'EC_ED25519': backend}, workingDirectory: cfg['tree'] as String);
  final serverLog = StringBuffer();
  server.stderr.transform(utf8.decoder).listen(serverLog.write);
  server.stdout.drain<void>();
  for (var i = 0; i < 100; i++) {
    try {
      (await Socket.connect('127.0.0.1', port)).destroy();
      break;
    } on SocketException {
      await Future<void>.delayed(const Duration(milliseconds: 100));
    }
  }
  proxy = Proxy(port);
  await proxy.start();
  var failed = false;
  try {
    await scenario(backend);
  } catch (_) {
    failed = true;
  } finally {
    server.kill();
    await proxy.server.close(force: true);
    proxy.client.close(force: true);
  }
  // Privacy: the relay logs no ids, keys or bodies.
  final logs = StringBuffer();
  for (final f in Directory('${cfg['tree']}/writable/logs').listSync().whereType<File>()) {
    logs.write(f.readAsStringSync());
  }
  final secretish = [for (final k in (cfg['keys'] as Map).values) k as String];
  if (secretish.any((s) => logs.toString().contains(s))) {
    results.add('FAIL logs contain a key');
    failed = true;
  }
  stdout.writeln('\n${results.length} steps, ${results.where((r) => r.startsWith('FAIL')).length} failed, '
      '${proxy.requests} requests through the proxy, backend $backend');
  if (bugs.isNotEmpty) stdout.writeln('notes:\n  ${bugs.join('\n  ')}');
  if (failed) {
    stdout.writeln('--- server log (tail) ---\n${serverLog.toString().split('\n').reversed.take(30).toList().reversed.join('\n')}');
    stdout.writeln('--- app log (tail) ---\n${logs.toString().split('\n').reversed.take(40).toList().reversed.join('\n')}');
    exit(1);
  }
}

Future<void> scenario(String backend) async {
  final pc = Dev('pc', 'windows', 'waraqatak-windows', hex32());
  final a = Dev('phone-a', 'android', 'waraqatak', hex32());
  final b = Dev('phone-b', 'android', 'waraqatak', hex32());
  for (final d in [pc, a, b]) {
    await d.open();
  }
  late String sugar;

  await step('trials: each device has a licence in its own app', () async {
    for (final d in [pc, a, b]) {
      await d.startTrial();
    }
  });

  await step('founding: the PC creates the group through waraqatak-windows', () async {
    await pc.e.createGroup(name: 'PC', platform: 'windows');
    await pc.client().createGroup('windows');
    pc.channel();
    await pc.sync(upload: true);
    final st = await pc.client().status();
    check((st['flags'] as Map)['sync_enabled'] == true, 'status reports the switches');
  });

  await step('pairing over the relay across the two apps (QR, code, pinned inviter); an old QR stays harmless', () async {
    final (invite, qr) = await pair(pc, a);
    // The same photographed QR: the request slot is taken, and the invite is consumed.
    final rv = await qr.rendezvous();
    final thief = Dev('thief', 'android', 'waraqatak', hex32());
    await thief.open();
    final stolen =
        await PairingJoiner.buildRequest(qr, thief.e.identity, name: 'thief', platform: 'android', nowMs: now());
    await expectCode(() => thief.client(group: qr.group).pairPost(rv, 'req', stolen), 'pairing_slot_used', status: 409);
    await expectCode(() => invite.handle(stolen, nowMs: now()), SyncErrorCodes.qrUsed);
    await expectCode(
        () => PairingJoiner.buildRequest(qr, thief.e.identity,
            name: 'thief', platform: 'android', nowMs: now() + 8 * 60 * 1000),
        SyncErrorCodes.qrExpired);
    a.channel();
    final r = await a.sync();
    check(r.snapshotImported, 'the phone starts from the PC snapshot');
  });

  await step('each device only through its own app; unlinked apps see nothing', () async {
    await expectCode(() => a.client(viaApp: 'waraqatak-windows').status(), 'unknown_device', status: 403);
    await expectCode(() => pc.client(viaApp: 'waraqatak').status(), 'unknown_device', status: 403);
    await expectCode(() => pc.client(viaApp: 'other').status(), 'unknown_device', status: 403);
  });

  await step('two-way sync between the Windows PC and the Android phone', () async {
    sugar = await pc.product();
    await pc.sync();
    await a.sync();
    check(a.store.db.rows['products']?.containsKey(sugar) == true, 'the phone got the PC product');
    await a.movement(sugar, 5);
    await a.sync();
    await pc.sync();
    check(pc.stock(sugar) == 5, 'the PC got the phone movement');
    await sameState([pc, a]);
  });

  await step('multi-part snapshot (uploaded in parts, an rc.1-form read is told 413) and a third device joins from it',
      () async {
    for (var i = 0; i < 300; i++) {
      await pc.product(name: 'Item $i ${'ب' * 120}');
    }
    pc.channel(partBytes: 32 * 1024);
    await pc.sync(upload: true);
    final snaps = await ctl(['snapshot']) as List;
    final parts = (snaps.first as Map)['parts'] as int;
    check(parts > 1, 'the snapshot is stored in $parts parts');
    await expectCode(() => a.client().call(RelayRoutes.snapshotGet, {}), 'too_large', status: 413);
    await pair(pc, b);
    b.channel();
    final r = await b.sync();
    check(r.snapshotImported, 'phone B imported the multi-part snapshot');
    await pc.sync();
    await a.sync();
    await sameState([pc, a, b]);
  });

  await step('hello_required: a day without hello, the channel says hello and retries once', () async {
    await ctl(['age-stamps']);
    await expectCode(() => a.client().call(RelayRoutes.pull, {'cursor': 0, 'limit': 1}), 'hello_required', status: 428);
    final page = await a.ch.pull(const PullRequest(cursor: 0, limit: 1));
    check(page.envelopes.isNotEmpty, 'retried after hello');
    await ctl(['age-stamps']);
    await a.movement(sugar, 1);
    await a.sync();
    await pc.sync();
    check(pc.stock(sugar) == 6, 'sessions keep working');
  });

  await step('duplicate push: the same batches again are duplicates, nothing is stored twice', () async {
    final mine = await a.e.batchesFor({}, limit: 10);
    check(mine.isNotEmpty, 'the phone has batches');
    final r = await a.ch.push(mine);
    check(r.accepted == 0 && r.duplicates == mine.length && r.rejected.isEmpty, 'all duplicates: $r');
  });

  await step('connection dropped after the relay stored a push: retry is safe, applied once', () async {
    await a.movement(sugar, 2);
    proxy.dropNextPush = true;
    await expectCode(() => a.sync(), SyncErrorCodes.transport);
    check(proxy.dropped == 1, 'the push was cut off');
    await a.sync();
    await pc.sync();
    check(pc.stock(sugar) == 8, 'the movement counts once (stock ${pc.stock(sugar)})');
    for (final g in (await ctl(['entries']) as List).cast<Map>()) {
      check(g['entries'] == g['positions'], 'one entry per position');
    }
  });

  await step('429: the per-device limit answers rate_limited with Retry-After; the client treats it as retryable',
      () async {
    final c = b.client();
    RelayError? hit;
    // Fixed one-minute windows of 600 per device: keep going until one window overflows (fast on CI, slower on a phone).
    final until = DateTime.now().add(const Duration(minutes: 3));
    for (var i = 0; i < 3000 && hit == null && DateTime.now().isBefore(until); i++) {
      try {
        await c.status();
      } on RelayError catch (e) {
        hit = e;
      }
    }
    check(hit != null && hit.status == 429 && hit.code == 'rate_limited' && hit.retryable, 'rate_limited 429: $hit');
    check(((hit!.details['retry_after'] as num?) ?? 0) > 0, 'Retry-After given');
  });

  await step('key rotation and unlink: the PC unlinks phone B; phone A gets the new key; B is refused', () async {
    final epoch = pc.e.keyring.current.epoch;
    final late = await pc.product(name: 'made just before the unlink');
    await unlinkViaRelay(pc.e, pc.client(), b.e.deviceId);
    check(pc.e.keyring.current.epoch == epoch + 1, 'the PC rotated');
    // Before any further PC session: the unlink request alone carried the PC's last change and the rotation, without a gap.
    final ra = await a.sync();
    check(ra.pending == 0, 'no batch held behind a gap');
    check(a.store.db.rows['products']?.containsKey(late) == true, 'the change made right before the unlink arrived');
    check(a.e.keyring.current.epoch == epoch + 1, 'phone A uses the new key');
    await pc.sync();
    check(await a.client().keysGet() != null, 'a key delivery waits for phone A');
    await expectCode(() => b.client().call(RelayRoutes.pull, {'cursor': 0}), 'device_revoked', status: 403);
    await expectCode(() => b.client().keysGet(), 'device_revoked', status: 403);
    await a.movement(sugar, 1);
    await a.sync();
    await pc.sync();
    await sameState([pc, a]);
  });

  await step('kill switches: the host app or the device own app can stop it; an archived host stops the guest', () async {
    await ctl(['switches', '1', '1', 'waraqatak', '0']);
    await expectCode(() => pc.sync(), SyncErrorCodes.syncDisabled, status: 503);
    await expectCode(() => a.sync(), SyncErrorCodes.syncDisabled, status: 503);
    await ctl(['switches', '1', '1', 'waraqatak-windows', '0']);
    await expectCode(() => pc.sync(), SyncErrorCodes.syncDisabled, status: 503);
    await a.sync();
    await ctl(['switches', '1', '0']);
    await expectCode(() => pc.sync(), SyncErrorCodes.relayDisabled, status: 503);
    await ctl(['switches', '1', '1']);
    await pc.sync();
    await ctl(['archive', 'waraqatak']);
    await expectCode(() => pc.sync(), SyncErrorCodes.syncDisabled, status: 503);
    await ctl(['restore', 'waraqatak']);
    await pc.sync();
    await a.sync();
  });

  await step('expired licence: checked in each device own app (PC refused, phone not), nothing deleted', () async {
    await ctl(['trial', 'waraqatak-windows', 'expire']);
    await ctl(['age-stamps']);
    await expectCode(() => pc.client().call(RelayRoutes.push, {'batches': <String>[]}), 'hello_required', status: 428);
    await expectCode(() => pc.sync(), SyncErrorCodes.licenceRequired, status: 402);
    await a.movement(sugar, 1);
    await a.sync();
    await ctl(['trial', 'waraqatak-windows', 'renew']);
    await pc.sync();
    check(pc.stock(sugar) == 10, 'the PC continues where it stopped (stock ${pc.stock(sugar)})');
  });

  await step('offline beyond retention: the phone resyncs from a fresh snapshot, its unsent change survives', () async {
    await a.movement(sugar, 4);
    await ctl(['retention', 'waraqatak', '1']);
    for (var i = 0; i < 3; i++) {
      await pc.movement(sugar, -1);
      await pc.sync();
    }
    final purged = await ctl(['age', '2']) as Map;
    check((purged['entries'] as int) > 0, 'the relay dropped old batches');
    final r = await pc.sync();
    check(r.snapshotUploaded, 'the relay asked for a fresh snapshot and the PC uploaded it');
    final ra = await a.sync();
    check(ra.snapshotImported, 'the phone below the floor imported the snapshot');
    await pc.sync();
    await a.sync();
    check(pc.stock(sugar) == 11 && a.stock(sugar) == 11, 'nothing lost: ${pc.stock(sugar)} / ${a.stock(sugar)}');
    await sameState([pc, a]);
  });

  await step('owner removes the sync link (with its devices): the PC is refused through every app', () async {
    await ctl(['unlink', 'waraqatak-windows', '1']);
    await expectCode(() => pc.sync(), 'unknown_device', status: 403);
    await expectCode(() => pc.client(viaApp: 'waraqatak').status(), 'unknown_device', status: 403);
    await a.sync();
  });
}
