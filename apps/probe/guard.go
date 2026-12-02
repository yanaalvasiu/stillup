package main

import "net/netip"

// Ranges that IsGlobalUnicast/IsPrivate still let through (or that tunnel to private space).
var denied = func() (p []netip.Prefix) {
	for _, s := range []string{
		"0.0.0.0/8", "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24",
		"198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24", "240.0.0.0/4",
		"::/96", "64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/32", "2001:db8::/32", "2002::/16", "fec0::/10",
	} {
		p = append(p, netip.MustParsePrefix(s))
	}
	return
}()

// public reports whether a is a routable address a check may connect to.
// Loopback, private, link-local (incl. cloud metadata 169.254.169.254), multicast,
// unspecified and special-use ranges are refused. IPv4-mapped IPv6 is unwrapped first.
func public(a netip.Addr) bool {
	a = a.Unmap()
	if !a.IsValid() || !a.IsGlobalUnicast() || a.IsPrivate() {
		return false
	}
	for _, p := range denied {
		if p.Contains(a) {
			return false
		}
	}
	return true
}
