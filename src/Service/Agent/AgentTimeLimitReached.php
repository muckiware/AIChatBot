<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/**
 * @internal thrown inside AgentLoop (also from the stream callback, which stops reading the stream)
 *           when the time budget of the turn is used up; never leaves AgentLoop
 */
final class AgentTimeLimitReached extends \RuntimeException
{
}
