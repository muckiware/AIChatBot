<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Status of the "done" event of a dialogue turn. */
enum AgentTurnStatus: string
{
    case Ok = 'ok';
    case StepLimit = 'step_limit';
    case TimeLimit = 'time_limit';
    case NoResults = 'no_results';
}
