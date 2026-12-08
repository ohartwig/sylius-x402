<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Http;

use Koh\SyliusX402\Payment\PaymentRequirement;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The x402 v2 `PaymentRequired` answer (specs/x402-specification-v2.md 5.1,
 * specs/transports-v2/http.md "Payment Required Signaling").
 *
 * The canonical carrier is the base64-encoded `PAYMENT-REQUIRED` header; the
 * body repeats the same object as JSON, which the HTTP transport leaves to the
 * server, so a client reading only the body still learns the price.
 *
 * Shared by the request listener (no or invalid payment) and the response
 * listener (settlement failed): both answer the same way, the second one with
 * the failed `SettlementResponse` in `PAYMENT-RESPONSE` as well
 * (specs/transports-v2/http.md "Settlement Response Delivery", failure example).
 */
final class PaymentRequiredResponseFactory
{
    /** x402 protocol version spoken on the wire. */
    public const X402_VERSION = 2;

    /** Server to client: base64-encoded `PaymentRequired`. */
    public const PAYMENT_REQUIRED_HEADER = 'PAYMENT-REQUIRED';

    /** Server to client: base64-encoded `SettlementResponse`. */
    public const PAYMENT_RESPONSE_HEADER = 'PAYMENT-RESPONSE';

    /**
     * @param string      $resource        the gated URI, echoed back so the payer
     *                                     knows what they are paying for
     * @param string|null $paymentResponse a base64-encoded `SettlementResponse`
     *                                     describing a failed settlement
     */
    public static function create(
        PaymentRequirement $requirement,
        string $error,
        string $resource,
        ?string $paymentResponse = null,
    ): Response {
        $paymentRequired = [
            'x402Version' => self::X402_VERSION,
            'error' => $error,
            'resource' => $requirement->toResourceInfo($resource),
            'accepts' => [$requirement->toAccepts()],
        ];

        $json = json_encode($paymentRequired, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        $response = new JsonResponse($json, Response::HTTP_PAYMENT_REQUIRED, [], true);
        $response->headers->set(self::PAYMENT_REQUIRED_HEADER, base64_encode($json));

        // A price is public information and agents read it cross-origin; a
        // browser hides any response header not listed here.
        $exposed = [self::PAYMENT_REQUIRED_HEADER];
        if (null !== $paymentResponse && '' !== $paymentResponse) {
            $response->headers->set(self::PAYMENT_RESPONSE_HEADER, $paymentResponse);
            $exposed[] = self::PAYMENT_RESPONSE_HEADER;
        }
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Expose-Headers', implode(', ', $exposed));

        // Never cache a 402: the requirement is per-request and a cached
        // challenge would keep serving after payment.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
