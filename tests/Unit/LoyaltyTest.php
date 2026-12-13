<?php
use FreshMart\Loyalty; use PHPUnit\Framework\TestCase;
final class LoyaltyTest extends TestCase {
  public function testPointsPer100Rwf(): void { $this->assertSame(12, Loyalty::points(1250)); }
  public function testZeroOrNegative(): void { $this->assertSame(0, Loyalty::points(-5)); }
}
