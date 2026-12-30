<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

/**
 * Deterministic extraction of candidate references from a document's own
 * content (filename, AI summary/title/description/keyPoints and the HEAD of
 * the full text), independent of what the model put in referenceNumber.
 *
 * Extracted references are a REFERENCE signal (match level 1), not keywords.
 * Only identifiers that name the case itself are extracted:
 *  - REGAGE registry numbers and AC… portal numbers (always);
 *  - "expediente nº X" (always);
 *  - complaint numbers NNN/YYYY tied to a garante ("CTG 252_26",
 *    "888/2026 CTPD", "Reclamación nº 2112/2026") — only for complaint-phase
 *    documents, where that number identifies the complaint.
 *
 * The full text is scanned only in its first FULL_TEXT_HEAD characters: the
 * case's own reference lives in the header; the body of a resolution cites
 * other resolutions ("R/0342/2024") that must not become match signals.
 */
final class ReferenceExtractor
{
    public const FULL_TEXT_HEAD = 2500;

    /** Garante codes accepted around a complaint number in free text. */
    public const GARANTES = ['CTBG', 'CTPD', 'CTPDA', 'CTG', 'CTAR', 'CTA', 'GAIP', 'CTCYL', 'CTCM', 'CTCLM', 'CRT', 'CTRM', 'CTIB', 'CTEX', 'CTCAN', 'CTC', 'CTN', 'CTPV', 'CVT', 'CTAPR'];

    /**
     * @param list<string|null> $texts
     * @return list<string> raw references, first-seen order, no duplicates
     */
    public function extract(array $texts, bool $complaintPhase): array
    {
        $text = implode("\n", array_filter($texts, static fn ($t) => \is_string($t) && $t !== ''));
        if ($text === '') {
            return [];
        }
        // Filenames use "_" for "/" ("CTG 252_26.pdf").
        $text = (string) preg_replace('/\.pdf\b/i', ' ', $text);

        $found = [];
        $add = static function (string $ref) use (&$found): void {
            $ref = trim($ref, " \t\n\r.,;:");
            if ($ref !== '' && !\in_array($ref, $found, true)) {
                $found[] = $ref;
            }
        };

        if (preg_match_all('/\bREGAGE\d{2}[A-Z]\d{8,}\b/i', $text, $m)) {
            array_map($add, $m[0]);
        }
        if (preg_match_all('/\bAC\d{10,}\b/', $text, $m)) {
            array_map($add, $m[0]);
        }
        if (preg_match_all('/\b(?:expediente|expte\.?)\s*(?:n\s*[º°o]\.?\s*)?:?\s*([A-Z0-9][A-Z0-9\/_.\-]{3,30}[A-Z0-9])/iu', $text, $m)) {
            foreach ($m[1] as $ref) {
                // Must carry a digit — "expediente de contratación" is prose.
                if (preg_match('/\d{3,}/', $ref)) {
                    $add($ref);
                }
            }
        }

        if ($complaintPhase) {
            $g = implode('|', self::GARANTES);
            // Prefixed: "CTG 252_26", "CTBG nº 2112/2026", "R/CTBG 30/2026" is NOT matched (R/ prefix = cited resolution).
            if (preg_match_all('/(?<![\/\w])(?:' . $g . ')\s*(?:n\s*[º°]\.?\s*)?\d{1,6}\s*[\/_\-]\s*(?:\d{4}|\d{2})\b/iu', $text, $m)) {
                array_map($add, $m[0]);
            }
            // Suffixed: "888/2026 CTPD", "888_2026 CTPD".
            if (preg_match_all('/(?<![\/\w])\d{1,6}\s*[\/_\-]\s*\d{4}\s+(?:' . $g . ')\b/iu', $text, $m)) {
                array_map($add, $m[0]);
            }
            // "Reclamación nº 2112/2026", "reclamación 915/2026".
            if (preg_match_all('/\breclamaci[oó]n\s*(?:n\s*[º°o]\.?\s*)?:?\s*(\d{1,6}\s*\/\s*\d{4})\b/iu', $text, $m)) {
                array_map($add, $m[1]);
            }
        }

        return $found;
    }

    /**
     * Texts of a document to scan: filename + AI fields + head of full text.
     *
     * @param array<string, mixed> $analysis
     * @return list<string|null>
     */
    public static function textsFor(array $analysis, ?string $filename, ?string $fullText): array
    {
        $keyPoints = \is_array($analysis['keyPoints'] ?? null) ? implode("\n", array_filter($analysis['keyPoints'], 'is_string')) : null;

        return [
            $filename,
            \is_string($analysis['summary'] ?? null) ? $analysis['summary'] : null,
            \is_string($analysis['requestTitle'] ?? null) ? $analysis['requestTitle'] : null,
            \is_string($analysis['requestDescription'] ?? null) ? $analysis['requestDescription'] : null,
            $keyPoints,
            $fullText !== null ? mb_substr($fullText, 0, self::FULL_TEXT_HEAD) : null,
        ];
    }
}
