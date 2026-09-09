<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\AI\Support;

/**
 * Recovers the JSON object from a completion that may be wrapped in prose or fences.
 */
final class JsonExtractor
{
    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $text): ?array
    {
        $candidates = [trim($text)];

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $text, $matches) === 1) {
            array_unshift($candidates, trim($matches[1]));
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $candidates[] = substr($text, $start, $end - $start + 1);
        }

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            $decoded = json_decode($candidate, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
