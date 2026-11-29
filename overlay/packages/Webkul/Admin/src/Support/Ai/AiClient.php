<?php

namespace Webkul\Admin\Support\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * One JSON answer from the AI provider chosen on Settings > TXN Settings >
 * Automation > AI reply booking (automation.ai.provider): OpenAI (Chat
 * Completions, structured outputs) or Anthropic (Messages API, structured
 * outputs). Both get the same system prompt, user text and JSON schema and
 * return the decoded object. No conversation is kept: one call, one answer.
 * Throws RuntimeException on anything unexpected (the caller sends the case
 * to an admin).
 */
final class AiClient
{
    public const PROVIDERS = ['openai' => 'OpenAI (ChatGPT API)', 'anthropic' => 'Anthropic (Claude API)'];

    /** @return array{data: array, model: string, tokens: int} */
    public function json(string $system, string $user, array $schema): array
    {
        $provider = (string) config('automation.ai.provider', 'openai');

        return match ($provider) {
            'anthropic' => $this->anthropic($system, $user, $schema),
            default => $this->openai($system, $user, $schema),
        };
    }

    public static function model(): string
    {
        $provider = (string) config('automation.ai.provider', 'openai');
        $model = trim((string) config('automation.ai.model', ''));

        return $model !== '' ? $model : (string) config("automation.ai.{$provider}_model");
    }

    public static function hasKey(): bool
    {
        $key = trim((string) config('automation.ai.'.(config('automation.ai.provider') === 'anthropic' ? 'anthropic_key' : 'openai_key')));

        return $key !== '' && $key !== 'CHANGE_ME';
    }

    private function openai(string $system, string $user, array $schema): array
    {
        $model = self::model();

        try {
            $response = Http::withToken($this->key('openai_key'))
                ->acceptJson()
                ->timeout(30)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    // max_completion_tokens (not max_tokens) and no temperature,
                    // so newer OpenAI models chosen in Settings work too.
                    'max_completion_tokens' => 2000,
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'reply_reading', 'strict' => true, 'schema' => $schema],
                    ],
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Krayin could not connect to OpenAI.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('OpenAI refused the request (HTTP '.$response->status().'): '.mb_substr((string) ($response->json('error.message') ?? ''), 0, 200));
        }

        if ($response->json('choices.0.message.refusal')) {
            throw new RuntimeException('OpenAI declined to read this message.');
        }

        return [
            'data' => $this->decode((string) $response->json('choices.0.message.content')),
            'model' => (string) ($response->json('model') ?? $model),
            'tokens' => (int) $response->json('usage.total_tokens'),
        ];
    }

    private function anthropic(string $system, string $user, array $schema): array
    {
        $model = self::model();

        try {
            $response = Http::withHeaders([
                'x-api-key' => $this->key('anthropic_key'),
                'anthropic-version' => '2026-10-21',
            ])
                ->acceptJson()
                ->timeout(30)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    'max_tokens' => 1024,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                    'output_config' => [
                        'effort' => 'low',
                        'format' => ['type' => 'json_schema', 'schema' => $schema],
                    ],
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Krayin could not connect to Anthropic.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Anthropic refused the request (HTTP '.$response->status().'): '.mb_substr((string) ($response->json('error.message') ?? ''), 0, 200));
        }

        if ($response->json('stop_reason') === 'refusal') {
            throw new RuntimeException('Anthropic declined to read this message.');
        }

        $text = collect((array) $response->json('content'))->where('type', 'text')->pluck('text')->implode('');

        return [
            'data' => $this->decode($text),
            'model' => (string) ($response->json('model') ?? $model),
            'tokens' => (int) $response->json('usage.input_tokens') + (int) $response->json('usage.output_tokens'),
        ];
    }

    private function key(string $name): string
    {
        if (! self::hasKey()) {
            throw new RuntimeException('No API key for the AI provider (Settings > TXN Settings > Automation > AI reply booking).');
        }

        return trim((string) config("automation.ai.{$name}"));
    }

    private function decode(string $text): array
    {
        $data = json_decode(trim($text), true);

        if (! is_array($data)) {
            throw new RuntimeException('The AI did not answer with valid JSON.');
        }

        return $data;
    }
}
