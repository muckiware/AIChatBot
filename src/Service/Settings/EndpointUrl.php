<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

/**
 * Rule for the endpoint URL (llmBaseUrl), shared by chat and embeddings: https:// is always accepted,
 * http:// only for local hosts (localhost, 127.0.0.1, host.docker.internal, ::1), e.g. a model server
 * on the same machine or in a neighbouring container. Anything else counts as "not configured".
 */
final class EndpointUrl
{
    /** Hosts as parse_url() returns them (IPv6 in brackets), compared in lower case. */
    public const LOCAL_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal', '[::1]'];

    /** The trimmed URL without trailing slash, or '' when the value is no acceptable endpoint URL. */
    public static function normalize(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }

        $url = rtrim(trim($value), '/');
        $host = parse_url($url, \PHP_URL_HOST);
        if (filter_var($url, \FILTER_VALIDATE_URL) === false || !\is_string($host) || $host === '') {
            return '';
        }

        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));
        if ($scheme === 'https') {
            return $url;
        }

        return $scheme === 'http' && \in_array(strtolower($host), self::LOCAL_HOSTS, true) ? $url : '';
    }
}
