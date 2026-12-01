<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional AI first draft of a template (Anthropic). Only the stated purpose and channel type are sent, never
 * recipient data (privacy policy §6). EA-4 (F-05, Q-01): bounded by a timeout, the answer is checked, a failure is
 * reported to the caller (null) instead of an empty draft, and the no-AI fallback is signed by the company itself.
 */
class AiNotifyService
{
    /**
     * @return array{subject: string, body: string}|null null when the AI draft failed
     */
    public function generateTemplate(string $purpose, string $channelType, string $company = 'your company'): ?array
    {
        $key = (string) config('services.anthropic.key', '');

        if ($key === '') {
            return [
                'subject' => "Your {$purpose} notification",
                'body' => "Hi {{ name }},\n\nThis is a notification about {$purpose}.\n\nRegards,\n{$company}",
            ];
        }

        $prompt = "You write short, plain transactional notifications for a business called {$company}.\n\n"
            ."Write a {$channelType} notification template for: {$purpose}\n\n"
            .'Return only JSON: {"subject": "...", "body": "..."}. Use {{ variable_name }} for dynamic content. No marketing tone.';

        try {
            $response = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                ->timeout(20)
                ->connectTimeout(5)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => (string) config('services.anthropic.model', 'claude-sonnet-4-6'),
                    'max_tokens' => 512,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ]);
        } catch (Throwable $e) {
            Log::warning('AI template draft failed.', ['reason' => class_basename($e)]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('AI template draft failed.', ['status' => $response->status()]);

            return null;
        }

        $text = trim((string) ($response->json('content.0.text') ?? ''));
        $text = (string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text);
        $decoded = json_decode($text, true);

        if (! is_array($decoded) || ! is_string($decoded['body'] ?? null) || trim($decoded['body']) === '') {
            return null;
        }

        return ['subject' => mb_substr((string) ($decoded['subject'] ?? ''), 0, 200), 'body' => mb_substr($decoded['body'], 0, 5000)];
    }
}
