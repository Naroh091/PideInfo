<?php

declare(strict_types=1);

namespace App\Tests\Service\Document\Matching;

use App\Service\Document\Matching\NormalizedReference;
use App\Service\Document\Matching\ReferenceNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReferenceNormalizerTest extends TestCase
{
    private ReferenceNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ReferenceNormalizer();
    }

    /** @return iterable<string, array{string, string}> */
    public static function equivalentPairs(): iterable
    {
        // Real case a): filename "CTG 252_26.pdf" vs complaint.externalId "CTG 252/2026".
        yield 'a) underscore + 2-digit year' => ['CTG 252_26', 'CTG 252/2026'];
        yield 'a) filename with .pdf' => ['CTG 252_26.pdf', 'CTG 252/2026'];
        yield 'a) without organism' => ['252/2026', 'CTG 252/2026'];
        yield 'a) dashes and lowercase' => ['ctg-252-2026', 'CTG 252/2026'];
        yield 'a) no space prefix' => ['CTG252/2026', 'CTG 252/2026'];
        // Real case b): "888_2026 CTPD" (filename) and "888/2026 CTPD" (AI).
        yield 'b) suffix organism, underscore' => ['888_2026 CTPD', '888/2026 CTPD'];
        yield 'b) suffix vs bare number' => ['888/2026 CTPD', '888/2026'];
        yield 'b) CTPDA alias' => ['CTPDA 888/2026', '888/2026 CTPD'];
        // Control: CTBG 2112/2026.
        yield 'control CTBG' => ['2112/2026', 'CTBG 2112/2026'];
        yield 'noise words + leading zeros' => ['Reclamación nº 02112/2026', '2112/2026'];
        yield 'spaces around slash' => ['2112 / 2026', '2112/2026'];
        yield 'non-breaking space' => ["CTG\u{00A0}252/2026", 'CTG 252/2026'];
        // Generic identifiers.
        yield 'REGAGE case' => ['regage26e00070208946', 'REGAGE26e00070208946'];
        yield 'portal ref separators' => ['2026-935306', '2026/935306'];
        yield 'AC portal number' => ['AC 2000000997001', 'AC2000000997001'];
        yield 'expediente prefix' => ['Expediente: 2026/935306', '2026/935306'];
        yield 'aliases CTA/CTAR' => ['CTA 45/2026', 'CTAR 45/2026'];
    }

    #[DataProvider('equivalentPairs')]
    public function testEquivalentVariants(string $a, string $b): void
    {
        self::assertTrue($this->normalizer->equivalent($a, $b), sprintf('"%s" should equal "%s"', $a, $b));
        self::assertTrue($this->normalizer->equivalent($b, $a));
    }

    /** @return iterable<string, array{string, string}> */
    public static function differentPairs(): iterable
    {
        yield 'other number' => ['CTG 252/2026', 'CTG 253/2026'];
        yield 'other year' => ['252/2026', '252/2025'];
        yield 'different garante' => ['CTG 252/2026', 'CTBG 252/2026'];
        yield 'complaint vs portal' => ['915/2026', '2026/935306'];
        yield 'RES vs RECL' => ['RES-2026/1987', 'RECL-2026/1407'];
        yield 'year-first is generic, not 1987/2026' => ['RES-2026/1987', '1987/2026'];
        yield 'REGAGE differ' => ['REGAGE26e00070208946', 'REGAGE26e00097580743'];
        yield 'substring is not a match' => ['2026/9353', '2026/935306'];
    }

    #[DataProvider('differentPairs')]
    public function testDifferentReferences(string $a, string $b): void
    {
        self::assertFalse($this->normalizer->equivalent($a, $b), sprintf('"%s" must not equal "%s"', $a, $b));
    }

    public function testShapes(): void
    {
        $ref = $this->normalizer->normalize('CTG 252_26');
        self::assertNotNull($ref);
        self::assertSame(NormalizedReference::KIND_NUMBERED, $ref->kind);
        self::assertSame('252/2026', $ref->key);
        self::assertSame('CTG', $ref->organism);
        self::assertSame('252/2026 (CTG)', $ref->label());

        $suffix = $this->normalizer->normalize('888/2026 CTPD');
        self::assertSame('CTPD', $suffix->organism);

        $generic = $this->normalizer->normalize('2026-E-RE-536');
        self::assertSame(NormalizedReference::KIND_GENERIC, $generic->kind);
        self::assertSame('2026ERE536', $generic->key);
    }

    public function testRejectsEmptyShortAndInvalid(): void
    {
        self::assertNull($this->normalizer->normalize(null));
        self::assertNull($this->normalizer->normalize('   '));
        self::assertNull($this->normalizer->normalize('E-12'), 'too short for a generic key');
        self::assertFalse($this->normalizer->equivalent(null, '252/2026'));
        // Year outside 1990–2099 is not a complaint number.
        self::assertSame(NormalizedReference::KIND_GENERIC, $this->normalizer->normalize('RECL-2026/1407')->kind);
    }
}
