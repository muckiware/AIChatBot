<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/**
 * Kind of an evaluation question: product (expects product numbers among the product cards), content
 * (expects a page title among the citations), unanswerable (expects a refusal: no cards, no citations, text).
 */
enum EvalQuestionType: string
{
    case Product = 'product';
    case Content = 'content';
    case Unanswerable = 'unanswerable';
}
