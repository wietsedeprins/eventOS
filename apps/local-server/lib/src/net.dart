import 'dart:io';

/// The local API is for the event LAN only: loopback, RFC 1918, link-local, IPv6 ULA.
bool isPrivateAddress(InternetAddress address) {
  if (address.isLoopback || address.isLinkLocal) return true;
  final b = address.rawAddress;
  if (address.type == InternetAddressType.IPv4) {
    return b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) || (b[0] == 192 && b[1] == 168);
  }
  if (address.type == InternetAddressType.IPv6) {
    if ((b[0] & 0xfe) == 0xfc) return true; // fc00::/7
    // IPv4-mapped (::ffff:a.b.c.d)
    final mapped = b.sublist(0, 10).every((x) => x == 0) && b[10] == 0xff && b[11] == 0xff;
    if (mapped) return isPrivateAddress(InternetAddress.fromRawAddress(b.sublist(12)));
  }
  return false;
}
