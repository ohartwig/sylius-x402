<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Tests;

use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusAgentContracts\Provider\PaymentBypassVoterInterface;
use Koh\SyliusX402\Config\RequirementTable;
use Koh\SyliusX402\Config\RequirementTableFactory;
use Koh\SyliusX402\EventListener\X402RequestListener;
use Koh\SyliusX402\EventListener\X402ResponseListener;
use Koh\SyliusX402\Payment\NullPaymentVerifier;
use Koh\SyliusX402\Payment\PaymentRequiredException;
use Koh\SyliusX402\Payment\PaymentRequirement;
use Koh\SyliusX402\Payment\PaymentVerifierInterface;
use Koh\SyliusX402\Payment\SettlementFailedException;
use Koh\SyliusX402\Payment\VerifiedPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class X402Test extends TestCase
{
    /** Installing the bundle must not start charging for anything. */
    public function testDisabledByDefault(): void
    {
        $event = $this->dispatch('/api/agent/feed', enabled: false);

        self::assertFalse($event->hasResponse());
    }

    public function testGatedRouteAnswers402WithPaymentRequirements(): void
    {
        $response = $this->dispatch('/api/agent/feed')->getResponse();

        self::assertNotNull($response);
        self::assertSame(402, $response->getStatusCode());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(2, $body['x402Version']);
        self::assertSame('10000', $body['accepts'][0]['amount']);
        self::assertArrayNotHasKey('maxAmountRequired', $body['accepts'][0]);
        self::assertSame('0xPayee', $body['accepts'][0]['payTo']);
        self::assertSame('eip155:84532', $body['accepts'][0]['network']);
        self::assertSame('http://localhost/api/agent/feed', $body['resource']['url']);
        self::assertSame('Product feed', $body['resource']['description']);
    }

    /**
     * The exact wire format of x402 v2 over HTTP: the `PaymentRequired`
     * object, base64-encoded in the `PAYMENT-REQUIRED` header. Fed the values
     * of the example in coinbase/x402 specs/transports-v2/http.md ("Payment
     * Required Signaling"), the header must be that example byte for byte.
     */
    public function testThePaymentRequiredHeaderIsTheSpecExampleByteForByte(): void
    {
        $requirement = new PaymentRequirement(
            pattern: '^/premium-data',
            amount: '10000',
            network: 'eip155:84532',
            asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
            payTo: '0x209693Bc6afc0C5328bA36FaF03C514EF312287C',
            description: 'Access to premium market data',
            extra: ['name' => 'USDC', 'version' => '2'],
        );
        $verifier = new class implements PaymentVerifierInterface {
            public function verify(Request $request, PaymentRequirement $requirement): VerifiedPayment
            {
                throw new PaymentRequiredException($requirement, 'PAYMENT-SIGNATURE header is required');
            }

            public function settle(VerifiedPayment $payment): ?string
            {
                return null;
            }
        };
        $event = new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('https://api.example.com/premium-data', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
        );

        (new X402RequestListener(new RequirementTable([$requirement]), $verifier, [], true))($event);
        $response = $event->getResponse();

        self::assertNotNull($response);
        self::assertSame(402, $response->getStatusCode());
        self::assertSame(
            'eyJ4NDAyVmVyc2lvbiI6MiwiZXJyb3IiOiJQQVlNRU5ULVNJR05BVFVSRSBoZWFkZXIgaXMgcmVxdWlyZWQiLCJyZXNvdXJjZSI6eyJ1cmwiOiJodHRwczovL2FwaS5leGFtcGxlLmNvbS9wcmVtaXVtLWRhdGEiLCJkZXNjcmlwdGlvbiI6IkFjY2VzcyB0byBwcmVtaXVtIG1hcmtldCBkYXRhIiwibWltZVR5cGUiOiJhcHBsaWNhdGlvbi9qc29uIn0sImFjY2VwdHMiOlt7InNjaGVtZSI6ImV4YWN0IiwibmV0d29yayI6ImVpcDE1NTo4NDUzMiIsImFtb3VudCI6IjEwMDAwIiwiYXNzZXQiOiIweDAzNkNiRDUzODQyYzU0MjY2MzRlNzkyOTU0MWVDMjMxOGYzZENGN2UiLCJwYXlUbyI6IjB4MjA5NjkzQmM2YWZjMEM1MzI4YkEzNkZhRjAzQzUxNEVGMzEyMjg3QyIsIm1heFRpbWVvdXRTZWNvbmRzIjo2MCwiZXh0cmEiOnsibmFtZSI6IlVTREMiLCJ2ZXJzaW9uIjoiMiJ9fV19',
            $response->headers->get('PAYMENT-REQUIRED'),
        );
        // A browser-based agent only sees the header if it is exposed.
        self::assertSame('PAYMENT-REQUIRED', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        // The body repeats the object for clients that read only the body.
        self::assertSame(
            base64_decode((string) $response->headers->get('PAYMENT-REQUIRED'), true),
            $response->getContent(),
        );
    }

    /** `extra` is an object; an empty one is left out rather than sent as []. */
    public function testAnEmptyExtraIsLeftOut(): void
    {
        self::assertArrayNotHasKey('extra', $this->requirement()->toAccepts());
    }

    /** ResourceInfo carries no empty description. */
    public function testAResourceWithoutADescriptionOmitsIt(): void
    {
        self::assertSame(
            ['url' => 'https://shop.example/f', 'mimeType' => 'application/json'],
            $this->requirement()->toResourceInfo('https://shop.example/f'),
        );
        self::assertSame(
            ['url' => 'https://shop.example/f', 'mimeType' => 'application/json'],
            (new PaymentRequirement('^/f', '1', 'eip155:84532', '0xAsset', '0xPayee', description: ''))->toResourceInfo('https://shop.example/f'),
        );
    }

    /** A cached challenge would keep demanding payment after it was made. */
    public function testChallengeIsNeverCached(): void
    {
        $response = $this->dispatch('/api/agent/feed')->getResponse();

        self::assertStringContainsString('no-store', (string) $response?->headers->get('Cache-Control'));
    }

    /**
     * The listener has always passed the request method into match(); until now
     * match() ignored it, so a rule scoped to POST silently gated every method.
     */
    public function testAMethodScopedRuleLeavesOtherMethodsAlone(): void
    {
        $table = RequirementTableFactory::create(
            [['pattern' => '^/_mcp$', 'amount' => '500', 'methods' => ['POST']]],
            'eip155:84532',
            '0xAsset',
            '0xPayee',
        );

        self::assertNotNull($table->match('/_mcp', 'POST'));
        self::assertNull($table->match('/_mcp', 'GET'));
    }

    public function testAMethodScopedRuleIsCaseInsensitive(): void
    {
        $table = RequirementTableFactory::create(
            [['pattern' => '^/_mcp$', 'amount' => '500', 'methods' => ['post']]],
            'eip155:84532',
            '0xAsset',
            '0xPayee',
        );

        self::assertNotNull($table->match('/_mcp', 'POST'));
    }

    /**
     * Empty is every method, HEAD included: gating GET alone would hand out a
     * resource's existence and size for free.
     */
    public function testARuleWithoutMethodsGatesAllOfThem(): void
    {
        $table = RequirementTableFactory::create(
            [['pattern' => '^/api/agent/feed', 'amount' => '10000']],
            'eip155:84532',
            '0xAsset',
            '0xPayee',
        );

        foreach (['GET', 'HEAD', 'POST', 'PATCH'] as $method) {
            self::assertNotNull($table->match('/api/agent/feed', $method), $method.' slipped through');
        }
    }

    /**
     * AUD-010-F01: the router decodes the path before matching, so an encoded
     * spelling of a gated path reaches the same controller. The gate must
     * charge for what the router serves, not for how the client spelled it.
     *
     * @return iterable<string, array{string}>
     */
    public static function encodedSpellingsOfTheFeed(): iterable
    {
        yield 'plain' => ['/api/agent/feed'];
        yield 'encoded letter' => ['/api/agent/fe%65d'];
        yield 'encoded slash' => ['/api/agent%2Ffeed'];
        yield 'encoded first segment' => ['/%61pi/agent/feed'];
        yield 'lower-case escape' => ['/api/agent/fe%65%64'];
    }

    #[DataProvider('encodedSpellingsOfTheFeed')]
    public function testAnEncodedSpellingOfAGatedPathIsStillGated(string $path): void
    {
        $routes = new RouteCollection();
        $routes->add('koh_acp_product_feed', new Route('/api/agent/feed'));
        $request = Request::create($path);

        // Precondition: the router serves the feed for this spelling.
        $matched = (new UrlMatcher($routes, (new RequestContext())->fromRequest($request)))->match($request->getPathInfo());
        self::assertSame('koh_acp_product_feed', $matched['_route']);

        self::assertSame(402, $this->dispatchRequest($request)->getResponse()?->getStatusCode());
    }

    public function testUngatedRoutesAreUntouched(): void
    {
        self::assertFalse($this->dispatch('/de_DE/products/zigarre')->hasResponse());
    }

    /** Storefront and checkout must never be reachable by the gate. */
    public function testStorefrontAndCheckoutAreNotMatched(): void
    {
        foreach (['/', '/de_DE/', '/de_DE/checkout/address', '/admin/dashboard'] as $path) {
            self::assertFalse($this->dispatch($path)->hasResponse(), $path.' must not be gated');
        }
    }

    /** The bypass lives in the granting package; x402 only asks. */
    public function testBypassVoterLetsACallerThrough(): void
    {
        $voter = new class implements PaymentBypassVoterInterface {
            public function shouldBypass(Request $request): bool
            {
                return $request->headers->has('Authorization');
            }
        };

        $request = Request::create('/api/agent/feed');
        $request->headers->set('Authorization', 'Bearer token');

        self::assertFalse($this->dispatchRequest($request, voters: [$voter])->hasResponse());
    }

    /**
     * The default verifier advertises but never grants. Refusing a valid
     * payment is recoverable; granting access for an unverified one is not.
     */
    public function testNullVerifierNeverGrantsAccess(): void
    {
        $this->expectException(PaymentRequiredException::class);

        (new NullPaymentVerifier())->verify(new Request(), $this->requirement());
    }

    /** A failed request delivered nothing, so charging for it would be theft. */
    public function testSettlementOnlyHappensOnSuccess(): void
    {
        $verifier = $this->countingVerifier();

        $this->settle($verifier, new Response('', 500));
        self::assertSame(0, $verifier->settled);

        $this->settle($verifier, new Response('{}', 200));
        self::assertSame(1, $verifier->settled);
    }

    public function testReceiptIsReturnedToTheCaller(): void
    {
        $response = new Response('{}', 200);
        $this->settle($this->countingVerifier(), $response);

        self::assertSame('receipt-1', $response->headers->get('PAYMENT-RESPONSE'));
        self::assertSame('PAYMENT-RESPONSE', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertFalse($response->headers->has('X-PAYMENT-RESPONSE'), 'the v1 header name is gone');
    }

    /**
     * Fail closed: content whose payment did not settle is not handed out
     * (specs/transports-v2/http.md, "Payment Failed" → 402). Otherwise a
     * replayed or underfunded authorisation would verify, run the controller
     * and walk away with the response.
     */
    public function testSettlementFailureAnswers402InsteadOfThePaidContent(): void
    {
        $verifier = new class implements PaymentVerifierInterface {
            public function verify(Request $request, PaymentRequirement $requirement): VerifiedPayment
            {
                return new VerifiedPayment($requirement);
            }

            public function settle(VerifiedPayment $payment): ?string
            {
                throw new SettlementFailedException('Payment settlement failed: insufficient_funds.', 'failed-receipt');
            }
        };

        $event = $this->settleEvent($verifier, new Response('{"ok":true}', 200));
        $response = $event->getResponse();

        self::assertSame(402, $response->getStatusCode());
        self::assertStringNotContainsString('"ok"', (string) $response->getContent());
        self::assertSame('failed-receipt', $response->headers->get('PAYMENT-RESPONSE'));
        self::assertNotNull($response->headers->get('PAYMENT-REQUIRED'));
        self::assertSame('PAYMENT-REQUIRED, PAYMENT-RESPONSE', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('Payment settlement failed: insufficient_funds.', $body['error']);
    }

    /** Any other error from a verifier's settle() fails closed the same way. */
    public function testAnUnexpectedSettlementErrorAlsoAnswers402(): void
    {
        $verifier = new class implements PaymentVerifierInterface {
            public function verify(Request $request, PaymentRequirement $requirement): VerifiedPayment
            {
                return new VerifiedPayment($requirement);
            }

            public function settle(VerifiedPayment $payment): ?string
            {
                throw new \RuntimeException('facilitator unreachable');
            }
        };

        $response = $this->settleEvent($verifier, new Response('{"ok":true}', 200))->getResponse();

        self::assertSame(402, $response->getStatusCode());
        self::assertFalse($response->headers->has('PAYMENT-RESPONSE'));
        self::assertSame('PAYMENT-REQUIRED', $response->headers->get('Access-Control-Expose-Headers'));
    }

    /**
     * AUD-010-F02: the feed answers with public, max-age=900 and
     * stale-while-revalidate. Delivered against a payment, that body would sit
     * in a shared cache and be served to the next callers for nothing.
     */
    public function testAPaidResponseIsNeverStoredByACache(): void
    {
        $request = Request::create('/api/agent/feed', 'GET', server: ['HTTP_PAYMENT_SIGNATURE' => 'payment-payload']);
        $event = new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $table = RequirementTableFactory::create(
            [['pattern' => '^/api/agent/feed', 'amount' => '10000']],
            'eip155:84532',
            '0xAsset',
            '0xPayee',
        );
        $verifier = $this->countingVerifier();
        (new X402RequestListener($table, $verifier, [], true))($event);
        self::assertFalse($event->hasResponse(), 'the payment was accepted');

        // What ProductFeedController answers with.
        $response = (new AgentJsonResponder())->respond(['items' => []], maxAge: 900, request: $request);
        self::assertTrue($response->isCacheable(), 'precondition: the feed response is cacheable on its own');

        (new X402ResponseListener($verifier))(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertFalse($response->isCacheable());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('max-age', $cacheControl);
        self::assertStringNotContainsString('stale-', $cacheControl);
        self::assertSame('receipt-1', $response->headers->get('PAYMENT-RESPONSE'));
    }

    /** Even a failed paid request is addressed to one payer. */
    public function testAFailedPaidResponseIsNotStoredEither(): void
    {
        $response = new Response('', 500, ['Cache-Control' => 'public, max-age=60']);
        $this->settle($this->countingVerifier(), $response);

        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** An unpaid, ungated response keeps whatever caching its controller chose. */
    public function testAnUnpaidResponseKeepsItsCacheHeaders(): void
    {
        $response = (new AgentJsonResponder())->respond(['items' => []], maxAge: 900);
        (new X402ResponseListener($this->countingVerifier()))(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/api/agent/feed'),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertTrue($response->isCacheable());
    }

    private function settle(PaymentVerifierInterface $verifier, Response $response): void
    {
        $this->settleEvent($verifier, $response);
    }

    private function settleEvent(PaymentVerifierInterface $verifier, Response $response): ResponseEvent
    {
        $request = Request::create('/api/agent/feed');
        $request->attributes->set(
            X402RequestListener::PAYMENT_ATTRIBUTE,
            new VerifiedPayment($this->requirement()),
        );

        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );
        (new X402ResponseListener($verifier))($event);

        return $event;
    }

    private function countingVerifier(): PaymentVerifierInterface
    {
        return new class implements PaymentVerifierInterface {
            public int $settled = 0;

            public function verify(Request $request, PaymentRequirement $requirement): VerifiedPayment
            {
                return new VerifiedPayment($requirement);
            }

            public function settle(VerifiedPayment $payment): ?string
            {
                ++$this->settled;

                return 'receipt-'.$this->settled;
            }
        };
    }

    /** @param list<PaymentBypassVoterInterface> $voters */
    private function dispatch(string $path, bool $enabled = true, array $voters = []): RequestEvent
    {
        return $this->dispatchRequest(Request::create($path), $enabled, $voters);
    }

    /** @param list<PaymentBypassVoterInterface> $voters */
    private function dispatchRequest(Request $request, bool $enabled = true, array $voters = []): RequestEvent
    {
        $table = RequirementTableFactory::create(
            [['pattern' => '^/api/agent/feed', 'amount' => '10000', 'description' => 'Product feed']],
            'eip155:84532',
            '0xAsset',
            '0xPayee',
        );

        $event = new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        (new X402RequestListener($table, new NullPaymentVerifier(), $voters, $enabled))($event);

        return $event;
    }

    private function requirement(): PaymentRequirement
    {
        return new PaymentRequirement('^/api/agent/feed', '10000', 'eip155:84532', '0xAsset', '0xPayee');
    }
}
