<?php declare(strict_types=1);

namespace AiChat\Service\Logging;

/** Formats a clock timestamp (seconds with fractions) as UTC storage time with milliseconds. */
final class UtcTime
{
    public static function format(float $timestamp): string
    {
        $time = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp));
        if ($time === false) {
            throw new \RuntimeException('Clock returned an invalid timestamp.');
        }

        return $time->format('Y-m-d H:i:s.v');
    }
}
