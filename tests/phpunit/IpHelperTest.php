<?php
/**
 * Unit tests for the centralized IpHelper: default REMOTE_ADDR-only trust,
 * trusted-proxy X-Forwarded-For chain walking, and CIDR matching.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\IpHelper;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';

class IpHelperTest extends TestCase {

	protected function setUp(): void {
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR'] );
	}

	// -------------------------------------------------------------------
	// DEFAULT: only REMOTE_ADDR is trusted
	// -------------------------------------------------------------------

	public function testReturnsRemoteAddrByDefault(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testIgnoresSpoofedForwardedHeaderWhenNoTrustedProxyConfigured(): void {
		// With no trusted proxies, XFF is completely ignored - even if it
		// claims a friendly internal IP.
		$_SERVER['REMOTE_ADDR']          = '203.0.113.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.99, 192.168.1.1';

		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testReturnsEmptyWhenNothingAvailable(): void {
		$this->assertSame( '', IpHelper::get_client_ip() );
	}

	// -------------------------------------------------------------------
	// TRUSTED PROXY CHAIN WALKING (right-to-left)
	// -------------------------------------------------------------------

	public function testWalksForwardedChainWhenPeerIsTrustedProxy(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return [ '10.0.0.1' ];
			}
		);

		$_SERVER['REMOTE_ADDR']          = '10.0.0.1'; // trusted proxy
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5'; // real client appended by proxy

		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testClientCannotSpoofByPrependingFakeEntries(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return [ '10.0.0.1' ];
			}
		);

		// The proxy APPENDS the real client IP; the client injected the
		// fake "6.6.6.6" at the left. Walking right-to-left, the first
		// non-trusted hop is the proxy-appended real client.
		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 203.0.113.5';

		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testMultiHopProxyChainResolves(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return [ '10.0.0.1', '10.0.0.2' ];
			}
		);

		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.7, 10.0.0.2';

		$this->assertSame( '203.0.113.7', IpHelper::get_client_ip() );
	}

	public function testMalformedChainHopFailsSafe(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return [ '10.0.0.1' ];
			}
		);

		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';

		// Invalid hop: cannot trust anything in the chain beyond it -> the
		// result must never be a client-controlled bogus value.
		$this->assertSame( '', IpHelper::get_client_ip() );
	}

	// -------------------------------------------------------------------
	// CIDR MATCHING
	// -------------------------------------------------------------------

	public function testIpv4CidrMatching(): void {
		$this->assertTrue( IpHelper::ip_matches( '10.1.2.3', '10.0.0.0/8' ) );
		$this->assertTrue( IpHelper::ip_matches( '10.1.2.3', '10.1.2.0/24' ) );
		$this->assertFalse( IpHelper::ip_matches( '11.0.0.1', '10.0.0.0/8' ) );
		$this->assertTrue( IpHelper::ip_matches( '10.0.0.1', '10.0.0.1' ) );
	}

	public function testInvalidPatternsNeverMatch(): void {
		$this->assertFalse( IpHelper::ip_matches( '10.0.0.1', '999.0.0.0/8' ) );
		$this->assertFalse( IpHelper::ip_matches( '10.0.0.1', '' ) );
		$this->assertFalse( IpHelper::ip_matches( '10.0.0.1', '10.0.0.0/40' ) );
	}

	public function testIpv6ExactMatch(): void {
		$this->assertTrue( IpHelper::ip_matches( '2001:db8::1', '2001:db8::1' ) );
		$this->assertFalse( IpHelper::ip_matches( '2001:db8::1', '2001:db8::2' ) );
	}

	public function testNormalizeIpRejectsGarbage(): void {
		$this->assertSame( '', IpHelper::normalize_ip( 'not an ip' ) );
		$this->assertSame( '', IpHelper::normalize_ip( '' ) );
		$this->assertSame( '10.0.0.1', IpHelper::normalize_ip( ' 10.0.0.1 ' ) );
	}

	// -------------------------------------------------------------------
	// DATA-002: CIDR-aware trusted-proxy configuration
	// -------------------------------------------------------------------

	public function testTrustedProxyConfigAcceptsCidrRanges(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '10.0.0.0/8', 'fc00::/7' );
			}
		);

		$this->assertSame( array( '10.0.0.0/8', 'fc00::/7' ), IpHelper::get_trusted_proxies() );
	}

	public function testMixedPlainIpAndCidrConfigKeepsBothEntries(): void {
		// The defect: with the old normalize_ip()-based mapping, the CIDR
		// entry was dropped and only the plain IP survived.
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '192.168.1.10', '10.0.0.0/8' );
			}
		);

		$this->assertSame( array( '192.168.1.10', '10.0.0.0/8' ), IpHelper::get_trusted_proxies() );
	}

	public function testGetTrustedProxiesDeduplicatesIdenticalEntries(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '10.0.0.1', '10.0.0.1', '10.0.0.0/8' );
			}
		);

		$this->assertSame( array( '10.0.0.1', '10.0.0.0/8' ), IpHelper::get_trusted_proxies() );
	}

	public function testMalformedProxyConfigEntriesAreDroppedNotTrusted(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array(
					'10.0.0.0/33',   // IPv4 prefix out of range.
					'fc00::/129',    // IPv6 prefix out of range.
					'10.0.0.0/',     // Empty prefix.
					'10.0.0.0/-1',   // Signed prefix.
					'10.0.0.0/+8',   // Prefix with sign.
					'10.0.0.0/x',    // Non-numeric prefix.
					'10.0.0.0/8/24', // Double separator.
					'999.1.1.1/8',   // Invalid subnet.
					'not-an-ip',     // Plain garbage.
					'',              // Empty entry: ignored quietly.
				);
			}
		);

		// Fail closed: nothing malformed is trusted.
		$this->assertSame( array(), IpHelper::get_trusted_proxies() );
	}

	public function testBoundaryPrefixLengthsAreAccepted(): void {
		$this->assertSame( '0.0.0.0/0', IpHelper::normalize_proxy_entry( '0.0.0.0/0' ) );
		$this->assertSame( '10.0.0.1/32', IpHelper::normalize_proxy_entry( ' 10.0.0.1/32 ' ) );
		$this->assertSame( '::/0', IpHelper::normalize_proxy_entry( '::/0' ) );
		$this->assertSame( '2001:db8::/128', IpHelper::normalize_proxy_entry( '2001:db8::/128' ) );
	}

	public function testCidrTrustedProxyActuallyExtendsTrustToEndToEndDecision(): void {
		// End-to-end consequence of DATA-002: a range-configured proxy must
		// genuinely extend trust to any address inside its network.
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '10.0.0.0/8' );
			}
		);

		$_SERVER['REMOTE_ADDR']          = '10.1.2.3'; // any host inside the trusted range
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5';

		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testUntrustedCidrPeerStillIgnoresForwardedHeader(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '10.0.0.0/8' );
			}
		);

		$_SERVER['REMOTE_ADDR']          = '203.0.113.5'; // outside the range
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';

		$this->assertSame( '203.0.113.5', IpHelper::get_client_ip() );
	}

	public function testNonScalarFilterValuesAreIgnoredSafely(): void {
		add_filter(
			'arm_trusted_proxies',
			function () {
				return array( '10.0.0.1', array( 'unexpected' ), 42 );
			}
		);

		$this->assertSame( array( '10.0.0.1' ), IpHelper::get_trusted_proxies() );
	}
}
