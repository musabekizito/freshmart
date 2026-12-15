<?php
use FreshMart\Auth;
use PHPUnit\Framework\TestCase;

final class AdminSetupTest extends TestCase {
  public function testLocalhostAddressesAreRecognized(): void {
    $this->assertTrue(Auth::isLocalAddress('127.0.0.1'));
    $this->assertTrue(Auth::isLocalAddress('::1'));
    $this->assertTrue(Auth::isLocalAddress('::ffff:127.0.0.1'));
    $this->assertTrue(Auth::isLocalAddress('192.168.1.20', '192.168.1.20'));
    $this->assertFalse(Auth::isLocalAddress('192.0.2.10'));
    $this->assertFalse(Auth::isLocalAddress('192.168.1.21', '192.168.1.20'));
  }

  public function testFirstAdminRegistrationIsRestrictedToLocalRequests(): void {
    $this->assertNull(Auth::registerFirstAdmin(
      'Test admin',
      'admin@example.test',
      'a sufficiently long password',
      '192.0.2.10'
    ));
  }
}
