<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Payment;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Verifies and settles x402 v2 payments through a facilitator.
 *
 * The facilitator interface is specs/x402-specification-v2.md section 7:
 * `POST /verify` (read-only) before the controller runs, `POST /settle` after
 * it produced a 2xx — the default `authorization` payment flow (section 6.1).
 * Both requests carry `{x402Version, paymentPayload, paymentRequirements}`.
 *
 * Everything fails closed. A missing, undecodable or mismatched
 * `PAYMENT-SIGNATURE`, a facilitator that says no, answers with an error, times
 * out or cannot be reached: each ends in 402, never in the paid content.
 * Refusing a valid payment is recoverable; delivering for an unverified or
 * unsettled one is not.
 *
 * The `paymentRequirements` sent are this shop's own, never the `accepted`
 * object the client echoed: the facilitator must check the payment against what
 * the shop asked for. The echo is compared locally first so an obvious
 * mismatch does not cost a facilitator round trip.
 *
 * No replay store: the `exact` scheme's EIP-3009 nonce is single-use on chain,
 * so a replayed authorisation verifies but cannot settle a second time, and a
 * failed settlement answers 402. A gated controller with side effects of its
 * own would run before that, which is why only reads should be gated.
 */
final class FacilitatorPaymentVerifier implements PaymentVerifierInterface
{
    /** Client to server: base64-encoded `PaymentPayload`. */
    public const PAYMENT_SIGNATURE_HEADER = 'PAYMENT-SIGNATURE';

    /** The only protocol version this verifier accepts. */
    private const X402_VERSION = 2;

    /** A payment payload is a few hundred bytes; anything far larger is not one. */
    private const MAX_HEADER_BYTES = 16384;

    private const JSON_DEPTH = 32;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $facilitatorUrl,
        private readonly string $apiKey = '',
        private readonly float $timeout = 10.0,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function verify(Request $request, PaymentRequirement $requirement): VerifiedPayment
    {
        $header = $request->headers->get(self::PAYMENT_SIGNATURE_HEADER) ?? '';
        if ('' === $header) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is required.');
        }

        [$payload, $json] = $this->decode($header, $requirement);

        if (!$this->matches($payload['accepted'], $requirement)) {
            throw new PaymentRequiredException($requirement, 'The payment does not match the payment requirements of this resource.');
        }

        try {
            [$status, $result] = $this->call('verify', $json, $requirement);
        } catch (FacilitatorUnavailable $exception) {
            $this->logger?->error('x402 facilitator verify failed; refusing the payment.', ['exception' => $exception]);

            throw new PaymentRequiredException($requirement, 'The payment could not be verified. Retry later.');
        }

        if (200 !== $status || true !== ($result['isValid'] ?? null)) {
            throw new PaymentRequiredException(
                $requirement,
                'Payment verification failed: '.self::reason($result['invalidReason'] ?? null, 'invalid_payload').'.',
            );
        }

