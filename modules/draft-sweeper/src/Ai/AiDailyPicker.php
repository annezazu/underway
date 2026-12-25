<?php
declare(strict_types=1);

namespace DraftSweeper\Ai;

use DraftSweeper\Dashboard\DailyPicker;
use DraftSweeper\Drafts\DraftSnapshot;

/**
 * When an AI provider is configured, this picker hands the top deterministic
 * candidates to the model and asks it to choose the single most resonant one
 * for today, returning a short "why this one" nudge.
 *
 * Token-budget conscious: we send at most 3 candidates, each truncated to
 * ~200 chars of excerpt, plus up to 5 recent topic terms for context. The
 * AI response is constrained to a JSON object with two short fields.
 *
 * Falls back to deterministic top-1 when no provider is available, the
 * AiClient class is missing, or the response can't be parsed.
 *
 * Each AI call is billed to the site owner, so a successful pick is cached
 * per user per day in a single user-meta entry. The cache is keyed by a
 * signature of the candidate IDs and their modified times: a new or edited
 * draft, or a "Not today" dismissal, changes the candidates and re-asks the
 * model. Failed or unparseable responses are never cached.
 *
 * @phpstan-type Scored array{draft: DraftSnapshot, score: \DraftSweeper\Scoring\Score}
 */
final class AiDailyPicker
{
    private const MAX_CANDIDATES = 3;
    private const EXCERPT_CHARS  = 200;
    private const MAX_TOKENS     = 160;
    private const CACHE_META     = '_draft_sweeper_ai_pick';

    public function __construct(
        private readonly AiProviderResolver $resolver,
        private readonly DailyPicker $deterministic,
    ) {
    }

    /**
     * @param list<Scored> $scored
     * @param list<string> $recentTopicLabels  e.g. ['gardening', 'WordPress', 'travel']
     * @param int|null $day  Site-local day index; when given, the pick is cached for that day.
     * @return array{draft: DraftSnapshot, score: \DraftSweeper\Scoring\Score, nudge: string}|null
     */
    public function pick(array $scored, array $recentTopicLabels = [], ?int $day = null): ?array
    {
        $candidates = $this->deterministic->topN($scored, self::MAX_CANDIDATES);
        if ($candidates === []) {
            return null;
        }

        // Need at least one candidate. When there's only one, AI can't
        // "choose" between options — just return it as the pick with no nudge.
        if (count($candidates) === 1) {
            $top = $candidates[0];
            return ['draft' => $top['draft'], 'score' => $top['score'], 'nudge' => ''];
        }

        $userId    = $day !== null ? get_current_user_id() : 0;
        $signature = $userId > 0 ? $this->signature($candidates) : '';
        if ($userId > 0) {
            $cached = get_user_meta($userId, self::CACHE_META, true);
            if (is_array($cached)
                && ($cached['day'] ?? null) === $day
                && ($cached['sig'] ?? null) === $signature
            ) {
                foreach ($candidates as $row) {
                    if ($row['draft']->id === (int) ($cached['post_id'] ?? 0)) {
                        return ['draft' => $row['draft'], 'score' => $row['score'], 'nudge' => (string) ($cached['nudge'] ?? '')];
                    }
                }
            }
        }

        $prompt = $this->buildPrompt($candidates, $recentTopicLabels);
        $text   = $this->callAi($prompt);

        if ($text !== null && $text !== '') {
            $parsed = $this->parse($text);
            if ($parsed !== null) {
                foreach ($candidates as $row) {
                    if ($row['draft']->id === $parsed['post_id']) {
                        if ($userId > 0) {
                            update_user_meta($userId, self::CACHE_META, [
                                'day'     => $day,
                                'sig'     => $signature,
                                'post_id' => $parsed['post_id'],
                                'nudge'   => $parsed['nudge'],
                            ]);
                        }
                        return ['draft' => $row['draft'], 'score' => $row['score'], 'nudge' => $parsed['nudge']];
                    }
                }
            }
        }

        $top = $candidates[0];
        return ['draft' => $top['draft'], 'score' => $top['score'], 'nudge' => ''];
    }

    /**
     * Hash of the candidate IDs and their last-modified times. Posts are
     * already in the object cache from the draft query, so this adds no
     * database queries.
     *
     * @param list<Scored> $candidates
     */
    private function signature(array $candidates): string
    {
        $parts = [];
        foreach ($candidates as $row) {
            $id = $row['draft']->id;
            $parts[] = $id . ':' . (string) get_post_field('post_modified_gmt', $id);
        }
        return md5(implode('|', $parts));
    }

    /**
     * Make the actual AI call. When bundled inside Underway, routes through
     * Underway's shared client which tries the fluent `wp_ai_client_prompt()`
     * helper first and falls back to the static `AiClient::generateText()`
     * — so the call fires reliably on either AI Client surface.
     *
     * Falls back to a direct static call when running standalone.
     */
    private function callAi(string $prompt): ?string
    {
        if (defined('UNDERWAY_BUNDLED') && class_exists('\\Underway\\Ai\\AiClient')) {
            return \Underway\Ai\AiClient::generate_text($prompt, ['max_tokens' => self::MAX_TOKENS]);
        }

        $provider = $this->resolver->resolve();
        if ($provider === null || ! class_exists('\\WordPress\\AiClient\\AiClient')) {
            return null;
        }
        try {
            $response = \WordPress\AiClient\AiClient::generateText([
                'provider'   => $provider['id'],
                'prompt'     => $prompt,
                'max_tokens' => self::MAX_TOKENS,
            ]);
            return is_string($response) ? $response : (string) ($response['text'] ?? '');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param list<Scored> $candidates
     * @param list<string> $topics
     */
    private function buildPrompt(array $candidates, array $topics): string
    {
        $lines = [];
        foreach ($candidates as $row) {
            $d = $row['draft'];
            $excerpt = $this->trimExcerpt($d->excerpt !== '' ? $d->excerpt : $d->openingSentence);
            $title = $d->hasTitle ? $d->title : '(untitled)';
            $lines[] = sprintf('- id=%d | %d words | %s | %s', $d->id, $d->wordCount, $title, $excerpt);
        }
        $candidateBlock = implode("\n", $lines);
        $topicBlock = $topics === []
            ? '(none)'
            : implode(', ', array_slice($topics, 0, 5));

        return <<<PROMPT
Pick the ONE draft from the list below that the writer would most want to return to today, given the recent topics on their site. Reply with JSON only, no preamble: {"id": <int>, "nudge": "<one short sentence, max 18 words, evocative, no productivity language>"}.

Recent site topics: {$topicBlock}

Drafts:
{$candidateBlock}
PROMPT;
    }

    private function trimExcerpt(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return '(no excerpt)';
        }
        if (function_exists('mb_strimwidth')) {
            return mb_strimwidth($text, 0, self::EXCERPT_CHARS, '…');
        }
        return strlen($text) > self::EXCERPT_CHARS ? substr($text, 0, self::EXCERPT_CHARS - 1) . '…' : $text;
    }

    /** @return array{post_id:int,nudge:string}|null */
    private function parse(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        // Extract first {...} block in case the model wraps it in prose.
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $data = json_decode($text, true);
        if (! is_array($data)) {
            return null;
        }
        $id = isset($data['id']) ? (int) $data['id'] : 0;
        $nudge = isset($data['nudge']) ? trim((string) $data['nudge']) : '';
        if ($id <= 0) {
            return null;
        }
        return ['post_id' => $id, 'nudge' => $nudge];
    }
}
