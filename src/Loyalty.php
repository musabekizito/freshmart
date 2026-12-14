<?php
namespace FreshMart;

final class Loyalty {
  /** Amount in RWF that earns one loyalty point. */
  public const RWF_PER_POINT = 100;

  /** 1 point per 100 RWF spent; partial amounts earn nothing. */
  public static function points(float $amount): int {
    if (!is_finite($amount) || $amount <= 0) {
      return 0;
    }
    // Sale totals are sums of floats, so round to cents before dividing
    return (int) floor(round($amount, 2) / self::RWF_PER_POINT);
  }
}