        return new VerifiedPayment(
            requirement: $requirement,
            payload: $payload,
            payloadJson: $json,
            payer: \is_string($result['payer'] ?? null) ? $result['payer'] : null,
        );
    }

    public function settle(VerifiedPayment $payment): string
    {
        $requirement = $payment->requirement;
        $json = '' !== $payment->payloadJson
            ? $payment->payloadJson
            : json_encode($payment->payload, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

        try {
            [$status, $result] = $this->call('settle', $json, $requirement);
        } catch (FacilitatorUnavailable $exception) {
            throw new SettlementFailedException('The payment could not be settled. Retry later.', previous: $exception);
        }

        $receipt = $this->settlementResponse($result, $requirement);
        $transaction = $result['transaction'] ?? null;

        if (200 !== $status || true !== ($result['success'] ?? null) || !\is_string($transaction) || '' === $transaction) {
            $reason = self::reason($result['errorReason'] ?? null, 'unexpected_settle_error');
            // settlement_pending is not terminal: the transaction may still
            // confirm. The hash goes to the log so it can be reconciled.
            $this->logger?->warning('x402 settlement failed; answering 402.', [
                'reason' => $reason,
                'transaction' => \is_string($transaction) ? $transaction : null,
                'network' => $requirement->network,
                'payer' => $payment->payer,
            ]);

            throw new SettlementFailedException('Payment settlement failed: '.$reason.'.', $receipt);
        }

        return $receipt;
    }

    /**
     * @return array{0: array{accepted: array<string, mixed>, payload: array<string, mixed>}&array<string, mixed>, 1: string}
     */
    private function decode(string $header, PaymentRequirement $requirement): array
    {
        if (\strlen($header) > self::MAX_HEADER_BYTES) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is too large.');
        }

        $json = base64_decode($header, true);
        if (false === $json) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is not valid base64.');
        }

        try {
            $payload = json_decode($json, true, self::JSON_DEPTH, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is not valid JSON.');
        }

        // x402 v2 PaymentPayload (section 5.2): x402Version, accepted and
        // payload are required; the scheme and network live inside accepted.
        if (!\is_array($payload) || array_is_list($payload)) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is not a PaymentPayload object.');
        }
        if (self::X402_VERSION !== ($payload['x402Version'] ?? null)) {
            throw new PaymentRequiredException($requirement, 'Unsupported x402Version; this resource speaks x402 version 2.');
        }
        if (!\is_array($payload['accepted'] ?? null) || !\is_array($payload['payload'] ?? null)) {
            throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE payload lacks accepted or payload.');
        }

        /** @var array{accepted: array<string, mixed>, payload: array<string, mixed>}&array<string, mixed> $payload */
        return [$payload, $json];
    }

    /**
     * Whether the requirement the client says it accepted is the one offered.
     *
     * EVM addresses are hex and their case is only a checksum, so they compare
     * case-insensitively there; anywhere else they compare exactly.
     *
     * @param array<string, mixed> $accepted
     */
    private function matches(array $accepted, PaymentRequirement $requirement): bool
    {
        $evm = str_starts_with($requirement->network, 'eip155:');
        $same = static fn (mixed $given, string $expected, bool $caseless = false): bool => \is_string($given)
            && ($caseless ? 0 === strcasecmp($given, $expected) : $given === $expected);

        return $same($accepted['scheme'] ?? null, $requirement->scheme)
            && $same($accepted['network'] ?? null, $requirement->network)
            && $same($accepted['amount'] ?? null, $requirement->amount)
            && $same($accepted['asset'] ?? null, $requirement->asset, $evm)
            && $same($accepted['payTo'] ?? null, $requirement->payTo, $evm);
    }

    /**
     * @return array{0: int, 1: array<mixed>}
     *
     * @throws FacilitatorUnavailable
     */
    private function call(string $operation, string $paymentPayloadJson, PaymentRequirement $requirement): array
    {
        $url = rtrim($this->facilitatorUrl, '/');
        if (!self::isAcceptableUrl($url)) {
            // Signed payment authorisations do not travel in clear text.
            throw new FacilitatorUnavailable('The x402 facilitator URL must use https.');
        }

        // The client's payload is embedded as the JSON text it sent: decoded
        // into PHP and encoded again, an empty object would come back as [].
        $body = '{"x402Version":'.self::X402_VERSION
            .',"paymentPayload":'.$paymentPayloadJson
            .',"paymentRequirements":'.json_encode($requirement->toAccepts(), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)
            .'}';

        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ('' !== $this->apiKey) {
            $headers['Authorization'] = 'Bearer '.$this->apiKey;
        }

        try {
            $response = $this->http->request('POST', $url.'/'.$operation, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
                // A redirect would resend a signed authorisation somewhere
                // nobody configured.
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 500 || $status < 200 || ($status >= 300 && $status < 400)) {
                throw new FacilitatorUnavailable(\sprintf('The x402 facilitator answered %s with HTTP %d.', $operation, $status));
            }
            $result = $response->toArray(false);
        } catch (HttpClientException $exception) {
            throw new FacilitatorUnavailable(\sprintf('The x402 facilitator could not be reached for %s: %s', $operation, $exception->getMessage()), 0, $exception);
        }

        return [$status, $result];
    }

    /**
     * The x402 v2 `SettlementResponse` (section 5.3) as the `PAYMENT-RESPONSE`
     * header carries it. Only the fields the schema defines are passed on.
     *
     * @param array<mixed> $result
     */
    private function settlementResponse(array $result, PaymentRequirement $requirement): string
    {
        $response = [
            'success' => true === ($result['success'] ?? null),
        ];
        if (\is_string($result['errorReason'] ?? null) && true !== $response['success']) {
            $response['errorReason'] = self::reason($result['errorReason'], 'unexpected_settle_error');
        }
        if (\is_string($result['payer'] ?? null)) {
            $response['payer'] = $result['payer'];
        }
        $response['transaction'] = \is_string($result['transaction'] ?? null) ? $result['transaction'] : '';
        $response['network'] = \is_string($result['network'] ?? null) ? $result['network'] : $requirement->network;
        if (\is_string($result['amount'] ?? null)) {
            $response['amount'] = $result['amount'];
        }

        return base64_encode(json_encode($response, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    /** An error code as section 9 defines them; free text from a facilitator is not repeated to the client. */
    private static function reason(mixed $reason, string $fallback): string
    {
        return \is_string($reason) && 1 === preg_match('/^[a-z0-9_]{1,64}\z/', $reason) ? $reason : $fallback;
    }

    /** https, or plain http to this host for a facilitator run next to the shop. */
    private static function isAcceptableUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        return 'https' === $scheme
            || ('http' === $scheme && \in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true));
    }
}
