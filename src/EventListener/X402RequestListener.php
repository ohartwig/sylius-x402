<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\EventListener;

use Koh\SyliusAgentContracts\Provider\PaymentBypassVoterInterface;
use Koh\SyliusX402\Config\RequirementTable;
use Koh\SyliusX402\Http\PaymentRequiredResponseFactory;
use Koh\SyliusX402\Payment\PaymentRequiredException;
use Koh\SyliusX402\Payment\PaymentVerifierInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Answers a gated request with 402 unless it carries a valid payment.
 *
 * Registered at priority 5, below Symfony's firewall (8), so the security token
 * exists by the time the bypass voters run. Above the firewall, "an
 * authenticated agent does not pay" could not be expressed at all.
 */
final class X402RequestListener
{
    public const PAYMENT_ATTRIBUTE = '_koh_x402_payment';

    /** x402 protocol version spoken on the wire. */
    public const X402_VERSION = PaymentRequiredResponseFactory::X402_VERSION;

    /** Server to client: base64-encoded `PaymentRequired`. */
    public const PAYMENT_REQUIRED_HEADER = PaymentRequiredResponseFactory::PAYMENT_REQUIRED_HEADER;

    /** Client to server: base64-encoded `PaymentPayload`, read by the verifier. */
    public const PAYMENT_SIGNATURE_HEADER = 'PAYMENT-SIGNATURE';

    /** @param iterable<PaymentBypassVoterInterface> $bypassVoters */
    public function __construct(
        private readonly RequirementTable $requirements,
        private readonly PaymentVerifierInterface $verifier,
        private readonly iterable $bypassVoters = [],
        private readonly bool $enabled = false,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest() || $this->requirements->isEmpty()) {
            return;
        }

        $request = $event->getRequest();
        // Match what the router matches. getPathInfo() is the raw path, while
        // Symfony's UrlMatcher decodes it first (rawurldecode($pathinfo)), so
        // /api/agent/fe%65d would reach the feed without ever matching
        // ^/api/agent/feed here. (The matcher's "?: '/'" fallback cannot apply:
        // path info always starts with a slash.)
        $requirement = $this->requirements->match(rawurldecode($request->getPathInfo()), $request->getMethod());
        if (null === $requirement) {
            return;
        }

        foreach ($this->bypassVoters as $voter) {
            if ($voter->shouldBypass($request)) {
                return;
            }
        }

        try {
            $request->attributes->set(
                self::PAYMENT_ATTRIBUTE,
                $this->verifier->verify($request, $requirement),
            );
        } catch (PaymentRequiredException $exception) {
            $event->setResponse($this->challenge($exception, $request->getUri()));
        }
    }

    /**
     * Built from the request rather than from AgentContext, unlike the rest of
     * this package family. That makes the echoed resource URL the one URL here
     * a caller can steer via the Host header. It is left that way deliberately:
     * this response goes back to whoever sent the request and carries no-store,
     * so a spoofed host misleads only the spoofer.
     */
    private function challenge(PaymentRequiredException $exception, string $resource): Response
    {
        return PaymentRequiredResponseFactory::create($exception->requirement, $exception->getMessage(), $resource);
    }
}
