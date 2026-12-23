/// Hybrid logical clock (contract section 3).
///
/// Text form: `<12 hex millis>-<4 hex counter>-<32 hex replica>`, which
/// sorts lexicographically in the same order as [compareTo].
class Hlc implements Comparable<Hlc> {
  static const int maxMillis = 0xFFFFFFFFFFFF;
  static const int maxCounter = 0xFFFF;

  final int millis;
  final int counter;
  final String node;

  const Hlc(this.millis, this.counter, this.node);

  static final RegExp _re = RegExp(r'^([0-9a-f]{12})-([0-9a-f]{4})-([0-9a-f]{32})$');

  factory Hlc.parse(String s) {
    final m = _re.firstMatch(s);
    if (m == null) throw FormatException('bad hlc: $s');
    return Hlc(
      int.parse(m.group(1)!, radix: 16),
      int.parse(m.group(2)!, radix: 16),
      m.group(3)!,
    );
  }

  static bool isValid(String s) => _re.hasMatch(s);

  @override
  int compareTo(Hlc o) {
    if (millis != o.millis) return millis.compareTo(o.millis);
    if (counter != o.counter) return counter.compareTo(o.counter);
    return node.compareTo(o.node);
  }

  bool operator >(Hlc o) => compareTo(o) > 0;
  bool operator <(Hlc o) => compareTo(o) < 0;

  @override
  bool operator ==(Object other) => other is Hlc && compareTo(other) == 0;

  @override
  int get hashCode => Object.hash(millis, counter, node);

  @override
  String toString() => '${millis.toRadixString(16).padLeft(12, '0')}-'
      '${counter.toRadixString(16).padLeft(4, '0')}-$node';
}

/// Outcome of observing a remote clock.
enum HlcObservation { advanced, unchanged, ignoredTooFarAhead }

class HlcClock {
  final String node;
  final int Function() wallMillis;

  /// A remote stamp further ahead of the local wall clock than this is
  /// still accepted as data but never moves the local clock (no poisoning).
  final int maxForwardDriftMs;
  Hlc _last;

  HlcClock({
    required this.node,
    required this.wallMillis,
    Hlc? last,
    this.maxForwardDriftMs = 10 * 60 * 1000,
  }) : _last = last ?? Hlc(0, 0, node);

  Hlc get last => _last;

  /// A new stamp, strictly greater than every stamp issued or observed.
  Hlc now() {
    final wall = wallMillis();
    if (wall > _last.millis) {
      _last = Hlc(wall, 0, node);
    } else if (_last.counter < Hlc.maxCounter) {
      _last = Hlc(_last.millis, _last.counter + 1, node);
    } else {
      // Counter exhausted inside one millisecond: borrow the next one.
      _last = Hlc(_last.millis + 1, 0, node);
    }
    return _last;
  }

  HlcObservation observe(Hlc remote) {
    final wall = wallMillis();
    if (remote.millis > wall + maxForwardDriftMs) {
      return HlcObservation.ignoredTooFarAhead;
    }
    if (remote.millis > _last.millis || (remote.millis == _last.millis && remote.counter > _last.counter)) {
      _last = Hlc(remote.millis, remote.counter, node);
      return HlcObservation.advanced;
    }
    return HlcObservation.unchanged;
  }
}
