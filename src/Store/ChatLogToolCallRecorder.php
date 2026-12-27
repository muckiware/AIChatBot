<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\ToolCallRecord;
use AiChat\Service\Agent\ToolCallRecorder;
use AiChat\Service\Logging\ChatLogger;

/**
 * Binds the tool calls of one dialogue turn to its session and the customer's message in the chat log
 * (ai_chat_tool_call). Whether the arguments are stored, ChatLogger decides by logMessages.
 */
final readonly class ChatLogToolCallRecorder implements ToolCallRecorder
{
    /**
     * @param string $sessionId hex id of the row in ai_chat_session
     * @param string $messageId hex id of the customer's message in ai_chat_message
     */
    public function __construct(
        private ChatLogger $chatLogger,
        private string $sessionId,
        private string $messageId,
    ) {
    }

    public function record(ToolCallRecord $record): void
    {
        $this->chatLogger->logToolCall(
            $this->sessionId,
            $this->messageId,
            $record->tool,
            $record->arguments,
            $record->resultCount,
            $record->durationMs,
            $record->status,
        );
    }
}
