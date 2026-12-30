<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

/**
 * Pure canonicalisation of case references so that the variants seen in
 * production compare equal (docs/document-processing.md, "Match"):
 *
 *   "CTG 252_26" = "CTG 252/2026" = "ctg-252-2026" = "252/2026" (organism optional)
 *   "888_2026 CTPD" = "888/2026 CTPD" = "888/2026" = "CTPDA 888/2026" (alias)
 *   "Reclamación nº 0252/2026" = "252/2026"            (noise words, leading zeros)
 *   "REGAGE26e00070208946" = "regage26E00070208946"     (case, generic skeleton)
 *   "2026/935306" = "2026-935306" = "2026 935306"       (generic, separators)
 *
 * Numbered references are compared by number + year; their organism only has
 * to be compatible. Everything else falls back to the uppercase alphanumeric
 * skeleton. Too-short skeletons (< MIN_GENERIC_LENGTH) are discarded: they
 * would collide across unrelated requests.
 */
final class ReferenceNormalizer
{
    public const MIN_GENERIC_LENGTH = 5;

    /**
     * Same organism written with different codes (source codes vs
     * ComplaintOrganism::shortName, see CLAUDE.md: CTAR≠CTA, CRT≠CTCLM,
     * CTPD≠CTPDA). Canonical value on the right.
     */
    private const ORGANISM_ALIASES = [
        'CTA' => 'CTAR',
        'CTPDA' => 'CTPD',
        'CRT' => 'CTCLM',
    ];

    /** Words that never belong to the reference itself. */
    private const NOISE = '/^(?:(?:EXPEDIENTE|EXPTE|EXP|RECLAMACION|RECLAMACIÓN|REFERENCIA|REF|RESOLUCION|RESOLUCIÓN|NUM|NUMERO|NÚMERO)\.?\s*)+(?:N\s*[º°O]?\.?\s*[º°]?\s*)?:?\s*/u';

    private const NUMBERED = '/^(?:(?P<org>[A-Z]{2,6})[\s._\-]*)?(?:N[º°]\.?\s*)?(?P<num>\d{1,6})\s*[\/_\-]\s*(?P<year>\d{4}|\d{2})(?:[\s._\-]*(?P<org2>[A-Z]{2,6}))?$/u';

    public function normalize(?string $raw): ?NormalizedReference
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $raw)));
        if ($clean === '') {
            return null;
        }

        $upper = mb_strtoupper($this->stripAccents($clean));
        $upper = (string) preg_replace('/\.PDF$/', '', $upper);
        $upper = trim((string) preg_replace(self::NOISE, '', $upper));

        if (preg_match(self::NUMBERED, $upper, $m)) {
            $year = $this->year($m['year']);
            $org = $m['org'] !== '' ? $m['org'] : ($m['org2'] ?? '');
            // "N" is the "nº" marker, not an organism.
            if ($year !== null && !\in_array($org, ['N', 'NO', 'NUM'], true)) {
                $number = ltrim($m['num'], '0');

                return NormalizedReference::numbered(
                    $raw,
                    $number === '' ? '0' : $number,
                    $year,
                    $org !== '' ? (self::ORGANISM_ALIASES[$org] ?? $org) : null,
                );
            }
        }

        $skeleton = (string) preg_replace('/[^A-Z0-9]/', '', $upper);
        if (\strlen($skeleton) < self::MIN_GENERIC_LENGTH) {
            return null;
        }

        return NormalizedReference::generic($raw, $skeleton);
    }

    /**
     * @param iterable<string|null> $raws
     * @return list<NormalizedReference> unique by kind+key+organism
     */
    public function normalizeAll(iterable $raws): array
    {
        $out = [];
        foreach ($raws as $raw) {
            $ref = $this->normalize($raw);
            if ($ref !== null) {
                $out[$ref->kind . '|' . $ref->key . '|' . $ref->organism] = $ref;
            }
        }

        return array_values($out);
    }

    public function equivalent(?string $a, ?string $b): bool
    {
        $na = $this->normalize($a);
        $nb = $this->normalize($b);

        return $na !== null && $nb !== null && $na->matches($nb);
    }

    public static function canonicalOrganism(?string $code): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }
        $upper = mb_strtoupper(trim($code));

        return self::ORGANISM_ALIASES[$upper] ?? $upper;
    }

    private function year(string $digits): ?int
    {
        $year = (int) $digits;
        if (\strlen($digits) === 2) {
            $year += 2000;
        }

        return $year >= 1990 && $year <= 2099 ? $year : null;
    }

    private function stripAccents(string $s): string
    {
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'ü' => 'u', 'Ü' => 'U']);
    }
}
