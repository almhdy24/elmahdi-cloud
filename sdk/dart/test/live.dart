import 'dart:convert';
import 'dart:io';
import 'package:elmahdi_cloud/elmahdi_cloud.dart';

Future<void> main() async {
  final args = jsonDecode(await stdin.transform(utf8.decoder).join())
      as Map<String, dynamic>;
  final project = args['project'] as String;
  final key = newInstallationKey();
  final digest = CloudLicenses.fingerprint(project, 'dev', 'synthetic');
  final client = CloudLicenses(
      project: project,
      app: 'tester',
      environment: 'dev',
      publicKey: args['key'],
      localTest: true,
      installationKey: key,
      hardwareFingerprint: digest);
  try {
    if ((await client.check()).allows('pro'))
      throw StateError('Unexpected access');
    if (!(await client.redeem(args['code'])).allows('pro'))
      throw StateError('Missing entitlement');
    if (!(await client.check()).allows('pro'))
      throw StateError('Lost entitlement');
    print('PASS Dart SDK check, redeem and recheck against local API');
  } finally {
    client.close();
  }
}
