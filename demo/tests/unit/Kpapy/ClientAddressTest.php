<?php

namespace Tests\Kpapy;

use CodeIgniter\Test\CIUnitTestCase;
use Kpapy\Auth\FailedRequests;
use Kpapy\Http\ClientAddress;

/**
 * @internal
 */
final class ClientAddressTest extends CIUnitTestCase
{
    public function testAnIpv6NetworkCountsAsOneAddress(): void
    {
        $key = ClientAddress::key(...);
        $this->assertSame($key('2001:db8:1:2::1'), $key('2001:0DB8:1:2:ffff:ffff:ffff:ffff'));
        $this->assertNotSame($key('2001:db8:1:2::1'), $key('2001:db8:1:3::1'));
        $this->assertNotSame($key('192.0.2.1'), $key('192.0.2.2'));
        $this->assertSame($key('192.0.2.1'), $key('::ffff:192.0.2.1'));
        $this->assertNotSame($key('::ffff:192.0.2.1'), $key('::ffff:192.0.2.2'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $key('unknown'));
    }

    public function testFailedTokensOfANetworkCountTogether(): void
    {
        service('throttler')->remove('kpapy-failed-' . ClientAddress::key('2001:db8:9:9::'));
        $failures = new FailedRequests();

        for ($i = 0; $i < config('Kpapy')->rateLimitFailures; $i++) {
            $this->assertSame(0, $failures->blockedFor('2001:db8:9:9::' . dechex($i)));
            $failures->record('2001:db8:9:9::' . dechex($i));
        }

        $this->assertGreaterThan(0, $failures->blockedFor('2001:db8:9:9:1::ffff'));
        $this->assertSame(0, $failures->blockedFor('2001:db8:9:8::1'));
    }
}
