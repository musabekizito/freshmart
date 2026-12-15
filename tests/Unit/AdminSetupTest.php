<?php
use FreshMart\Auth;
use PHPUnit\Framework\TestCase;

final class AdminSetupTest extends TestCase {
  public function testFirstAdminRegistrationRejectsAnInvalidSetupKey(): void {
    $this->assertNull(Auth::registerFirstAdmin(
      'Test admin',
      'admin@example.test',
      'a sufficiently long password',
      'invalid-setup-key'
    ));
  }
}
