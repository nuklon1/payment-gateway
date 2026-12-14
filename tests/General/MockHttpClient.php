<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Tests\General;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class MockHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $sentRequests = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $queue = [];

    public function enqueueResponse(ResponseInterface $response): self
    {
        $this->queue[] = $response;
        return $this;
    }

    public function enqueueException(Throwable $exception): self
    {
        $this->queue[] = $exception;
        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sentRequests[] = $request;

        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('MockHttpClient queue is empty.');
        }

        if ($next instanceof Throwable) {
            if ($next instanceof ClientExceptionInterface) {
                throw $next;
            }

            throw new class($next->getMessage(), 0, $next) extends RuntimeException implements ClientExceptionInterface {};
        }

        return $next;
    }
}
