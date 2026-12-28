<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Settings\AiChatSettings;
use AiChat\Service\Settings\ContentSearchSettings;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Everything an evaluation run needs of the sales channel: context, customer language and settings. */
final readonly class EvalEnvironment
{
    public function __construct(
        public SalesChannelContext $context,
        public CustomerLanguage $language,
        public AiChatSettings $settings,
        public ContentSearchSettings $contentSearch,
    ) {
    }

    /** @return array<string, int|float|string> settings of the run for the result file (no API key) */
    public function describe(): array
    {
        return [
            'model' => $this->settings->llmModel,
            'locale' => $this->language->locale,
            'temperature' => $this->settings->temperature,
            'maxSteps' => $this->settings->maxSteps,
            'timeBudgetSeconds' => $this->settings->timeBudgetSeconds,
            'topK' => $this->contentSearch->topK,
            'minScore' => $this->contentSearch->minScore,
            'addressForm' => $this->settings->addressForm->value,
        ];
    }
}
