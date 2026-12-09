<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;

/**
 * A one-shot request whose names reach the edges of the record's columns,
 * on strict MariaDB: a 300-character multibyte requested model, a stored
 * server name of exactly 255 multibyte characters (the most `llm_servers.name`
 * holds, so the longest a stored server can carry), a 64-character source,
 * and a server that reports back a different 300-character model.
 *
 * The record must be written (strict mode refuses an over-long value instead
 * of truncating it): the requested model cut to 128 characters, the full
 * 255-character server name, and the 64-character source.
 */
#[Group('real-db')]
class OneShotStrictLengthTest extends RealDatabaseTestCase
{
    protected array $seedTables = [
        'usage_records',
        'usage_summaries',
        'cost_summaries',
        'agent_runs',
        'agent_run_steps',
        'agent_run_actions',
        'llm_servers',
    ];

    private ?OneShotStandIn $standIn = null;

    protected function tearDown(): void
    {
        $this->standIn?->stop();
        $this->standIn = null;

        parent::tearDown();
    }

    #[Test]
    public function a_record_with_names_at_every_column_edge_is_written_on_strict_mariadb(): void
    {
        $this->assertReady();
        $this->app['config']->set('llm-client.run_trace.enabled', true);

        $requestedModel = str_repeat('é模', 150);
        $reportedModel = str_repeat('ß報', 150);
        $serverName = str_repeat('ü名', 127).'ü';
        $source = 'project-portfolio-'.str_repeat('a1-', 15).'z';

        $this->assertSame(300, mb_strlen($requestedModel), 'fixture sanity: a 300-character requested model');
        $this->assertSame(300, mb_strlen($reportedModel), 'fixture sanity: a 300-character reported model');
        $this->assertNotSame($requestedModel, $reportedModel, 'fixture sanity: S reports a different model');
        $this->assertSame(255, mb_strlen($serverName), 'fixture sanity: a 255-character server name');
        $this->assertGreaterThan(255, strlen($serverName), 'fixture sanity: the server name is multibyte');
        $this->assertSame(64, mb_strlen($source), 'fixture sanity: a 64-character source');

        $this->standIn = (new OneShotStandIn())->start([
            'answer' => 'text',
            'text' => 'A personal assistant written in PHP.',
            'model' => $reportedModel,
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);

        $server = Server::create([
            'name' => $serverName,
            'server_url' => $this->standIn->url(),
            'token' => 'sk-test-SECRET-123',
            'provider_type' => ProviderType::OpenAI->value,
        ]);
        $this->assertSame(
            $serverName,
            DB::table('llm_servers')->where('id', $server->id)->value('name'),
            'fixture sanity: strict MariaDB stored the 255-character name unchanged',
        );

        $user = $this->makeUser();

        $result = $this->app->make(OneShotModelRequests::class)->ask(new OneShotRequest(
            userId: (string) $user->id,
            source: $source,
            serverId: (string) $server->id,
            model: $requestedModel,
            instructions: 'Write one sentence describing this project.',
            text: 'Name: clarion. Language: PHP. Purpose: a personal assistant.',
        ));

        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A personal assistant written in PHP.', $result->text);
        $this->assertNotNull($result->usageRecordId, 'the answer carries its usage record id');

        $requests = $this->standIn->requests();
        $this->assertCount(1, $requests, 'S received the one request');
        $this->assertSame($requestedModel, $requests[0]['model'], 'the requested model was sent unchanged');

        $records = DB::table('usage_records')->get();
        $this->assertCount(1, $records, 'exactly one usage record was written');
        $record = $records->first();

        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame(mb_substr($requestedModel, 0, 128), $record->model, 'the requested model, cut to 128 characters');
        $this->assertSame($serverName, $record->server_name, 'the full 255-character server name');
        $this->assertSame((string) $server->id, (string) $record->server_id);
        $this->assertSame($source, $record->source, 'the full 64-character source');
        $this->assertNull($record->conversation_id);
        $this->assertSame((string) $user->id, (string) $record->user_id);
        $this->assertSame(120, (int) $record->input_tokens);
        $this->assertSame(30, (int) $record->output_tokens);
    }

    private function makeUser(): User
    {
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $id = (string) Str::uuid();

        return User::create([
            'id' => $id,
            'name' => 'One Shot User',
            'email' => 'oneshot-'.$id.'@example.com',
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
        ]);
    }
}
