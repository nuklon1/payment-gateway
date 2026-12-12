<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Drivers;

use JsonException;
use Nuklon\PaymentGateway\Contracts\PaymentDriverInterface;
use Nuklon\PaymentGateway\Exceptions\PaymentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

abstract readonly class AbstractJsonDriver implements PaymentDriverInterface
{
    public function __construct(
        protected ClientInterface $httpClient,
        protected RequestFactoryInterface $requestFactory,
        protected StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    protected function sendJson(string $method, string $url, array $payload = [], array $headers = []): array
    {
        try {
            $body = $payload !== [] ? json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '';
        } catch (JsonException $e) {
            throw new PaymentException('Failed to encode request JSON: ' . $e->getMessage(), 0, $e);
        }

        $request = $this->requestFactory->createRequest($method, $url)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== '') {
            $request = $request->withBody($this->streamFactory->createStream($body));
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new PaymentException('HTTP transport error: ' . $e->getMessage(), 0, $e);
        }

        $rawBody = (string) $response->getBody();

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PaymentException("Invalid JSON response (HTTP {$response->getStatusCode()}): {$rawBody}", 0, $e);
        }

        if ($response->getStatusCode() >= 400) {
            $errorMsg = $decoded['message'] ?? $decoded['description'] ?? $decoded['error']['name'] ?? $rawBody;
            throw new PaymentException("Gateway error (HTTP {$response->getStatusCode()}): " . (is_string($errorMsg) ? $errorMsg : $rawBody));
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseJsonBody(string $rawBody): array
    {
        try {
            /** @var array<string, mixed> $data */
            $data = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            return $data;
        } catch (JsonException $e) {
            throw new PaymentException('Invalid webhook JSON payload: ' . $e->getMessage(), 0, $e);
        }
    }
}
