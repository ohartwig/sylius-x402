<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Tests;

use Koh\SyliusX402\Config\RequirementTable;
use Koh\SyliusX402\EventListener\X402RequestListener;
use Koh\SyliusX402\EventListener\X402ResponseListener;
use Koh\SyliusX402\Payment\FacilitatorPaymentVerifier;
use Koh\SyliusX402\Payment\PaymentRequiredException;
use Koh\SyliusX402\Payment\PaymentRequirement;
use Koh\SyliusX402\Payment\SettlementFailedException;
use Koh\SyliusX402\Payment\VerifiedPayment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The facilitator-backed verifier (x402 v2 section 7). The cases that matter
 * most are the negative ones: whatever goes wrong — a bad signature, a
 * facilitator that errors, times out or cannot be reached — the caller gets a
 * 402, never the paid content.
 */
#[CoversClass(FacilitatorPaymentVerifier::class)]
final class FacilitatorPaymentVerifierTest extends TestCase
{
    private const URL = 'https://facilitator.example/x402';

    public function testAValidPaymentIsVerifiedWithTheShopsOwnRequirements(): void
    {
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options];

            return new MockResponse('{"isValid":true,"payer":"0xPayer"}', ['http_code' => 200]);
        });

        $payment = $this->verifier($http, apiKey: 'secret')->verify($this->request($this->payload()), $this->requirement());

        self::assertSame('0xPayer', $payment->payer);
        self::assertCount(1, $calls);
        [$method, $url, $options] = $calls[0];
        self::assertSame('POST', $method);
        self::assertSame(self::URL.'/verify', $url);
        self::assertContains('Authorization: Bearer secret', $options['headers']);
        self::assertSame(0, $options['max_redirects']);

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $options['body'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(2, $body['x402Version']);
        self::assertSame($this->requirement()->toAccepts(), $body['paymentRequirements']);
        self::assertSame($this->payload(), $body['paymentPayload']);
    }

    /** `{}` in the client's payload must reach the facilitator as `{}`, not `[]`. */
    public function testThePayloadIsForwardedAsSent(): void
    {
        $sent = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = (string) $options['body'];

            return new MockResponse('{"isValid":true}', ['http_code' => 200]);
        });
        $json = json_encode($this->payload() + ['extensions' => new \stdClass()], \JSON_THROW_ON_ERROR);

        $this->verifier($http)->verify($this->rawRequest(base64_encode($json)), $this->requirement());

        self::assertStringContainsString('"extensions":{}', (string) $sent);
    }

    public function testNoAuthorizationHeaderWithoutAKey(): void
    {
        $headers = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): MockResponse {
            $headers = $options['headers'];

            return new MockResponse('{"isValid":true}', ['http_code' => 200]);
        });

        $this->verifier($http)->verify($this->request($this->payload()), $this->requirement());

        self::assertIsArray($headers);
        foreach ($headers as $header) {
            self::assertStringStartsNotWith('Authorization', (string) $header);
        }
    }

    public function testAnEvmAddressComparesCaseInsensitively(): void
    {
        $payload = $this->payload();
        $payload['accepted']['payTo'] = strtoupper((string) $payload['accepted']['payTo']);
        $http = new MockHttpClient(new MockResponse('{"isValid":true}', ['http_code' => 200]));

        $payment = $this->verifier($http)->verify($this->request($payload), $this->requirement());

        self::assertSame($payload, $payment->payload);
    }

    /**
     * Malformed or mismatched payments never reach the facilitator.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function malformedHeaders(): iterable
    {
        $payload = self::basePayload();

        yield 'not base64' => ['%%%not-base64%%%', 'not valid base64'];
        yield 'not JSON' => [base64_encode('{nope'), 'not valid JSON'];
        yield 'a list' => [base64_encode('[1,2]'), 'not a PaymentPayload'];
        yield 'version 1' => [base64_encode((string) json_encode(['x402Version' => 1] + $payload)), 'x402Version'];
        yield 'no accepted' => [base64_encode((string) json_encode(array_diff_key($payload, ['accepted' => 1]))), 'lacks accepted'];
        yield 'no payload' => [base64_encode((string) json_encode(array_diff_key($payload, ['payload' => 1]))), 'lacks accepted or payload'];
        yield 'too large' => [str_repeat('A', 20000), 'too large'];

        foreach (['scheme' => 'upto', 'network' => 'eip155:8453', 'amount' => '1', 'asset' => '0xOther', 'payTo' => '0x0000000000000000000000000000000000000001'] as $field => $value) {
            $changed = $payload;
            $changed['accepted'][$field] = $value;
            yield 'other '.$field => [base64_encode((string) json_encode($changed)), 'does not match'];
        }
    }

    #[DataProvider('malformedHeaders')]
    public function testAMalformedOrMismatchedPaymentIsRefusedLocally(string $header, string $message): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('The facilitator must not be called.');
        });

        try {
            $this->verifier($http)->verify($this->rawRequest($header), $this->requirement());
            self::fail('Expected the payment to be refused.');
        } catch (PaymentRequiredException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function testAMissingHeaderIsRefused(): void
    {
        $this->expectException(PaymentRequiredException::class);
        $this->expectExceptionMessage('PAYMENT-SIGNATURE header is required');

        $this->verifier(new MockHttpClient())->verify(Request::create('/api/agent/feed'), $this->requirement());
    }

    public function testABadSignatureIsRefused(): void
    {
        $http = new MockHttpClient(new MockResponse(
            '{"isValid":false,"invalidReason":"invalid_exact_evm_payload_signature","payer":"0xPayer"}',
            ['http_code' => 200],
        ));

        $this->expectException(PaymentRequiredException::class);
        $this->expectExceptionMessage('invalid_exact_evm_payload_signature');

        $this->verifier($http)->verify($this->request($this->payload()), $this->requirement());
    }

    /** A facilitator's free text is not repeated to the client; only a section-9 code is. */
    public function testAnUnknownInvalidReasonIsNotEchoed(): void
    {
        $http = new MockHttpClient(new MockResponse('{"isValid":false,"invalidReason":"<script>"}', ['http_code' => 400]));

        try {
            $this->verifier($http)->verify($this->request($this->payload()), $this->requirement());
            self::fail('Expected the payment to be refused.');
        } catch (PaymentRequiredException $exception) {
            self::assertStringNotContainsString('<script>', $exception->getMessage());
            self::assertStringContainsString('invalid_payload', $exception->getMessage());
        }
    }

    /** isValid must be exactly true; a truthy value is not a yes. */
    public function testATruthyIsValidIsNotEnough(): void
    {
        $http = new MockHttpClient(new MockResponse('{"isValid":"true"}', ['http_code' => 200]));

        $this->expectException(PaymentRequiredException::class);

        $this->verifier($http)->verify($this->request($this->payload()), $this->requirement());
    }

    /**
     * Whatever the facilitator does other than answering, the payment is refused.
     *
     * @return iterable<string, array{MockResponse}>
     */
    public static function failingFacilitators(): iterable
    {
        yield 'server error' => [new MockResponse('{"isValid":true}', ['http_code' => 500])];
        yield 'redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://elsewhere.example/verify']])];
        yield 'not JSON' => [new MockResponse('<html>', ['http_code' => 200])];
        yield 'timeout' => [new MockResponse([''], ['error' => 'Idle timeout reached'])];
    }

    #[DataProvider('failingFacilitators')]
    public function testAFailingFacilitatorRefusesThePayment(MockResponse $answer): void
    {
        $this->expectException(PaymentRequiredException::class);
        $this->expectExceptionMessage('could not be verified');

        $this->verifier(new MockHttpClient($answer))->verify($this->request($this->payload()), $this->requirement());
    }

    public function testAnUnreachableFacilitatorRefusesThePayment(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Could not resolve host');
        });

        $this->expectException(PaymentRequiredException::class);

        $this->verifier($http)->verify($this->request($this->payload()), $this->requirement());
    }

    /** Signed authorisations do not travel in clear text. */
    public function testAPlainHttpFacilitatorIsRefused(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('The facilitator must not be called.');
        });

        $this->expectException(PaymentRequiredException::class);

        $this->verifier($http, url: 'http://facilitator.example')->verify($this->request($this->payload()), $this->requirement());
    }

    public function testAFacilitatorOnLocalhostMayUsePlainHttp(): void
    {
        $http = new MockHttpClient(new MockResponse('{"isValid":true}', ['http_code' => 200]));

        $payment = $this->verifier($http, url: 'http://localhost:4021/')->verify($this->request($this->payload()), $this->requirement());

        self::assertSame($this->payload(), $payment->payload);
    }

    public function testANonsenseUrlIsRefused(): void
    {
        $this->expectException(PaymentRequiredException::class);

        $this->verifier(new MockHttpClient(), url: 'facilitator')->verify($this->request($this->payload()), $this->requirement());
    }

    public function testASuccessfulSettlementBecomesThePaymentResponse(): void
    {
        $sent = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = [$url, (string) $options['body']];

            return new MockResponse(
                '{"success":true,"payer":"0xPayer","transaction":"0xabc","network":"eip155:84532","amount":"10000","extensionResponses":{"x":1}}',
                ['http_code' => 200],
            );
        });

        $receipt = $this->verifier($http)->settle($this->verified());

        self::assertSame(self::URL.'/settle', $sent[0] ?? null);
        self::assertStringContainsString('"paymentPayload":'.json_encode($this->payload()), (string) ($sent[1] ?? ''));
        self::assertSame(
            ['success' => true, 'payer' => '0xPayer', 'transaction' => '0xabc', 'network' => 'eip155:84532', 'amount' => '10000'],
            json_decode((string) base64_decode($receipt, true), true),
        );
    }

    public function testAPayloadWithoutItsJsonTextIsEncodedForSettlement(): void
    {
        $sent = '';
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = (string) $options['body'];

            return new MockResponse('{"success":true,"transaction":"0xabc","network":"eip155:84532"}', ['http_code' => 200]);
        });

        $this->verifier($http)->settle(new VerifiedPayment($this->requirement(), $this->payload()));

        self::assertStringContainsString('"paymentPayload":{"x402Version":2', $sent);
    }

    public function testAFailedSettlementCarriesTheFailureResponse(): void
    {
        $http = new MockHttpClient(new MockResponse(
            '{"success":false,"errorReason":"insufficient_funds","payer":"0xPayer","transaction":"","network":"eip155:84532"}',
            ['http_code' => 200],
        ));

        try {
            $this->verifier($http)->settle($this->verified());
            self::fail('Expected the settlement to fail.');
        } catch (SettlementFailedException $exception) {
            self::assertStringContainsString('insufficient_funds', $exception->getMessage());
            self::assertSame(
                ['success' => false, 'errorReason' => 'insufficient_funds', 'payer' => '0xPayer', 'transaction' => '', 'network' => 'eip155:84532'],
                json_decode((string) base64_decode((string) $exception->paymentResponse, true), true),
            );
        }
    }

    /** success without a transaction hash is not a settlement. */
    public function testASuccessWithoutATransactionIsAFailure(): void
    {
        $http = new MockHttpClient(new MockResponse('{"success":true,"network":"eip155:84532"}', ['http_code' => 200]));

        $this->expectException(SettlementFailedException::class);

        $this->verifier($http)->settle($this->verified());
    }

    public function testASettlementTimeoutIsAFailure(): void
    {
        $http = new MockHttpClient(new MockResponse([''], ['error' => 'Idle timeout reached']));

        try {
            $this->verifier($http)->settle($this->verified());
            self::fail('Expected the settlement to fail.');
        } catch (SettlementFailedException $exception) {
            self::assertNull($exception->paymentResponse);
        }
    }

    /**
     * End to end through both listeners: a valid payment gets the content with
     * a receipt; a bad signature, or a facilitator that fails at either step,
     * gets 402 — never 200.
     */
    public function testEndToEndAValidPaymentIsServedWithAReceipt(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"isValid":true,"payer":"0xPayer"}', ['http_code' => 200]),
            new MockResponse('{"success":true,"transaction":"0xabc","network":"eip155:84532"}', ['http_code' => 200]),
        ]);

        $response = $this->roundTrip($this->verifier($http));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"paid":true}', $response->getContent());
        self::assertNotNull($response->headers->get('PAYMENT-RESPONSE'));
    }

    /** @return iterable<string, array{list<MockResponse>}> */
    public static function failingRoundTrips(): iterable
    {
        yield 'bad signature' => [[new MockResponse('{"isValid":false,"invalidReason":"invalid_exact_evm_payload_signature"}', ['http_code' => 200])]];
        yield 'verify error' => [[new MockResponse('oops', ['http_code' => 503])]];
        yield 'verify timeout' => [[new MockResponse([''], ['error' => 'Idle timeout reached'])]];
        yield 'settle error' => [[
            new MockResponse('{"isValid":true}', ['http_code' => 200]),
            new MockResponse('oops', ['http_code' => 500]),
        ]];
        yield 'settle timeout' => [[
            new MockResponse('{"isValid":true}', ['http_code' => 200]),
            new MockResponse([''], ['error' => 'Idle timeout reached']),
        ]];
        yield 'settle refused' => [[
            new MockResponse('{"isValid":true}', ['http_code' => 200]),
            new MockResponse('{"success":false,"errorReason":"invalid_transaction_state","transaction":"","network":"eip155:84532"}', ['http_code' => 200]),
        ]];
    }

    /** @param list<MockResponse> $answers */
    #[DataProvider('failingRoundTrips')]
    public function testEndToEndAnyFailureAnswers402(array $answers): void
    {
        $response = $this->roundTrip($this->verifier(new MockHttpClient($answers)));

        self::assertSame(402, $response->getStatusCode());
        self::assertStringNotContainsString('paid', (string) $response->getContent());
        self::assertNotNull($response->headers->get('PAYMENT-REQUIRED'));
    }

    // --- helpers -------------------------------------------------------------

    private function roundTrip(FacilitatorPaymentVerifier $verifier): Response
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = $this->request($this->payload());
        $requestEvent = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        (new X402RequestListener(new RequirementTable([$this->requirement()]), $verifier, [], true))($requestEvent);
        if ($requestEvent->hasResponse()) {
            return $requestEvent->getResponse();
        }

        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('{"paid":true}', 200));
        (new X402ResponseListener($verifier))($responseEvent);

        return $responseEvent->getResponse();
    }

    private function verifier(MockHttpClient $http, string $url = self::URL, string $apiKey = ''): FacilitatorPaymentVerifier
    {
        return new FacilitatorPaymentVerifier($http, $url, $apiKey, 5.0);
    }

    private function verified(): VerifiedPayment
    {
        return new VerifiedPayment($this->requirement(), $this->payload(), (string) json_encode($this->payload(), \JSON_UNESCAPED_SLASHES), '0xPayer');
    }

    /** @param array<string, mixed> $payload */
    private function request(array $payload): Request
    {
        return $this->rawRequest(base64_encode((string) json_encode($payload, \JSON_UNESCAPED_SLASHES)));
    }

    private function rawRequest(string $header): Request
    {
        return Request::create('https://shop.example/api/agent/feed', 'GET', server: ['HTTP_PAYMENT_SIGNATURE' => $header]);
    }

    private function requirement(): PaymentRequirement
    {
        return new PaymentRequirement(
            pattern: '^/api/agent/feed',
            amount: '10000',
            network: 'eip155:84532',
            asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
            payTo: '0x209693Bc6afc0C5328bA36FaF03C514EF312287C',
            extra: ['name' => 'USDC', 'version' => '2'],
        );
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return self::basePayload();
    }

    /**
     * The PaymentPayload example of specs/x402-specification-v2.md 5.2.1.
     *
     * @return array<string, mixed>
     */
    private static function basePayload(): array
    {
        return [
            'x402Version' => 2,
            'accepted' => [
                'scheme' => 'exact',
                'network' => 'eip155:84532',
                'amount' => '10000',
                'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
                'payTo' => '0x209693Bc6afc0C5328bA36FaF03C514EF312287C',
                'maxTimeoutSeconds' => 60,
                'extra' => ['name' => 'USDC', 'version' => '2'],
            ],
            'payload' => [
                'signature' => '0x2d6a7588d6acca505cbf0d9a4a227e0c52c6c34008c8e8986a1283259764173608a2ce6496642e377d6da8dbbf5836e9bd15092f9ecab05ded3d6293af148b571c',
                'authorization' => [
                    'from' => '0x857b06519E91e3A54538791bDbb0E22373e36b66',
                    'to' => '0x209693Bc6afc0C5328bA36FaF03C514EF312287C',
                    'value' => '10000',
                    'validAfter' => '1740672089',
                    'validBefore' => '1740672154',
                    'nonce' => '0xf3746613c2d920b5fdabc0856f2aeb2d4f88ee6037b8cc5d04a71a4462f13480',
                ],
            ],
        ];
    }
}
