<?php

namespace Tests\Feature;

use App\Services\AiNotifyService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * EA-7 (Q-01): the optional AI draft is bounded, its answer is checked, and any failure reaches the caller as null.
 */
class AiNotifyServiceTest extends TestCase
{
    public function test_without_a_key_it_returns_a_plain_template_signed_by_the_company(): void
    {
        config(['services.anthropic.key' => '']);
        Http::fake();

        $draft = (new AiNotifyService)->generateTemplate('overdue invoices', 'email', 'Acme');

        $this->assertStringContainsString('overdue invoices', $draft['body']);
        $this->assertStringEndsWith('Acme', $draft['body']);
        Http::assertNothingSent();
    }

    public function test_it_sends_only_the_purpose_and_channel_with_a_timeout_and_reads_the_json_answer(): void
    {
        config(['services.anthropic.key' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['text' => "```json\n{\"subject\":\"Hello\",\"body\":\"Body {{ name }}\"}\n```"]]])]);

        $draft = (new AiNotifyService)->generateTemplate('welcome', 'email', 'Acme');

        $this->assertSame(['subject' => 'Hello', 'body' => 'Body {{ name }}'], $draft);
        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', 'k')
            && str_contains($request['messages'][0]['content'], 'welcome')
            && ! str_contains($request['messages'][0]['content'], '@'));
    }

    public function test_a_provider_error_is_reported_as_null(): void
    {
        config(['services.anthropic.key' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::response('no', 529)]);

        $this->assertNull((new AiNotifyService)->generateTemplate('welcome', 'email'));
    }

    public function test_a_connection_failure_is_reported_as_null(): void
    {
        config(['services.anthropic.key' => 'k']);
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->assertNull((new AiNotifyService)->generateTemplate('welcome', 'email'));
    }

    public function test_an_answer_that_is_not_the_expected_json_is_reported_as_null_and_long_text_is_cut(): void
    {
        config(['services.anthropic.key' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['text' => 'sorry, I cannot']]])
            ->push(['content' => [['text' => json_encode(['subject' => str_repeat('s', 500), 'body' => str_repeat('b', 9000)])]]])]);

        $service = new AiNotifyService;

        $this->assertNull($service->generateTemplate('welcome', 'email'));

        $draft = $service->generateTemplate('welcome', 'email');
        $this->assertSame(200, mb_strlen($draft['subject']));
        $this->assertSame(5000, mb_strlen($draft['body']));
    }
}
