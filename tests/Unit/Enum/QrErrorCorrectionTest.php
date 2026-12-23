<?php

declare(strict_types=1);

namespace Nowo\QrCodeBundle\Tests\Unit\Enum;

use Nowo\QrCodeBundle\Enum\QrErrorCorrection;
use PHPUnit\Framework\TestCase;

final class QrErrorCorrectionTest extends TestCase
{
    public function testCasesHaveExpectedValues(): void
    {
        self::assertSame(QrErrorCorrection::Low, QrErrorCorrection::from('low'));
        self::assertSame(QrErrorCorrection::Medium, QrErrorCorrection::from('medium'));
        self::assertSame(QrErrorCorrection::Quartile, QrErrorCorrection::from('quartile'));
        self::assertSame(QrErrorCorrection::High, QrErrorCorrection::from('high'));
        self::assertCount(4, QrErrorCorrection::cases());
    }
}
