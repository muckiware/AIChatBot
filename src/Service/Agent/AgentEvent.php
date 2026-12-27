<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/**
 * One event of a dialogue turn for the storefront (wire contract, design section 7):
 * token {t}, products {items}, citations {items: [{title, url}]},
 * done {status, text, toolCalls, usage: {promptTokens, completionTokens}}, error {code, message} plus
 * usage {promptTokens, completionTokens} when the agent loop ends with an error.
 */
final readonly class AgentEvent
{
    public const TOKEN = 'token';

    public const PRODUCTS = 'products';

    public const CITATIONS = 'citations';

    public const DONE = 'done';

    public const ERROR = 'error';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public string $type,
        public array $data,
    ) {
    }
}
