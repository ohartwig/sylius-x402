<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Config;

use Koh\SyliusX402\Payment\PaymentRequirement;

/**
 * Maps request paths to their price.
 *
 * Path patterns rather than route attributes: the gated routes come from other
 * packages — a product feed here, an MCP transport there — and this bundle
 * cannot annotate classes it does not own.
 */
final class RequirementTable
{
    /** @param list<PaymentRequirement> $requirements */
    public function __construct(private readonly array $requirements = [])
    {
    }

    public function match(string $path, string $method = 'GET'): ?PaymentRequirement
    {
        $method = strtoupper($method);

        foreach ($this->requirements as $requirement) {
            if (!$requirement->coversMethod($method)) {
                continue;
            }
            if (1 === preg_match(self::regex($requirement->pattern), $path)) {
                return $requirement;
            }
        }

        return null;
    }

    /**
     * A pattern PCRE rejects would raise a warning, and with Symfony's error
     * handler an exception, on every request to the shop. It is refused where
     * the table is configured instead.
     *
     * @throws \InvalidArgumentException naming the pattern and PCRE's complaint
     */
    public static function assertPattern(string $pattern): void
    {
        $error = null;
        set_error_handler(static function (int $type, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $result = preg_match(self::regex($pattern), '');
        } finally {
            restore_error_handler();
        }

        if (false === $result) {
            throw new \InvalidArgumentException(\sprintf('The koh_x402 resource pattern "%s" is not a valid regular expression: %s', $pattern, $error ?? preg_last_error_msg()));
        }
    }

    private static function regex(string $pattern): string
    {
        return '{'.$pattern.'}';
    }

    public function isEmpty(): bool
    {
        return [] === $this->requirements;
    }

    /** @return list<PaymentRequirement> */
    public function all(): array
    {
        return $this->requirements;
    }
}
