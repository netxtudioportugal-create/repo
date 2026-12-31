<?php

namespace App\Support;

use Normalizer;

/**
 * Fingerprint schema full_record_v1 (Flow_ExamPrep_Fingerprint_Schema_full_record_v1.md,
 * in use since 2026-12-11, Domain D Batch 1 onward).
 *
 * SHA-256 of a canonical JSON of the whole English master record: schema name,
 * id, version (without "v"), task, level (integer), claim, stem, opts A-D, key,
 * rat A-D, source and scope (null when none). Every string is NFC-normalized,
 * whitespace runs become one space, and it is trimmed. Keys are sorted at every
 * level, separators are compact, non-ASCII and "/" are written as is.
 *
 * Items locked earlier keep the fingerprint of their own method; fingerprints
 * of different schemas are never compared.
 */
final class FullRecordFingerprint
{
    public const SCHEMA = 'full_record_v1';

    public const FIELDS = ['id', 'version', 'task', 'level', 'claim', 'stem', 'opts', 'key', 'rat', 'source', 'scope'];

    public static function canonical(array $record): string
    {
        $rec = ['fingerprint_schema' => self::SCHEMA];
        foreach (self::FIELDS as $field) {
            $rec[$field] = self::norm($record[$field] ?? null);
        }
        ksort($rec, SORT_STRING);

        return json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function of(array $record): string
    {
        return hash('sha256', self::canonical($record));
    }

    private static function norm(mixed $value): mixed
    {
        if (is_string($value)) {
            $nfc = Normalizer::normalize($value, Normalizer::FORM_C);

            return trim(preg_replace('/\s+/u', ' ', $nfc === false ? $value : $nfc));
        }
        if (is_array($value)) {
            ksort($value, SORT_STRING);

            return array_map([self::class, 'norm'], $value);
        }

        return $value; // int or null
    }
}
