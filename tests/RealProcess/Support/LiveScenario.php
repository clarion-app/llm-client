<?php

namespace Tests\RealProcess\Support;

/**
 * The script of the model stand-in: ordered rules, each a set of matchers over
 * the request's messages and a reply. The first rule whose matchers all hold
 * answers. A scenario never contains a secret.
 */
final class LiveScenario
{
    /** @var list<array{when: array<string, mixed>, reply: array<string, mixed>, label?: string}> */
    private array $rules = [];

    public static function new(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $when assistant_tool_turns, user_contains, last_tool_result_contains,
     *                                   helper_task, judge or default
     * @param array<string, mixed> $reply content | tool_calls, delay_ms, chunk_delay_ms, usage
     */
    public function rule(array $when, array $reply, ?string $label = null): self
    {
        $rule = ['when' => $when, 'reply' => $reply];
        if ($label !== null) {
            $rule['label'] = $label;
        }
        $this->rules[] = $rule;

        return $this;
    }

    public function helperAnswersAtOnce(?int $delayMs = null): self
    {
        $reply = ['content' => json_encode(['status' => 'success', 'summary' => 'Done.', 'output' => (object) [], 'undone' => ''])];
        if ($delayMs !== null) {
            $reply['delay_ms'] = $delayMs;
        }

        return $this->rule(['helper_task' => true], $reply, 'helper');
    }

    public function otherwise(string $content = 'The live task is complete.'): self
    {
        return $this->rule(['default' => true], ['content' => $content], 'default');
    }

    /** @return array{id: string, name: string, arguments: array<string, mixed>} */
    public static function operation(string $callId, string $operationId, array $parameters = []): array
    {
        $arguments = ['operationId' => $operationId];
        if ($parameters !== []) {
            $arguments['parameters'] = $parameters;
        }

        return ['id' => $callId, 'name' => 'execute_operation', 'arguments' => $arguments];
    }

    /** @return array{id: string, name: string, arguments: array<string, mixed>} */
    public static function ledgerWrite(string $callId, int $n): array
    {
        return self::operation($callId, 'ledger.write', ['body' => ['n' => $n]]);
    }

    /** @return array{id: string, name: string, arguments: array<string, mixed>} */
    public static function ledgerRead(string $callId): array
    {
        return self::operation($callId, 'ledger.read');
    }

    /** @return array{id: string, name: string, arguments: array<string, mixed>} */
    public static function listApplications(string $callId): array
    {
        return ['id' => $callId, 'name' => 'list_applications', 'arguments' => []];
    }

    /** @return array{rules: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['rules' => $this->rules];
    }
}
