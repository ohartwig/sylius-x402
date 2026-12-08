<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\EventListener;

use Koh\SyliusX402\Http\PaymentRequiredResponseFactory;
use Koh\SyliusX402\Payment\PaymentVerifierInterface;
use Koh\SyliusX402\Payment\SettlementFailedException;
use Koh\SyliusX402\Payment\VerifiedPayment;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Settles the payment once the response is known, and keeps the paid response
 * out of shared caches.
 *
 * Settlement belongs after the controller: a request that ends in a 500 has
 * delivered nothing, and charging for it would be theft. Only a successful
 * response settles.
 *
 * A successful response whose payment does not settle is replaced by a 402
 * (specs/transports-v2/http.md, "Payment Failed": verification or settlement
 * failed → 402, with the failed `SettlementResponse` in `PAYMENT-RESPONSE`).
 * Handing out the content anyway would make every replayed or underfunded
 * authorisation a free pass: it verifies, the controller runs, and only the
 * settlement notices.
 */
final class X402ResponseListener
{
    /** Server to client: base64-encoded `SettlementResponse` (x402 v2 HTTP transport). */
    public const PAYMENT_RESPONSE_HEADER = PaymentRequiredResponseFactory::PAYMENT_RESPONSE_HEADER;

    public function __construct(
        private readonly PaymentVerifierInterface $verifier,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $payment = $event->getRequest()->attributes->get(X402RequestListener::PAYMENT_ATTRIBUTE);
        if (!$payment instanceof VerifiedPayment) {
            return;
        }

        $response = $event->getResponse();

        // A response delivered against a payment is addressed to one payer.
        // Whatever the controller chose (the feed answers public, max-age=900,
        // stale-while-revalidate), a shared cache must not keep it and hand it
        // to the next caller for free. Vary: PAYMENT-SIGNATURE would not do: a cache
        // keyed on the header still serves a replayed header's response.
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->remove('Expires');

        if (!$response->isSuccessful()) {
            return;
        }

        try {
            $receipt = $this->verifier->settle($payment);
        } catch (\Throwable $exception) {
            // Fail closed: content whose payment did not settle is not handed
            // out. The 402 carries the requirement again so the caller can pay
            // and retry.
            $this->logger?->error('x402 settlement failed; answering 402 instead of the paid response.', [
                'exception' => $exception,
            ]);
            $event->setResponse(PaymentRequiredResponseFactory::create(
                $payment->requirement,
                $exception instanceof SettlementFailedException ? $exception->getMessage() : 'Payment settlement failed.',
                $event->getRequest()->getUri(),
                $exception instanceof SettlementFailedException ? $exception->paymentResponse : null,
            ));

            return;
        }

        if (null !== $receipt) {
            $response->headers->set(self::PAYMENT_RESPONSE_HEADER, $receipt);
            $response->headers->set('Access-Control-Expose-Headers', self::PAYMENT_RESPONSE_HEADER);
        }
    }
}
