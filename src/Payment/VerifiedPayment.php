<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Payment;

final readonly class VerifiedPayment
{
    /**
     * @param array<string, mixed> $payload     the decoded `PaymentPayload` of the PAYMENT-SIGNATURE header
     * @param string               $payloadJson the same payload as the JSON text the client sent, forwarded
     *                                          verbatim to the facilitator (a PHP array cannot tell `{}` from `[]`)
     * @param string|null          $payer       the payer address the facilitator reported on verify
     */
    public function __construct(
        public PaymentRequirement $requirement,
        public array $payload = [],
        public string $payloadJson = '',
        public ?string $payer = null,
    ) {
    }
}
