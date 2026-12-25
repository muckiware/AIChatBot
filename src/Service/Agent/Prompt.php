<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Input for one model call: chat messages and tool schemas in the OpenAI format. */
final readonly class Prompt
{
    /**
     * @param list<array<string, mixed>> $messages system message, then at most the last six turns, then the new question
     * @param list<array<string, mixed>> $tools    {type: "function", function: {name, description, parameters}}
     */
    public function __construct(
        public array $messages,
        public array $tools,
    ) {
    }
}
