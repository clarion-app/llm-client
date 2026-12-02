<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Services\ProgressStatusDirective;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which messages are an on-demand status request. Only a first line that is
 * the command and nothing else counts; free text such as "how is it going?"
 * is an ordinary message and is never interpreted.
 */
class ProgressStatusDirectiveTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function requests(): array
    {
        return [
            'plain' => ['/status'],
            'upper case' => ['/STATUS'],
            'mixed case' => ['/Status'],
            'addressed to a bot' => ['/status@clarion_bot'],
            'addressed, upper case' => ['/STATUS@Clarion_Bot'],
            'extra lines after it' => ["/status\nmore"],
            'surrounding space' => ["  /status \t"],
            'windows line ending' => ["/status\r\nmore"],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function ordinaryMessages(): array
    {
        return [
            'text after the command' => ['/status please'],
            'longer word' => ['/statusx'],
            'free text' => ['how is it going?'],
            'a different command' => ['/budget'],
            'empty' => [''],
            'blank' => ["  \n "],
            'the command on a later line' => ["hello\n/status"],
            'the word without a slash' => ['status'],
            'a bot name with nothing' => ['/status@'],
            'two commands' => ['/status /status'],
        ];
    }

    #[Test]
    #[DataProvider('requests')]
    public function a_status_request_is_recognised(string $message): void
    {
        $this->assertTrue(ProgressStatusDirective::matches($message));
    }

    #[Test]
    #[DataProvider('ordinaryMessages')]
    public function anything_else_is_an_ordinary_message(string $message): void
    {
        $this->assertFalse(ProgressStatusDirective::matches($message));
    }
}
