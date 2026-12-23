<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\McpConfirmationToken;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Services\CallValidatorInterface;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\LlmClient\Services\McpToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A destructive tool call goes ahead only with the confirmation token it was
 * given, sent from the same session with the same arguments, once. An id
 * guessed from the real one, or made the way the framework makes ids at the
 * same moment, is refused like any unknown token, whatever generator made
 * the real one; so is the real token from another session or with other
 * arguments. A refused call reaches nothing.
 */
class ConfirmationTokenGuessTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'contacts.destroy';

    private const ARGUMENTS = ['path' => ['contact' => 'contact-1']];

    private McpSession $session;

    private McpSession $otherSession;

    private McpToolExecutor $executor;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->session = McpSession::create(['user_id' => $user->id, 'protocol_version' => '2025-03-26']);
        $this->otherSession = McpSession::create(['user_id' => $user->id, 'protocol_version' => '2025-03-26']);

        $registry = Mockery::mock(McpToolRegistry::class);
        $registry->shouldReceive('findTool')->with(self::TOOL)->andReturn([
            'name' => self::TOOL,
            'inputSchema' => [],
            '_meta' => [
                'operationId' => 'destroyContact',
                'method' => 'DELETE',
                'path' => '/clarion-app/contacts/contact/{contact}',
            ],
        ]);
        $validator = Mockery::mock(CallValidatorInterface::class);
        $validator->shouldReceive('validate')->andReturn(['status' => 'confirm', 'reason' => 'DELETE requests require user confirmation']);

        Http::fake(['*' => Http::response(['deleted' => true], 200)]);

        $this->executor = new McpToolExecutor($registry, $validator, fn () => 'test-access-token');

        $asked = $this->executor->executeTool(self::TOOL, self::ARGUMENTS, $this->session);
        $this->assertFalse($asked['isError'], 'precondition: the call asks for confirmation');
        $content = json_decode($asked['content'][0]['text'], true);
        $this->assertTrue($content['confirmation_required'], 'precondition: confirmation required');
        $this->token = $content['confirmation_token'];
        Http::assertNothingSent();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function refusedCalls(): array
    {
        return [
            'an id one above the real token' => ['derived_up'],
            'an id one below the real token' => ['derived_down'],
            'a COMB id made at the same moment' => ['comb_now'],
            'a version-7 id made at the same moment' => ['v7_now'],
            'the real token from another session' => ['other_session'],
            'the real token with other arguments' => ['other_arguments'],
        ];
    }

    #[Test]
    #[DataProvider('refusedCalls')]
    public function a_guessed_or_misused_token_is_refused_and_nothing_is_called(string $case): void
    {
        $tokenRow = McpConfirmationToken::findOrFail($this->token);
        [$tokenId, $arguments, $session] = match ($case) {
            'derived_up' => [self::nextLastDigit($this->token, 1), self::ARGUMENTS, $this->session],
            'derived_down' => [self::nextLastDigit($this->token, 15), self::ARGUMENTS, $this->session],
            'comb_now' => [(string) Str::orderedUuid(), self::ARGUMENTS, $this->session],
            'v7_now' => [(string) Str::uuid7($tokenRow->created_at), self::ARGUMENTS, $this->session],
            'other_session' => [$this->token, self::ARGUMENTS, $this->otherSession],
            'other_arguments' => [$this->token, ['path' => ['contact' => 'contact-2']], $this->session],
        };
        if (!in_array($case, ['other_session', 'other_arguments'], true)) {
            $this->assertNotSame($this->token, $tokenId, 'precondition: not the real token');
        }
        if (str_starts_with($case, 'derived')) {
            $this->assertSame(substr($this->token, 0, 13), substr($tokenId, 0, 13), 'precondition: the same first 48 bits');
        }

        $result = $this->executor->executeTool(self::TOOL, $arguments + ['_confirmation_token' => $tokenId], $session);

        $this->assertSame(
            ['content' => [['type' => 'text', 'text' => 'Error: Invalid confirmation token']], 'isError' => true],
            $result,
        );
        Http::assertNothingSent();
        $this->assertNull(McpConfirmationToken::findOrFail($this->token)->used_at, 'the real token is not used up');

        // The refusal leaves the real call as it was.
        $this->assertFalse($this->confirm()['isError']);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_real_token_from_the_same_session_with_the_same_arguments_goes_ahead_once(): void
    {
        $first = $this->confirm();

        $this->assertFalse($first['isError']);
        $this->assertSame(['deleted' => true], json_decode($first['content'][0]['text'], true));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), 'api/clarion-app/contacts/contact/contact-1'));
        $this->assertNotNull(McpConfirmationToken::findOrFail($this->token)->used_at, 'the token is used up');

        $second = $this->confirm();

        $this->assertSame(
            ['content' => [['type' => 'text', 'text' => 'Error: Confirmation token already used']], 'isError' => true],
            $second,
        );
        Http::assertSentCount(1);
    }

    /** @return array<string, mixed> */
    private function confirm(): array
    {
        return $this->executor->executeTool(self::TOOL, self::ARGUMENTS + ['_confirmation_token' => $this->token], $this->session);
    }

    /** The same id with its last hex digit moved by $step (mod 16). */
    private static function nextLastDigit(string $id, int $step): string
    {
        $last = hexdec(substr($id, -1));

        return substr($id, 0, -1).dechex(($last + $step) % 16);
    }
}
