<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/** A provider that is broken the same way for every call, after the good answers given first. */
final class BrokenProviderTransport implements ProviderTransport
{
    /** @var list<string> "METHOD /path" of every call made */
    public array $calls = [];

    /** @param list<array<string, mixed>> $first the JSON answers to the first calls */
    public function __construct(private readonly ProviderResponse|TransportFailure $fault, private array $first = [])
    {
    }

    public function send(string $baseUrl, ProviderRequest $request, ProviderCredential $credential): ProviderResponse
    {
        $this->calls[] = $request->method . ' ' . $request->path;
        $good = array_shift($this->first);
        if ($good !== null) {
            return new ProviderResponse(200, ['Content-Type' => 'application/json'], json_encode($good, JSON_THROW_ON_ERROR));
        }

        return $this->fault instanceof TransportFailure ? throw $this->fault : $this->fault;
    }
}
