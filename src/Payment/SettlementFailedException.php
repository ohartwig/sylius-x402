<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Payment;

/**
 * A verified payment that could not be settled.
 *
 * Thrown from {@see PaymentVerifierInterface::settle()}. The response listener
 * answers it with 402 instead of the paid content (specs/transports-v2/http.md,
 * "Payment Failed": verification or settlement failed → 402).
 */
final class SettlementFailedException extends \RuntimeException
{
    /**
     * @param string|null $paymentResponse the failed `SettlementResponse`,
     *                                     base64-encoded for `PAYMENT-RESPONSE`,
     *                                     when the facilitator returned one
     */
    public function __construct(
        string $reason,
        public readonly ?string $paymentResponse = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
