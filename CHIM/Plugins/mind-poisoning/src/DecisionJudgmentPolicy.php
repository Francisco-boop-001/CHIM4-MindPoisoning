<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Managers\SentimentManager\SentimentClassifier;

/** Pure builder and parser for CHIM 4 DecisionModelDriver::askMany() claim judgments. */
final class DecisionJudgmentPolicy
{
    public const MAX_DELTA_PER_DIMENSION = 5;
    public const MAX_TOTAL_DELTA = 10;
    private const DEADZONE = 0.35;

    /** Exact 0–4 score legend used by CHIM 4's SentimentQuestions. */
    private const LEGEND = [
        '0: Strong decrease in the sentiment.',
        '1: Slight decrease in the sentiment.',
        '2: No meaningful change in the sentiment.',
        '3: Slight increase in the sentiment.',
        '4: Strong increase in the sentiment.',
    ];

    /**
     * Builds the compact untrusted-data state JSON for one (listener, candidate) pair.
     *
     * @param array<string, mixed> $listener
     * @param array<string, mixed> $candidate
     * @param array{character_id: int|null, name: string, kind: 'npc'|'player'} $speaker
     * @return array<string, mixed>
     */
    public static function state(
        string $text,
        array $listener,
        array $candidate,
        array $speaker,
        bool $registeredReflection,
        int $maxTextBytes = 2000,
        int $maxPersonalityBytes = 600,
    ): array {
        $route = (string) ($listener['route'] ?? 'direct');

        return [
            'kind' => $registeredReflection ? 'registered_self_reflection' : 'spoken_gossip',
            'route' => $route,
            'evidence_note' => $registeredReflection
                ? 'This is the speaker\'s own registered self-reflection; treat it as evidence of the speaker\'s present stance.'
                : ($route === 'overheard'
                    ? 'Overheard second-hand gossip; weigh cautiously based on listener personality and feelings toward speaker.'
                    : 'Direct speech heard by listener; fallible gossip, not objective truth.'),
            'speaker' => [
                'name' => self::truncateBytes((string) $speaker['name'], 120),
                'kind' => $speaker['kind'],
            ],
            'listener' => [
                'name' => self::truncateBytes((string) ($listener['ownerName'] ?? ''), 120),
                'personality' => self::truncateBytes((string) ($listener['personality'] ?? ''), $maxPersonalityBytes),
            ],
            'listener_feelings_toward_speaker' => is_array($listener['sourceFeelings'] ?? null)
                ? self::nonZeroFeelings($listener['sourceFeelings'])
                : null,
            'subject' => [
                'name' => self::truncateBytes((string) ($candidate['name'] ?? ''), 120),
                'kind' => (string) ($candidate['targetKind'] ?? 'npc'),
                'current_feelings' => is_array($candidate['feelings'] ?? null)
                    ? self::nonZeroFeelings($candidate['feelings'])
                    : [],
                'current_labels' => is_array($candidate['labels'] ?? null) ? array_values($candidate['labels']) : [],
            ],
            'utterance' => self::truncateBytes($text, $maxTextBytes),
        ];
    }

    /**
     * Builds the 18 batched questions (1 claim gate + 17 dimension scores) for one pair.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function questions(
        string $listenerName,
        string $subjectName,
        string $route,
        bool $registeredReflection,
    ): array {
        $gateInstruction = $registeredReflection
            ? sprintf(
                'Does %s\'s self-reflection express a sentiment, opinion, or judgment about %s?',
                $listenerName,
                $subjectName
            )
            : sprintf(
                'Does this %s utterance actually make a claim, opinion, or judgment about %s relevant to how %s feels about %s?',
                $route === 'overheard' ? 'overheard' : 'spoken',
                $subjectName,
                $listenerName,
                $subjectName
            );

        $questions = [
            'about_subject' => [
                'type' => 'choice',
                'instructions' => $gateInstruction,
                'criteria' => [
                    'yes' => sprintf('The utterance expresses a meaningful claim, praise, criticism, or feeling about %s.', $subjectName),
                    'no' => sprintf('The utterance only passes %s\'s name, refers to someone else, or carries no emotional relevance for %s.', $subjectName, $subjectName),
                ],
            ],
        ];

        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $questions[strtolower($dimension)] = [
                'type' => 'score',
                'instructions' => sprintf(
                    'From %s\'s perspective, how should %s\'s %s toward %s change after hearing this?',
                    $listenerName,
                    $listenerName,
                    strtolower($dimension),
                    $subjectName
                ),
                'criteria' => self::LEGEND,
            ];
        }

        return $questions;
    }

    /**
     * Converts validated DecisionModelDriver::askMany() answers into Mind Poisoning judgment format.
     *
     * @param array<string, array<string, mixed>> $answers
     * @return array{mentioned: bool, delta: array<string, int>}
     */
    public static function parse(array $answers, string $route): array
    {
        $gate = $answers['about_subject'] ?? null;
        if (!is_array($gate) || ($gate['type'] ?? null) !== 'choice' || ($gate['choice'] ?? 'no') !== 'yes') {
            return ['mentioned' => false, 'delta' => []];
        }

        $scale = $route === 'overheard' ? 1.0 : 2.0;
        $raw = [];
        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $answer = $answers[strtolower($dimension)] ?? null;
            if (!is_array($answer) || ($answer['type'] ?? null) !== 'score' || !is_numeric($answer['score'] ?? null)) {
                continue;
            }
            $score = (float) $answer['score'];
            if ($score < 0.0 || $score > 4.0) {
                continue;
            }
            $diff = $score - 2.0;
            if (abs($diff) < self::DEADZONE) {
                continue;
            }
            $change = (int) round($diff * $scale);
            $change = max(-self::MAX_DELTA_PER_DIMENSION, min(self::MAX_DELTA_PER_DIMENSION, $change));
            if ($change !== 0) {
                $raw[$dimension] = $change;
            }
        }

        if ($raw === []) {
            return ['mentioned' => true, 'delta' => []];
        }

        // Enforce total absolute change cap of 10: keep largest-magnitude dimensions first, alphabetical tie-break.
        $dims = array_keys($raw);
        usort($dims, static fn (string $a, string $b): int => (abs($raw[$b]) <=> abs($raw[$a])) ?: strcmp($a, $b));

        $capped = [];
        $remaining = self::MAX_TOTAL_DELTA;
        foreach ($dims as $dim) {
            if ($remaining <= 0) {
                break;
            }
            $val = $raw[$dim];
            $mag = abs($val);
            if ($mag <= $remaining) {
                $capped[$dim] = $val;
                $remaining -= $mag;
            } else {
                $capped[$dim] = $val > 0 ? $remaining : -$remaining;
                $remaining = 0;
            }
        }
        ksort($capped, SORT_STRING);

        return ['mentioned' => true, 'delta' => $capped];
    }

    /**
     * @param array<string, mixed> $vector
     * @return array<string, int>
     */
    private static function nonZeroFeelings(array $vector): array
    {
        $out = [];
        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $value = (int) ($vector[$dimension] ?? 0);
            if ($value > 0) {
                $out[$dimension] = $value;
            }
        }

        return $out;
    }

    private static function truncateBytes(string $text, int $maxBytes): string
    {
        $text = trim($text);
        if ($maxBytes <= 0 || strlen($text) <= $maxBytes) {
            return $text;
        }

        return mb_strcut($text, 0, $maxBytes, 'UTF-8');
    }
}
