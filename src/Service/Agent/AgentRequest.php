<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Tools\ToolInterface;

/** Everything one dialogue turn needs, as values. */
final readonly class AgentRequest
{
    /**
     * @param list<array{role: 'user'|'assistant', text: string}> $turns   earlier turns, oldest first
     * @param list<ToolInterface>                                 $tools   tools the model may call
     */
    public function __construct(
        public CustomerLanguage $language,
        public array $turns,
        public string $message,
        public string $shopNotes,
        public LlmConfig $llmConfig,
        public array $tools,
        public AgentLimits $limits = new AgentLimits(),
        public AddressForm $addressForm = AddressForm::Sie,
        public string $contactUrl = '',
    ) {
    }
}
