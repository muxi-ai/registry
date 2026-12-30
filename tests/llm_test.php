<?php

/**
 * Tests for the request and response handling of the Llm model.
 *
 * Run:  php tests/llm_test.php
 */

declare(strict_types=1);

if (!class_exists('TinyModel')) {
    class TinyModel
    {
    }
}
require_once dirname(__DIR__) . '/app/models/llm.php';

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
}

$payload = Llm::payload('system', 'user', 2000);
check('the limit has the name that current models accept', $payload['max_completion_tokens'] === 2000);
check('the old name is not sent', !isset($payload['max_tokens']));
check('the answer must be JSON', $payload['response_format'] === ['type' => 'json_object']);

$answer = fn(string $content) => json_encode(['choices' => [['message' => ['content' => $content]]]]);
check('a JSON answer is read', Llm::parse($answer('{"readme": "# Hi"}')) === ['readme' => '# Hi']);
check('an answer that was cut off gives null', Llm::parse($answer('{"readme": "# H')) === null);
check('an API error gives null', Llm::parse('{"error": {"message": "model not found"}}') === null);
check('an empty body gives null', Llm::parse('') === null);

echo "\n$pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
