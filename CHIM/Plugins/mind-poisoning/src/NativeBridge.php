<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Core\DbManager\Dao\SentimentDecisionCacheDAO;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Workers\Sentiments\SentimentWorker;
use JsonException;
use RuntimeException;
use Throwable;

/** Thin CHIM 4 adapter wrapping plugin context reads, LLM calls, and logging. */
class NativeBridge
{
    private const MAX_CATALOG_NPCS = 4096;
    private const MODEL_SETTING = 'llm_connector';
    private const MODEL_MAX_TOKENS = 4096;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function context(): PluginContext
    {
        return $this->context;
    }

    /** @return array{enabled: bool, overhearing: bool, injectPromptSection: bool, judgmentMode: 'decision'|'llm'}|null */
    public function controls(): ?array
    {
        try {
            $enabled = $this->context->setting('enabled');
            $overhearing = $this->context->setting('overhearing');
            $injectPromptSection = $this->context->setting('inject_prompt_section');
            $judgmentMode = $this->context->setting('judgment_mode');
        } catch (Throwable) {
            return null;
        }
        if (!is_bool($enabled) || !is_bool($overhearing) || !is_bool($injectPromptSection)
            || ($judgmentMode !== 'decision' && $judgmentMode !== 'llm')) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'overhearing' => $overhearing,
            'injectPromptSection' => $injectPromptSection,
            'judgmentMode' => $judgmentMode,
        ];
    }

    /** @return array{playthroughId: string, sessionId: ?string, controlRevision: int}|null */
    public function scope(): ?array
    {
        $row = $this->context->database()->fetchOne(
            'SELECT p.playthrough_id::text AS playthrough_id, '
            . 'p.companion_comment_session::text AS session_id, t.control_revision '
            . 'FROM core_playthrough p CROSS JOIN core_timeline_control t '
            . 'WHERE p.active = TRUE AND t.control_id = 1 LIMIT 1'
        );
        if ($row === null) {
            return null;
        }
        $playthroughId = $row['playthrough_id'] ?? null;
        $sessionId = $row['session_id'] ?? null;
        $controlRevision = self::nonNegativeInt($row['control_revision'] ?? null);
        if (!is_string($playthroughId) || $playthroughId === '' || $controlRevision === null
            || ($sessionId !== null && !is_string($sessionId))) {
            return null;
        }

        return [
            'playthroughId' => $playthroughId,
            'sessionId' => $sessionId,
            'controlRevision' => $controlRevision,
        ];
    }

    /** @return array<string, mixed>|null */
    public function event(int $eventId): ?array
    {
        if ($eventId < 1) {
            return null;
        }
        $row = $this->context->database()->fetchOne(
            'SELECT e.id, e.playthrough_id::text AS playthrough_id, e.gamets, e.gametm, '
            . 'e.event_type, e.dialogue_status, e.chain_id, e.request_id, '
            . 'e.characters_present::text AS characters_present_raw, '
            . 'e.payload::text AS payload_raw, '
            . 'e.context_metadata::text AS metadata_raw, '
            . 'r.request_type, r.input_mode, r.request_payload::text AS request_payload_raw '
            . 'FROM core_context_event e '
            . 'LEFT JOIN core_dialogue_request r ON r.request_id = e.request_id '
            . 'WHERE e.id = ?',
            [$eventId]
        );
        if ($row === null) {
            return null;
        }

        $id = self::positiveInt($row['id'] ?? null);
        $gamets = self::nonNegativeInt($row['gamets'] ?? null);
        $gametm = self::nonNegativeInt($row['gametm'] ?? 0);
        if ($id !== $eventId || $gamets === null || $gametm === null
            || !is_string($row['playthrough_id'] ?? null) || !is_string($row['event_type'] ?? null)) {
            return null;
        }

        try {
            $characters = self::decodeJson($row['characters_present_raw'] ?? null, false);
            $payload = self::decodeJson($row['payload_raw'] ?? null, true);
            $metadata = self::decodeJson($row['metadata_raw'] ?? null, true);
            $requestPayload = ($row['request_payload_raw'] ?? null) === null
                ? null
                : self::decodeJson($row['request_payload_raw'], true);
        } catch (JsonException) {
            return null;
        }
        if ($characters === null || $payload === null || $metadata === null) {
            return null;
        }

        return [
            'eventId' => $id,
            'playthroughId' => $row['playthrough_id'],
            'gamets' => $gamets,
            'gametm' => $gametm,
            'eventType' => $row['event_type'],
            'dialogueStatus' => is_string($row['dialogue_status'] ?? null) ? $row['dialogue_status'] : null,
            'chainId' => is_string($row['chain_id'] ?? null) ? $row['chain_id'] : null,
            'requestId' => is_string($row['request_id'] ?? null) ? $row['request_id'] : null,
            'charactersPresent' => $characters,
            'payload' => $payload,
            'metadata' => $metadata,
            'requestPayload' => $requestPayload,
            'request' => is_string($row['request_type'] ?? null) ? [
                'type' => $row['request_type'],
                'inputMode' => is_string($row['input_mode'] ?? null) ? $row['input_mode'] : null,
            ] : null,
        ];
    }

    /** @return list<array{characterId: int, name: string, hasActor: bool}> */
    public function catalog(): array
    {
        $rows = $this->context->database()->fetchAll(
            'SELECT n.character_id, n.canonical_name, '
            . 'CASE WHEN EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id) '
            . 'THEN 1 ELSE 0 END AS has_actor '
            . 'FROM core_npc n ORDER BY lower(n.canonical_name), n.character_id LIMIT ?',
            [self::MAX_CATALOG_NPCS + 1]
        );
        if (count($rows) > self::MAX_CATALOG_NPCS) {
            throw new RuntimeException('catalog_limit');
        }

        $catalog = [];
        foreach ($rows as $row) {
            $characterId = self::positiveInt($row['character_id'] ?? null);
            $name = $row['canonical_name'] ?? null;
            if ($characterId === null || !is_string($name) || trim($name) === '') {
                continue;
            }
            $hasActor = match ($row['has_actor'] ?? null) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => throw new RuntimeException('catalog_row_invalid'),
            };
            $catalog[] = ['characterId' => $characterId, 'name' => trim($name), 'hasActor' => $hasActor];
        }

        return $catalog;
    }

    /** @return array{characterId: int, name: string, personality: string}|null */
    public function profile(int $characterId): ?array
    {
        $profile = $characterId < 1 ? null : $this->context->core()->npcs()->get($characterId);
        if ($profile === null || !is_string($profile['name'] ?? null) || trim($profile['name']) === '') {
            return null;
        }
        $personality = is_string($profile['personality'] ?? null) ? $profile['personality'] : '';

        return [
            'characterId' => $characterId,
            'name' => trim($profile['name']),
            'personality' => mb_substr($personality, 0, 1200, 'UTF-8'),
        ];
    }

    /** @return array{name: string, aliases: list<string>} */
    public function player(string $playthroughId): array
    {
        $summary = $this->context->core()->player()->summary();
        $display = is_string($summary['name'] ?? null) && trim($summary['name']) !== ''
            ? trim($summary['name'])
            : 'Player';
        $aliases = [];
        try {
            $saveNames = SentimentManager::playerNamesFor($playthroughId);
            foreach ([$saveNames['match'] ?? '', $saveNames['display'] ?? ''] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    $aliases[] = trim($candidate);
                }
            }
        } catch (Throwable) {
            // Fall back to summary name only.
        }
        $normalized = PlayerName::forSave($display);
        if ($normalized !== '') {
            $aliases[] = $normalized;
        }

        return [
            'name' => $display,
            'aliases' => array_values(array_unique($aliases)),
        ];
    }

    /** @param list<array{role: string, content: string}> $messages */
    public function judge(array $messages): string
    {
        return $this->context->llm()->chat(
            $messages,
            self::MODEL_SETTING,
            ['max_tokens' => self::MODEL_MAX_TOKENS, 'temperature' => 0.2, 'json' => true]
        );
    }

    /**
     * Calls CHIM 4's DecisionModelDriver::askMany() with SentimentDecisionCacheDAO caching.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $questions
     * @return array<string, array<string, mixed>>
     */
    public function judgeDecision(array $state, array $questions): array
    {
        $connectorId = $this->resolveDecisionConnectorId();
        if ($connectorId === null) {
            throw new RuntimeException('decision_connector_missing');
        }

        $driver = LLMWrapper::forDecisionConnectorId($connectorId);
        $stateJson = '';
        $body = '';
        $current = $state;
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $stateJson = json_encode((object) $current, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                $body = $driver->previewBody($stateJson, $questions);
                break;
            } catch (DriverRequestException $exception) {
                if (!str_starts_with($exception->getMessage(), DecisionModelDriver::STATE_TOO_LARGE) || $attempt === 5) {
                    throw $exception;
                }
                if (is_string($current['utterance'] ?? null) && strlen($current['utterance']) > 250) {
                    $current['utterance'] = mb_strcut($current['utterance'], 0, max(250, (int) floor(strlen($current['utterance']) * 0.6)), 'UTF-8');
                } elseif (is_array($current['listener'] ?? null) && is_string($current['listener']['personality'] ?? null) && strlen($current['listener']['personality']) > 0) {
                    $current['listener']['personality'] = '';
                } else {
                    throw $exception;
                }
            }
        }

        $key = hash('sha256', $body);
        $cached = SentimentDecisionCacheDAO::find($key);
        if (is_array($cached['answers'] ?? null)) {
            return $cached['answers'];
        }

        $answers = $driver->askMany($stateJson, $questions, 45.0, 131072, 'decision.plugin.mind_poisoning');
        SentimentDecisionCacheDAO::store($key, $driver->getModel(), ['answers' => $answers]);

        return $answers;
    }

    private function resolveDecisionConnectorId(): ?int
    {
        try {
            $selected = $this->context->setting('decision_connector');
        } catch (Throwable) {
            $selected = 0;
        }
        if (is_int($selected) && $selected > 0) {
            $usable = ConfigManager::usableDecisionConnectorId($selected);
            if ($usable !== null) {
                return $usable;
            }
        }

        $config = new ConfigManager();
        $fromSentiments = SentimentWorker::connectorId($config);
        if ($fromSentiments !== null) {
            return $fromSentiments;
        }

        return ConfigManager::usableDecisionConnectorId($config->decisionConnectorId(ConfigManager::LLM_DECISIONS));
    }

    /** @param array<string, scalar> $fields */
    public function log(string $reason, array $fields = [], int $level = Logger::INFO): void
    {
        $parts = ['reason=' . $reason];
        foreach ($fields as $key => $value) {
            if (is_bool($value)) {
                $parts[] = $key . '=' . ($value ? 'true' : 'false');
            } elseif (is_int($value) || is_float($value) || (is_string($value) && strlen($value) <= 64)) {
                $parts[] = $key . '=' . $value;
            }
        }
        $this->context->log($level, implode(' ', $parts));
    }

    /** @return array<mixed>|null */
    private static function decodeJson(mixed $raw, bool $expectObject): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }
        if ($expectObject && $decoded !== [] && array_is_list($decoded)) {
            return null;
        }

        return $decoded;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            $parsed = (int) $value;
            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
