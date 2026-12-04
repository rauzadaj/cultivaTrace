<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/** Deliberate negative proof for #257. This branch must never be merged. */
final class ProductionGateProofTest extends TestCase
{
    public function testBackendGateRejectsAnIntentionalRegression(): void
    {
        self::fail('ISSUE-257 NEGATIVE PROOF: backend gate must reject this branch.');
    }
}
