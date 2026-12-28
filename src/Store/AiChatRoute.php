<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentErrorCode;
use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentLimits;
use AiChat\Service\Agent\BudgetGuard;
use AiChat\Service\Agent\CustomerLanguageResolver;
use AiChat\Service\Agent\RateLimiter;
use AiChat\Service\Settings\AiChatSettings;
use AiChat\Service\Settings\AiChatSettingsProvider;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * POST /store-api/ai-chat (routes.xml, scope store-api): checks the input, the settings of the sales
 * channel, the rate limit and the daily token budget, then streams one dialogue turn of the agent as
 * server-sent events (SseWriter). Rejections before the agent are a stream with one "error" event
 * (HTTP 400 for invalid input, otherwise 200). The PSR log only gets the error code.
 */
final readonly class AiChatRoute
{
    public function __construct(
        private AiChatSettingsProvider $settingsProvider,
        private RateLimiter $rateLimiter,
        private BudgetGuard $budgetGuard,
        private CustomerLanguageResolver $languageResolver,
        private ChatTurnRunner $turnRunner,
        private LoggerInterface $logger,
    ) {
    }

    public function load(Request $request, SalesChannelContext $context): Response
    {
        $language = $this->languageResolver->resolve($context);
        $salesChannelId = $context->getSalesChannelId();
        $settings = $this->settingsProvider->forSalesChannel($salesChannelId);
        $input = AiChatRequest::fromRequest($request);
        if ($input === null) {
            return $this->reject(AgentErrorCode::InvalidInput, AgentErrorCode::InvalidInput->message($language, $settings->addressForm), Response::HTTP_BAD_REQUEST);
        }

        if (!$settings->enabled || !$settings->isConfigured()) {
            return $this->reject(AgentErrorCode::Disabled, AgentErrorCode::Disabled->message($language, $settings->addressForm));
        }
        // The endpoint limits calls per key (e.g. 30 per minute): first the limit of the whole sales channel.
        if (!$this->rateLimiter->isAllowedForSalesChannel($salesChannelId, $settings->rateLimitPerMinute)
            || !$this->rateLimiter->isAllowed($input->sessionId, (string) $request->getClientIp())) {
            return $this->reject(AgentErrorCode::RateLimit, AgentErrorCode::RateLimit->message($language, $settings->addressForm));
        }
        if ($this->budgetGuard->isExceeded($salesChannelId, $settings->dailyTokenBudget)) {
            // Own text: a shorter question does not help against the daily budget; the code stays BUDGET_EXCEEDED.
            return $this->reject(AgentErrorCode::BudgetExceeded, AgentErrorCode::dailyBudgetMessage($language, $settings->addressForm));
        }

        $producer = $this->turnRunner->start($input, $settings, $context, new ChatTurnContext($language, $this->tokenBudget($salesChannelId, $settings)));

        return SseWriter::response(static function (SseWriter $writer) use ($producer): void {
            // The agent sets the time limit of the turn; PHP must not end the stream before.
            set_time_limit(0);
            $producer($writer);
        });
    }

    /** Rest of today's budget, at least 1; without daily budget (0) the default budget of one turn. */
    private function tokenBudget(string $salesChannelId, AiChatSettings $settings): int
    {
        if ($settings->dailyTokenBudget <= 0) {
            return AgentLimits::DEFAULT_TOKEN_BUDGET;
        }

        return max(1, $settings->dailyTokenBudget - $this->budgetGuard->usedTokens($salesChannelId));
    }

    /** @param string $message customer message in the customer language and address form */
    private function reject(AgentErrorCode $code, string $message, int $status = Response::HTTP_OK): StreamedResponse
    {
        $this->logger->info('AiChat request rejected', ['code' => $code->value]);
        $event = new AgentEvent(AgentEvent::ERROR, ['code' => $code->value, 'message' => $message]);

        return SseWriter::response(static function (SseWriter $writer) use ($event): void {
            $writer->write($event);
        }, $status);
    }
}
