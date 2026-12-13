<?php
namespace FreshMart;
final class Loyalty {
  /** 1 point per 100 RWF spent */
  public static function points(float $amount): int { return $amount <= 0 ? 0 : (int) floor($amount / 100); }
}
