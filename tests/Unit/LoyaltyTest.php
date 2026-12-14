<?php
use FreshMart\Loyalty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoyaltyTest extends TestCase {
  #[DataProvider('amounts')]
  public function testPoints(float $amount, int $expected): void {
    $this->assertSame($expected, Loyalty::points($amount));
  }

  public static function amounts(): array {
    return [
      'normal sale'                => [1250.0, 12],
      'exact multiple'             => [2400.0, 24],
      'just under a point'         => [99.99, 0],
      'exactly one point'          => [100.0, 1],
      'zero'                       => [0.0, 0],
      'negative'                   => [-5.0, 0],
      'float noise rounds to 11'   => [1099.9999999999998, 11],
      'not a number'               => [NAN, 0],
      'infinity'                   => [INF, 0],
    ];
  }
}