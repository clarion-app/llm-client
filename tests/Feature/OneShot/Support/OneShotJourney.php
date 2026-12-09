<?php

namespace Tests\Feature\OneShot\Support;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\RoleAssignment;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\RoleAssignmentService;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use Illuminate\Support\Str;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;

/**
 * Shared setting for the one-shot journeys, for classes extending
 * `Tests\TestCase`.
 *
 * Before each test (testbench calls `setUpOneShotJourney()` itself):
 *  - two stand-in model servers are running: S, the server a request names,
 *    and D, a decoy;
 *  - both are registered as `Server` rows at their stand-in address; S is
 *    OpenAI-typed with the token `sk-test-SECRET-123` until a test calls
 *    `useNamedServerType()` or `updateNamedServer()`; D is OpenAI-typed with
 *    its own token;
 *  - a user U exists, and D (model `decoy-model`) is assigned to the
 *    inference role (the default server), the judge role and the embedding
 *    role, both for U and for the installation, through
 *    `RoleAssignmentService`.
 *
 * After each test every stand-in started here is stopped.
 */
trait OneShotJourney
{
    public const ONE_SHOT_SOURCE = 'project-portfolio';

    public const ONE_SHOT_MODEL = 'M';

    public const ONE_SHOT_INSTRUCTIONS = 'Write one sentence describing this project.';

    public const ONE_SHOT_TEXT = 'Name: clarion. Language: PHP. Purpose: a personal assistant.';

    public const ONE_SHOT_TOKEN = 'sk-test-SECRET-123';

    public const DECOY_MODEL = 'decoy-model';

    public const DECOY_TOKEN = 'sk-decoy-TOKEN-789';

    protected OneShotStandIn $namedStandIn;

    protected OneShotStandIn $decoyStandIn;

    protected Server $namedServer;

    protected Server $decoyServer;

    protected User $journeyUser;

    /** @var list<OneShotStandIn> */
    private array $oneShotStandIns = [];

    protected function setUpOneShotJourney(): void
    {
        try {
            $this->namedStandIn = $this->startStandIn();
            $this->decoyStandIn = $this->startStandIn();

            $this->namedServer = Server::create([
                'name' => 'Named Server S',
                'server_url' => $this->namedStandIn->url(),
                'token' => self::ONE_SHOT_TOKEN,
                'provider_type' => ProviderType::OpenAI->value,
            ]);
            $this->decoyServer = Server::create([
                'name' => 'Decoy Server D',
                'server_url' => $this->decoyStandIn->url(),
                'token' => self::DECOY_TOKEN,
                'provider_type' => ProviderType::OpenAI->value,
            ]);

            $this->journeyUser = $this->makeUser();

            $roles = $this->app->make(RoleAssignmentService::class);
            foreach ([ModelRole::Inference, ModelRole::Judge, ModelRole::Embedding] as $role) {
                foreach ([(string) $this->journeyUser->id, RoleAssignment::INSTALLATION_SCOPE_ID] as $owner) {
                    $roles->set($role, $owner, (string) $this->decoyServer->id, self::DECOY_MODEL);
                }
            }
        } catch (\Throwable $e) {
            $this->tearDownOneShotJourney();

            throw $e;
        }
    }

    protected function tearDownOneShotJourney(): void
    {
        foreach ($this->oneShotStandIns as $standIn) {
            $standIn->stop();
        }
        $this->oneShotStandIns = [];
    }

    /**
     * Start one more stand-in (for example the redirect target R), stopped
     * with the others after the test.
     */
    protected function startStandIn(array $scenario = []): OneShotStandIn
    {
        $standIn = (new OneShotStandIn())->start($scenario);
        $this->oneShotStandIns[] = $standIn;

        return $standIn;
    }

    /** Store S with the given provider type (`openai`, `anthropic`, `llama.cpp`). */
    protected function useNamedServerType(ProviderType|string $type): Server
    {
        return $this->updateNamedServer([
            'provider_type' => $type instanceof ProviderType ? $type->value : $type,
        ]);
    }

    /**
     * Change S's stored row (`server_url`, `token`, `provider_type`, `name`),
     * e.g. `['token' => null]` or an address carrying `user:pass@`.
     */
    protected function updateNamedServer(array $attributes): Server
    {
        $this->namedServer->fill($attributes)->save();
        $this->namedServer = $this->namedServer->fresh();

        return $this->namedServer;
    }

    /** A new user, with a unique email address. */
    protected function makeUser(string $name = 'One Shot User'): User
    {
        $id = (string) Str::uuid();

        return User::create([
            'id' => $id,
            'name' => $name,
            'email' => 'oneshot-'.$id.'@example.com',
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
        ]);
    }

    /** The one-shot service exactly as another package would get it. */
    protected function oneShot(): OneShotModelRequests
    {
        return $this->app->make(OneShotModelRequests::class);
    }

    /**
     * A request with the journey defaults: user U, source `project-portfolio`,
     * server S, model `M`, the standard instructions and text. Pass named
     * arguments to change any of them.
     */
    protected function request(
        ?string $userId = null,
        string $source = self::ONE_SHOT_SOURCE,
        ?string $serverId = null,
        string $model = self::ONE_SHOT_MODEL,
        string $instructions = self::ONE_SHOT_INSTRUCTIONS,
        string $text = self::ONE_SHOT_TEXT,
    ): OneShotRequest {
        return new OneShotRequest(
            userId: $userId ?? (string) $this->journeyUser->id,
            source: $source,
            serverId: $serverId ?? (string) $this->namedServer->id,
            model: $model,
            instructions: $instructions,
            text: $text,
        );
    }

    /** The decoy D, though default and role target, received no request. */
    protected function assertDecoyUntouched(): void
    {
        $requests = $this->decoyStandIn->requests();
        $this->assertSame(
            [],
            $requests,
            'the decoy server D was contacted: '.json_encode($requests, JSON_UNESCAPED_SLASHES),
        );
    }
}
